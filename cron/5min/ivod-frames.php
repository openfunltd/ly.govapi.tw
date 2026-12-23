<?php

// IVOD 畫面分析：ivod-wav-full.php 轉完 wav 後保留的 Full 影片（imports/ivod/video-cache），
// 逐支跑 ivod_frames.py（人臉、投影片、表決畫面、會議狀態等），結果寫到 imports/ivod/frames/{id}/，跑完刪影片。
// 獨立一個檔案，各自有 run.php 的鎖；run.php 對 5min 的作業超過 1 小時會砍掉，所以每輪最多 50 分鐘。
// 沒有影片時安靜結束。
// 暫停檔 /tmp/lycron-heavy-io.pause 存在時整輪跳過：infra 要求暫停磁碟重 IO 的批次時（例：別的專案匯出、建索引）放這個檔，恢復時刪掉
if (file_exists('/tmp/lycron-heavy-io.pause')) return;
$dir = __DIR__ . '/../../imports/ivod';
if (!getenv('IVOD_VIDEO_DIR')) putenv('IVOD_VIDEO_DIR=' . realpath($dir) . '/video-cache');
$cmd = sprintf('cd %s && nice -n 19 %s run-frames.py --max-minutes 50', escapeshellarg($dir), escapeshellarg($dir . '/.venv/bin/python'));
system($cmd, $ret);
if ($ret != 0) {
    throw new Exception("Failed to run $cmd");
}
