<?php
/**
 * live-asr.php：IVOD 直播即時轉錄（常駐）。
 *
 * 讀森林 block pure-tw.gov.ly.ivod-最新實況 錄下的直播音訊（{日期}/{會議室}-{場次}/*.ts，約 1 分鐘一個檔，
 * 檔名開頭是第一段的牆上時間），在停頓處切段（追上即時時 45～90 秒一段，落後很多時一次最長約 5 分鐘，見 cutRange()），送 asr-tool 的 pipeline（whisper medium＋pyannote，
 * 帶 embedding），講者用 IVodParser::identifySpeaker 比對聲紋庫，結果寫到 live-asr/{日期}/{會議室}-{場次}/chunks.jsonl。
 *
 * 2026-12-22 用 12-21 公聽會（IVOD 17922）模擬：每段 4～6 秒轉完，跟 Full 的 AI 逐字稿相似度約 0.96；
 * 直播比 Full 影片固定晚約 9.5 秒（LIVE_FULL_LAG），Full 上架後可依此換算成 Full 的秒數沿用。
 *
 * 送件規則（infra 2026-12-22）：
 *  - 全部會議由這支程式統一送件，一次只有一個 job；送件交給 asr-tool 的先進先出佇列，不插隊
 *  - 每段送出前過 slowdown_wait，load1 > 25 暫停
 *  - asr-tool 回 503（GPU 被其他服務佔用）等失敗：音訊留著，退避 1、2、4…最長 10 分鐘後補送
 *  - 關掉：touch live-asr.disabled（每輪檢查，有這個檔就不送新件）
 *  - 每段記錄排隊時間（wait）與處理時間（proc），評估要不要在 asr-tool 加優先權
 *
 * 範圍：LIVE_ASR_ROOMS（預設 3）＝同時最多轉幾場；院會一定轉，其他依開始錄的先後。
 *
 * 輸出 chunks.jsonl 一行一段：
 *   {"start": "2026-12-22T09:41:41.572+08:00", "end": ..., "audio_start": 秒（這場錄音第 0 秒起算）, "audio_end": ...,
 *    "segments": [{"start": 秒, "end": 秒, "text": "...", "speaker": "SPEAKER_00"}],   // 秒數是這場錄音起算
 *    "speakers": [{"id": "SPEAKER_00", "seconds": 33.2, "person_name": "韓國瑜", "label": "韓院長國瑜", "score": 0.81}],
 *    "submitted_at": ..., "wait": 秒, "proc": 秒}
 *   同一段裡的 SPEAKER_XX 只在這段內有意義（每段各自分群）。
 *
 * 用法：
 *   php live-asr.php                       # 常駐，處理今天的直播
 *   php live-asr.php --dry 20261221        # 只切段、不送 asr-tool（看切點），處理那天全部錄音
 */
include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/IVodParser.php');
putenv('https_proxy');   // 這支只打 asr-tool 與 ES，不走 config.php 給立法院用的 proxy

