<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../../imports/Importer.php');

$term = getenv('term');
if (!$term) {
    $term = 11;
    putenv('term=' . $term);
}

// 從線上抓取所有資料，並存入 cache/bill-list.jsonl.$term.$date
$target_jsonl = sprintf(__DIR__ . '/../../cache/bill-list.jsonl.%02d.%d', $term, date('Ymd'));
if (true) { //!file_exists($target_jsonl)) {
    $cmd = sprintf("php %s > %s",
        escapeshellarg(__DIR__ . '/../../imports/bill/crawl-list.php'),
        escapeshellarg($target_jsonl)
    );
    system($cmd, $ret);
    if ($ret) {
        throw new Exception("{$cmd} failed");
    }
}

foreach ([
    'crawl-lis-progress.php',
    'check-lis-progress.php',
    'crawl-third-reading-dispatch.php', // 三讀後咨請總統公布的發文，要在匯入議案前跑
    '../law/crawl-president-orders.php', // 歐噴資料庫的總統令
    'map-post-third-reading.php', // 咨請公布、覆議、總統公布對到議案和法律版本
    'check-updated-bill.php',
    'crawl-entry.php',
    'crawl-doc.php',
    'parse-doc.php',
] as $script) {
    $cmd = sprintf("php %s %s",
        escapeshellarg(__DIR__ . '/../../imports/bill/' . $script),
        escapeshellarg($target_jsonl)
    );
    system($cmd, $ret);
    if ($ret) {
        // 這幾步失敗不中斷後面的流程（各自獨立），但一定要留下明顯紀錄：
        // 2026-07-24～10-21 check-lis-progress.php 每輪 fatal 都沒人發現，三讀資訊因此三個月沒更新
        error_log("bill: {$script} failed (exit={$ret})，後續步驟照常執行");
    }
}

// 匯入有變動的議案（判斷規則見 imports/bill/import-bill.php 的 needReimport()）
$cmd = sprintf("php %s %s",
    escapeshellarg(__DIR__ . '/../../imports/bill/import-bill.php'),
    escapeshellarg($target_jsonl)
);
system($cmd, $ret);
if ($ret) {
    throw new Exception("{$cmd} failed");
}
