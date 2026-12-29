<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/IVodParser.php');

// config.php 的 https_proxy 是給 ivod.ly.gov.tw 下載用（process-wide putenv，
// curl 會自動套用到「所有」https 請求）。這支不下載 ivod（wav 由 ivod-wav.php
// 另外處理），只打 asr-tool 跟 ES，清掉避免 identify_speaker() 的 Elastic
// 呼叫被不相關的 proxy 拖慢／失敗（實測同款 bulk 呼叫走 proxy 會卡住或整個
// 失敗，清掉後瞬間完成——這代表這支程式先前可能有部分身分比對因為這個
// 原因被漏掉，誤判成「沒有比對到」）。
putenv('https_proxy');

$ivod_dir = __DIR__;
$asr_base = 'https://asr-tool.api.openfun.dev';
$asr_input_dir = '/srv/data/api.openfun.dev/asr-tool/input';
$api_key = getenv('OPENFUN_API_KEY');

// ──────────────────────────────────────────────
// 工具函式
// ──────────────────────────────────────────────

function asr_get($job_id) {
    global $asr_base, $api_key;
    $curl = curl_init("{$asr_base}/jobs/{$job_id}");
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ["X-Api-Key: {$api_key}"],
    ]);
    $result = curl_exec($curl);
    curl_close($curl);
    return json_decode($result);
}

function asr_submit($wav_name, $live_lane = false) {
    global $asr_base, $api_key;
    $body = [
        'tool' => 'pipeline',
        'input' => "local:{$wav_name}",
        'params' => ['language' => 'zh', 'model_id' => 'medium', 'return_embeddings' => true],
    ];
    if ($live_lane) $body['priority'] = 'live';   // 借道 live 線（見 live_lane_free()）
    $curl = curl_init("{$asr_base}/jobs");
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => [
            "X-Api-Key: {$api_key}",
            'Content-Type: application/json',
        ],
    ]);
    $result = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $ret = json_decode($result) ?: new StdClass;
    $ret->http_code = $code;
    return $ret;
}

// ──────────────────────────────────────────────
// 歷史 IVOD 補 AI 逐字稿（2026-12-25 Ronny 決定、infra 同意）
// 歷史 wav（影片日期 180 天以前，由 backfill-video.py 從畫面分析下載的 mp4 抽出）：
//   - 2026-12-28 起全天都送（Ronny 取消 4090 的時段限制；原本只在放假日送）
//   - 新 IVOD 一律優先，在途總數最多 3 個，其中歷史最多 1 個（2026-12-28 infra：asr-tool 一般工作一次只跑 1 支，
//     歷史送 2 支不會變快，只會讓 ccdata 的歷史件多排一支；歷史 1＋總共 3 一般槽就不會閒著）
//   - 30 分鐘內送件被拒（429 等）2 次以上，就先不送歷史
//     （2026-12-28 拿掉「最近 1 小時排隊中位數超過 60 秒就不送」：排隊多半是排在自己送的工作後面，會被自己觸發，
//      12-28 15:12 起因此停送；之前 12-26 也因為這條週末整天卡住）
//   - 沒有直播時，另外借道 asr-tool 的 live 線多送 1 支歷史（priority=live，2026-12-28 Ronny 同意、infra 定規則）：
//     借道的同時最多 1 支（排隊＋執行都算；live 線忙時 asr-tool 會讓 live 工作去佔一般線，送 2 支第二支就擋到 ccdata、新 IVOD）；
//     條件見 live_lane_free()；總共最多 3 支照舊，30 分鐘內被拒 2 次也一起停
// 每個 job 結束記一行到 ivod-asr-log.jsonl（排隊／處理秒數、音訊長度、是否歷史、是否借道 live 線），每天的回報從這裡算
// ──────────────────────────────────────────────

$asr_log = $ivod_dir . '/ivod-asr-log.jsonl';

