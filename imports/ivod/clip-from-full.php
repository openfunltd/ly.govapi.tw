<?php
// Clip 的逐字稿和 pyannote 從同一場 Full 的結果剪出來，不用下載 Clip、也不用對 Clip 跑 ASR。
//
// Clip 的時段（委員發言時間 start_time～end_time）落在某支 Full（start_time～end_time）裡，
// 就把 Full 的 whisper 句子、pyannote 發言者片段剪出這段，時間改成從 Clip 開頭算，
// 存成跟 ASR 一樣格式的 ivod-transcript/clip-N.json、ivod-pyannote/clip-N.json（多一個 source 註明來源 Full 和時間差）。
// 發言者的聲紋、身分沿用 Full 的（Full 整場聚類，比 Clip 自己的準：2026-12-25 比對 294 支，286 支相同，不同的 7 支多半 Full 對）。
//
// 2026-12-25 用近 30 天資料驗證：200 支 Clip 有 197 支找得到涵蓋它的 Full；
// 跟 Clip 自己跑的 whisper 比，文字相似度中位數 0.94（最差 10% 0.88）；主要發言者聲紋 cosine 中位數 0.99。
//
// 用法：
//   php clip-from-full.php clip-172731 [clip-…]   剪指定的 Clip（已有逐字稿就略過，加 --force 重剪）
//   cron/5min/ivod-wav.php 會 include 這支、對還沒有逐字稿的 Clip 先呼叫 clip_from_full()

include_once(__DIR__ . '/../../init.inc.php');
include_once(__DIR__ . '/IVodParser.php');

// 找涵蓋這支 Clip 的 Full：同一天、Full 時段包住 Clip 時段（前後容許 5 秒），有好幾支時取會議名稱相同的
function clip_find_full($clip)
{
    static $cache = [];
    $date = $clip->date;
    if (!array_key_exists($date, $cache) or $cache[$date][0] < time() - 300) {
        $ret = Elastic::dbQuery('/{prefix}ivod/_search', 'POST', json_encode([
            'size' => 200,
            'query' => ['bool' => ['must' => [
                ['term' => ['date' => $date]],
                ['term' => ['type.keyword' => 'Full']],
            ]]],
            '_source' => ['id', 'key', 'start_time', 'end_time', '會議名稱', 'meet.id'],
        ]));
        $cache[$date] = [time(), array_map(fn($h) => $h->_source, $ret->hits->hits ?? [])];
    }
    $cs = strtotime($clip->start_time);
    $ce = strtotime($clip->end_time);
    $hits = [];
    foreach ($cache[$date][1] as $full) {
        if (!($full->start_time ?? null) or !($full->end_time ?? null)) continue;
        if (strtotime($full->start_time) - 5 <= $cs and strtotime($full->end_time) + 5 >= $ce) {
            $hits[] = $full;
        }
    }
    if (count($hits) > 1) {
        $same = array_values(array_filter($hits, fn($f) => ($f->會議名稱 ?? '') === ($clip->會議名稱 ?? '')));
        if ($same) $hits = $same;
    }
    if (count($hits) > 1) {
        // 還是好幾支（同一場拆成好幾段 Full）：取開始時間最接近的
        usort($hits, fn($a, $b) => strtotime($b->start_time) <=> strtotime($a->start_time));
    }
    return $hits[0] ?? null;
}

