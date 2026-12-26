<?php
/**
 * 補齊 101 卷（2012）以前的公報（gazette）：開放資料和 ppg 冊別網頁只有 101 卷起，
 * ppg 目錄 API 從 40 卷（1951）起都有整冊 PDF（7,782 冊，2026-12-26）。
 *
 * - 冊別清單：https://ppg.ly.gov.tw/ppg/api/v1/publication?queryType=0，一次 500 冊、間隔 3 秒
 *   （存一份到 catalog 參數指定的檔案，重跑時給同一個檔就不再打 API）
 * - 公報編號：{卷:03d}{期:02d}{冊別:02d}（跟 LCIDC01_ 檔名一致；早年有冊別 00）
 * - 發布日期：gazette-txt/{公報編號}.txt 封面「中華民國100 年1 月12 日(星期三)出版」；
 *   還沒轉成文字或是掃描版（89 卷年中以前）就先空著，之後重跑會補上
 * - PDF網址（pdf_url）：目錄給的整冊 PDF 網址（早年是 .../pdf/lib/{編號}.pdf，2000～2006 年是 communique 不是 communique1，
 *   不能用規則組，所以照存）
 * - 寫 gazette-data/{公報編號}.json 和 ES gazette；已有且內容相同的跳過。
 *   101 卷起只補 pdf_url（ES 部分更新、gazette-data 加一個欄位），其他欄位由 gazette.php 處理
 *
 * 使用：
 *   dry=1 php backfill-gazette-catalog.php [catalog.jsonl]   # 只列出會新增／修改的
 *   php backfill-gazette-catalog.php [catalog.jsonl]
 */

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../Importer.php');

$dry = (bool)getenv('dry');
$catalog = $_SERVER['argv'][1] ?? null;
$data_dir = __DIR__ . '/gazette-data';
$txt_dir = __DIR__ . '/gazette-txt';

$books = [];
if ($catalog && file_exists($catalog)) {
    foreach (file($catalog) as $line) {
        $books[] = json_decode($line);
    }
} else {
    for ($page = 1; ; $page ++) {
        $json = json_decode(Importer::getURL("https://ppg.ly.gov.tw/ppg/api/v1/publication?size=500&page={$page}&sortCode=01&queryType=0", 60));
        foreach ($json->items as $item) {
            $books[] = (object)['id' => $item->id, 'title' => $item->title, 'tags' => $item->tags, 'pdf' => $item->attachments[0]->link ?? null];
        }
        if ($page >= $json->totalPages) {
            break;
        }
        sleep(3);
    }
    if ($catalog) {
        file_put_contents($catalog, implode('', array_map(fn($b) => json_encode($b, JSON_UNESCAPED_UNICODE) . "\n", $books)));
    }
}

$stat = ['new' => 0, 'update' => 0, 'same' => 0, 'with_date' => 0];
foreach ($books as $book) {
    if (!preg_match('#^(\d+)-(\d+)-(\d+)$#', $book->id, $m)) {
        error_log("看不懂的冊別：{$book->id}");
        continue;
    }
    [, $vol, $issue, $bk] = array_map('intval', $m);
    $gazette_id = sprintf('%03d%02d%02d', $vol, $issue, $bk);
    if ($vol >= 101) {
        $file = "{$data_dir}/{$gazette_id}.json";
        if (!$book->pdf or !file_exists($file)) {
            continue;
        }
        $old = json_decode(file_get_contents($file), true);
        if (($old['pdf_url'] ?? null) == $book->pdf) {
            $stat['same'] ++;
            continue;
        }
        $stat['update'] ++;
        if (!$dry) {
            $old['pdf_url'] = $book->pdf;
            file_put_contents($file, json_encode($old, JSON_UNESCAPED_UNICODE));
            Elastic::dbBulkInsert('gazette', $gazette_id, ['pdf_url' => $book->pdf]);
        }
        continue;
    }
    $gazette = ['comYear' => $vol, 'comVolume' => $issue, 'comBookId' => $bk, 'published_at' => null, 'pdf_url' => $book->pdf];
    $txt = "{$txt_dir}/{$gazette_id}.txt";
    if (file_exists($txt)) {
        // 只讀開頭 4000 bytes，可能切在 UTF-8 字元中間，先去掉不完整的字元，不然 /u 整段比對失敗
        $head = preg_replace('#\s+#u', '', mb_convert_encoding(file_get_contents($txt, false, null, 0, 4000), 'UTF-8', 'UTF-8'));
        if (preg_match('#中華民國(\d+)年(\d+)月(\d+)日\(星期.\)出版#u', $head, $dm)) {
            $gazette['published_at'] = sprintf('%04d-%02d-%02d', 1911 + $dm[1], $dm[2], $dm[3]);
            $stat['with_date'] ++;
        }
    }
    $file = "{$data_dir}/{$gazette_id}.json";
    $old = file_exists($file) ? json_decode(file_get_contents($file), true) : null;
    if ($old == $gazette) {
        $stat['same'] ++;
        continue;
    }
    $stat[$old ? 'update' : 'new'] ++;
    if ($dry) {
        if ($stat['new'] + $stat['update'] <= 5) {
            echo "{$gazette_id} " . json_encode($gazette) . "\n";
        }
        continue;
    }
    file_put_contents($file, json_encode($gazette, JSON_UNESCAPED_UNICODE));
    Elastic::dbBulkInsert('gazette', $gazette_id, $gazette);
}
if (!$dry) {
    Elastic::dbBulkCommit();
}
echo json_encode($stat) . "\n";
