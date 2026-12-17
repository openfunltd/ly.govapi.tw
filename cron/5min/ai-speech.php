<?php

// AI 逐字稿發言索引（speech_ai，LYAPI /speeches?包含AI=1）：還沒有公報的會議日放 AI 修正版或 AI 轉錄。
// 放 5min：公報匯入、終結版寫進 meet_ai_transcript、新影片轉錄完成後，下一輪就換成更優先的來源。
// 每天記版本簽章，沒變的日子跳過，平常幾秒就結束。只做 2026 年起（更早的會議日應該都有公報，沒有的要去補公報）。
$dir = __DIR__ . '/../../imports/segment';
$cmd = sprintf('cd %s && nice %s index-ai-speech.py --since 2026-01-01 --quiet', escapeshellarg($dir), escapeshellarg($dir . '/.venv/bin/python'));
system($cmd, $ret);
if ($ret != 0) {
    throw new Exception("Failed to run $cmd");
}
