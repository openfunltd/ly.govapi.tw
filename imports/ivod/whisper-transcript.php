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

function asr_submit($wav_name) {
    global $asr_base, $api_key;
    $curl = curl_init("{$asr_base}/jobs");
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'tool' => 'pipeline',
            'input' => "local:{$wav_name}",
            'params' => ['language' => 'zh', 'model_id' => 'medium', 'return_embeddings' => true],
        ]),
        CURLOPT_HTTPHEADER => [
            "X-Api-Key: {$api_key}",
            'Content-Type: application/json',
        ],
    ]);
    $result = curl_exec($curl);
    curl_close($curl);
    return json_decode($result);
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
    $v = intval(basename($f, '.json'));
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

foreach ($pending as $v => $job_id) {
    $result = asr_get($job_id);
    error_log("pending {$v} ({$job_id}): {$result->status}" . ($result->stage ? " stage:{$result->stage}" : ''));
    if ($result->status === 'done') {
        if (!empty_result_retry($v, $result)) {
            save_transcript($v, $result);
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

$max_full_id = intval(file_get_contents($ivod_dir . '/current-full-id'));
$clips = [];
$fulls = [];
foreach (glob($ivod_dir . '/wav/*.wav') ?: [] as $wav_file) {
    $v = intval(basename($wav_file, '.wav'));
    if (file_exists($ivod_dir . "/ivod-transcript/{$v}.json")) continue;
    if (file_exists($ivod_dir . "/ivod-asr-jobs/{$v}.json")) continue;
    if ($v <= $max_full_id) {
        $fulls[] = $v;
    } else {
        $clips[] = $v;
    }
}
rsort($clips); // 最新的優先
rsort($fulls);
$slots = max(0, 3 - count($pending));
$to_submit = array_slice(array_merge($clips, $fulls), 0, $slots);

$new_jobs = [];
foreach ($to_submit as $v) {
    $wav_name = "ivod-{$v}.wav";
    $asr_path = $asr_input_dir . '/' . $wav_name;

    if (!copy($ivod_dir . "/wav/{$v}.wav", $asr_path)) {
        error_log("copy failed: {$v}.wav");
        continue;
    }

    $job = asr_submit($wav_name);
    if (empty($job->job_id)) {
        error_log("submit failed for {$v}: " . json_encode($job));
        @unlink($asr_path);
        continue;
    }

    file_put_contents($ivod_dir . "/ivod-asr-jobs/{$v}.json", json_encode([
        'job_id' => $job->job_id,
        'v' => $v,
        'submitted_at' => time(),
    ]));
    $new_jobs[$v] = $job->job_id;
    error_log("submitted {$v}: {$job->job_id}");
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
