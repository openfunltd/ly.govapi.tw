<?php
// 三讀後沒有總統公布（例：行政院不副署）的法律版本，用咨請公布文附的「三讀通過條文」掃描檔 OCR 補上。
//
// 法律版本平常來自全國法規資料庫，要總統公布後才有；國會圖書館也是比對總統公布才更新。
// 不副署的法律兩邊都不會有新版本，但議事網「最新三讀通過」的咨請公布發文附有三讀通過條文 PDF（掃描檔），
// 這裡把它的 OCR 結果寫成法律版本，並標示是 OCR、尚未公布。
//
// 流程：
// 1. 咨請公布清單（cache/ppg-third-reading-dispatch.json，crawl-third-reading-dispatch.php 產生）裡有公布狀態標籤的，
//    把 PDF 存到 law-data/third-reading-ocr/{發文編號}.pdf
// 2. OCR 目前人工做（Claude 看圖，只看圖不給參考文字），結果存成 law-data/third-reading-ocr/{發文編號}.ocr.json：
//    {"發文編號", "標題", "通過日期", "會議", "條文": [{"條號", "內容", "類型"?: "章"}]}
//    這支只會列出還沒 OCR 的 PDF，不會自己 OCR
// 3. 跟公報比對：議事錄公報（imports/gazette/agenda-tikahtml）會印三讀條文全文，但比咨請公布晚幾週出來。
//    每一條去掉空白後要在公報裡找得到一模一樣的文字；全部找到記「一致」，之後不再比對
// 4. 寫進 ES law_version、law_content：版本編號跟正式版本同規則（{法律編號}:{三讀日期}-{動作}），
//    加上 ocr=true、current=三讀未公布、source=咨請公布文 等欄位；LYAPI 預設不列 ocr=true 的資料
// 5. 之後有正式版本（全國法規資料庫的版本日期 >= 三讀日期）就不再寫，並清掉 OCR 的資料：
//    版本編號相同的，正式版已經寫在同一筆上（bulk 是 upsert），只拿掉 OCR 欄位、刪掉正式版沒有的法條；
//    版本編號不同的（例：覆議後再三讀），整個刪掉
// 6. 結果寫到 cache/law-ocr-versions.json（法律編號 => 版本），import-law.php 用來更新法律的最新版本
//
// 使用：php import-ocr-versions.php           # 排程，放在 import-law-content.php 之後、import-law.php 之前
//      download_only=1 php import-ocr-versions.php
//      dry=1 php import-ocr-versions.php     # 不寫 ES、不寫 cache/law-ocr-versions.json

include(__DIR__ . '/../../init.inc.php');
include_once(__DIR__ . '/../../LawLib.php');
include_once(__DIR__ . '/../../PostThirdReading.php');
include_once(__DIR__ . '/../Importer.php');

$ocr_dir = __DIR__ . '/law-data/third-reading-ocr';
$gazette_dir = __DIR__ . '/../gazette/agenda-tikahtml';
$output_file = __DIR__ . '/../../cache/law-ocr-versions.json';
$dry = getenv('dry');
if (!file_exists($ocr_dir)) {
    mkdir($ocr_dir);
}

$normalize = function ($str) {
    $str = preg_replace('#[\s　]#u', '', $str);
    return str_replace(['(', ')', ',', ';', ':'], ['（', '）', '，', '；', '：'], $str);
};

// 1. 下載 PDF
$dispatches = [];
foreach (PostThirdReading::getDispatchList() as $d) {
    if (!$d['公布狀態'] or !$d['三讀通過條文']) {
        continue;
    }
    $dispatches[$d['發文編號']] = $d;
    $pdf = "{$ocr_dir}/{$d['發文編號']}.pdf";
    if (!file_exists($pdf)) {
        $content = Importer::getURL($d['三讀通過條文'][0], 120);
        if (strpos($content, '%PDF') !== 0) {
            error_log("ocr-versions: {$d['發文編號']} 下載 PDF 失敗 {$d['三讀通過條文'][0]}");
            continue;
        }
        file_put_contents($pdf, $content);
        sleep(1);
    }
    if (!file_exists("{$ocr_dir}/{$d['發文編號']}.ocr.json")) {
        error_log("ocr-versions: {$d['發文編號']} 還沒 OCR：{$d['標題']}");
    }
}
if (getenv('download_only')) {
    exit;
}

