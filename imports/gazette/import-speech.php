<?php
/**
 * 公報發言索引（第二階段）：把各會議「公報發言紀錄」指到的公報子文件切成「一次發言」一筆，寫進 ES 的 speech index。
 * 切分與欄位定義在 GazetteSpeechParser.php；設計見 PLAN.md「規劃中：會議屬性欄位與公報發言索引」。
 *
 * 用法：
 *   php import-speech.php                       # 全部會議；只處理來源 md5 或 parser 版本變過的文件（狀態在 speech-state/）
 *   meet_id=委員會-11-5-20-18 php import-speech.php   # 單場
 *   gztxt=1 term=7 php import-speech.php        # 第 7 屆以前：cut-meet-from-gazette-txt.php 切出的 gztxt-html/（cron 那輪不處理，要另外跑）
 *   term=11 php import-speech.php               # 只處理某屆
 *   meet_type=委員會 php import-speech.php       # 只處理某種會議
 *   force=1 php import-speech.php               # 不看狀態檔，全部重做
 *   dry=1 php import-speech.php                 # 只解析、印統計，不寫 ES、不寫狀態檔
 *   force=1 dry=1 show_pages=1 show_len=200 meet_id=院會-11-5-18 php import-speech.php   # 列出每則發言的頁次與前 200 字
 *   limit=200 php import-speech.php             # 最多處理 N 份文件（背景分批回填用）
 *   load_wait=1 ...                             # 全面重匯用：load1 > 25、降速旗標、平日 09–15 IO 壓力高就暫停
 *   pause_every=300 pause_sec=180 php import-speech.php   # 全面重匯用：每處理 N 份停一下（停的時候仍拿著鎖，cron 那輪會跳過）
 *   quiet_hours=0,3,6 ...                       # 這些整點的 :00–:30 不跑（避開 3hr cron 的爬蟲），配合 pause_every 使用
 *   upgrade_all=1 ...                           # parser 第 7 版預設只重做民國 115（2026）以後的文件，這個打開才連舊的一起重做
 *   run_window=22-8 ...                         # 只在 22:00–07:59 處理；時段外拿著鎖睡到時段開始（cron 那輪會跳過），隔夜接著跑
 */
include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../../imports/Importer.php');
include(__DIR__ . '/GazettePageLocator.php');
include(__DIR__ . '/GazetteSpeechTime.php');
putenv('https_proxy'); // 只打 ES 和本機／lydata 檔案

$dry = (bool)getenv('dry');
$force = (bool)getenv('force');
$limit = intval(getenv('limit')) ?: PHP_INT_MAX;
$pause_every = intval(getenv('pause_every'));
// load_wait=1（全面重匯用）：每份文件前檢查，load1 > 25 或有降速旗標（/srv/config/slowdown）就暫停，降到 20 以下、旗標消失再繼續；
// 平日 09–15 另外看 /proc/pressure/io 的 full avg60，高於 20 暫停、降到 10 以下再繼續（infra 2026-12-24）
$io_full = function () {
    $l = @file('/proc/pressure/io') ?: [];
    foreach ($l as $line) {
        if (preg_match('#^full .*avg60=([\d.]+)#', $line, $m)) return floatval($m[1]);
    }
    return 0;
};
$load_wait = function () use ($io_full) {
    if (!getenv('load_wait')) return;
    $paused = false;
    while (true) {
        $day = (date('N') <= 5 && date('G') >= 9 && date('G') < 15);
        $busy = (sys_getloadavg()[0] > ($paused ? 20 : 25) || file_exists('/srv/config/slowdown')
            || ($day && $io_full() > ($paused ? 10 : 20)));
        if (!$busy) break;
        if (!$paused) error_log(sprintf('%s load1 %.1f／io full %.1f 或降速中，暫停', date('H:i:s'), sys_getloadavg()[0], $io_full()));
        $paused = true;
        sleep(30);
    }
    if ($paused) error_log(date('H:i:s') . ' 繼續');
};
$pause_sec = intval(getenv('pause_sec')) ?: 180;
$quiet_hours = array_map('intval', array_filter(explode(',', (string)getenv('quiet_hours')), 'strlen'));
$run_window = preg_match('#^(\d{1,2})-(\d{1,2})$#', (string)getenv('run_window'), $m) ? [intval($m[1]), intval($m[2])] : null;
$in_window = function () use ($run_window) {
    if (!$run_window) {
        return true;
    }
    [$from, $to] = $run_window;
    $h = intval(date('G'));
    return ($from <= $to) ? ($h >= $from and $h < $to) : ($h >= $from or $h < $to);
};
$only_meet = getenv('meet_id') ?: null;
$only_term = getenv('term') ? intval(getenv('term')) : null;
$state_dir = __DIR__ . '/speech-state';
$html_dir = __DIR__ . '/agenda-tikahtml';
if (!$dry and !file_exists($state_dir)) {
    mkdir($state_dir, 0775, true);
}
// 同時只跑一支（手動回填和 cron/3hr/meet.php 撞在一起會對同一份文件先刪後寫）
$lock = fopen(__DIR__ . '/.import-speech.lock', 'c');
if (!$dry and !flock($lock, LOCK_EX | LOCK_NB)) {
    error_log('另一支 import-speech.php 還在跑，略過');
    exit(0);
}

// ---- index 不存在就建（text 用 standard analyzer，中文逐字切，match_phrase 可用）----
if (!$dry) {
    try {
        Elastic::dbQuery('/{prefix}speech/_mapping');
    } catch (Exception $e) {
        $kw = ['type' => 'keyword'];
        $int = ['type' => 'integer'];
        Elastic::createIndex('speech', ['properties' => [
            'id' => $kw, 'lcidc_id' => $kw, 'gazette_id' => $kw, 'agenda_id' => $kw, 'meet_id' => $kw, 'meet_type' => $kw,
            'term' => $int, 'sessionPeriod' => $int, 'committees' => $int, 'date' => ['type' => 'date'],
            'seq' => $int, 'block_line' => $int, 'block_part' => $int, 'kind' => $kw,
            'section' => ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]],
            'speaker_raw' => $kw, 'speaker_name' => $kw, 'speaker_role' => $kw, 'speaker_title' => $kw,
            'turn_seq' => $int, 'turn_speaker' => $kw,
            'text' => ['type' => 'text'], 'chars' => $int,
            'time_start' => ['type' => 'date'], 'time_source' => $kw, 'clip_id' => $int,
            'video' => ['properties' => ['ivod_id' => $int, 'offset' => $int]],
            'page_start' => $int, 'page_end' => $int, 'pdf_file' => $kw, 'pdf_page' => $int, 'source_url' => $kw, 'imported_at' => ['type' => 'date'],
        ]]);
        error_log('created speech index');
    }
    // 後來加的欄位（已存在的 index 也要補 mapping，不然會被 dynamic mapping 猜成 text／long）
    Elastic::dbQuery('/{prefix}speech/_mapping', 'PUT', json_encode(['properties' => [
        'pdf_file' => ['type' => 'keyword'], 'pdf_page' => ['type' => 'integer'], 'block_part' => ['type' => 'integer'],
        'speaker_org' => ['type' => 'keyword'],
        'rule_time' => ['type' => 'date'], 'rule_time_source' => ['type' => 'keyword'],
        'images' => ['properties' => ['url' => ['type' => 'keyword'], 'thumb' => ['type' => 'keyword'], 'width' => ['type' => 'integer'], 'height' => ['type' => 'integer'],
            'ocr' => ['type' => 'text'], 'ocr_score' => ['type' => 'float']]],
        'vote_id' => ['type' => 'keyword'],
        'proposals' => ['properties' => [
            'title' => ['type' => 'keyword'], 'subtitle' => ['type' => 'keyword'], 'reason' => ['type' => 'text'], 'other_text' => ['type' => 'text'],
            'caucus' => ['type' => 'keyword'], 'proposers' => ['type' => 'keyword'], 'cosigners' => ['type' => 'keyword'],
            'proposers_raw' => ['type' => 'keyword', 'index' => false], 'cosigners_raw' => ['type' => 'keyword', 'index' => false],
            'line_start' => ['type' => 'integer'], 'line_end' => ['type' => 'integer'],
        ]],
        'agenda_items' => ['properties' => [
            'number' => ['type' => 'integer'], 'text' => ['type' => 'text'], 'opinion' => ['type' => 'text'],
            'bill_no' => ['type' => 'keyword'], 'bill_type' => ['type' => 'keyword'],
            'line_start' => ['type' => 'integer'], 'line_end' => ['type' => 'integer'],
        ]],
        'consensus' => ['properties' => [
            'title' => ['type' => 'keyword'], 'items' => ['type' => 'text'], 'representatives' => ['type' => 'keyword'],
            'line_start' => ['type' => 'integer'], 'line_end' => ['type' => 'integer'],
        ]],
    ]]));
}

