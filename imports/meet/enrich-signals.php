<?php
/**
 * enrich-signals.php：把會議散在其他 index 的「狀態訊號」算好寫回 meet 的 signals 欄位。
 *
 * 網站要畫一筆會議的狀態（已排定／AI 轉錄稿產生中／AI 轉錄稿／公報定稿）、在做什麼（審預算）、表決幾次，
 * 本來要分別查 ivod（有沒有 Full、有沒有 ai-transcript）、speech（有沒有公報發言）、meet_section（切分器、標籤），
 * 列 100 場就要打二十幾次 API。這支每輪用三個 terms agg 一次算完，再 bulk update 寫回 meet。
 *
 * meet 的寫入（link-meet.php）是 update + doc_as_upsert，只會覆蓋它自己有的欄位，signals 不會被洗掉。
 *
 * 用法：
 *   php enrich-signals.php              # 最近 60 天有開的會議（cron/3hr/meet.php 鏈尾）
 *   days=3 php enrich-signals.php       # import-ivod 之後跑，剛上架的影片 5 分鐘內反映在狀態上
 *   all=1 php enrich-signals.php        # 全部會議（第一次回填）
 *
 * signals 欄位（v2 API 對照名稱在 LYAPI/Type/Meet.php）：
 *   full_ivods [int]        Full 影片的 IVOD_ID，依開始時間
 *   ai_transcript bool      任一支 Full 的 features 含 ai-transcript
 *   speech_count int        公報發言索引（speech）的筆數
 *   has_speech bool         speech_count > 0（黨團協商沒有 公報發言紀錄 欄位，網站靠這個判斷公報定稿）
 *   segmenters [string]     meet_section 的切分器（去重；委員會同一場可能預算日與非預算日各一個）
 *   vote_sections int       標籤含「表決」的段數
 *   third_reading_sections  標籤含「三讀」的段數
 *   held_dates [date]       實際開會的日期（判斷不了是 null），見 heldDates()
 *   not_held_dates [date]   排定了但沒開的日期（提早散會）
 *   held_dates_source       判斷依據：議事錄（「時間」欄）／AI逐字稿（主席宣布散會）
 *   updated_at              這次計算時間
 */
include(__DIR__ . '/../../init.inc.php');
if (getenv('dry_held')) {
    // 只印實際開會日期的判斷結果，不寫入：dry_held='會議代碼 會議代碼' php enrich-signals.php
    foreach (heldDates(preg_split('/\s+/', trim(getenv('dry_held')))) as $mid => $h) {
        echo json_encode(['id' => $mid] + $h, JSON_UNESCAPED_UNICODE) . "\n";
    }
    exit;
}

$days = intval(getenv('days') ?: 60);
$all = (bool)getenv('all');
$batch = 500;

// 1. 要處理哪些會議
if ($all) {
    $query = ['match_all' => new stdClass];
} else {
    $query = ['range' => ['dates' => ['gte' => date('Y-m-d', strtotime("-{$days} days"))]]];
}
$meet_ids = [];
$ret = Elastic::dbQuery('/{prefix}meet/_search?scroll=5m', 'POST', json_encode([
    'size' => 1000,
    'query' => $query,
    '_source' => ['meet_id'],
]));
while (true) {
    foreach ($ret->hits->hits ?? [] as $hit) {
        $meet_ids[] = $hit->_source->meet_id ?? $hit->_id;
    }
    if (!count($ret->hits->hits ?? [])) {
        break;
    }
    $ret = Elastic::dbQuery('/_search/scroll', 'POST', json_encode(['scroll' => '5m', 'scroll_id' => $ret->_scroll_id]));
}
$meet_ids = array_values(array_unique($meet_ids));
error_log(sprintf('enrich-signals: %d meets (%s)', count($meet_ids), $all ? 'all' : "{$days} days"));

$now = date('c');
$updated = 0;
$failed = 0;
foreach (array_chunk($meet_ids, $batch) as $ids) {
    // 全量回填時每批之間看負載：load1 超過 25 就等，降到 20 以下再繼續
    if ($all and sys_getloadavg()[0] > 25) {
        error_log('enrich-signals: load1 > 25，暫停');
        while (sys_getloadavg()[0] >= 20) {
            sleep(60);
        }
    }
    for ($try = 0; ; $try ++) {
        try {
            $before = Elastic::$_bulk_errors;
            enrichBatch($ids, $batch, $now);
            if (Elastic::$_bulk_errors == $before) {
                $updated += count($ids);
                break;
            }
            $msg = 'bulk 有 ' . (Elastic::$_bulk_errors - $before) . ' 筆失敗';
        } catch (Exception $e) {
            $msg = mb_strimwidth($e->getMessage(), 0, 200);
        }
        Elastic::$_db_bulk_pool = [];
        if ($try >= 3) {
            error_log("enrich-signals: 放棄這批 " . count($ids) . " 場：{$msg}");
            $failed += count($ids);
            break;
        }
        // ES 429／rejected 等：退避後重試整批
        error_log("enrich-signals: {$msg}，" . (30 * ($try + 1)) . ' 秒後重試');
        sleep(30 * ($try + 1));
    }
}
error_log("enrich-signals: updated {$updated} meets, failed {$failed}");