// 回傳：'done'（剪好了）、'wait'（找到 Full 但它的逐字稿還沒好）、'no_full'（沒有涵蓋它的 Full）
function clip_from_full($clip_id, $force = false)
{
    $ivod_dir = __DIR__;
    $k = IVodParser::key('Clip', $clip_id);
    // 環境變數 slice_out：寫到別的目錄（測試用，transcript/、pyannote/ 兩個子目錄），不動正式檔案
    $out_tr = getenv('slice_out') ? getenv('slice_out') . '/transcript' : "{$ivod_dir}/ivod-transcript";
    $out_py = getenv('slice_out') ? getenv('slice_out') . '/pyannote' : "{$ivod_dir}/ivod-pyannote";
    $out = "{$out_tr}/{$k}.json";
    if (!$force and file_exists($out)) return 'done';
    $html = "{$ivod_dir}/html/{$k}.html";
    if (!file_exists($html)) return 'no_full';
    $clip = IVodParser::parseHTML($clip_id, file_get_contents($html));
    if (!($clip->start_time ?? null) or !($clip->end_time ?? null)) return 'no_full';

    $full = clip_find_full($clip);
    if (!$full) return 'no_full';
    $fk = $full->key ?? IVodParser::key('Full', $full->id);
    $full_tr = "{$ivod_dir}/ivod-transcript/{$fk}.json";
    if (!file_exists($full_tr)) return 'wait';
    $tr = json_decode(file_get_contents($full_tr));
    if (!$tr or !isset($tr->pipeline->result)) return 'wait';  // 舊格式（沒有 pipeline 原始結果）剪不了，等 Clip 自己跑

    $offset = strtotime($clip->start_time) - strtotime($full->start_time);
    $dur = strtotime($clip->end_time) - strtotime($clip->start_time);
    $win_s = $offset;
    $win_e = $offset + $dur;
    $r3 = fn($x) => round($x, 3);

    // whisper 句子：句子中點在 Clip 時段內才算（邊界上被切一半的句子歸給中點那一邊）
    $segments = [];
    foreach ($tr->pipeline->result->segments ?? [] as $seg) {
        $mid = ($seg->start + $seg->end) / 2;
        if ($mid < $win_s or $mid >= $win_e) continue;
        $segments[] = (object)[
            'id' => count($segments),
            'start' => $r3(max(0, $seg->start - $offset)),
            'end' => $r3(min($dur, $seg->end - $offset)),
            'text' => $seg->text,
            'speaker' => $seg->speaker ?? null,
        ];
    }

    // pyannote：各發言者在 Clip 時段內的片段（切到時段邊界），聲紋、身分用 Full 的
    $full_py = "{$ivod_dir}/ivod-pyannote/{$fk}.json";
    $identity = [];
    if (file_exists($full_py)) {
        foreach (json_decode(file_get_contents($full_py))->speakers ?? [] as $spk) {
            if (isset($spk->identity)) $identity[$spk->id] = $spk->identity;
        }
    }
    $speakers = [];
    foreach ($tr->pipeline->result->speakers ?? [] as $spk) {
        $segs = [];
        $total = 0;
        foreach ($spk->segments as $s) {
            $a = max($s->start, $win_s);
            $b = min($s->end, $win_e);
            if ($b - $a < 0.05) continue;
            $segs[] = (object)['start' => $r3($a - $offset), 'end' => $r3($b - $offset), 'speaker' => $spk->id];
            $total += $b - $a;
        }
        if (!$segs or $total < 1) continue;
        $o = (object)['id' => $spk->id, 'total_seconds' => round($total, 2), 'segments' => $segs];
        if (isset($spk->embedding)) $o->embedding = $spk->embedding;
        $speakers[] = $o;
    }

    $source = ['type' => 'full', 'full' => $fk, 'offset' => $offset, 'duration' => $dur, 'created_at' => date('c')];

    // ivod-transcript：跟 whisper-transcript.php 的 pipeline_to_transcript() 同格式
    $pyannote_segs = [];
    foreach ($speakers as $spk) {
        foreach ($spk->segments as $s) $pyannote_segs[] = [$s->start, $s->end, $spk->id];
    }
    usort($pyannote_segs, fn($a, $b) => $a[0] <=> $b[0]);
    $data = (object)[
        'id' => $k,
        'source' => $source,
        'pipeline' => (object)[
            'tool' => 'full-slice',
            'status' => 'done',
            'result' => (object)[
                'segments' => $segments,
                'text' => implode('', array_map(fn($s) => $s->text, $segments)),
                'speakers' => $speakers,
            ],
        ],
        'pyannote' => (object)['status' => 'done', 'result' => (object)['result' => $pyannote_segs]],
        'whisperx' => (object)['status' => 'done', 'result' => (object)[
            'json' => json_encode(['segments' => array_map(fn($s) => ['start' => $s->start, 'end' => $s->end, 'text' => $s->text], $segments)], JSON_UNESCAPED_UNICODE),
        ]],
    ];
    if (!$segments) $data->no_speech = true;

    // ivod-pyannote：跟 save_pyannote() 同格式（只留有聲紋的發言者）
    $py = ['id' => $k, 'source' => $source, 'speakers' => []];
    foreach ($speakers as $spk) {
        if (!isset($spk->embedding)) continue;
        $e = [
            'id' => $spk->id,
            'total_seconds' => $spk->total_seconds,
            'embedding' => $spk->embedding,
            'segments' => array_map(fn($s) => [$s->start, $s->end], $spk->segments),
        ];
        if (isset($identity[$spk->id])) $e['identity'] = $identity[$spk->id];
        $py['speakers'][] = $e;
    }

    // 先寫暫存檔再改名，避免寫到一半被讀到
    if ($py['speakers']) {
        file_put_contents("{$out_py}/{$k}.json.tmp", json_encode($py, JSON_UNESCAPED_UNICODE));
        rename("{$out_py}/{$k}.json.tmp", "{$out_py}/{$k}.json");
    }
    file_put_contents("{$out}.tmp", json_encode($data, JSON_UNESCAPED_UNICODE));
    rename("{$out}.tmp", $out);
    error_log("{$k}: 從 {$fk} 剪出（offset {$offset}s，{$dur}s，" . count($segments) . ' 句、' . count($speakers) . ' 位發言者）');
    return 'done';
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $args = array_slice($_SERVER['argv'], 1);
    $force = in_array('--force', $args);
    foreach (array_diff($args, ['--force']) as $a) {
        if (!$p = IVodParser::parseKey($a) or $p[0] !== 'Clip') {
            error_log("{$a}: 不是 Clip 代碼");
            continue;
        }
        echo $a, ' ', clip_from_full($p[1], $force), "\n";
    }
}
