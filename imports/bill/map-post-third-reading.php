<?php

// 算出三讀之後的流程（咨請公布、覆議、總統公布）對到哪些議案、法律版本，存到 cache/post-third-reading.json。
// 議案匯入（BillParser::addBillInfo）和法律版本匯入（import-law-content.php）都讀這份。
// 議案的結果有變動時，把該議案 bill-data 的修改時間歸零，讓這一輪的議案匯入重新產生它（見 import-bill.php 的 needReimport()）。

include(__DIR__ . '/../../init.inc.php');
include_once(__DIR__ . '/../../PostThirdReading.php');

$old = PostThirdReading::getCache();
$new = PostThirdReading::build();
error_log('三讀後流程：' . json_encode($new['stat'], JSON_UNESCAPED_UNICODE));

$tmp = PostThirdReading::CACHE_FILE . '.tmp';
file_put_contents($tmp, json_encode($new, JSON_UNESCAPED_UNICODE));
rename($tmp, PostThirdReading::CACHE_FILE);

$changed = 0;
$touched = 0;
foreach (array_unique(array_merge(array_keys($old['by_bill'] ?? []), array_keys($new['by_bill']))) as $billNo) {
    if (json_encode($old['by_bill'][$billNo] ?? null) === json_encode($new['by_bill'][$billNo] ?? null)) {
        continue;
    }
    $changed++;
    $path = __DIR__ . "/bill-data/{$billNo}.json.gz";
    if (file_exists($path)) {
        touch($path, 0, 0);
        $touched++;
    }
}
error_log("三讀後流程：議案有變動 {$changed} 件（其中 {$touched} 件會重新匯入）");
