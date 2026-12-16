<?php

// AI 修正版：30 天內「AI 轉錄整天完成、沒有公報、還沒整理過」的會議日，用 claude -p 整理後寫進 meet_ai_transcript。
// 放 5min：影片轉錄完成（import-ivod 寫進 ivod-data）後不用等 3 小時；沒有要跑的會議日時幾秒就結束。
// 獨立一個檔案（不寫進 import-ivod.php）：一場要 10～15 分鐘，各自有 run.php 的 pid 鎖，才不會擋住 ivod 匯入。
// run.php 對 5min 的作業跑超過 1 小時會砍掉，所以每輪最多 50 分鐘，剩下的下一輪接著做。
$dir = __DIR__ . '/../../imports/segment';
$cmd = sprintf('cd %s && %s run-asr-llm.py --max-minutes 50', escapeshellarg($dir), escapeshellarg($dir . '/.venv/bin/python'));
system($cmd, $ret);
if ($ret != 0) {
    throw new Exception("Failed to run $cmd");
}