// ---- 收集要處理的公報子文件：lcidc_id → 會議與公報發言紀錄 ----
// 單場重跑（meet_id=）也先收全部文件：連到這場的文件可能列在別場的公報發言紀錄（院會依時間行改連、委員會章節補連），
// 下面改連完才只留最後連到這場的
$must = [['exists' => ['field' => '公報發言紀錄']]];
if ($only_term) $must[] = ['term' => ['term' => $only_term]];
if (getenv('meet_type')) $must[] = ['term' => ['meet_type.keyword' => getenv('meet_type')]];
$targets = [];
$misnumbered = [];   // 編錯號的重複冊（GazettePageLocator::misnumbered）：不匯，之前匯過的刪掉
$ret = Elastic::dbQuery('/{prefix}meet/_search?scroll=5m', 'POST', json_encode([
    'size' => 500, 'query' => ['bool' => ['must' => $must]], 'sort' => [['meet_id.keyword' => 'desc']],
    '_source' => ['meet_id', 'meet_type', 'term', 'sessionPeriod', 'committees', 'dates',
        '公報發言紀錄.agenda_id', '公報發言紀錄.gazette_id', '公報發言紀錄.agenda_lcidc_ids', '公報發言紀錄.meetingDate',
        '公報發言紀錄.page_start', '公報發言紀錄.page_end'],
]));
while (count($ret->hits->hits)) {
    foreach ($ret->hits->hits as $hit) {
        $meet = $hit->_source;
        foreach ($meet->{'公報發言紀錄'} ?? [] as $record) {
            foreach ($record->agenda_lcidc_ids ?? [] as $lcidc_id) {
                if (GazettePageLocator::misnumbered(explode('_', $lcidc_id)[0])) {
                    $misnumbered[$lcidc_id] = true;
                    continue;
                }
                if (!isset($targets[$lcidc_id])) {
                    $targets[$lcidc_id] = ['meets' => [], 'record' => $record];
                }
                $targets[$lcidc_id]['meets'][$meet->meet_id] = $meet;
            }
        }
    }
    $ret = Elastic::dbQuery('/_search/scroll', 'POST', json_encode(['scroll' => '5m', 'scroll_id' => $ret->_scroll_id]));
}

// ---- 委員會紀錄章節對回會議：會議資料的公報發言紀錄常漏連（開兩天的會議第二天、整場沒連）或連錯場 ----
// 公報目錄的章節標題寫明「{委員會}第{N}次會議」「{委員會}、{委員會}委員會第{N}次聯席會議」「全院委員會第{N}次會議」，
// 加上目錄的屆、會期就能直接算出會議代碼（不用日期：目錄日期常差幾天，例：1155004_00004 是 06-11 那天卻標 06-10）。
// 沒連到任何會議的章節補連；連到的會議不是標題那場的（例：外交及國防委員會的紀錄 1135801_00002 連到內政委員會）改連。
// 院會章節的標題沒有會次，改看文件時間行的日期：連到的院會沒有這天、同會期剛好另一場院會有這天，就改連那場
// （例：11410402 是 院會-11-4-13 的 12-16，連到 院會-11-4-12）。
// link_dry=1：只印補連／改連的清單，不匯入
$link_log = [];
(function () use (&$targets, &$link_log, $only_meet, $only_term, $state_dir) {
    $names = [];
    $ret = Elastic::dbQuery('/{prefix}committee/_search', 'POST', json_encode(['size' => 100, '_source' => ['comtCd', 'comtName']]));
    foreach ($ret->hits->hits as $hit) {
        $names[preg_replace('#委員會$#u', '', $hit->_source->comtName)] = intval($hit->_source->comtCd);
    }
    $chapters = [];
    foreach (glob(__DIR__ . '/gazette-agenda-data/*.json') as $f) {
        $d = json_decode(file_get_contents($f));
        if (intval($d->agendaType ?? 0) !== 3 or empty($d->term) or empty($d->sessionPeriod)) continue;
        if ($only_term and intval($d->term) !== $only_term) continue;
        if (GazettePageLocator::misnumbered($d->gazette_id)) continue;
        $sub = preg_replace('#^委員會紀錄#u', '', trim($d->subject ?? ''));
        if (!preg_match('#^(.{2,80}?)第(\d+)次(全體委員會議|聯席會議|會議)#u', $sub, $m)) continue;
        $n = intval($m[2]);
        if (preg_match('#^全院委員會$#u', $m[1])) {
            $mid = "全院委員會-{$d->term}-{$d->sessionPeriod}-{$n}";
        } else {
            $codes = [];
            foreach (explode('、', preg_replace('#委員會$#u', '', $m[1])) as $nm) {
                if (!isset($names[$nm])) { $codes = null; break; }
                $codes[] = $names[$nm];
            }
            if (!$codes) continue;
            $mid = ($m[3] === '聯席會議' or count($codes) > 1)
                ? ['聯席', intval($d->term), intval($d->sessionPeriod), $codes, $n]
                : "委員會-{$d->term}-{$d->sessionPeriod}-{$codes[0]}-{$n}";
        }
        $lcs = [];
        foreach ((array)($d->docUrls ?? []) as $u) {
            if (preg_match('#LCIDC01_(\d+_\d+)\.doc#', $u, $mm)) $lcs[] = $mm[1];
        }
        if ($lcs) $chapters[] = [$d, $mid, $lcs];
    }
    if (!$chapters) return;
    // 會議：委員會、全院委員會用會議代碼直接查；聯席會議的委員會順序不一定跟標題一樣，用委員會集合＋會次比
    $src = ['meet_id', 'meet_type', 'term', 'sessionPeriod', 'committees', 'dates'];
    $meets = [];
    $ids = array_values(array_unique(array_filter(array_map(fn($c) => is_string($c[1]) ? $c[1] : null, $chapters))));
    foreach (array_chunk($ids, 500) as $chunk) {
        $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode(['size' => 1000, 'query' => ['terms' => ['meet_id.keyword' => $chunk]], '_source' => $src]));
        foreach ($ret->hits->hits as $hit) $meets[$hit->_source->meet_id] = $hit->_source;
    }
    $joint = [];
    $ret = Elastic::dbQuery('/{prefix}meet/_search?scroll=2m', 'POST', json_encode(['size' => 1000, 'query' => ['term' => ['meet_type.keyword' => '聯席會議']], '_source' => $src]));
    while (count($ret->hits->hits)) {
        foreach ($ret->hits->hits as $hit) {
            $x = $hit->_source;
            if (!preg_match('#^聯席會議-(\d+)-(\d+)-([\d,]+)-(\d+)$#', $x->meet_id, $mm)) continue;
            $cs = array_map('intval', explode(',', $mm[3]));
            sort($cs);
            $joint[implode('|', [$mm[1], $mm[2], implode(',', $cs), $mm[4]])] = $x;
        }
        $ret = Elastic::dbQuery('/_search/scroll', 'POST', json_encode(['scroll' => '2m', 'scroll_id' => $ret->_scroll_id]));
    }
    // 聯席會議同一組委員會偶有兩個會議代碼（委員會順序不同：聯席會議-11-3-23,22-1／聯席會議-11-3-22,23-1），視為同一場
    $norm = function ($meet_id) {
        if (preg_match('#^聯席會議-(\d+)-(\d+)-([\d,]+)-(\d+)$#', $meet_id, $mm)) {
            $cs = explode(',', $mm[3]);
            sort($cs);
            return "聯席會議-{$mm[1]}-{$mm[2]}-" . implode(',', $cs) . "-{$mm[4]}";
        }
        return $meet_id;
    };
    // 同一份文件可能是好幾個章節（各委員會第 1 次會議選召委寫在同一份）：一份文件收齊所有章節算出的會議再比
    $by_lcidc = [];
    foreach ($chapters as [$d, $mid, $lcs]) {
        if (is_array($mid)) {
            [, $t, $sp, $cs, $n] = $mid;
            sort($cs);
            $meet = $joint[implode('|', [$t, $sp, implode(',', $cs), $n])] ?? null;
        } else {
            $meet = $meets[$mid] ?? null;
        }
        if (!$meet) continue;
        // 會議日期跟目錄日期差太多就不信（標題會次打錯之類）
        $cd = strtotime($d->meetingDate[0] ?? '') ?: null;
        if ($cd and $meet->dates and min(array_map(fn($x) => abs(strtotime($x) - $cd), $meet->dates)) > 31 * 86400) continue;
        foreach ($lcs as $lcidc_id) {
            $by_lcidc[$lcidc_id]['meets'][$meet->meet_id] = $meet;
            $by_lcidc[$lcidc_id]['chapter'] ??= [$d, $lcs];
        }
    }
    foreach ($by_lcidc as $lcidc_id => $x) {
        [$d, $lcs] = $x['chapter'];
        $linked = array_keys($targets[$lcidc_id]['meets'] ?? []);
        if (array_intersect(array_map($norm, $linked), array_map($norm, array_keys($x['meets'])))) continue;
        $to = array_keys($x['meets']);
        if ($only_meet and !in_array($only_meet, $to, true)) {
            unset($targets[$lcidc_id]);   // 單場重跑時，連錯到這場的章節不在這場處理
            continue;
        }
        $record = $targets[$lcidc_id]['record'] ?? (object)['gazette_id' => $d->gazette_id, 'agenda_id' => $d->agenda_id,
            'meetingDate' => (array)$d->meetingDate, 'page_start' => intval($d->pageStart) ?: null, 'page_end' => intval($d->pageEnd) ?: null,
            'agenda_lcidc_ids' => $lcs];
        $link_log[] = sprintf('%s: %s → %s（%s）', $lcidc_id, $linked ? '改連 ' . implode(',', $linked) : '補連', implode(',', $to), mb_substr(trim($d->subject), 0, 30));
        $targets[$lcidc_id] = ['meets' => $x['meets'], 'record' => $record];
    }
    // 院會：用時間行日期（state 裡存的）檢查
    $plenary = [];
    foreach ($targets as $lcidc_id => $tg) {
        $ids = array_keys($tg['meets']);
        if (count($ids) === 1 and str_starts_with($ids[0], '院會-')) $plenary[$lcidc_id] = $tg['meets'][$ids[0]];
    }
    if (!$plenary) return;
    $by_session = [];
    $ret = Elastic::dbQuery('/{prefix}meet/_search?scroll=2m', 'POST', json_encode(['size' => 1000, 'query' => ['term' => ['meet_type.keyword' => '院會']], '_source' => $src]));
    while (count($ret->hits->hits)) {
        foreach ($ret->hits->hits as $hit) $by_session["{$hit->_source->term}-{$hit->_source->sessionPeriod}"][] = $hit->_source;
        $ret = Elastic::dbQuery('/_search/scroll', 'POST', json_encode(['scroll' => '2m', 'scroll_id' => $ret->_scroll_id]));
    }
    foreach ($plenary as $lcidc_id => $meet) {
        $st = @json_decode(@file_get_contents("{$state_dir}/{$lcidc_id}.json"), true);
        $date = $st['date'] ?? null;
        if (!$date or in_array($date, (array)($meet->dates ?? []), true)) continue;
        $others = array_values(array_filter($by_session["{$meet->term}-{$meet->sessionPeriod}"] ?? [],
            fn($x) => $x->meet_id !== $meet->meet_id and in_array($date, (array)($x->dates ?? []), true)));
        if (count($others) !== 1) continue;
        if ($only_meet and $others[0]->meet_id !== $only_meet) {
            unset($targets[$lcidc_id]);
            continue;
        }
        $link_log[] = sprintf('%s: 改連 %s → %s（時間行 %s）', $lcidc_id, $meet->meet_id, $others[0]->meet_id, $date);
        $targets[$lcidc_id]['meets'] = [$others[0]->meet_id => $others[0]];
    }
})();
if ($only_meet) {
    $targets = array_filter($targets, fn($tg) => isset($tg['meets'][$only_meet]));
    $link_log = array_values(array_filter($link_log, fn($l) => str_contains($l, $only_meet)));
}
foreach ($link_log as $l) error_log($l);
if (getenv('link_dry')) exit(0);

