#!/usr/bin/env php
<?php

include(__DIR__ . '/../init.inc.php');

$cmd = $_SERVER['argv'][1];

$start = microtime(true);
if (!is_file($cmd)) {
    throw new Exception("File not found: $cmd");
}
$cmd_id = implode('_', array_slice(explode('/', $cmd), -2));
// 暫停檔 /tmp/lycron-ivod.pause：IVOD 本地檔／ES ivod 大改（例：2026-12-25 改 IVOD 代碼）時放這個檔，
// 讀寫 IVOD 資料的排程整輪跳過，改完刪掉就恢復。檔案內容可以寫原因
if (file_exists('/tmp/lycron-ivod.pause') && in_array(basename($cmd, '.php'), [
    'ivod-html', 'import-ivod', 'ivod-wav', 'ivod-wav-full', 'ivod-backfill', 'ivod-frames', 'asr-llm', 'ai-speech', 'speaker-embed', 'meet',
])) {
    exit;
}
// 前一輪還在跑多久才算卡住、要砍掉重跑：依排程間隔（3hr 的一輪平常 15～80 分鐘，IO 慢時可能超過 3 小時，不能用 1 小時）
$kill_after = [
    '1min' => 3600, '5min' => 3600, '1hr' => 3 * 3600, '3hr' => 6 * 3600,
][basename(dirname($cmd))] ?? 12 * 3600;
$pid_file = "/tmp/lycron-{$cmd_id}.pid";
if (file_exists($pid_file)) {
    $pid = intval(file_get_contents($pid_file));
    if ($pid and posix_kill($pid, 0)) {
        $run_time = time() - filemtime($pid_file);
        if ($run_time > $kill_after) {
            // Kill the stuck process group and remove the PID file so we can re-run.
            posix_kill(-$pid, SIGTERM);   // send SIGTERM to process group
            sleep(3);
            if (posix_kill($pid, 0)) {
                posix_kill(-$pid, SIGKILL); // force kill if still alive
                sleep(1);
            }
            if (posix_kill($pid, 0)) {
                // 砍不掉就不要再開一份，免得兩輪同時跑
                throw new Exception("Already running and cannot kill: $cmd (pid={$pid})");
            }
            unlink($pid_file);
            error_log("run.php: killed stuck {$cmd_id} (pid={$pid}, run_time={$run_time}s)");

            $data = [
                'id' => "{$cmd_id}-{$start}",
                "cmd_id" => $cmd_id,
                "start" => date('c', $start),
                'end' => date('c'),
                'log_at' => microtime(true),
                "delta" => 0,
                'output' => [
                    'stdout' => '',
                    'stderr' => "killed after running over {$kill_after}s ({$run_time}s)",
                ],
                'pid' => $pid,
                'code' => 255,
            ];

            Elastic::dbBulkInsert('logs-cron-' . date('Y'), null, $data);
            Elastic::dbBulkCommit();
            // fall through — PID file is gone, will start fresh below
        } else {
            throw new Exception("Already running: $cmd");
        }
    }
}
// 自己開一個 process group（pgid = 自己的 pid），卡住時上面的 posix_kill(-$pid) 才砍得到這一輪底下所有子程序。
// 原本 pgid 是 cron.php 的，-$pid 找不到 group，舊的一輪沒被砍掉，pid 檔卻被刪掉，結果兩輪同時跑。
posix_setsid();
$pid = getmypid();
file_put_contents($pid_file, $pid);

// 讀寫量：子程序被回收後，/proc/self/io 會把它們的量加進來，所以結束減開始就是這一輪（含底下所有被等待結束的子程序）的總量。
// 背景脫離（setsid nohup）的程式不會算進來。rchar/wchar 含快取命中與網路（ES）；read_bytes/write_bytes 是實際到碟的量，ZFS 上不準
function proc_io() {
    $io = [];
    foreach (@file('/proc/self/io') ?: [] as $line) {
        [$k, $v] = array_map('trim', explode(':', $line));
        $io[$k] = intval($v);
    }
    return $io;
}
$io_start = proc_io();

if (!is_executable($cmd)) {
    $cmd = "/usr/bin/env php $cmd";
}
$proc = proc_open($cmd, [
    0 => ['pipe', 'r'],
    1 => ['file', "/tmp/run-{$pid}-1.log", 'w'],
    2 => ['file', "/tmp/run-{$pid}-2.log", 'w'],
], $pipes);

if (is_resource($proc)) {
    fclose($pipes[0]);
    $ret = proc_close($proc);
    $stdout = file_get_contents("/tmp/run-{$pid}-1.log");
    $stderr = file_get_contents("/tmp/run-{$pid}-2.log");
    unlink("/tmp/run-{$pid}-1.log");
    unlink("/tmp/run-{$pid}-2.log");
} else {
    $ret = 1;
}

$delta = microtime(true) - $start;
$io = [];
foreach (proc_io() as $k => $v) {
    if (in_array($k, ['rchar', 'wchar', 'syscr', 'syscw', 'read_bytes', 'write_bytes'])) {
        $io[$k] = $v - ($io_start[$k] ?? 0);
    }
}

$data = [
    'id' => "{$cmd_id}-{$start}",
    "cmd_id" => $cmd_id,
    "start" => date('c', $start),
    'end' => date('c'),
    "delta" => $delta,
    'log_at' => microtime(true),
    'output' => [
        'stdout' => $stdout,
        'stderr' => $stderr,
    ],
    'pid' => $pid,
    'code' => $ret,
    'io' => $io,
];

Elastic::dbBulkInsert('logs-cron-' . date('Y'), null, $data);
Elastic::dbBulkCommit();
