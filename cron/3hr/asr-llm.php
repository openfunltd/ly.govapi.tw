<?php

// AI 修正版：30 天內「AI 轉錄完成、沒有公報、還沒整理過」的會議日，用 claude -p 整理後寫進 meet_ai_transcript。
// 跟 meet.php 分開跑（一場要 10～15 分鐘，不要卡住公報匯入）；run.php 的 pid 檔防止前一輪還沒跑完又開一輪。
$dir = __DIR__ . '/../../imports/segment';
$cmd = sprintf('cd %s && %s run-asr-llm.py', escapeshellarg($dir), escapeshellarg($dir . '/.venv/bin/python'));
system($cmd, $ret);
if ($ret != 0) {
    throw new Exception("Failed to run $cmd");
}