function enrichBatch(array $ids, $batch, $now)
{
    $signals = [];
    foreach ($ids as $id) {
        $signals[$id] = [
            'full_ivods' => [],
            'ai_transcript' => false,
            'speech_count' => 0,
            'has_speech' => false,
            'segmenters' => [],
            'vote_sections' => 0,
            'third_reading_sections' => 0,
            'held_dates' => null,
            'not_held_dates' => null,
            'held_dates_source' => null,
            'updated_at' => $now,
        ];
    }

    // 2a. ivod：Full 影片
    $ret = Elastic::dbQuery('/{prefix}ivod/_search', 'POST', json_encode([
        'size' => 10000,
        'query' => ['bool' => ['filter' => [
            ['term' => ['type.keyword' => 'Full']],
            ['terms' => ['meet.id.keyword' => $ids]],
        ]]],
        '_source' => ['id', 'meet.id', 'features', 'start_time'],
        'sort' => [['start_time' => 'asc']],
    ]));
    foreach ($ret->hits->hits ?? [] as $hit) {
        $s = $hit->_source;
        $mid = $s->meet->id ?? null;
        if (!isset($signals[$mid])) {
            continue;
        }
        $signals[$mid]['full_ivods'][] = intval($s->id);
        if (in_array('ai-transcript', (array)($s->features ?? []))) {
            $signals[$mid]['ai_transcript'] = true;
        }
    }

    // 2b. speech：公報發言筆數
    $ret = Elastic::dbQuery('/{prefix}speech/_search', 'POST', json_encode([
        'size' => 0,
        'query' => ['terms' => ['meet_id' => $ids]],
        'aggs' => ['m' => ['terms' => ['field' => 'meet_id', 'size' => $batch * 2]]],
    ]));
    foreach ($ret->aggregations->m->buckets ?? [] as $b) {
        if (isset($signals[$b->key])) {
            $signals[$b->key]['speech_count'] = intval($b->doc_count);
            $signals[$b->key]['has_speech'] = $b->doc_count > 0;
        }
    }

    // 2c. meet_section：切分器、表決與三讀的段數
    $ret = Elastic::dbQuery('/{prefix}meet_section/_search', 'POST', json_encode([
        'size' => 0,
        'query' => ['terms' => ['meet_id' => $ids]],
        'aggs' => ['m' => [
            'terms' => ['field' => 'meet_id', 'size' => $batch * 2],
            'aggs' => [
                'seg' => ['terms' => ['field' => 'segmenter', 'size' => 10]],
                'tags' => ['terms' => ['field' => 'tags', 'include' => ['表決', '三讀'], 'size' => 10]],
            ],
        ]],
    ]));
    foreach ($ret->aggregations->m->buckets ?? [] as $b) {
        if (!isset($signals[$b->key])) {
            continue;
        }
        foreach ($b->seg->buckets ?? [] as $sb) {
            $signals[$b->key]['segmenters'][] = $sb->key;
        }
        foreach ($b->tags->buckets ?? [] as $tb) {
            if ($tb->key === '表決') {
                $signals[$b->key]['vote_sections'] = intval($tb->doc_count);
            } elseif ($tb->key === '三讀') {
                $signals[$b->key]['third_reading_sections'] = intval($tb->doc_count);
            }
        }
    }

    // 2d. 實際開會日期：排定好幾天的會議常提早開完，後面的日子就不開了
    foreach (heldDates($ids) as $mid => $held) {
        $signals[$mid] = array_merge($signals[$mid], $held);
    }

    // 3. 寫回 meet（update，不動其他欄位）
    foreach ($signals as $mid => $sig) {
        Elastic::dbBulkInsert('meet', $mid, ['signals' => $sig]);
    }
    Elastic::dbBulkCommit();
}

/**
 * 議事錄「時間」欄裡的日期。後面的日子常省略年，例：
 * 「115年12月16日（星期三）9時至12時；12月17日（星期四）9時至11時」，年份沿用前一個。
 */
