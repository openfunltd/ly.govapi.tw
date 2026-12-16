<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../../imports/Importer.php');

$term = getenv('term');
if (!$term) {
    $term = 11;
    putenv('term=' . $term);
}

foreach ([
    'gazette.php',
    'gazette-ppg.php',  // 開放資料 41 漏收的公報目錄（整冊、冊裡漏項目、修憲委員會）從 ppg 公報網頁補，要在 gazette.php 之後、crawl-doc 之前
    'gazette/crawl.php',
    'gazette/crawl-doc.php',
    'gazette/parse-vote.php',
    'gazette/parse-sub-documents.py',  // 公報網頁 → 各子文件的 PDF 與頁碼（gazette-data 的 sub_documents），meet 的 enrich-gazette-pdf-links 靠它補 pdf_url；--missing：還沒有子文件、或公報網頁重抓過的才解析（只解析網頁，不連網）
    'gazette/build-gazette-reader.php',  // 公報閱讀器：只更新已轉好的冊的 index.json（章節清單、目錄比頁面晚到）；頁面由 crawl.php 下載新公報時轉
] as $script) {
    $cmd = sprintf("%sphp %s",
        $script == 'gazette/build-gazette-reader.php' ? 'index_only=1 ' : '',
        escapeshellarg(__DIR__ . '/../../imports/' . $script)
    );
    if (substr($script, -3) == '.py') {
        $cmd = sprintf("python3 %s --missing",
            escapeshellarg(__DIR__ . '/../../imports/' . $script)
        );
    }
    system($cmd, $ret);
    if ($ret != 0) {
        throw new Exception("Failed to run $cmd");
    }
}