// 法律名稱（新制定的法律還沒有版本，laws-versions.csv 沒有，用立法院法律清單）
list($law_titles, $law_version_dates) = PostThirdReading::loadLaws();
$fp = fopen(__DIR__ . '/../../cache/301-law.csv', 'r');
fgetcsv($fp);
while ($rows = fgetcsv($fp)) {
    if (preg_match('#^\d{8}$#', $rows[0]) and $rows[0] % 1000 == 0) {
        $law_titles[sprintf('%05d', $rows[0] / 1000)] ??= $rows[1];
    }
}
fclose($fp);

$official_ids = [];
foreach ($law_version_dates as $law_id => $dates) {
    foreach ($dates as $date => $version_id) {
        $official_ids[$version_id] = $law_id;
    }
}

$bills = PostThirdReading::fetchBills(array_merge(...array_values(array_map(fn($d) => $d['關聯議案'], $dispatches))));

$output = [];
foreach ($dispatches as $dispatch_id => $d) {
    $ocr_file = "{$ocr_dir}/{$dispatch_id}.ocr.json";
    if (!file_exists($ocr_file)) {
        continue;
    }
    $ocr = json_decode(file_get_contents($ocr_file));

    // 法律編號：關聯議案的法律，再用標題篩（一次咨請可能有好幾部法律，這裡只處理標題只提到一部的）
    $laws = [];
    $meet_id = null;
    foreach ($d['關聯議案'] as $billNo) {
        foreach ($bills[$billNo]->laws ?? [] as $law_id) {
            $laws[$law_id] = true;
        }
        foreach ($bills[$billNo]->議案流程 ?? [] as $f) {
            if (($f->狀態 ?? '') == '三讀' and in_array($ocr->通過日期, $f->日期 ?? [])) {
                $meet_id = $f->會議代碼 ?? $meet_id;
            }
        }
    }
    $laws = PostThirdReading::lawsInTitle($d['標題'], array_keys($laws), $law_titles);
    if (count($laws) != 1) {
        error_log("ocr-versions: {$dispatch_id} 對不到唯一的法律：" . json_encode($laws));
        continue;
    }
    $law_id = $laws[0];
    $action = preg_match('#^制定#u', $d['標題']) ? '制定' : '修正';
    $version_id = "{$law_id}:{$ocr->通過日期}-{$action}";

    // 5. 已經有正式版本
    $official = null;
    foreach ($law_version_dates[$law_id] ?? [] as $date => $vid) {
        if ($date >= $ocr->通過日期) {
            $official = $vid;
        }
    }
    if ($official and !$dry) {
        foreach (['law_version', 'law_content'] as $index) {
            $query = ['bool' => ['must' => [
                ['term' => ['version_id.keyword' => $version_id]],
                ['term' => ['ocr' => true]],
            ]]];
            if ($version_id != $official) {
                Elastic::dbQuery("/{prefix}{$index}/_delete_by_query?refresh=true", 'POST', json_encode(['query' => $query]));
                continue;
            }
            if ($index == 'law_content') {
                $result = json_decode(@file_get_contents(__DIR__ . "/law-data/laws-result/{$version_id}.json"));
                $max_idx = $result ? count($result->contents) - 1 : PHP_INT_MAX;
                $del = $query;
                $del['bool']['must'][] = ['range' => ['idx' => ['gt' => $max_idx]]];
                Elastic::dbQuery("/{prefix}{$index}/_delete_by_query?refresh=true", 'POST', json_encode(['query' => $del]));
            }
            Elastic::dbQuery("/{prefix}{$index}/_update_by_query?refresh=true", 'POST', json_encode([
                'query' => $query,
                'script' => ['source' => "for (f in ['ocr', 'source', 'publish_status', 'dispatch_no', 'pdf_url', 'gazette_check']) { ctx._source.remove(f) }"],
            ]));
        }
    }
    if ($official) {
        error_log("ocr-versions: {$dispatch_id} {$version_id} 已有正式版本 {$official}，不寫 OCR 版本");
        continue;
    }

    // 3. 跟公報比對（一致後就不再比）
    $check_file = "{$ocr_dir}/{$dispatch_id}.check.json";
    $check = file_exists($check_file) ? json_decode(file_get_contents($check_file), true) : null;
    if (($check['結果'] ?? '') != '一致') {
        $articles = array_values(array_filter($ocr->條文, fn($a) => ($a->類型 ?? '') != '章'));
        $texts = array_map(fn($a) => $normalize($a->內容), $articles);
        // 公報只會在三讀之後出來；用幾條條文中的短句粗篩（公報 HTML 裡同一句可能被標籤或空白切開，所以多給幾段，任一段找到就算候選）
        $probes = [];
        $sorted = $texts;
        usort($sorted, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_slice($sorted, 0, 5) as $t) {
            foreach ([10, intdiv(mb_strlen($t), 2), max(0, mb_strlen($t) - 20)] as $off) {
                $p = mb_substr($t, $off, 6);
                if (mb_strlen($p) == 6 and !preg_match('#[，。、；：（）]#u', $p)) {
                    $probes[] = '-e ' . escapeshellarg($p);
                }
            }
        }
        $cmd = sprintf("find -L %s -name '*.html' -newermt %s -print0 | xargs -0 -r grep -lF %s",
            escapeshellarg($gazette_dir), escapeshellarg($ocr->通過日期), implode(' ', array_unique($probes)));
        $docs = array_filter(explode("\n", trim(shell_exec($cmd) ?? '')));
        $gazette = [];
        foreach ($docs as $doc) {
            $gazette[basename($doc)] = $normalize(html_entity_decode(strip_tags(file_get_contents($doc))));
        }
        $check = ['結果' => '未找到公報', '公報' => [], '不一致條文' => [], '比對時間' => date('c')];
        if ($gazette) {
            foreach ($articles as $i => $a) {
                $found = array_keys(array_filter($gazette, fn($g) => mb_strpos($g, $texts[$i]) !== false));
                if ($found) {
                    $check['公報'] = array_values(array_unique(array_merge($check['公報'], $found)));
                } else {
                    $check['不一致條文'][] = $a->條號;
                }
            }
            $check['結果'] = $check['不一致條文'] ? '不一致' : '一致';
            if (!$check['公報']) {
                $check['公報'] = array_keys($gazette);
            }
        }
        file_put_contents($check_file, json_encode($check, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    // 4. 寫進 ES
    $history = [];
    $history[] = array_filter([
        '進度' => '三讀',
        '會議日期' => $ocr->通過日期,
        '會議代碼' => $meet_id,
    ]);
    $h = [
        '進度' => '咨請公布',
        '會議日期' => $d['發文日期'],
        '發文字號' => $d['發文字號'],
        '網址' => $d['網址'],
        '公布狀態' => implode('、', $d['公布狀態']),
        '三讀通過條文' => $d['三讀通過條文'][0],
    ];
    $history[] = $h;
    $common = [
        'ocr' => true,
        'source' => '咨請公布文',
        'publish_status' => implode('、', $d['公布狀態']),
        'dispatch_no' => $d['發文字號'],
        'pdf_url' => $d['三讀通過條文'][0],
        'gazette_check' => [
            'result' => $check['結果'],
            'gazette' => array_map(fn($f) => preg_replace('#^LCIDC01_(.*)\.doc\.html$#', '$1', $f), $check['公報']),
            'checked_at' => $check['比對時間'],
        ],
    ];
    $dry or Elastic::dbBulkInsert('law_version', $version_id, array_merge([
        'version_id' => $version_id,
        'law_id' => $law_id,
        'date' => $ocr->通過日期,
        'action' => $action,
        'current' => '三讀未公布',
        'history' => $history,
    ], $common));

    $contents = [['rule_no' => '法律名稱', 'content' => $law_titles[$law_id]]];
    foreach ($ocr->條文 as $a) {
        if (($a->類型 ?? '') == '章') {
            $contents[] = ['section_name' => "{$a->條號} {$a->內容}"];
        } else {
            $contents[] = ['rule_no' => $a->條號, 'content' => $a->內容];
        }
    }
    foreach ($contents as $idx => $c) {
        $law_content_id = "{$law_id}:{$version_id}:{$idx}";
        $dry or Elastic::dbBulkInsert('law_content', $law_content_id, array_merge([
            'law_content_id' => $law_content_id,
            'law_id' => $law_id,
            'version_id' => $version_id,
            'idx' => $idx,
            'current' => '三讀未公布',
            'version_trace' => 'new',
        ], $c, ['ocr' => true]));
    }
    $output[$law_id] = [
        'version_id' => "{$ocr->通過日期}-{$action}",
        'date' => $ocr->通過日期,
        'action' => $action,
        'ocr' => true,
    ];
    error_log("ocr-versions: {$dispatch_id} {$version_id} " . count($contents) . " 筆法條，公報比對：{$check['結果']}");
}
if ($dry) {
    echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit;
}
Elastic::dbBulkCommit();
file_put_contents($output_file, json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