const LIVE_ROOT = '/srv/data-20t-1/user/open-forest/pure-tw.gov.ly.ivod-最新實況';
const LIVE_FULL_LAG = 9.5;
// 追上即時的時候：45～90 秒間找停頓；LIVE_ASR_FAST=1 改成 8～15 秒（測即時的極限，句子常被切斷、講者辨識也較差）
$fast = (bool)getenv('LIVE_ASR_FAST');
define('CUT_MIN', $fast ? 8 : 45);
define('CUT_TARGET', $fast ? 10 : 60);
define('CUT_MAX', $fast ? 15 : 90);
define('SEG_SECONDS', 4);   // 直播 HLS 每段 4 秒
// LIVE_ASR_STREAM=1 暫定字模式：追上即時後不等停頓，每多 STREAM_STEP 秒新音訊就把「上次確定的位置～現在」整段送轉；
// 結果除了最後一句都定案（寫 chunks.jsonl），最後一句可能還沒講完，當暫定字寫 provisional.json（網頁灰字），
// 下一次從這句開頭重轉，換成完整的版本。落後超過 STREAM_MAX_LAG 秒就照一般切法追進度
define('STREAM', (bool)getenv('LIVE_ASR_STREAM'));
define('STREAM_STEP', 4);
// 佇列裡有別人的 job（我們這段排隊超過 STREAM_BUSY_WAIT 秒）就把送件間隔拉長成 STREAM_BUSY_STEP，排隊降回 1 秒內再恢復
define('STREAM_BUSY_STEP', 15);
define('STREAM_BUSY_WAIT', 3);
$stream_step = STREAM_STEP;
// LIVE_ASR_SKIP=N：落後超過 N 秒就跳過中間、直接從最新 N 秒開始轉（看即時用；跳過的部分等 Full 上架再轉）
$skip_lag = intval(getenv('LIVE_ASR_SKIP') ?: 0);
// LIVE_ASR_START_BACK=N：程式啟動時各場次落後超過 N 秒就從最新 N 秒前開始（不從開會或上次停的地方補起）
$start_back = intval(getenv('LIVE_ASR_START_BACK') ?: 0);
// 一個 job 從送出起超過 LIVE_ASR_JOB_TIMEOUT 秒（預設 120，含排隊）還沒結束就放棄：刪掉 job 和輸入檔，照送件失敗退避後補送。
// 12-23 試跑時 ccdata 一支 2.4 小時的錄影排在前面，我們的 job 等了 277 秒，5 場一起停住
$job_timeout = intval(getenv('LIVE_ASR_JOB_TIMEOUT') ?: 120);
define('STREAM_MAX_LAG', intval(getenv('LIVE_ASR_STREAM_MAX') ?: 60));   // LIVE_ASR_STREAM_MAX=180：落後 3 分鐘內都把「確定位置～現在」整段送（多場同時跑時一個 job 多處理一點，省固定開銷）
define('STREAM_FORCE', 30);
// LIVE_ASR_SPK_CONTEXT=60：暫定字模式每次多送「確定位置」前面最多這麼多秒給 pyannote，whisper 用 asr-tool 的 asr_start 只轉新的部分
// （internal-api dfbfb3f）。短音訊算出的 speaker embedding 不準（每段約 7 秒時有名字的發言時間 55%，約 63 秒 84%），多送前文讓講者比對準一點。
// LIVE_ASR_SPK_ROOMS：只有這些會議室這樣送（逗號分隔，會議室編號（key 的 - 前面）或完整 key；all＝全部）；沒設 LIVE_ASR_SPK_CONTEXT 就跟原本一樣。
// 同時 SPK_BUSY_ROOMS 間以上在轉時，每 SPK_EVERY 段才送一次前文（即時通道忙碌比例壓在 70% 以下，infra 2026-12-30）
define('SPK_CONTEXT', floatval(getenv('LIVE_ASR_SPK_CONTEXT') ?: 0));
define('SPK_ROOMS', array_filter(explode(',', getenv('LIVE_ASR_SPK_ROOMS') ?: 'all')));
define('SPK_BUSY_ROOMS', 3);
define('SPK_EVERY', 3);   // 一句話講超過這麼久（只有一句、整段都還在講）就直接定案，不然確定位置一直不前進
define('BIG_MAX', intval(getenv('LIVE_ASR_BIG_MAX') ?: 300));   // 落後很多（剛啟動、asr-tool 卡住後）就一次送大段，預設最長約 5 分鐘：job 少、pyannote 分群與聲紋比對也比較準

/** 依落後秒數決定這段切多長：[最短, 目標, 最長] */
function cutRange($lag)
{
    if ($lag < 2 * CUT_MAX) {
        return [CUT_MIN, CUT_TARGET, CUT_MAX];
    }
    $target = min(BIG_MAX, $lag - CUT_TARGET);
    return [$target * 0.8, $target, min(BIG_MAX, $target * 1.2)];
}
const ROOM_END_IDLE = 360;   // 錄音檔超過這麼久沒有新的，當這場結束，剩下不足一段的也送