// ---- 黨團協商（公報版）：公報目錄「黨團協商」類的章節（gazette-agenda-data 的 section），用日期＋協商主題對到 黨團協商-{會議編號} ----
// 會議的公報發言紀錄不列黨團協商，所以在這裡自己對。公報版是 Word 檔、有頁碼，同一場有公報版就不用下面 ppg 附件的 PDF。
// 例：黨團協商-2025071433 會議頁沒有附件，紀錄刊在公報 1146701_00008（第 407–422 頁）。
// 一場可能分好幾冊（總預算協商「後接第三冊」），每冊各對一次。
// gazette_dangtuan_from=民國年：只做那年以後的公報（試跑用；預設全部）
$gz_dangtuan_meets = [];
if (!getenv('meet_type') or getenv('meet_type') === '黨團協商') {
    $from_year = getenv('gazette_dangtuan_from') !== false ? intval(getenv('gazette_dangtuan_from')) : 0;
    $norm = function ($s) {
        $s = preg_replace('#^協商主題#u', '', (string)$s);
        return preg_replace('#[\s\p{P}\p{S}]+#u', '', mb_convert_kana($s, 'as', 'UTF-8'));
    };
    $bigrams = function ($s) {
        $b = [];
        for ($i = 0, $n = mb_strlen($s); $i < $n - 1; $i++) $b[mb_substr($s, $i, 2)] = 1;
        return $b;
    };
    $chapters = [];
    foreach (glob(__DIR__ . '/gazette-agenda-data/*.json') as $f) {
        $d = json_decode(file_get_contents($f));
        if (($d->section ?? '') !== '黨團協商' or intval($d->comYear ?? 0) < $from_year) continue;
        if (empty($d->meetingDate[0]) or GazettePageLocator::misnumbered($d->gazette_id)) continue;
        $chapters[] = $d;
    }
    $by_date = [];
    foreach (array_chunk(array_values(array_unique(array_map(fn($d) => $d->meetingDate[0], $chapters))), 200) as $ds) {
        $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode([
            'size' => 2000, 'query' => ['bool' => ['must' => [['term' => ['meet_type.keyword' => '黨團協商']], ['terms' => ['dates' => $ds]]]]],
            '_source' => ['meet_id', 'meet_type', 'term', 'sessionPeriod', 'committees', 'dates', 'meet_data.date', 'meet_data.meetingContent'],
        ]));
        foreach ($ret->hits->hits as $hit) {
            foreach ($hit->_source->dates as $dt) $by_date[$dt][] = $hit->_source;
        }
    }
    foreach ($chapters as $d) {
        $dt = $d->meetingDate[0];
        $sub = $bigrams($norm($d->subject ?? ''));
        $best = null; $best_score = 0;
        foreach ($by_date[$dt] ?? [] as $meet) {
            $content = '';
            foreach ($meet->meet_data ?? [] as $md) {
                if (($md->date ?? null) == $dt) $content .= $md->meetingContent ?? '';
            }
            $c = $bigrams($norm($content));
            $score = ($sub and $c) ? count(array_intersect_key($sub, $c)) / min(count($sub), count($c)) : 0;
            if ($score > $best_score) { $best = $meet; $best_score = $score; }
        }
        // 當天只有一場就是那場；好幾場要協商主題夠像（2025–2026 對到的最低 0.79，第二名最高 0.21）
        if (count($by_date[$dt] ?? []) > 1 and $best_score < 0.5) $best = null;
        // 會議資料的協商內容只寫「議案協商」這種泛稱時主題比不出來（分數 0）：當天只有一場這種泛稱的會議就是它。
        // 公報目錄類別「黨團協商」底下混了別的東西（書面質詢、懲戒法院判決書），這些不算
        if (!$best and !preg_match('#書面質詢|判決書|索引|勘誤#u', $d->subject ?? '')) {
            $generic = array_values(array_filter($by_date[$dt] ?? [], function ($meet) use ($dt) {
                $content = '';
                foreach ($meet->meet_data ?? [] as $md) {
                    if (($md->date ?? null) == $dt) $content .= $md->meetingContent ?? '';
                }
                return (bool)preg_match('#^\s*(議案|黨團)?(協商|研商)\s*$#u', $content);
            }));
            if (count($generic) === 1) $best = $generic[0];
        }
        if (!$best) {
            error_log("{$d->agenda_id} {$dt}: 黨團協商章節對不到會議");
            continue;
        }
        if ($only_meet and $best->meet_id !== $only_meet) continue;
        if ($only_term and intval($best->term ?? 0) !== $only_term) continue;
        $best = clone $best;   // 同一天的其他章節還要用 meet_data 比對，不能動到原本的
        unset($best->meet_data);
        $lcidc_ids = [];
        foreach ((array)($d->docUrls ?? []) as $u) {
            if (preg_match('#LCIDC01_(\d+_\d+)\.doc#', $u, $m)) $lcidc_ids[] = $m[1];
        }
        $record = (object)['gazette_id' => $d->gazette_id, 'agenda_id' => $d->agenda_id, 'meetingDate' => (array)$d->meetingDate,
            'page_start' => intval($d->pageStart) ?: null, 'page_end' => intval($d->pageEnd) ?: null, 'agenda_lcidc_ids' => $lcidc_ids];
        foreach ($lcidc_ids as $lcidc_id) {
            $targets[$lcidc_id] = $targets[$lcidc_id] ?? ['meets' => [], 'record' => $record];
            $targets[$lcidc_id]['meets'][$best->meet_id] = $best;
        }
        if ($lcidc_ids) $gz_dangtuan_meets[$best->meet_id] = true;
    }
}

