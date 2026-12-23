<?php
// Full 影片的 wav 下載，與 ivod-wav.php（Clip）分開跑、各自有 run.php 的鎖，避免長影片擋住 Clip
// 暫停檔 /tmp/lycron-heavy-io.pause 存在時整輪跳過：infra 要求暫停磁碟重 IO 的批次時（例：別的專案匯出、建索引）放這個檔，恢復時刪掉
if (file_exists('/tmp/lycron-heavy-io.pause')) return;
putenv('mode=full');
// 轉完 wav 後另存 mp4 給畫面分析（cron/5min/ivod-frames.php），存在不公開的固定目錄
if (!getenv('IVOD_VIDEO_DIR')) putenv('IVOD_VIDEO_DIR=' . realpath(__DIR__ . '/../../imports/ivod') . '/video-cache');
include(__DIR__ . '/ivod-wav.php');