$asr_base = 'https://asr-tool.api.openfun.dev';
$asr_input_dir = '/srv/data/api.openfun.dev/asr-tool/input';
$api_key = getenv('OPENFUN_API_KEY');
$out_root = __DIR__ . '/live-asr';
$tmp_root = sys_get_temp_dir() . '/live-asr';
$disabled_flag = __DIR__ . '/live-asr.disabled';
$max_rooms = intval(getenv('LIVE_ASR_ROOMS') ?: 3);
$dry = ($argv[1] ?? '') === '--dry';
$dry_date = $dry ? ($argv[2] ?? date('Ymd')) : null;
@mkdir($tmp_root, 0775, true);

pcntl_async_signals(true);
$shutdown = false;
pcntl_signal(SIGTERM, function () use (&$shutdown) { $shutdown = true; });
pcntl_signal(SIGINT, function () use (&$shutdown) { $shutdown = true; });

function logmsg($msg)
{
    echo date('H:i:s') . " {$msg}\n";
}

function asr($method, $path, $body = null)
{
    global $asr_base, $api_key;
    $c = curl_init($asr_base . $path);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 90,   // asr-tool 閒置會被停掉，第一次送件要等容器啟動
        CURLOPT_HTTPHEADER => ["X-Api-Key: {$api_key}", 'Content-Type: application/json'],
    ]);
    if (!is_null($body)) {
        curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $res = curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
    return [$code, json_decode($res)];
}

/** 錄音檔清單：[[file, 牆上開始時間, 長度秒]]；長度用下一個檔的開始時間推，最後一個用 ffprobe */
function roomFiles($dir, $ymd, $key = null)
{
    $files = [];
    foreach (glob("{$dir}/*.ts") as $f) {
        if (!preg_match('#^(\d{2})(\d{2})(\d{2})\.(\d{3})_#', basename($f), $m)) {
            continue;
        }
        $t = strtotime(sprintf('%s-%s-%sT%s:%s:%s+08:00', substr($ymd, 0, 4), substr($ymd, 4, 2), substr($ymd, 6, 2), $m[1], $m[2], $m[3])) + $m[4] / 1000;
        $files[] = [$f, $t, null];
    }
    usort($files, fn($a, $b) => $a[1] <=> $b[1]);
    foreach ($files as $i => &$f) {
        if (isset($files[$i + 1])) {
            $f[2] = $files[$i + 1][1] - $f[1];
        } elseif (preg_match('#_(\d+)-(\d+)\.ts$#', $f[0], $m)) {
            $f[2] = ($m[2] - $m[1] + 1) * SEG_SECONDS;
        }
    }
    unset($f);
    // 錄音 worker 每分鐘才合併寫進森林；LIVE_REC_TMP（worker 的暫存目錄）有設就把還沒合併的 4 秒小段也接上，
    // 不用等到整分鐘。小段檔名只有 seq，時間用最後一個合併檔的開始時間＋（seq 差）× 4 秒推
    $rec_tmp = getenv('LIVE_REC_TMP');
    if ($rec_tmp and $key and $files and preg_match('#_(\d+)-(\d+)\.ts$#', end($files)[0], $m)) {
        [$first_seq, $last_seq, $t_last] = [intval($m[1]), intval($m[2]), end($files)[1]];
        $segs = [];
        foreach (glob("{$rec_tmp}/{$key}/*.ts") as $f) {
            $seq = intval(basename($f, '.ts'));
            if ($seq > $last_seq) {
                $segs[$seq] = $f;
            }
        }
        ksort($segs);
        $expect = $last_seq + 1;
        foreach ($segs as $seq => $f) {
            if ($seq != $expect) {
                break;   // 中間缺段就停在缺口前，等 worker 合併
            }
            $files[] = [$f, $t_last + ($seq - $first_seq) * SEG_SECONDS, SEG_SECONDS];
            $expect ++;
        }
    }
    return $files;
}