// ---- 黨團協商：公報目錄大多不列黨團協商紀錄，改用 ppg 會議頁附件的紀錄 PDF（crawl-dangtuan.php 抓到 dangtuan-tikahtml/）----
// PDF 轉的 HTML 一行一段，匯入前先用 GazetteSpeechParser::reflowPdfHtml() 重排；文件編號用 dangtuan-{PDF 檔名}
$replaced_by_gazette = [];
if (!getenv('meet_type') or getenv('meet_type') === '黨團協商') {
    $dangtuan = [];
    foreach (glob(__DIR__ . '/dangtuan-data/*.json') as $f) {
        $d = json_decode(file_get_contents($f));
        if (!$d or empty($d->pdfs)) continue;
        $meet_id = '黨團協商-' . $d->meeting_no;
        if ($only_meet and $meet_id !== $only_meet) continue;
        if ($only_term and intval($d->term ?? 0) !== $only_term) continue;
        $dangtuan[$meet_id] = $d;
    }
    foreach (array_chunk(array_keys($dangtuan), 200) as $ids) {
        $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode([
            'size' => count($ids), 'query' => ['terms' => ['meet_id.keyword' => $ids]],
            '_source' => ['meet_id', 'meet_type', 'term', 'sessionPeriod', 'committees', 'dates'],
        ]));
        foreach ($ret->hits->hits as $hit) {
            $meet = $hit->_source;
            $d = $dangtuan[$meet->meet_id];
            foreach ($d->pdfs as $pdf) {
                $html_path = __DIR__ . '/dangtuan-tikahtml/' . $pdf->pdf_file . '.html';
                if (!file_exists($html_path)) continue;
                $lcidc_id = 'dangtuan-' . preg_replace('#\.pdf$#i', '', $pdf->pdf_file);
                if (isset($gz_dangtuan_meets[$meet->meet_id])) {   // 這場有公報版了
                    $replaced_by_gazette[$lcidc_id] = true;
                    continue;
                }
                $record = (object)['meetingDate' => [$d->date], 'pdf_url' => $pdf->pdf_url, 'page_start' => null, 'page_end' => null];
                if (preg_match('#LCIDC01_(\d+)_#', $pdf->pdf_file, $m)) $record->gazette_id = $m[1];
                // 同一天幾場協商常附同一份紀錄 PDF（例：2026-11-11 的 2026110995、2026110996），發言掛到每一場
                if (isset($targets[$lcidc_id])) {
                    $targets[$lcidc_id]['meets'][$meet->meet_id] = $meet;
                    continue;
                }
                $targets[$lcidc_id] = ['meets' => [$meet->meet_id => $meet], 'record' => $record, 'html_path' => $html_path, 'reflow' => true];
            }
        }
    }
}
// ---- 第 7 屆以前：沒有公報章節 doc，用 cut-meet-from-gazette-txt.php 從整冊公報文字切出的會議紀錄（gztxt-html/）----
// 文件編號用 {公報編號}_T{序號}；頁次照樣用整冊 gazette-txt 對（GazettePageLocator::locate）
// 量大（第 7 屆約 130 萬則發言）、內容不會再變：3hr cron 那輪不處理，要 gztxt=1 或指定 meet_id 才處理（回補時跟 infra 排時段手動跑）
foreach ((getenv('gztxt') or $only_meet) ? glob(__DIR__ . '/gztxt-html/index-*.json') : [] as $index_file) {
    $index = json_decode(file_get_contents($index_file));
    $by_meet = [];
    foreach ($index as $lcidc_id => $row) {
        // 一個標題寫兩場會議（委員會全體會議＋聯席會議）時同一份文件掛兩場
        $ids = $row->meet_ids ?? [$row->meet_id];
        if ($only_meet and !in_array($only_meet, $ids)) continue;
        foreach ($ids as $id) $by_meet[$id][$lcidc_id] = $row;
    }
    foreach (array_chunk(array_keys($by_meet), 200) as $ids) {
        $must = [['terms' => ['meet_id.keyword' => $ids]]];
        if ($only_term) $must[] = ['term' => ['term' => $only_term]];
        if (getenv('meet_type')) $must[] = ['term' => ['meet_type.keyword' => getenv('meet_type')]];
        $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode([
            'size' => count($ids), 'query' => ['bool' => ['must' => $must]],
            '_source' => ['meet_id', 'meet_type', 'term', 'sessionPeriod', 'committees', 'dates'],
        ]));
        foreach ($ret->hits->hits as $hit) {
            $meet = $hit->_source;
            foreach ($by_meet[$meet->meet_id] as $lcidc_id => $row) {
                $gdata = @json_decode(@file_get_contents(__DIR__ . "/gazette-data/{$row->gazette_id}.json"));
                $record = (object)['gazette_id' => $row->gazette_id, 'meetingDate' => (array)$row->date,
                    'page_start' => $row->page_start, 'page_end' => $row->page_end, 'pdf_url' => $gdata->pdf_url ?? null];
                $meets = ($targets[$lcidc_id]['meets'] ?? []) + [$meet->meet_id => $meet];
                $targets[$lcidc_id] = ['meets' => $meets, 'record' => $record,
                    'html_path' => __DIR__ . "/gztxt-html/{$lcidc_id}.html"];
            }
        }
    }
}
error_log(sprintf("%d 份公報子文件待檢查", count($targets)));

// ---- 改用公報版的黨團協商：之前用附件 PDF 匯的發言刪掉（同一份 PDF 還掛在別場沒有公報版的協商就留著）----
foreach (array_keys($replaced_by_gazette) as $lcidc_id) {
    $state_file = "{$state_dir}/{$lcidc_id}.json";
    if (isset($targets[$lcidc_id]) or !file_exists($state_file)) {
        continue;
    }
    error_log("{$lcidc_id}: 這場黨團協商有公報版了，刪掉之前用附件 PDF 匯入的發言" . ($dry ? '（dry，不刪）' : ''));
    if (!$dry) {
        Elastic::dbQuery('/{prefix}speech/_delete_by_query?conflicts=proceed&refresh=true', 'POST', json_encode(['query' => ['term' => ['lcidc_id' => $lcidc_id]]]));
        unlink($state_file);
    }
}

// ---- 編錯號的重複冊：之前匯過的發言刪掉（同一份紀錄已經用正確編號匯了）----
foreach (array_keys($misnumbered) as $lcidc_id) {
    $state_file = "{$state_dir}/{$lcidc_id}.json";
    if (!file_exists($state_file)) {
        continue;
    }
    error_log("{$lcidc_id}: 公報編號跟封面卷期對不上（開放資料編錯號的重複冊），刪掉之前匯入的發言" . ($dry ? '（dry，不刪）' : ''));
    if (!$dry) {
        Elastic::dbQuery('/{prefix}speech/_delete_by_query?conflicts=proceed&refresh=true', 'POST', json_encode(['query' => ['term' => ['lcidc_id' => $lcidc_id]]]));
        unlink($state_file);
    }
}

