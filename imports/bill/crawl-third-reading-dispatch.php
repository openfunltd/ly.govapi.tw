<?php

// 立法院三讀後「咨請總統公布」的發文紀錄（議事暨公報資訊網「最新三讀通過」）
//
// 三讀 → 下次院會確認議事錄 → 立法院發文咨請總統公布 → （覆議）→ 總統公布 → 施行。
// 這支抓的是「咨請公布」這一步：發文日期、發文字號、關聯議案、三讀通過條文 PDF，
// 以及頁面上的公布狀態標籤（例：「不副署未公布」，正常公布的沒有標籤）。
//
// 結果存在 cache/ppg-third-reading-dispatch.json（以發文編號為 key），
// BillParser::addBillInfo 寫進議案的「議案流程」、import-law-content.php 寫進法律版本的「歷程」。
//
// 使用：
//   php crawl-third-reading-dispatch.php          # 只抓今年和去年（排程用）
//   full=1 php crawl-third-reading-dispatch.php   # 從民國 99 年（清單最早的資料）抓到今年
//
// 清單 API 一次最多回 1000 筆，所以按年分次抓。每筆的詳細頁（關聯議案、公布狀態）只在
// 第一次看到、發文日期在 90 天內、或有公布狀態標籤（狀態可能會變）時重抓，每次間隔 1 秒。
// 有新增或變動的發文，會把關聯議案的 bill-data 時間戳記歸零，讓後面的匯入重新產生這些議案。

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../Importer.php');

$cache_file = __DIR__ . '/../../cache/ppg-third-reading-dispatch.json';
$cache = file_exists($cache_file) ? (json_decode(file_get_contents($cache_file), true) ?: []) : [];

$this_year = intval(date('Y')) - 1911;
$years = getenv('full') ? range(99, $this_year) : [$this_year - 1, $this_year];

$parse_roc_date = function ($str) {
    if (!preg_match('#(\d+)年(\d+)月(\d+)日#u', $str, $m)) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', intval($m[1]) + 1911, $m[2], $m[3]);
};

$list = [];
foreach ($years as $y) {
    $url = sprintf('https://ppg.ly.gov.tw/ppg/api/v1/latest-pass-third-reading?size=-1&page=1&sortCode=11&startDate=%03d/01/01&endDate=%03d/12/31&queryType=0', $y, $y);
    $json = json_decode(Importer::getURL($url, 60));
    if (!$json or !isset($json->items)) {
        throw new Exception("三讀通過清單回傳非 JSON: {$url}");
    }
    if (count($json->items) < ($json->totalItems ?? 0)) {
        throw new Exception("{$y} 年三讀通過清單超過單次上限（{$json->totalItems} 筆），需要改分頁");
    }
    foreach ($json->items as $item) {
        $list[$item->id] = $item;
    }
    sleep(1);
}
error_log(sprintf('三讀咨請公布清單：%d 年～%d 年共 %d 筆', $years[0], end($years), count($list)));

$changed_bills = [];
$fetched = 0;
foreach ($list as $id => $item) {
    $info = $item->content3 ?? $item->content ?? '';
    $date = $parse_roc_date($info);
    $no = preg_match('#（?\(?\s*(台立院[^)）]*號)\s*\)?#u', $info, $m) ? trim($m[1]) : null;

    $old = $cache[$id] ?? null;
    $need_detail = (!$old
        || ($date and strtotime($date) > strtotime('-90 days'))
        || !empty($old['公布狀態']));
    $record = [
        '發文編號' => (string)$id,
        '標題' => trim($item->title ?? ''),
        '發文日期' => $date,
        '發文字號' => $no,
        '網址' => "https://ppg.ly.gov.tw/ppg/bills/latest-pass-third-readings/{$id}/process",
        '公布狀態' => $old['公布狀態'] ?? [],
        '關聯議案' => $old['關聯議案'] ?? [],
        '三讀通過條文' => $old['三讀通過條文'] ?? [],
    ];

    if ($need_detail) {
        sleep(1);
        try {
            $html = Importer::getURL($record['網址'], 60);
        } catch (Exception $e) {
            error_log("{$id} 詳細頁抓取失敗: " . $e->getMessage());
            $html = null;
        }
        if ($html and strpos($html, '關聯議案') !== false) {
            $fetched++;
            // 公布狀態標籤（正常公布的沒有）
            preg_match_all('#<span class="badge fs-7 badge-lagoon">\s*(.*?)\s*</span>#su', $html, $m);
            $record['公布狀態'] = array_values(array_filter(array_map('trim', array_map('strip_tags', $m[1]))));
            preg_match_all('#/ppg/bills/(\d+)/details#', $html, $m);
            $record['關聯議案'] = array_values(array_unique($m[1]));
            preg_match_all('#href="([^"]+)"\s+title="三讀通過條文下載[^"]*"#u', $html, $m);
            $record['三讀通過條文'] = array_values(array_unique($m[1]));
        }
    }

    $cmp = fn($r) => json_encode(array_diff_key($r ?? [], ['抓取時間' => 1]), JSON_UNESCAPED_UNICODE);
    if ($cmp($old) !== $cmp($record)) {
        foreach (array_unique(array_merge($record['關聯議案'], $old['關聯議案'] ?? [])) as $billNo) {
            $changed_bills[$billNo] = true;
        }
        $record['抓取時間'] = date('c');
    } else {
        $record['抓取時間'] = $old['抓取時間'] ?? date('c');
    }
    $cache[$id] = $record;
    if ($need_detail and $fetched % 100 == 99) {
        // 全量補抓要一小時，中途存檔，失敗重跑時已抓的不用再抓
        file_put_contents($cache_file, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

ksort($cache);
file_put_contents($cache_file, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

// 讓有變動的議案在這一輪 import 時重新產生（import 以 bill-data 時間戳記早於 bill-html 判斷要不要重做；
// 不動 bill-html，避免改到「資料抓取時間」）
$touched = 0;
foreach (array_keys($changed_bills) as $billNo) {
    $path = __DIR__ . "/bill-data/{$billNo}.json.gz";
    if (file_exists($path)) {
        touch($path, 0, 0);
        $touched++;
    }
}
error_log(sprintf('三讀咨請公布：詳細頁抓 %d 筆，變動議案 %d 件（其中 %d 件會重新匯入）', $fetched, count($changed_bills), $touched));
