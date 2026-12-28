<?php

// 早年掃描版公報（40～89 卷）整冊 OCR：imports/gazette/ocr-scan.py，結果存 lydata/gazette-ocr，之後再切會議、發言。
// 2026-12-28 起全天跑（Ronny 取消 4090 的時段限制），連線數、降速、load 的規則見 ocr-scan.py。
// run.php 對 1hr 的作業超過 3 小時會砍掉，每輪最多 150 分鐘，沒做完的冊下一輪從下一頁接著做。
if (file_exists('/tmp/lycron-heavy-io.pause')) return;
$dir = __DIR__ . '/../../imports/gazette';
$cmd = sprintf('cd %s && nice -n 19 python3 ocr-scan.py', escapeshellarg($dir));
system($cmd, $ret);
if ($ret != 0) {
    throw new Exception("Failed to run $cmd");
}