// ---- 每場會議的 Clip／Full（時間錨點用）----
$ivod_cache = [];
$get_ivods = function($meet_id) use (&$ivod_cache) {
    if (isset($ivod_cache[$meet_id])) return $ivod_cache[$meet_id];
    $clips = []; $fulls = [];
    $ret = Elastic::dbQuery('/{prefix}ivod/_search', 'POST', json_encode([
        'size' => 1000, 'query' => ['term' => ['meet.id.keyword' => $meet_id]],
        '_source' => ['id', 'type', '委員名稱', 'start_time', 'end_time'],
    ]));
    foreach ($ret->hits->hits as $hit) {
        $v = $hit->_source;
        if (empty($v->start_time)) continue;
        if ($v->type == 'Full') {
            $fulls[] = ['id' => $v->id, 'start' => $v->start_time, 'end' => $v->end_time];
        } else {
            $clips[] = ['id' => $v->id, 'name' => str_replace(' ', '', $v->{'委員名稱'} ?? ''), 'start' => $v->start_time, 'end' => $v->end_time];
        }
    }
    return $ivod_cache[$meet_id] = [$clips, $fulls];
};

// 依文件編號處理：同一場的第一份（有標題區塊、名單）先做，續篇才拿得到名單
ksort($targets);
// 同一場會議的文件（多天會議的續篇沒有標題區塊，名單要拿同場其他文件的）；標題解析結果存在狀態檔的 header
$meet_docs = [];
foreach ($targets as $lcidc_id => $target) {
    foreach (array_keys($target['meets']) as $mid) $meet_docs[$mid][] = $lcidc_id;
}
$headers = [];
$get_header = function ($lcidc_id) use (&$headers, $state_dir) {
    if (!array_key_exists($lcidc_id, $headers)) {
        $st = @json_decode(@file_get_contents("{$state_dir}/{$lcidc_id}.json"), true);
        $headers[$lcidc_id] = ($st and ($st['version'] ?? 0) >= 6 and isset($st['header'])) ? ['header' => $st['header'] ?? null, 'date' => $st['date'] ?? null] : null;
    }
    return $headers[$lcidc_id];
};
// 某天在任的立委（legislator index 的到職日、離職日），表決的「未投票」用
$serving_cache = [];
$serving_on = function ($term, $date) use (&$serving_cache) {
    if (!$term or !$date) return null;
    if (!isset($serving_cache[$term])) {
        $serving_cache[$term] = [];
        $r = Elastic::dbQuery('/{prefix}legislator/_search', 'POST', json_encode(['size' => 500, 'query' => ['term' => ['term' => intval($term)]],
            '_source' => ['name', 'onboardDate', 'leaveDate']]));
        foreach ($r->hits->hits as $h) {
            $serving_cache[$term][] = [trim($h->_source->name), trim($h->_source->onboardDate ?? ''), trim($h->_source->leaveDate ?? '')];
        }
    }
    $d = str_replace('-', '/', substr($date, 0, 10));
    $out = [];
    foreach ($serving_cache[$term] as [$name, $on, $off]) {
        if ($on !== '' and $on > $d) continue;
        if ($off !== '' and $off <= $d) continue;
        $out[] = $name;
    }
    return $out ?: null;
};

/**
 * 宣讀表決的發言連到 gazette_vote（vote_id = {文件編號}_{段落行號}，跟 parse-vote.php 的 _id 一樣），
 * 並把三樣只有對著逐字稿才知道的東西寫回 gazette_vote：
 *   宣布結果：前後三則內主席宣布的那句（「贊成者少數，民進黨黨團提議不通過」），有報贊成人數的要對得上
 *   相關提案：同一段前面拆出的提案，標題開頭的「XX黨團」出現在表決議題裡的
 *   未投票：當天在任、但不在贊成／反對／棄權名單上的委員（未出席、出席未投票、擔任主席）
 */
