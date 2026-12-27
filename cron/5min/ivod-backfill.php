<?php

// IVOD 影片長期回補：由新往舊補下載還沒分析過的 Full 影片到 imports/ivod/video-cache（原本只補到 2020 年，
// 2026-12-27 Ronny 決定一路往回補、infra 同意資源，--until 改成 2000-01-01，等於補到最舊的一支；2013-09 以前的抓 300K），
// 分析交給 ivod-frames.php（run-frames.py，新影片優先）。infra 2026-12-16 同意常態跑：一次一支、照順序下載，
// 全站降速旗標亮著、暫存超過 16GB（infra 同意；8GB 時一支大會議就占滿，第二支分析等不到影片）、IVOD 出錯退避時這一輪直接結束（細節見 imports/ivod/backfill-video.py）。
// run.php 對 5min 的作業超過 1 小時會砍掉，所以每輪最多 45 分鐘開始新的下載（下載一支 8 小時影片約 15 分鐘，不會切在中間）；系統碟剩不到 50GB 會停並報錯（run.php 發到 Slack）。
// 暫停檔 /tmp/lycron-heavy-io.pause 存在時整輪跳過：infra 要求暫停磁碟重 IO 的批次時（例：別的專案匯出、建索引）放這個檔，恢復時刪掉
if (file_exists('/tmp/lycron-heavy-io.pause')) return;
$dir = __DIR__ . '/../../imports/ivod';
if (!getenv('IVOD_VIDEO_DIR')) putenv('IVOD_VIDEO_DIR=' . realpath($dir) . '/video-cache');
$cmd = sprintf('cd %s && https_proxy= HTTPS_PROXY= nice python3 backfill-video.py --continue --until 2000-01-01 --max-minutes 45 --max-gb 100', escapeshellarg($dir));
system($cmd, $ret);
if ($ret != 0) {
    throw new Exception("Failed to run $cmd");
}
