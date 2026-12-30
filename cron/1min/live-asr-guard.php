<?php

// IVOD 直播即時轉錄自動啟停（2026-12-28 Ronny）：每分鐘看森林 ivod-最新實況 今天的直播錄音
//   - 任何會議室 3 分鐘內有新錄音、live-asr.php 沒在跑 → 在背景啟動 live-asr.php 與 live-asr-push.mjs
//     （live-asr.php 會往回補 3 分鐘，開頭不漏；臨時加開的會議、週末開會也會自動接上）
//   - 在跑、但所有會議室 30 分鐘沒有新錄音 → 兩支都停（中午休息會先停，下午開會再自動啟動）
//   - imports/ivod/live-asr.disabled 存在時不啟動（live-asr.php 自己也會看這個檔不送新件）
// run.php 對 1min 的作業超過 1 小時會砍掉，所以 live-asr.php 不在這裡面跑：用 setsid 放到背景，這支只負責檢查、啟動、停止。
// 停掉 live-asr.php 後，whisper-transcript.php 的歷史 ASR 就會借道 asr-tool 的 live 線（見那邊的 live_lane_free()），有直播時自動讓出來。
// 每分鐘把直播狀態寫到 /tmp/lyapi-live-status.json，給 whisper-transcript.php 判斷能不能借道 live 線
// log：imports/ivod/live-asr/{日期}/live-asr.log、live-asr-push.log；pid：imports/ivod/live-asr/live-asr.pid

date_default_timezone_set('Asia/Taipei');   // 沒 include init.inc.php；CLI 預設 UTC，00:00～08:00 會找錯日期的目錄
$dir = realpath(__DIR__ . '/../../imports/ivod');
$live_root = '/srv/data-20t-1/user/open-forest/pure-tw.gov.ly.ivod-最新實況/' . date('Ymd');
$pid_file = "{$dir}/live-asr/live-asr.pid";
const START_IF_NEW = 180;    // 3 分鐘內有新錄音就啟動
const STOP_IF_IDLE = 1800;   // 30 分鐘沒有新錄音就停

// 鎖檔的 fd 會被 setsid 啟動的 live-asr.php、push 繼承（同一個 open file description），結束時不明確解鎖的話，
// 子程式活著鎖就一直在，之後每分鐘的 guard 都拿不到鎖直接結束（2026-12-29 08:46 起狀態檔不再更新、閒置也停不掉）。
// 所以結束時一定 LOCK_UN；鎖檔改名，避開舊檔還被 12-29 那次啟動的子程式鎖著
$lock = fopen('/tmp/lycron-live-asr-guard-v2.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) return;
register_shutdown_function(fn() => flock($lock, LOCK_UN));

// 今天最新一段直播錄音的時間：只看各會議室目錄的修改時間（錄音每分鐘新增一個 .ts，目錄時間跟著更新，
// 2026-12-28 比對 7 間會議室都跟最新的 .ts 一致），不列、不 stat 裡面的檔案（錄音目錄在忙碌的 sdb 上）。
// 會議室目錄名是「會議室-場次」，其他目錄（例 totalspeech）不算
function latest_recording($live_root) {
    $latest = 0;
    foreach (glob($live_root . '/*', GLOB_ONLYDIR) ?: [] as $room) {
        if (preg_match('/^\d+-\d+$/', basename($room))) $latest = max($latest, @filemtime($room) ?: 0);
    }
    return $latest;
}

// pid 還活著、而且真的是那支程式（pid 可能被重用）
function alive($pid, $name) {
    return $pid and posix_kill($pid, 0) and strpos(@file_get_contents("/proc/{$pid}/cmdline") ?: '', $name) !== false;
}

$pids = json_decode(@file_get_contents($pid_file), true) ?: [];
$php_alive = alive($pids['php'] ?? 0, 'live-asr.php');
$push_alive = alive($pids['push'] ?? 0, 'live-asr-push.mjs');
$latest = latest_recording($live_root);
$idle = time() - $latest;

if (!$php_alive and $idle < START_IF_NEW and !file_exists("{$dir}/live-asr.disabled")) {
    $log_dir = "{$dir}/live-asr/" . date('Ymd');
    @mkdir($log_dir, 0775, true);
    // LIVE_ASR_NO_SLOWDOWN、LIVE_ASR_MAX_LOAD=40：即時轉錄最優先，全站降速不擋、load1 超過 40 才暫停（infra 2026-12-30 長期規則；
    // 原本 load1 > 25 或降速就停，12-30 09:30 起逐字稿停了數分鐘）
    // LIVE_ASR_SPK_CONTEXT=60：每次多送前面 60 秒給 pyannote 算講者聲紋，whisper 只轉新的部分（asr-tool asr_start）；3 間以上同時轉時每 3 段送一次（見 live-asr.php）
    // LIVE_REC_TMP：錄音 worker（森林 pure-tw.gov.ly.ivod-最新實況）的暫存目錄，有 4 秒小段，接上才不用等每分鐘合併（延遲約 10 秒，沒接上約 60～70 秒）
    $env = 'LIVE_ASR_STREAM=1 LIVE_ASR_ROOMS=8 LIVE_ASR_START_BACK=180 LIVE_ASR_STREAM_MAX=180 LIVE_ASR_BIG_MAX=180 LIVE_REC_TMP=/tmp/ivod-live LIVE_ASR_NO_SLOWDOWN=1 LIVE_ASR_MAX_LOAD=40 LIVE_ASR_SPK_CONTEXT=60';
    $start = fn($cmd, $log) => intval(shell_exec(sprintf('cd %s && setsid nohup %s >> %s 2>&1 < /dev/null & echo $!',
        escapeshellarg($dir), $cmd, escapeshellarg($log))));
    $pids['php'] = $start("env {$env} nice php live-asr.php", "{$log_dir}/live-asr.log");
    if (!$push_alive) {
        $pids['push'] = $start('node live-asr-push.mjs', "{$log_dir}/live-asr-push.log");
    }
    file_put_contents($pid_file, json_encode($pids));
    error_log("啟動 live-asr.php（pid {$pids['php']}）、push（pid {$pids['push']}）：{$idle} 秒前有新錄音");
} elseif (($php_alive or $push_alive) and $idle > STOP_IF_IDLE) {
    foreach (['php', 'push'] as $k) {
        if (alive($pids[$k] ?? 0, $k === 'php' ? 'live-asr.php' : 'live-asr-push.mjs')) posix_kill($pids[$k], SIGTERM);
    }
    @unlink($pid_file);
    error_log(sprintf('停止 live-asr.php 與 push：%d 分鐘沒有新錄音', $idle / 60));
}

// 給 whisper-transcript.php 借道 live 線用的狀態（它每秒跑一次，不直接碰錄音目錄）
// live-asr.php 是否在跑用 pgrep 看（手動啟動的也算，不只看這支記的 pid）
file_put_contents('/tmp/lyapi-live-status.json.tmp', json_encode([
    'at' => time(), 'latest_recording' => $latest, 'live_asr_running' => (bool)trim(shell_exec('pgrep -f "^php live-asr.php"') ?? ''),
]));
rename('/tmp/lyapi-live-status.json.tmp', '/tmp/lyapi-live-status.json');