$link_votes = function (array &$docs, $lcidc_id, $term, $date) use ($serving_on, $dry) {
    $has = false;
    foreach ($docs as $d) if ($d['kind'] === '宣讀表決') { $has = true; break; }
    if (!$has) return [0, 0];
    $r = Elastic::dbQuery('/{prefix}gazette_vote/_search', 'POST', json_encode(['size' => 200, 'query' => ['term' => ['lcidc_doc_id.keyword' => $lcidc_id]]]));
    $votes = [];
    foreach ($r->hits->hits as $h) $votes[$h->_id] = $h->_source;
    $linked = 0;
    $updates = [];
    foreach ($docs as $i => &$d) {
        if ($d['kind'] !== '宣讀表決') continue;
        $vid = $lcidc_id . '_' . $d['block_line'];
        if (!isset($votes[$vid])) continue;
        $v = $votes[$vid];
        $d['vote_id'] = $vid;
        $linked ++;
        $ann = null;
        foreach ([-1, 1, -2, 2, -3, 3] as $off) {
            $o = $docs[$i + $off] ?? null;
            if (!$o or $o['kind'] === '宣讀表決') continue;
            if (preg_match('#表決結果[：:][^。]*?[，,]\s*(贊成者[^，,。]*[，,][^。]*?(?:通過|否決))#u', $o['text'], $m)) {
                if (preg_match('#贊成(\d+)位#u', $m[0], $y) and intval($y[1]) !== intval($v->表決結果->贊成人數 ?? -1)) continue;
                $ann = $m[1];
                break;
            }
        }
        $topic = preg_replace('#[\s　]+#u', '', (string)($v->表決議題 ?? ''));
        $rel = [];
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($docs[$j]['section'] !== $d['section']) break;
            foreach ($docs[$j]['proposals'] ?? [] as $pi => $p) {
                if (!preg_match('#^(.+?黨團)#u', (string)$p['title'], $m)) continue;
                $pos = mb_strpos($topic, $m[1]);
                if ($pos === false or isset($rel[$m[1]])) continue;
                $rel[$m[1]] = ['發言編號' => $docs[$j]['id'], '案序' => $pi + 1, 'pos' => $pos];
            }
        }
        uasort($rel, fn($a, $b) => $a['pos'] - $b['pos']);
        $rel = array_values(array_map(fn($x) => ['發言編號' => $x['發言編號'], '案序' => $x['案序']], $rel));
        $serving = $serving_on($term, $date);
        $voted = array_flip(array_merge((array)($v->贊成 ?? []), (array)($v->反對 ?? []), (array)($v->棄權 ?? [])));
        $updates[$vid] = [
            '發言編號' => $d['id'],
            '宣布結果' => $ann,
            '相關提案' => $rel,
            '未投票' => is_null($serving) ? null : array_values(array_filter($serving, fn($n) => !isset($voted[$n]))),
        ];
    }
    unset($d);
    if (!$dry) {
        foreach ($updates as $vid => $u) Elastic::dbBulkInsert('gazette_vote', $vid, $u);
        Elastic::dbBulkCommit('gazette_vote');
    }
    return [$linked, count($votes)];
};
// 院會報告事項的議程項目對回同場會議的議案（bill index 的 meet_id）：項目文字 =「提案單位／提案委員」＋「擬具」＋議案名稱，或就是議案的案由
$bill_cache = [];
// 議事網的案名常夾相容表意字（U+F9xx 的「零」「紐」「量」…），先 NFKC 轉回一般字
$norm_bill = fn($x) => preg_replace('#[^\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}0-9A-Za-z「」]#u', '', Normalizer::normalize((string)$x, Normalizer::FORM_KC) ?: (string)$x);
$link_bills = function (array &$docs, $meet_ids) use (&$bill_cache, $norm_bill) {
    $has = false;
    foreach ($docs as $d) if (!empty($d['agenda_items'])) { $has = true; break; }
    if (!$has) return [0, 0];
    $bills = [];
    $ppg = [];
    foreach ((array)$meet_ids as $mid) {
        if (!isset($bill_cache[$mid])) {
            $bill_cache[$mid] = [];
            $r = Elastic::dbQuery('/{prefix}bill/_search', 'POST', json_encode(['size' => 2000, 'query' => ['term' => ['meet_id.keyword' => $mid]],
                '_source' => ['billNo', '議案名稱', '提案單位/提案委員', '案由', '議案類別']]));
            foreach ($r->hits->hits as $h) {
                $b = $h->_source;
                $bill_cache[$mid][] = [$b->billNo, $norm_bill($b->{'提案單位/提案委員'} ?? ''), $norm_bill(preg_replace('#^函[，,]#u', '', (string)($b->議案名稱 ?? ''))), $norm_bill($b->案由 ?? ''), $b->議案類別 ?? null];
            }
        }
        $bills = array_merge($bills, $bill_cache[$mid]);
        // 議事網的院會議程（meet 的 ppg_data[].關係文書.bills）：有序號、議事網目前的案名和 billNo，最準，先用這個
        if (!isset($bill_cache["ppg:$mid"])) {
            $bill_cache["ppg:$mid"] = [];
            $m = Elastic::dbQuery('/{prefix}meet/_doc/' . urlencode($mid), 'GET');
            foreach ($m->_source->ppg_data ?? [] as $x) {
                foreach ($x->關係文書->bills ?? [] as $b) {
                    if (($b->type ?? '') !== '報告事項' or empty($b->billNo)) continue;
                    if (!preg_match('#^([一二三四五六七八九十百○零]+)、(.*)$#u', trim($b->title ?? ''), $bm)) continue;
                    $bill_cache["ppg:$mid"][] = [GazetteTranscriptParser::parseNumber($bm[1]), $b->billNo, preg_replace('#等\d+人#u', '', $norm_bill($bm[2]))];
                }
            }
        }
        $ppg = array_merge($ppg, $bill_cache["ppg:$mid"]);
    }
    $type_of = [];
    foreach ($bills as [$no, , , , $type]) $type_of[$no] = $type;
    $hit = 0; $total = 0;
    foreach ($docs as &$d) {
        foreach ($d['agenda_items'] as &$it) {
            $total ++;
            $t = $norm_bill($it['text']);
            $t0 = preg_replace('#等\d+人#u', '', $t);
            $found = [];
            // 1. 議事網議程：序號相同、案名（不看人數）相同（議事網序號有時跟公報不同，所以兩個都要對）
            foreach ($ppg as [$pn, $no, $title]) {
                if ($pn === $it['number'] and $title === $t0) $found[$no] = $type_of[$no] ?? null;
            }
            if (count($found) > 1) $found = [];
            // 2. 案由完全相同的都算：行政院一案送多部法律時，議案資料會拆成 …0000、…0001 好幾筆，案由一樣
            $match = function ($bills) use ($t, $t0) {
                $by_reason = []; $by_name = []; $by_name0 = [];
                foreach ($bills as [$no, $who, $name, $reason, $type]) {
                    if ($reason !== '' and $reason === $t) $by_reason[$no] = $type;
                    if ($who === '' or $name === '') continue;
                    if (str_starts_with($t, $who) and str_ends_with($t, $name)) $by_name[$no] = $type;
                    // 公報和議案資料的連署人數常差幾人（「等18人」／「等23人」）
                    $w0 = preg_replace('#等\d+人#u', '', $who);
                    if (str_starts_with($t0, $w0) and str_ends_with($t0, $name)) $by_name0[$no] = $type;
                }
                if ($by_reason) return $by_reason;
                // 用提案人＋議案名稱對的，唯一才算
                if (count($by_name) === 1) return $by_name;
                if (!$by_name and count($by_name0) === 1) return $by_name0;
                return [];
            };
            $found += $match($bills);
            // 3. 同場會議都找不到（議案資料掛在別場會議）：用案名裡的「…」到全部議案找
            if (!$found and preg_match_all('#「([^」]+)」#u', $it['text'], $qm)) {
                $key = 'q:' . implode('|', $qm[1]);
                if (!isset($bill_cache[$key])) {
                    $should = array_map(fn($q) => ['match_phrase' => ['議案名稱' => $q]], $qm[1]);
                    $r = Elastic::dbQuery('/{prefix}bill/_search', 'POST', json_encode(['size' => 200, 'query' => ['bool' => ['must' => $should]],
                        '_source' => ['billNo', '議案名稱', '提案單位/提案委員', '案由', '議案類別']]));
                    $bill_cache[$key] = [];
                    foreach ($r->hits->hits ?? [] as $h) {
                        $b = $h->_source;
                        $bill_cache[$key][] = [$b->billNo, $norm_bill($b->{'提案單位/提案委員'} ?? ''), $norm_bill(preg_replace('#^函[，,]#u', '', (string)($b->議案名稱 ?? ''))), $norm_bill($b->案由 ?? ''), $b->議案類別 ?? null];
                    }
                }
                // billNo 第 4、5 碼是屆次，只收同一屆的（行政院不同屆送的同名案案由一字不差）
                $term = preg_match('#-(\d+)-#', (string)(((array)$meet_ids)[0] ?? ''), $tm) ? sprintf('%02d', $tm[1]) : null;
                $found = $match(array_filter($bill_cache[$key], fn($b) => $term and substr($b[0], 3, 2) === $term));
            }
            if ($found) {
                ksort($found);
                $it['bill_no'] = array_map('strval', array_keys($found));
                $it['bill_type'] = array_values($found);
                $hit ++;
            } else {
                $it['bill_no'] = [];
                $it['bill_type'] = [];
            }
        }
        unset($it);
    }
    unset($d);
    return [$hit, $total];
};
// 正式環境 ES：每批最多 bulk_max 筆（預設 500），每批之間停 bulk_sleep 秒（預設 0.3），429／逾時退避重試
$bulk_max = intval(getenv('bulk_max')) ?: 500;
$bulk_sleep = floatval(getenv('bulk_sleep') !== false ? getenv('bulk_sleep') : 0.3);
$bulk_commit = function ($mapping, $first_error = null) use ($bulk_sleep) {
    $err = $first_error;
    for ($try = 0; $try < 6; $try ++) {
        if ($err) {
            $wait = 5 * (3 ** $try);
            error_log(sprintf("bulk %s 失敗，%d 秒後重試：%s", $mapping, $wait, mb_strimwidth($err->getMessage(), 0, 200)));
            sleep($wait);
        }
        try {
            Elastic::dbBulkCommit($mapping);
            if ($bulk_sleep > 0) usleep(intval($bulk_sleep * 1e6));
            return;
        } catch (Exception $e) {
            $err = $e;
        }
    }
    throw $err;
};
$touched_meets = [];
// 跨場次名單索引（本場名單對不到時用）：所有有 header 的狀態檔
foreach (glob("{$state_dir}/*.json") as $f) {
    $st = json_decode(file_get_contents($f), true);
    if (!empty($st['header']['與會人員'])) GazetteSpeechParser::indexPersons($st['header']['與會人員'], $st['date'] ?? null);
}