function asr_log($row) {
    global $asr_log;
    file_put_contents($asr_log, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

function is_history_ivod($v) {
    global $ivod_dir;
    $f = $ivod_dir . "/ivod-data/{$v}.json";
    if (!file_exists($f)) return false;
    $date = json_decode(file_get_contents($f))->date ?? '';
    return $date && strtotime($date) < time() - 180 * 86400;
}

// 歷史 job 能不能送：回傳 [上限, 原因]
function history_cap() {
    global $asr_log;
    $rows = [];
    if (file_exists($asr_log)) {
        $fp = fopen($asr_log, 'r');
        fseek($fp, max(0, filesize($asr_log) - 200000));
        while (($line = fgets($fp)) !== false) {
            if ($r = json_decode($line)) $rows[] = $r;
        }
        fclose($fp);
    }
    $rejects = 0;
    foreach ($rows as $r) {
        if (($r->status ?? '') === 'submit_fail' && $r->at > time() - 1800) $rejects++;
    }
    if ($rejects >= 2) return [0, "30 分鐘內送件被拒 {$rejects} 次"];
    return [1, ''];
}

// 能不能借道 live 線：回傳 [可以嗎, 原因]。確定沒有直播才借：
//   - 每天 08:15～09:30 不送：手上那支要在 08:29 直播轉錄啟動前跑完；09:30 以後靠下面兩條判斷有沒有直播
//   - live-asr.php 在跑就不送（cron/1min/live-asr-guard.php 有直播就啟動、30 分鐘沒錄音才停）
//   - 任何會議室 5 分鐘內有新的直播錄音（包括臨時加開的會議）就不送
// 已經送出的那支不收回，只是不送下一支。
// 錄音狀態讀 live-asr-guard.php 每分鐘寫的 /tmp/lyapi-live-status.json，這裡不碰錄音目錄（auto-loop.sh 每秒跑一次，
// 錄音目錄在忙碌的 sdb 上，2026-12-28 infra）；狀態檔超過 3 分鐘沒更新（guard 沒在跑）就當作可能有直播，不借
function live_lane_free() {
    $hm = intval(date('Hi'));
    if ($hm >= 815 && $hm < 930) return [false, '08:15～09:30 讓給直播轉錄'];
    $st = json_decode(@file_get_contents('/tmp/lyapi-live-status.json'), true);
    if (!$st or time() - $st['at'] > 180) return [false, '直播狀態檔太久沒更新'];
    if ($st['live_asr_running']) return [false, 'live-asr.php 在跑'];
    if (time() - $st['latest_recording'] < 300) return [false, '5 分鐘內有直播錄音'];
    // 主機可用記憶體低於 15GB 不借（infra 2026-12-29）：asr-tool 的 RSS 跟錄音長度成正比，兩條線同時跑長錄音最壞約 13～14GB。
    // 12/28 舊版一次把整段音訊轉成特徵，峰值 38.5GB、swap 吃滿，暫停借道；11:47 重建改成分段算特徵後恢復。
    // 只在要不要送出時判斷，已經送進 live 線的照常跑完
    if (preg_match('/^MemAvailable:\s+(\d+) kB/m', (string)@file_get_contents('/proc/meminfo'), $mm) and $mm[1] < 15 * 1048576) {
        return [false, sprintf('主機可用記憶體 %.1fGB 低於 15GB', $mm[1] / 1048576)];
    }
    return [true, ''];
}

// pipeline 結果轉成向下相容的舊格式（同時保留 pipeline 原始結果）
function pipeline_to_transcript($v, $job_result) {
    $data = new StdClass;
    $data->id = (string)$v;

    // 保留 pipeline 原始結果
    $data->pipeline = $job_result;

    // 舊 pyannote 格式：[[start, end, speaker], ...]（從 speakers 展開）
    $pyannote_segs = [];
    foreach ($job_result->result->speakers ?? [] as $speaker) {
        foreach ($speaker->segments as $seg) {
            $pyannote_segs[] = [$seg->start, $seg->end, $speaker->id];
        }
    }
    usort($pyannote_segs, fn($a, $b) => $a[0] <=> $b[0]);
    $data->pyannote = (object)[
        'status' => 'done',
        'result' => (object)['result' => $pyannote_segs],
    ];

    // 舊 whisperx 格式：result->json 是 JSON 字串，內有 segments
    $whisperx_segs = [];
    foreach ($job_result->result->segments ?? [] as $seg) {
        $whisperx_segs[] = ['start' => $seg->start, 'end' => $seg->end, 'text' => $seg->text];
    }
    $data->whisperx = (object)[
        'status' => 'done',
        'result' => (object)[
            'json' => json_encode(['segments' => $whisperx_segs], JSON_UNESCAPED_UNICODE),
        ],
    ];
    if (!empty($job_result->result->no_speech)) {
        $data->no_speech = true;
    }

    return $data;
}

function identify_speaker($embedding_b64, $term = 11) {
    // 門檻與比對規則統一在 IVodParser::identifySpeaker（含宣讀人員 role=reader 的處理）
    return IVodParser::identifySpeaker($embedding_b64, $term);
}

function save_pyannote($v, $job_result) {
    global $ivod_dir;
    $speakers = $job_result->result->speakers ?? [];
    $has_embedding = false;
    foreach ($speakers as $spk) {
        if (isset($spk->embedding)) { $has_embedding = true; break; }
    }
    if (!$has_embedding) return;
    $data = ['id' => (string)$v, 'speakers' => []];
    foreach ($speakers as $spk) {
        if (!isset($spk->embedding)) continue; // 太短的雜訊 speaker 可能沒有 embedding
        $entry = [
            'id'            => $spk->id,
            'total_seconds' => $spk->total_seconds,
            'embedding'     => $spk->embedding,
            'segments'      => array_map(fn($s) => [$s->start, $s->end], $spk->segments),
        ];
        $identity = identify_speaker($spk->embedding);
        if ($identity) {
            $entry['identity'] = $identity;
        }
        $data['speakers'][] = $entry;
    }
    file_put_contents($ivod_dir . "/ivod-pyannote/{$v}.json", json_encode($data, JSON_UNESCAPED_UNICODE));
    error_log("pyannote saved: {$v} (" . count($speakers) . " speakers)");
}

function save_transcript($v, $job_result) {
    global $ivod_dir, $asr_input_dir;
    $transcript = pipeline_to_transcript($v, $job_result);
    file_put_contents($ivod_dir . "/ivod-transcript/{$v}.json", json_encode($transcript, JSON_UNESCAPED_UNICODE));
    save_pyannote($v, $job_result);
    @unlink($ivod_dir . "/wav/{$v}.wav");
    @unlink($ivod_dir . "/ivod-asr-jobs/{$v}.json");
    @unlink($asr_input_dir . "/ivod-{$v}.wav");
    error_log("transcript done: {$v}");
}

// ──────────────────────────────────────────────
// Step 1：輪詢上次未完成的 job（crash 後恢復）
// ──────────────────────────────────────────────

$pending = [];
foreach (glob($ivod_dir . '/ivod-asr-jobs/*.json') ?: [] as $f) {
    $v = basename($f, '.json');          // IVOD 代碼 full-…／clip-…（見 IVodParser::key）
    if (!IVodParser::parseKey($v) or ctype_digit($v)) continue;
    $info = json_decode(file_get_contents($f));
    // 送出超過 3 小時還沒完成的 job 視為卡住：丟掉 job 檔（wav 還在，下一輪會重送）
    if (($info->submitted_at ?? time()) < time() - 3 * 3600) {
        error_log("stale job {$v} ({$info->job_id}), dropped");
        @unlink($f);
        continue;
    }
    $pending[$v] = $info->job_id;
}

// ASR 回報 done 但沒有任何句子（2024-07～2026-07 有 31 支 Full 是這樣：pyannote、whisperx 都只跑幾秒就 done、結果是空的，
// 存下來之後因為 ivod-transcript/{id}.json 已存在就永遠不會重跑）：不存，丟掉 job 檔、保留 wav，下一輪 Step 2 會重送。
// 同一支連續空 3 次（可能真的沒有聲音）才照常存，避免無限重送；次數記在 wav/{id}.wav.asr-empty
function empty_result_retry($v, $result) {
    global $ivod_dir, $asr_input_dir;
    if (!empty($result->result->segments)) return false;
    // asr-tool 判定整支沒有人說話（例如會議一直沒開始，只錄到底噪）會帶 no_speech=true：這是正確結果，直接存、不重送
    if (!empty($result->result->no_speech)) {
        error_log("asr no_speech {$v}: 無語音，照常存");
        return false;
    }
    $mark = $ivod_dir . "/wav/{$v}.wav.asr-empty";
    $n = file_exists($mark) ? count(file($mark, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
    if ($n >= 2) {
        error_log("asr empty {$v}: 第 " . ($n + 1) . " 次還是空的，照常存");
        @unlink($mark);
        return false;
    }
    file_put_contents($mark, date('c') . "\n", FILE_APPEND);
    @unlink($ivod_dir . "/ivod-asr-jobs/{$v}.json");
    @unlink($asr_input_dir . "/ivod-{$v}.wav");
    error_log("asr empty {$v}: done 但沒有句子，下一輪重送（第 " . ($n + 1) . " 次）");
    return true;
}

function log_job_end($v, $result) {
    global $ivod_dir;
    $info = json_decode(@file_get_contents($ivod_dir . "/ivod-asr-jobs/{$v}.json"));
    $first = $result->stage_history[0]->at ?? null;
    asr_log([
        'v' => $v, 'history' => $info->history ?? false, 'live_lane' => $info->live_lane ?? false, 'status' => $result->status, 'at' => time(),
        'submitted_at' => $info->submitted_at ?? null,
        'queued_s' => ($first && isset($result->created_at)) ? $first - $result->created_at : null,
        'proc_s' => ($first && isset($result->updated_at)) ? $result->updated_at - $first : null,
        'audio_s' => $result->meta->audio_duration_s ?? null,
    ]);
}

foreach ($pending as $v => $job_id) {
    $result = asr_get($job_id);
    if (in_array($result->status, ['done', 'error'])) log_job_end($v, $result);
    error_log("pending {$v} ({$job_id}): {$result->status}" . ($result->stage ? " stage:{$result->stage}" : ''));
    if ($result->status === 'done') {
        if (!empty_result_retry($v, $result)) {
            $is_history = json_decode(@file_get_contents($ivod_dir . "/ivod-asr-jobs/{$v}.json"))->history ?? false;
            save_transcript($v, $result);
            // 歷史影片：import-ivod 平常只看最近 7 天，要指定編號才會把新逐字稿推進 ivod-data 與 ES（features 加 ai-transcript），
            // 之後 3hr cron 的 align-speech-time 才會拿它對公報發言時間
            if ($is_history) {
                system(sprintf('only_ids=%s nice php %s > /dev/null 2>&1', escapeshellarg($v), escapeshellarg(__DIR__ . '/import-ivod.php')));
                error_log("history {$v}: 已匯入 ES");
            }
            @unlink($ivod_dir . "/wav/{$v}.wav.asr-empty");
        }
        unset($pending[$v]);
    } elseif ($result->status === 'error') {
        error_log("asr error {$v}: " . ($result->error ?? 'unknown'));
        @unlink($ivod_dir . "/ivod-asr-jobs/{$v}.json");
        unset($pending[$v]);
    }
}

// ──────────────────────────────────────────────
// Step 2：掃描 wav/ 目錄，送出新 job（在途最多 3 個，clip 優先、最新優先）
// 送出後不等它完成：由下一輪的 Step 1 收結果。以前是送 3 個然後等整批做完才送下一批，
// 一支 3～5 小時的 Full 要跑幾十分鐘，開會日幾十支 Clip 會全部排在它後面。
// ──────────────────────────────────────────────

$clips = [];
$fulls = [];
$history = [];
foreach (glob($ivod_dir . '/wav/*.wav') ?: [] as $wav_file) {
    $v = basename($wav_file, '.wav');    // IVOD 代碼
    $p = IVodParser::parseKey($v);
    if (!$p or ctype_digit($v)) continue;
    if (file_exists($ivod_dir . "/ivod-transcript/{$v}.json")) continue;
    if (file_exists($ivod_dir . "/ivod-asr-jobs/{$v}.json")) continue;
    if ($p[0] === 'Full') {
        if (is_history_ivod($v)) {
            $history[] = $v;
        } else {
            $fulls[] = $v;
        }
    } else {
        $clips[] = $v;
    }
}
// 最新的優先（代碼是字串，依編號排）
$by_num_desc = fn($a, $b) => IVodParser::parseKey($b)[1] <=> IVodParser::parseKey($a)[1];
usort($clips, $by_num_desc);
usort($fulls, $by_num_desc);
$slots = max(0, 3 - count($pending));
$to_submit = array_slice(array_merge($clips, $fulls), 0, $slots);
$history_submit = [];
$live_lane_submit = [];
if ($history and count($to_submit) < $slots) {
    usort($history, $by_num_desc);
    [$cap, $why] = history_cap();
    $history_pending = 0;
    $live_lane_pending = 0;
    foreach ($pending as $pv => $_) {
        $info = json_decode(@file_get_contents($ivod_dir . "/ivod-asr-jobs/{$pv}.json"));
        if ($info->live_lane ?? false) $live_lane_pending++;
        elseif ($info->history ?? false) $history_pending++;
    }
    $n = min($slots - count($to_submit), max(0, $cap - $history_pending));
    $history_submit = array_slice($history, 0, $n);
    if (!$history_submit and $why) {
        error_log("歷史 wav " . count($history) . " 支等待中：{$why}");
    }
    $to_submit = array_merge($to_submit, $history_submit);
    // 借道 live 線：一般線之外再 1 支（cap 為 0 表示被拒太多次，一起停）
    $rest = array_slice($history, count($history_submit));
    if ($rest and $cap > 0 and $live_lane_pending == 0 and count($to_submit) < $slots) {
        [$free, $lane_why] = live_lane_free();
        if ($free) {
            $live_lane_submit = [$rest[0]];
            $to_submit[] = $rest[0];
        }
    }
}

$new_jobs = [];
foreach ($to_submit as $v) {
    $wav_name = "ivod-{$v}.wav";
    $asr_path = $asr_input_dir . '/' . $wav_name;

    if (!copy($ivod_dir . "/wav/{$v}.wav", $asr_path)) {
        error_log("copy failed: {$v}.wav");
        continue;
    }

    $job = asr_submit($wav_name, in_array($v, $live_lane_submit));
    if (empty($job->job_id)) {
        error_log("submit failed for {$v}: " . json_encode($job));
        asr_log(['v' => $v, 'history' => in_array($v, $history_submit) || in_array($v, $live_lane_submit), 'live_lane' => in_array($v, $live_lane_submit), 'status' => 'submit_fail', 'code' => $job->http_code ?? null, 'at' => time()]);
        @unlink($asr_path);
        continue;
    }

    file_put_contents($ivod_dir . "/ivod-asr-jobs/{$v}.json", json_encode([
        'job_id' => $job->job_id,
        'v' => $v,
        'submitted_at' => time(),
        'history' => in_array($v, $history_submit) || in_array($v, $live_lane_submit),
        'live_lane' => in_array($v, $live_lane_submit),
    ]));
    $new_jobs[$v] = $job->job_id;
    error_log("submitted {$v}: {$job->job_id}" . (in_array($v, $live_lane_submit) ? '（借道 live 線）' : ''));
}

// ──────────────────────────────────────────────
// Step 3：在途 job 由下一輪的 Step 1 輪詢；沒事做就睡久一點
// ──────────────────────────────────────────────

if (empty($new_jobs) && empty($pending)) {
    error_log("no jobs, sleep 60 seconds");
    sleep(60);
} else {
    sleep(5);
}