/** 從這場錄音的第 $from 秒起，把還沒轉的音訊解成 16k mono wav；回傳 [wav, 長度秒] */
function pendingAudio($key, $files, $from, $max)
{
    global $tmp_root;
    $t0 = $files[0][1];
    $use = array_values(array_filter($files, fn($f) => $f[1] - $t0 + $f[2] > $from + 0.01));
    if (!$use) {
        return [null, 0];
    }
    $list = "{$tmp_root}/{$key}.txt";
    file_put_contents($list, implode('', array_map(fn($f) => "file '" . str_replace("'", "'\\''", $f[0]) . "'\n", $use)));
    $wav = "{$tmp_root}/{$key}.wav";
    $skip = max(0, $from - ($use[0][1] - $t0));
    // 只解下一段需要的長度（最多 $max 秒多一點）
    system(sprintf('nice ffmpeg -nostdin -loglevel error -threads 2 -f concat -safe 0 -i %s -ss %.3f -t %d -ac 1 -ar 16000 -y %s',
        escapeshellarg($list), $skip, $max + 5, escapeshellarg($wav)), $ret);
    if ($ret) {
        throw new Exception("ffmpeg 解碼失敗 {$key}");
    }
    $dur = floatval(shell_exec('ffprobe -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($wav)));
    return [$wav, $dur];
}

/** 切點：$range 的最短～最長之間最接近目標的停頓（-35dB 0.4 秒）；音訊還不夠就回 null（等更多），$final 時剩下的全送 */
function cutPoint($wav, $dur, $final, $range)
{
    [$cmin, $ctarget, $cmax] = $range;
    if ($dur < $cmin) {
        return $final && $dur > 1 ? $dur : null;
    }
    $log = shell_exec(sprintf('nice ffmpeg -nostdin -threads 2 -t %d -i %s -af silencedetect=noise=-35dB:d=%s -f null - 2>&1', $cmax + 1, escapeshellarg($wav), CUT_MAX < 30 ? '0.25' : '0.4'));
    preg_match_all('#silence_start: ([\d.]+)[\s\S]*?silence_end: ([\d.]+)#', $log, $mm, PREG_SET_ORDER);
    $best = null;
    foreach ($mm as $m) {
        $c = (floatval($m[1]) + floatval($m[2])) / 2;
        if ($c < $cmin or $c > min($cmax, $dur)) {
            continue;
        }
        if (is_null($best) or abs($c - $ctarget) < abs($best - $ctarget)) {
            $best = $c;
        }
    }
    if (!is_null($best)) {
        return $best;
    }
    if ($dur >= $cmax) {
        return $cmax;
    }
    return $final ? $dur : null;
}

/** whisper 偶爾輸出簡體（長段、快速宣讀時常見），一律轉臺灣正體；opencc s2tw 只換字不換詞（不會把「軟件」改「軟體」） */
function toTraditional(array $texts)
{
    if (!$texts) {
        return $texts;
    }
    $p = proc_open(['opencc', '-c', 's2tw'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        return $texts;
    }
    // 一行一句；句子裡的換行先換成空白，才能一對一對回去
    fwrite($pipes[0], implode("\n", array_map(fn($t) => str_replace(["\r", "\n"], ' ', $t), $texts)));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    $lines = explode("\n", rtrim($out, "\n"));
    return count($lines) === count($texts) ? $lines : $texts;
}

function isoTime($t)
{
    return date('Y-m-d\TH:i:s', (int)$t) . sprintf('.%03d', ($t - floor($t)) * 1000) . date('P', (int)$t);
}

// 每場的進度：live-asr/{日期}/{key}/state.json {"cursor": 已轉到第幾秒}
$rooms = [];      // key => [dir, ymd, out_dir, cursor, retry_at, fail, meta]
$backoff_until = 0;
$asr_fail = 0;

while (!$shutdown) {
    $ymd = $dry ? $dry_date : date('Ymd');
    // 1. 今天的會議室
    foreach (glob(LIVE_ROOT . "/{$ymd}/*", GLOB_ONLYDIR) as $dir) {
        $key = basename($dir);
        if (isset($rooms[$key]) or !file_exists("{$dir}/meta.json")) {
            continue;
        }
        $out_dir = "{$out_root}/{$ymd}/{$key}";
        $state = @json_decode(@file_get_contents("{$out_dir}/state.json"));
        $rooms[$key] = ['dir' => $dir, 'ymd' => $ymd, 'out' => $out_dir, 'cursor' => floatval($state->cursor ?? 0),
            'done' => (bool)($state->done ?? false), 'meta' => json_decode(file_get_contents("{$dir}/meta.json")), 'first_seen' => time(),
            'fresh' => true];
    }
    // 已結束的場次又有新錄音（院會午休後下午繼續、同一個場次）就重新開始
    if (!$dry) {
        foreach ($rooms as $key => $r) {
            if ($r['done'] and ($m = glob("{$r['dir']}/*.ts")) and max(array_map('filemtime', $m)) > time() - 120) {
                $rooms[$key]['done'] = false;
                logmsg("{$key} 有新錄音，繼續轉");
            }
        }
    }
    // 範圍：院會一定轉，其他依出現先後，最多 $max_rooms 場同時
    $active = array_filter($rooms, fn($r) => !$r['done']);
    uasort($active, fn($a, $b) => [($b['meta']->committee ?? '') === '院會', -$a['first_seen']] <=> [($a['meta']->committee ?? '') === '院會', -$b['first_seen']]);
    $active = array_slice($active, 0, $max_rooms, true);

    // 2. 挑落後最多的一場送一段
    $did = false;
    if (!$dry and file_exists($disabled_flag)) {
        sleep(30);
        continue;
    }
    $cands = [];
    foreach ($active as $key => $r) {
        $files = roomFiles($r['dir'], $r['ymd'], $key);
        if (!$files) {
            continue;
        }
        $end = end($files);
        $avail = $end[1] + $end[2] - $files[0][1];
        $idle = time() - (@filemtime($end[0]) ?: time());
        if ($start_back and !$dry and ($r['fresh'] ?? false)) {
            $rooms[$key]['fresh'] = false;
            if ($avail - $r['cursor'] > $start_back) {
                $r['cursor'] = $rooms[$key]['cursor'] = $avail - $start_back;
                logmsg(sprintf('%s 從第 %.0f 秒（最新 %d 秒前）開始轉', $key, $r['cursor'], $start_back));
            }
        }
        if ($skip_lag and !$dry and $avail - $r['cursor'] > $skip_lag + 60) {
            $to = $avail - $skip_lag;
            logmsg(sprintf('%s 落後 %.0f 秒，跳過第 %.0f～%.0f 秒，從最新 %d 秒開始轉', $key, $avail - $r['cursor'], $r['cursor'], $to, $skip_lag));
            $r['cursor'] = $rooms[$key]['cursor'] = $to;
        }
        $final = $dry || $idle > ROOM_END_IDLE;
        $need = (STREAM and !$final) ? STREAM_STEP : ($final ? 1 : CUT_MIN);
        if (STREAM and !$final and $avail - $r['cursor'] < STREAM_MAX_LAG and $avail - ($r['sent_until'] ?? 0) < $stream_step) {
            continue;   // 暫定字模式：上次送到現在還沒多一段新音訊
        }
        if ($avail - $r['cursor'] < $need) {
            if ($final) {
                $rooms[$key]['done'] = true;
                @mkdir($r['out'], 0775, true);
                file_put_contents("{$r['out']}/state.json", json_encode(['cursor' => $r['cursor'], 'done' => true]));
                logmsg("{$key} 結束：轉到第 " . round($r['cursor']) . ' 秒');
            }
            continue;
        }
        $cands[$key] = [$files, $avail - $r['cursor'], $final];
    }
    uasort($cands, fn($a, $b) => $b[1] <=> $a[1]);

    foreach ($cands as $key => [$files, $lag, $final]) {
        $r = $rooms[$key];
        if (!$dry and time() < $backoff_until) {
            break;
        }
        $stream = STREAM && !$final && $lag < STREAM_MAX_LAG;
        $range = $stream ? [0, 0, STREAM_MAX_LAG] : cutRange($lag);
        $ctx = 0;   // 多送給 pyannote 的前文秒數（見 SPK_CONTEXT）
        if ($stream and SPK_CONTEXT > 0 and $r['cursor'] > 1
                and (in_array('all', SPK_ROOMS) or in_array($key, SPK_ROOMS) or in_array(explode('-', $key)[0], SPK_ROOMS))) {
            $n = $rooms[$key]['spk_n'] = ($r['spk_n'] ?? 0) + 1;
            if (count($cands) < SPK_BUSY_ROOMS or $n % SPK_EVERY == 1) {
                $ctx = round(min(SPK_CONTEXT, $r['cursor']), 3);
            }
        }
        try {
            [$wav, $dur] = pendingAudio($key, $files, $r['cursor'] - $ctx, $range[2] + $ctx);
            $dur -= $ctx;   // 之後的 $dur、$cut 都是確定位置以後的新音訊
        } catch (Exception $e) {
            continue;   // 小段剛好被 worker 合併刪掉，下一輪重抓清單
        }
        if ($stream) {
            $cut = $wav && $dur >= 1 ? $dur : null;   // 確定位置～現在整段送
        } else {
            $cut = $wav ? cutPoint($wav, $dur, $final, $range) : null;
        }
        if (is_null($cut)) {
            continue;
        }
        $t0 = $files[0][1];
        $rec = ['start' => isoTime($t0 + $r['cursor']), 'end' => isoTime($t0 + $r['cursor'] + $cut),
            'audio_start' => round($r['cursor'], 3), 'audio_end' => round($r['cursor'] + $cut, 3)];
        if ($dry) {
            $rec['lag'] = round($lag, 1);
        } else {
            if (!getenv('LIVE_ASR_NO_SLOWDOWN')) {   // 展示時可設 LIVE_ASR_NO_SLOWDOWN=1 不理全站降速（load1 > 25 仍暫停）
                system('bash -c "source /srv/config/slowdown-lib/slowdown.sh; slowdown_wait"');
            }
            $max_load = floatval(getenv('LIVE_ASR_MAX_LOAD') ?: 25);   // load1 超過就暫停（展示時可調高）
            if (sys_getloadavg()[0] > $max_load) {
                logmsg(sprintf('load1 %.1f 超過 %.0f，暫停到降下來', sys_getloadavg()[0], $max_load));
            }
            while (sys_getloadavg()[0] > $max_load and !$shutdown) {
                sleep(60);
            }
            $name = sprintf('live-asr-%s-%s-%d.wav', $r['ymd'], $key, $r['cursor'] * 1000);
            system(sprintf('nice ffmpeg -nostdin -loglevel error -threads 2 -t %.3f -i %s -c copy -y %s', $ctx + $cut, escapeshellarg($wav), escapeshellarg("{$asr_input_dir}/{$name}")));
            $sent = $ctx + $cut;
            $t_submit = microtime(true);
            // priority=live：asr-tool 的即時通道（internal-api c94fc8c），一般工作（Clip、Full、ccdata）同時只跑 1 支、
            // 即時工作有空的通道就直接跑，不用等前面整支錄音轉完。只有直播段落帶這個，長錄音不要帶（會佔住即時通道）
            $params = ['language' => 'zh', 'model_id' => 'medium', 'return_embeddings' => true];
            if ($ctx > 0) {
                $params['asr_start'] = $ctx;
            }
            [$code, $job] = asr('POST', '/jobs', ['tool' => 'pipeline', 'input' => "local:{$name}", 'priority' => 'live', 'params' => $params]);
            $res = null;
            $t_start = null;
            $stages = [];   // 各階段（pyannote、whisper…）第一次看到的時間，算各自花多久
            if (!empty($job->job_id)) {
                while (!$shutdown) {
                    usleep((STREAM or CUT_MAX < 30) ? 300000 : 2000000);
                    [$code, $res] = asr('GET', "/jobs/{$job->job_id}");
                    if (!$res) {
                        continue;
                    }
                    if (!empty($res->stage) and !isset($stages[$res->stage])) {
                        $stages[$res->stage] = microtime(true);
                    }
                    if ($res->status === 'processing' and !$t_start) {
                        $t_start = microtime(true);
                    }
                    if (in_array($res->status, ['done', 'failed', 'error'])) {
                        break;
                    }
                    if (microtime(true) - $t_submit > $job_timeout) {
                        $res = (object)['status' => 'timeout', 'error' => "超過 {$job_timeout} 秒沒結束（{$res->status}），放棄"];
                        break;
                    }
                }
                asr('DELETE', "/jobs/{$job->job_id}");
            }
            @unlink("{$asr_input_dir}/{$name}");
            if (($res->status ?? null) !== 'done') {
                // 503、GPU 被佔用、job 失敗：音訊留著，退避後補送
                $asr_fail ++;
                $wait = min(600, 60 * 2 ** ($asr_fail - 1));
                $backoff_until = time() + $wait;
                logmsg("{$key} 送件失敗（HTTP {$code}，" . mb_strimwidth(json_encode($res->error ?? $job, JSON_UNESCAPED_UNICODE), 0, 150) . "），{$wait} 秒後補送");
                break;
            }
            $asr_fail = 0;
            $t_done = microtime(true);
            $speakers = [];
            foreach ($res->result->speakers ?? [] as $s) {
                $sp = ['id' => $s->id, 'seconds' => round($s->total_seconds ?? 0, 1)];
                if (!empty($s->embedding) and $id = IVodParser::identifySpeaker($s->embedding)) {
                    $sp += ['person_name' => $id['person_name'], 'label' => $id['label'], 'score' => $id['score']];
                    if (!empty($id['role'])) {
                        $sp['role'] = $id['role'];
                    }
                }
                $speakers[] = $sp;
            }
            $segs = [];
            foreach ($res->result->segments ?? [] as $s) {
                if ($ctx > 0 and $s->end <= $ctx + 0.1) {
                    continue;   // 前文（已經確定過的部分）不重複收
                }
                $segs[] = ['start' => round($r['cursor'] - $ctx + $s->start, 2), 'end' => round($r['cursor'] - $ctx + $s->end, 2),
                    'text' => $s->text, 'speaker' => $s->speaker ?? null];
            }
            usort($segs, fn($a, $b) => $a['start'] <=> $b['start']);
            foreach (toTraditional(array_column($segs, 'text')) as $i => $t) {
                $segs[$i]['text'] = $t;
            }
            $prov = null;
            $win_end = $r['cursor'] + $cut;
            if ($stream) {
                // 最後一句結尾離「現在」不到 1.2 秒＝可能還沒講完，當暫定字；只有一句又不到 STREAM_FORCE 秒也算暫定
                $last = end($segs);
                if ($last and $last['end'] > $win_end - 1.2 and (count($segs) > 1 or $cut < STREAM_FORCE)) {
                    $prov = array_pop($segs);
                }
                if ($prov) {
                    $cut = $prov['start'] - $r['cursor'];
                } elseif ($segs) {
                    $cut = end($segs)['end'] - $r['cursor'];
                } elseif ($ctx > 0 and $cut < 6) {
                    $cut = 0;   // 送了前文、新音訊又短：asr_start 落在最後幾秒 pyannote 可能沒判斷到說話而回空，確定位置不前進，下次同一點再送
                } else {
                    $cut = max(0, $cut - 2);   // 沒人講話：確定到現在前 2 秒（留一點給剛開口的字）
                }
                $rec['end'] = isoTime($t0 + $r['cursor'] + $cut);
                $rec['audio_end'] = round($r['cursor'] + $cut, 3);
                @mkdir($r['out'], 0775, true);
                file_put_contents("{$r['out']}/provisional.json.tmp", json_encode([
                    'audio_start' => $prov['start'] ?? null, 'at' => $prov ? isoTime($t0 + $prov['start']) : null,
                    'text' => $prov['text'] ?? '', 'window_end' => isoTime($t0 + $win_end), 'updated_at' => date('c'),
                ], JSON_UNESCAPED_UNICODE));
                rename("{$r['out']}/provisional.json.tmp", "{$r['out']}/provisional.json");
                $rooms[$key]['sent_until'] = $win_end;
            }
            $rec += ['segments' => $segs, 'speakers' => $speakers, 'submitted_at' => date('c', (int)$t_submit),
                'wait' => round(($t_start ?: $t_done) - $t_submit, 1), 'proc' => round($t_done - ($t_start ?: $t_submit), 1),
                'job' => $job->job_id ?? null, 'sent_seconds' => round($sent, 1), 'spk_context' => $ctx,
                'stages' => array_map(fn($t) => round($t - $t_submit, 1), $stages) + ['done' => round($t_done - $t_submit, 1)]];
        }
        @mkdir($r['out'], 0775, true);
        if (!file_exists("{$r['out']}/meta.json")) {
            file_put_contents("{$r['out']}/meta.json", json_encode((array)$r['meta'] + ['audio_t0' => isoTime($t0), 'live_full_lag' => LIVE_FULL_LAG], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        if (!$stream or $rec['segments'] ?? []) {
            file_put_contents("{$r['out']}/" . ($dry ? 'dry.jsonl' : 'chunks.jsonl'), json_encode($rec, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        }
        $rooms[$key]['cursor'] += $cut;
        if (!$dry) {
            file_put_contents("{$r['out']}/state.json", json_encode(['cursor' => $rooms[$key]['cursor']]));
            logmsg(sprintf('%s %s～%s 落後 %.0f 秒，排隊 %.1f 秒，處理 %.1f 秒，%d 句%s', $key, substr($rec['start'], 11, 8), substr($rec['end'], 11, 8), $lag, $rec['wait'], $rec['proc'], count($rec['segments']), $stream ? ($prov ? '＋暫定 1 句' : '') : ''));
        }
        if ($stream and !$dry and isset($rec['wait'])) {
            if ($rec['wait'] > STREAM_BUSY_WAIT and $stream_step != STREAM_BUSY_STEP) {
                $stream_step = STREAM_BUSY_STEP;
                logmsg('asr-tool 佇列有其他 job，送件間隔改成 ' . STREAM_BUSY_STEP . ' 秒');
            } elseif ($rec['wait'] < 1 and $stream_step != STREAM_STEP) {
                $stream_step = STREAM_STEP;
                logmsg('asr-tool 佇列已清空，送件間隔恢復 ' . STREAM_STEP . ' 秒');
            }
        }
        $did = true;
        break;   // 一次一段，回頭重新挑落後最多的那場
    }
    if ($dry and !$did and !array_filter($rooms, fn($r) => !$r['done'])) {
        break;
    }
    if (!$did and !$dry) {
        sleep((STREAM or CUT_MAX < 30) ? 1 : 10);
    }
}
foreach (glob("{$tmp_root}/*") as $f) {
    @unlink($f);
}