$done = 0; $skipped = 0; $docs_total = 0; $errors = 0; $now = date('c');
$org_total = [];
$img_total = ['hit' => 0, 'miss' => 0];
$vote_total = ['linked' => 0, 'votes' => 0];
$bill_total = ['hit' => 0, 'items' => 0];
// 公報內的圖片：tika 版只有 image12.jpg 這種名字，對到 unoserver 版抽出來的 agenda-pic（LYLib::parseDoc），縮圖在 agenda-pic-thumb
$pic_dir = __DIR__ . '/agenda-pic';
$pic_url = 'https://lydata.ronny-s3.click/agenda-pic/';
$thumb_url = 'https://lydata.ronny-s3.click/agenda-pic-thumb/';
// 圖片尺寸讀每份文件的 agenda-pic-thumb/{文件檔名}.size.json（LYLib::picSizePath），沒記過的圖才讀圖檔（ZFS 硬碟，忙的時候一張 0.1 秒以上）。
// 縮圖還沒產生的圖每次再查一次縮圖在不在。
$get_images = function ($lcidc_id, $html) use ($html_dir, $pic_dir, $pic_url, $thumb_url, $dry) {
    if (strpos($html, 'embedded:image') === false) return [];
    $lo = @file_get_contents(dirname($html_dir) . "/agenda-html/LCIDC01_{$lcidc_id}.doc.html");
    if (!$lo) return [];
    $map = GazetteSpeechParser::mapImages($html, $lo);
    if (!$map) return [];
    $size_path = LYLib::picSizePath("{$pic_dir}/" . reset($map));
    $sizes = LYLib::loadPicSizes($size_path);
    $changed = false;
    $images = [];
    foreach ($map as $name => $file) {
        $c = $sizes[$file] ?? null;      // [寬, 高, 有縮圖]
        if (!$c) {
            $c = LYLib::picSizeOf("{$pic_dir}/{$file}");
            $sizes[$file] = $c;
            $changed = true;
        } elseif ($c[0] >= 100 and $c[1] >= 100 and !$c[2] and file_exists(LYLib::picThumbPath("{$pic_dir}/{$file}"))) {
            $sizes[$file][2] = $c[2] = true;
            $changed = true;
        }
        if ($c[0] < 100 or $c[1] < 100) continue;
        $images[$name] = [
            'url' => $pic_url . $file,
            'thumb' => $c[2] ? $thumb_url . preg_replace('#\.[^.]*$#', '', $file) . '.jpg' : null,
            'width' => $c[0],
            'height' => $c[1],
        ];
        // ocr-images.py 的 OCR 結果（目前只做修正動議的掃描圖）：未經人工校對
        $ocr_file = __DIR__ . "/agenda-pic-ocr/{$file}.json.gz";
        if (file_exists($ocr_file) and ($o = json_decode(gzdecode(file_get_contents($ocr_file)), true))) {
            $images[$name]['ocr'] = $o['text'];
            $images[$name]['ocr_score'] = $o['score'];
        }
    }
    if ($changed and !$dry) LYLib::savePicSizes($size_path, $sizes);
    return $images;
};
$kinds_total = []; $time_total = []; $page_total = ['hit' => 0, 'fill' => 0, 'none' => 0, 'notxt' => 0];
foreach ($targets as $lcidc_id => $target) {
    if ($done >= $limit) break;
    $path = $target['html_path'] ?? sprintf('%s/LCIDC01_%s.doc.html', $html_dir, $lcidc_id);
    $html = file_exists($path) ? file_get_contents($path) : false;
    if (($html === false or strlen($html) < 100) and empty($target['html_path'])) {
        $html = @file_get_contents(sprintf('https://lydata.ronny-s3.click/agenda-tikahtml/LCIDC01_%s.doc.html', $lcidc_id));
    }
    if ($html === false or strlen($html) < 100) {
        error_log("{$lcidc_id}: 找不到 tikahtml");
        $errors ++;
        continue;
    }
    $md5 = md5($html);
    $state_file = "{$state_dir}/{$lcidc_id}.json";
    // align-speech-time.py 用 AI 逐字稿對出的發言時間：結果有變也要重匯
    $align = GazetteSpeechTime::load($lcidc_id);
    $align_fp = GazetteSpeechTime::fingerprint($align);
    $meet_ids = array_keys($target['meets']);
    sort($meet_ids);
    // 頁次的輸入（整冊文字 gazette-txt、章節清單 gazette-data 的 sub_documents）：常比 doc 晚到，到了要重算頁次
    $page_gid = str_starts_with($lcidc_id, 'dangtuan-') ? null : explode('_', $lcidc_id)[0];
    $page_fp = $page_gid ? GazettePageLocator::fingerprint($page_gid) : null;
    if (!$force and file_exists($state_file)) {
        $state = json_decode(file_get_contents($state_file), true);
        // 舊狀態檔沒有 pages 指紋：整冊文字、章節清單比狀態檔新才算變過（避免全部重匯）
        if (array_key_exists('pages', $state)) {
            $pages_ok = $state['pages'] === $page_fp;
        } else {
            $pages_ok = true;
            foreach ($page_gid ? [__DIR__ . "/gazette-txt/{$page_gid}.txt", __DIR__ . "/gazette-data/{$page_gid}.json"] : [] as $f) {
                if (file_exists($f) and filemtime($f) > filemtime($state_file)) $pages_ok = false;
            }
        }
        // 第 7 版先只重做 2026 年（民國 115）以後的公報：使用者要邊檢查邊改（2026-12-10）；確定後設 upgrade_all=1 或拿掉這段全部重做
        $ver_ok = (($state['version'] ?? 0) === GazetteSpeechParser::VERSION)
            || (!getenv('upgrade_all') and ($state['version'] ?? 0) === 6 and (
                (preg_match('#^(\d{3})\d{4}_#', $lcidc_id, $ym) and intval($ym[1]) < 115)
                or (preg_match('#^dangtuan-(\d{4})#', $lcidc_id, $ym) and intval($ym[1]) < 2026)));   // 用 ||：「=」比 or 先算
        // ocr-images.py 做完這份文件的圖會寫 agenda-pic-ocr/done/{文件編號}，比狀態檔新就重匯
        $ocr_done = __DIR__ . "/agenda-pic-ocr/done/{$lcidc_id}";
        $ocr_ok = (!file_exists($ocr_done) || filemtime($ocr_done) <= filemtime($state_file));   // 用 ||：「=」比 or 先算
        if (($state['md5'] ?? '') === $md5 and $ver_ok and $ocr_ok
            and ($state['meets'] ?? []) === $meet_ids and ($state['align'] ?? '') === $align_fp and $pages_ok) {
            $skipped ++;
            continue;
        }
    }
    $load_wait();
    // stop_before=HH:MM：到這個時間就在兩份文件之間結束（已做的寫了狀態檔，下次接著跑），平日早上讓出資源用
    if (getenv('stop_before') and date('H:i') >= getenv('stop_before') and date('H:i') < '19:00') {
        error_log(sprintf('%s 到 stop_before %s，已處理 %d 份，結束', date('H:i:s'), getenv('stop_before'), $done));
        break;
    }
    if (!$dry and !$in_window()) {
        Elastic::dbBulkCommit();
        error_log(sprintf('%s 不在執行時段 %d-%d，已處理 %d 份，拿著鎖等到時段開始', date('H:i:s'), $run_window[0], $run_window[1], $done));
        while (!$in_window()) {
            sleep(60);
        }
        error_log(date('H:i:s') . ' 時段開始，繼續');
    }

    $meet = $target['meets'][$meet_ids[0]];
    $record = $target['record'];
    $clips = []; $fulls = [];
    foreach ($meet_ids as $mid) {
        [$c, $f] = $get_ivods($mid);
        $clips = array_merge($clips, $c); $fulls = array_merge($fulls, $f);
    }
    $meta = [
        'lcidc_id' => $lcidc_id,
        'gazette_id' => $record->gazette_id ?? (str_starts_with($lcidc_id, 'dangtuan-') ? null : explode('_', $lcidc_id)[0]),
        'agenda_id' => $record->agenda_id ?? null,
        'meet_id' => count($meet_ids) == 1 ? $meet_ids[0] : $meet_ids,
        'meet_type' => $meet->meet_type ?? null,
        'term' => isset($meet->term) ? intval($meet->term) : null,
        'sessionPeriod' => isset($meet->sessionPeriod) ? intval($meet->sessionPeriod) : null,
        'committees' => array_map('intval', (array)($meet->committees ?? [])),
        'page_start' => $record->page_start ?? null,
        'page_end' => $record->page_end ?? null,
        'source_url' => $record->pdf_url ?? sprintf('https://lydata.ronny-s3.click/agenda-tikahtml/LCIDC01_%s.doc.html', $lcidc_id),
        'clips' => $clips,
        'fulls' => $fulls,
        'persons' => [],
    ];
    foreach ($meet_ids as $mid) {
        foreach ($meet_docs[$mid] ?? [] as $other) {
            if ($other !== $lcidc_id and ($h = $get_header($other)) and !empty($h['header']['與會人員'])) {
                $meta['persons'] = array_merge($meta['persons'], $h['header']['與會人員']);
            }
        }
    }
    // 續冊沒有標題區塊、讀不到主席：用同一場同一天其他文件標題的主席（只有一種時才用）
    $my = $get_header($lcidc_id);
    $my_date = $my['date'] ?? ($record->meetingDate[0] ?? null);
    $chairs = [];
    foreach ($meet_ids as $mid) {
        foreach ($meet_docs[$mid] ?? [] as $other) {
            if ($other !== $lcidc_id and ($h = $get_header($other)) and ($h['date'] ?? null) === $my_date and !empty($h['header']['主席'])) {
                if ($cn = GazetteSpeechParser::chairName($h['header']['主席'], $meta['term'])) $chairs[$cn] = true;
            }
        }
    }
    if (count($chairs) === 1) {
        $meta['chair'] = array_key_first($chairs);
    }
    $meta['fallback_date'] = $record->meetingDate[0] ?? ($meet->dates[0] ?? null);
    if (!empty($target['reflow'])) {
        $meta['date'] = $record->meetingDate[0] ?? null;
    } else {
        $meta['images'] = $get_images($lcidc_id, $html);
    }
    try {
        [$docs, $info] = GazetteSpeechParser::build(!empty($target['reflow']) ? GazetteSpeechParser::reflowPdfHtml($html) : $html, $meta);
        if (!empty($target['reflow']) and empty($info['kinds']['發言'])) {
            // 附件裡也有議案列表之類不是紀錄的 PDF，沒有任何發言就不當文件
            throw new Exception('沒有發言，不是會議紀錄');
        }
    } catch (Throwable $e) {
        error_log("{$lcidc_id}: 解析失敗 " . $e->getMessage());
        $errors ++;
        if (!$dry) {
            file_put_contents($state_file, json_encode(['md5' => $md5, 'version' => GazetteSpeechParser::VERSION, 'meets' => $meet_ids, 'error' => $e->getMessage(), 'imported_at' => $now]));
        }
        continue;
    }
    $catalog_date = $record->meetingDate[0] ?? null;
    if ($info['date'] and $catalog_date and abs(strtotime($info['date']) - strtotime($catalog_date)) > 15 * 86400) {
        // 時間行日期優先（公報目錄常把星期五的國是論壇、議事錄標成下週二）；但差太多（實測有公報把年份印錯一年的）就信目錄
        error_log("{$lcidc_id}: 時間行日期 {$info['date']} 與公報目錄 {$catalog_date} 差超過 15 天，用目錄日期");
        $info['date'] = null;
    }
    if (!$info['date']) {
        // 公報文件沒有時間行時用公報發言紀錄的日期
        $info['date'] = $record->meetingDate[0] ?? ($meet->dates[0] ?? null);
        foreach ($docs as &$d) $d['date'] = $info['date'];
        unset($d);
    }
    // 每則的公報印刷頁碼、章節 PDF 頁次（需要整冊 gazette-txt；黨團協商、PDF 轉的文件沒有）
    $pstat = (empty($target['reflow']) and $meta['gazette_id']) ? GazettePageLocator::locate($docs, $meta['gazette_id'], $meta['page_start']) : null;
    $tstat = GazetteSpeechTime::apply($docs, $align, $fulls);
    foreach ($docs as &$d) $d['vote_id'] = null;
    unset($d);
    [$vl, $vn] = $link_votes($docs, $lcidc_id, $meta['term'], $info['date']);
    [$bh, $bt] = $link_bills($docs, $meet_ids);
    $bill_total['hit'] += $bh;
    $bill_total['items'] += $bt;
    $vote_total['linked'] += $vl;
    $vote_total['votes'] += $vn;
    if ($pstat) {
        $page_total['hit'] += $pstat['hit'];
        $page_total['fill'] += $pstat['fill'];
        $page_total['none'] += count($docs) - $pstat['hit'] - $pstat['fill'];
    } else {
        $page_total['notxt'] += count($docs);
    }
    foreach ($info['kinds'] as $k => $v) $kinds_total[$k] = ($kinds_total[$k] ?? 0) + $v;
    foreach ($info['org'] as $k => $v) $org_total[$k] = ($org_total[$k] ?? 0) + $v;
    foreach ($info['img'] as $k => $v) $img_total[$k] += $v;
    $headers[$lcidc_id] = ['header' => $info['header'], 'date' => $info['date']];
    if (!empty($info['header']['與會人員'])) GazetteSpeechParser::indexPersons($info['header']['與會人員'], $info['date']);
    foreach ($meet_ids as $mid) $touched_meets[$mid] = true;
    foreach ($info['time'] as $k => $v) $time_total[$k] = ($time_total[$k] ?? 0) + $v;

    if ($dry) {
        printf("%s %s %s %s: %d blocks, %d turns (%d with clip), kinds=%s, time=%s, clips=%d fulls=%d, pages=%s, org=%s\n", $lcidc_id, implode(',', $meet_ids), $info['date'], $info['chair'],
            $info['blocks'], $info['turns'], $info['turns_with_clip'], json_encode($info['kinds'], JSON_UNESCAPED_UNICODE), json_encode($info['time']) . ($align ? ' ai=' . json_encode($tstat) : ''), count($clips), count($fulls), json_encode($pstat), json_encode($info['org']));
        if (getenv('show_header')) {
            echo '  ' . json_encode($info['header'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            foreach ($docs as $d) {
                if ($d['speaker_org'] or in_array($d['speaker_role'], ['官員', '其他'])) $orgs["{$d['speaker_raw']}\t{$d['speaker_org']}"] = true;
            }
            echo '  ' . implode("\n  ", array_keys($orgs ?? [])) . "\n";
            $orgs = [];
        }
        if (getenv('dump_json')) {
            // 測試用：把這份文件解析出的發言整批輸出成 JSON lines（寫到 dump_json 指定的檔案）
            foreach ($docs as $d) file_put_contents(getenv('dump_json'), json_encode($d, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        }
        if (getenv('show_pages')) {
            foreach ($docs as $d) {
                printf("  %s p%s-%s %s#%s %s %s %s\n", $d['id'] ?? $d['seq'], $d['page_start'] ?? '-', $d['page_end'] ?? '-', $d['pdf_file'] ?? '-', $d['pdf_page'] ?? '-',
                    $d['time_start'] ? substr($d['time_start'], 5, 14) : '--', $d['time_source'] ?? '-', mb_substr(preg_replace('#\s+#u', ' ', ($d['speaker_raw'] ? $d['speaker_raw'] . '：' : '') . $d['text']), 0, intval(getenv('show_len')) ?: 40));
            }
        }
    } else {
        Elastic::dbQuery('/{prefix}speech/_delete_by_query?conflicts=proceed&refresh=true', 'POST', json_encode(['query' => ['term' => ['lcidc_id' => $lcidc_id]]]));
        Elastic::$_bulk_errors = 0;
        foreach ($docs as $i => $doc) {
            $doc['imported_at'] = $now;
            try {
                Elastic::dbBulkInsert('speech', $doc['id'], $doc);   // 超過 1MB 會自動送出，失敗時資料還留在 pool
            } catch (Exception $e) {
                $bulk_commit('speech', $e);
            }
            if (($i + 1) % $bulk_max === 0) $bulk_commit('speech');
        }
        $bulk_commit('speech');
        if (Elastic::$_bulk_errors) {
            // 寫入失敗（例如欄位值超出 mapping 範圍）：不留狀態檔，下次執行會重做
            error_log("{$lcidc_id}: 寫入 ES 失敗 " . Elastic::$_bulk_errors . " 筆");
            $errors ++;
            if (file_exists($state_file)) unlink($state_file);
            continue;
        }
        file_put_contents($state_file, json_encode(['md5' => $md5, 'version' => GazetteSpeechParser::VERSION, 'meets' => $meet_ids, 'align' => $align_fp, 'pages' => $page_fp, 'blocks' => count($docs), 'imported_at' => $now,
            'date' => $info['date'], 'header' => $info['header']], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    $docs_total += count($docs);
    $done ++;
    if ($pause_every and $done % $pause_every == 0) {
        error_log(sprintf('%s 已處理 %d 份，停 %d 秒', date('H:i:s'), $done, $pause_sec));
        sleep($pause_sec);
        while (in_array(intval(date('G')), $quiet_hours) and intval(date('i')) < 30) {
            sleep(60);
        }
    }
}
// 會議紀錄開頭的結構化資訊寫回 meet（gazette_header；v2 叫 公報會議資訊）：同場每份有標題區塊的文件一筆，依文件編號排
if (!$dry) {
    foreach (array_keys($touched_meets) as $mid) {
        $list = [];
        $ids = $meet_docs[$mid] ?? [];
        sort($ids);
        foreach ($ids as $lcidc_id) {
            $h = $get_header($lcidc_id);
            if (!$h or empty($h['header'])) continue;
            $list[] = array_merge(['文件編號' => $lcidc_id, '日期' => $h['date']], $h['header']);
        }
        Elastic::dbBulkInsert('meet', $mid, ['gazette_header' => $list]);
    }
}
if (!$dry) {
    Elastic::dbBulkCommit();
    if ($done) {
        Importer::addImportLog([
            'event' => 'speech-import',
            'group' => 'gazette',
            'message' => sprintf("公報發言索引：更新 %d 份文件、%d 筆發言（略過 %d、失敗 %d）", $done, $docs_total, $skipped, $errors),
        ]);
    }
}
error_log(sprintf("處理 %d 份、%d 筆；略過 %d；失敗 %d；kinds=%s；time=%s；頁次=%s；機關=%s；圖片=%s；表決=%s；議程項目=%s", $done, $docs_total, $skipped, $errors,
    json_encode($kinds_total, JSON_UNESCAPED_UNICODE), json_encode($time_total), json_encode($page_total), json_encode($org_total), json_encode($img_total), json_encode($vote_total), json_encode($bill_total)));