function parseMinutesDates($text)
{
    preg_match_all('#(?:(\d+)\s*年\s*)?(\d+)\s*月\s*(\d+)\s*日#u', $text, $matches, PREG_SET_ORDER);
    $dates = [];
    $year = null;
    foreach ($matches as $m) {
        if ($m[1] !== '') {
            $year = intval($m[1]);
        }
        if (!$year) {
            continue;
        }
        $date = sprintf('%04d-%02d-%02d', $year + 1911, $m[2], $m[3]);
        if (checkdate($m[2], $m[3], $year + 1911)) {
            $dates[$date] = true;
        }
    }
    $dates = array_keys($dates);
    sort($dates);
    return $dates;
}

/**
 * 那天的 AI 逐字稿最後主席有沒有宣布散會：看最後 25 段裡主席講的最後 5 段。
 * 只看最後幾段會漏：主席說完「現在散會」常還有在場人員閒聊（委員會-11-6-26-9 12/09）。
 * 「休息」（例：現在休息，明天上午 9 時繼續開會）表示後面還要開，不算。
 */
function aiAdjourned(array $paragraphs)
{
    $chair = [];
    foreach (array_reverse(array_slice($paragraphs, -25)) as $p) {
        if (preg_match('#^(主席|召委|召集委員)#u', $p->speaker ?? '')) {
            $chair[] = $p->text ?? '';
            if (count($chair) >= 5) {
                break;
            }
        }
    }
    return (bool)preg_match('#散會#u', implode("\n", $chair));
}

/**
 * 算每場會議實際開會的日期。回傳 [meet_id => [held_dates, not_held_dates, held_dates_source]]，判斷不了的會議不回傳。
 *   1. 有議事錄：以議事錄「時間」列出的日期為準（官方紀錄）
 *   2. 沒有議事錄、有 AI 逐字稿：依排定日期順序，第一個主席宣布散會的日子之後都沒開；
 *      沒聽到散會但最後一天有 AI 逐字稿，就是每天都開了；其他（還在開、只說休息）判斷不了
 */
function heldDates(array $ids)
{
    $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode([
        'size' => count($ids),
        'query' => ['ids' => ['values' => $ids]],
        '_source' => ['dates', '議事錄.時間'],
    ]));
    $meets = [];
    foreach ($ret->hits->hits ?? [] as $hit) {
        $dates = array_values(array_unique((array)($hit->_source->dates ?? [])));
        sort($dates);
        $meets[$hit->_id] = ['dates' => $dates, 'minutes' => $hit->_source->{'議事錄'}->{'時間'} ?? null];
    }

    $result = [];
    $need_ai = [];
    foreach ($meets as $mid => $m) {
        $held = $m['minutes'] ? parseMinutesDates($m['minutes']) : [];
        if ($held) {
            $result[$mid] = [
                'held_dates' => $held,
                'not_held_dates' => array_values(array_diff($m['dates'], $held)),
                'held_dates_source' => '議事錄',
            ];
        } elseif ($m['dates']) {
            $need_ai[] = $mid;
        }
    }
    if (!$need_ai) {
        return $result;
    }

    // 每場取最新的 AI 逐字稿版本
    $ret = Elastic::dbQuery('/{prefix}meet_ai_transcript/_search', 'POST', json_encode([
        'size' => 10000,
        'query' => ['terms' => ['meet_id' => $need_ai]],
        '_source' => ['meet_id', 'updated_at'],
    ]));
    $latest = [];
    foreach ($ret->hits->hits ?? [] as $hit) {
        $mid = $hit->_source->meet_id;
        if (!isset($latest[$mid]) or strcmp($hit->_source->updated_at ?? '', $latest[$mid][1]) > 0) {
            $latest[$mid] = [$hit->_id, $hit->_source->updated_at ?? ''];
        }
    }
    foreach ($latest as $mid => list($doc_id)) {
        $doc = Elastic::dbQuery('/{prefix}meet_ai_transcript/_doc/' . urlencode($doc_id) . '?_source=paragraphs.date,paragraphs.speaker,paragraphs.text', 'GET');
        $by_date = [];
        foreach ($doc->_source->paragraphs ?? [] as $p) {
            $by_date[$p->date ?? ''][] = $p;
        }
        $dates = $meets[$mid]['dates'];
        foreach ($dates as $i => $date) {
            if (!isset($by_date[$date]) or !aiAdjourned($by_date[$date])) {
                continue;
            }
            $result[$mid] = [
                'held_dates' => array_slice($dates, 0, $i + 1),
                'not_held_dates' => array_slice($dates, $i + 1),
                'held_dates_source' => 'AI逐字稿',
            ];
            break;
        }
        // 沒聽到散會，但最後一天也有 AI 逐字稿：排定的日子都開了
        if (!isset($result[$mid]) and isset($by_date[end($dates)])) {
            $result[$mid] = [
                'held_dates' => $dates,
                'not_held_dates' => [],
                'held_dates_source' => 'AI逐字稿',
            ];
        }
    }
    return $result;
}
