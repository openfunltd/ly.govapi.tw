<?php
// 從公報還原的會議（imports/gazette/restore-meet-from-gazette.py 的輸出）寫成 meet-data／meet-sub-data，
// 之後由 link-meet.php 合併、寫進 ES（fb5481e：不在開放資料清單、但 meet-data 和 meet-sub-data 都有檔的會議也會處理）。
// 第 7 屆以前沒有開放資料的會議資料（getds 42）和議事網開會資料，會議只能從公報 PDF 的內文標題還原：
//   - meet-data/{代碼}.json：meet_id、term、meet_type、committees、sessionPeriod、sessionTimes、title；
//     meet_data 用內文標題後面的「時間」「地點」（資料來源：議事錄、公報紀錄；只有日期的：公報、公報目次）
//   - meet-sub-data/{代碼}.json：議事錄（GazetteParser::parseAgendaWholeMeetingNote 解析公報內文）
// 已經有 meet-data 的會議不動（不覆蓋開放資料來的會議）。
// 用法：php import-meet-from-gazette.php term=7 [src=gazette-meet 目錄] [out=輸出目錄（底下 meet-data、meet-sub-data，dry run 用）]
include(__DIR__ . '/../../init.inc.php');

$args = [];
foreach (array_slice($argv, 1) as $a) {
    [$k, $v] = explode('=', $a, 2) + [1 => null];
    $args[$k] = $v;
}
$term = intval($args['term'] ?? 0) or die("用法：php import-meet-from-gazette.php term=7 [src=...] [out=...]\n");
$src = $args['src'] ?? __DIR__ . '/../gazette/gazette-meet';
$out = $args['out'] ?? __DIR__;
$txt_dir = __DIR__ . '/../gazette/gazette-txt';
@mkdir("{$out}/meet-data", 0775, true);
@mkdir("{$out}/meet-sub-data", 0775, true);

// 會議種類 → meet_type（跟第 8 屆以後一樣：臨時會的院會也是「院會」）
const MEET_TYPE = [
    '院會' => '院會', '臨時會院會' => '院會', '委員會' => '委員會', '聯席會議' => '聯席會議', '全院委員會' => '全院委員會',
    '公聽會' => '公聽會', '黨團協商' => '黨團協商', '其他會議' => '其他會議', '委員會預算審查' => '委員會',
];

// 標題「立法院第7屆第6會期…第22次全體委員會議議事錄」→ 會議名稱「第7屆第6會期…第22次全體委員會議」
function meet_title($t)
{
    $t = preg_replace('/^立法院/u', '', $t);
    return preg_replace('/(（秘密會議）)?(會議議事錄|議事錄|議事紀錄|會議紀錄|紀錄)$/u', '', $t)
        . (preg_match('/(會議議事錄|會議紀錄)$/u', $t) ? '會議' : '');
}

// 「12月15（星期一）」：「日」在早年公報 PDF 偶爾抽不出來，看到後面接星期就補回；
// 多天的時間換行處被接成一行（「…5時58分7月2日（星期三）…」）或用「、」隔開，在下一天的日期前換行，parseProceedingTime 才分得出來
function fix_date($s)
{
    $s = preg_replace('/(\d+\s*月\s*\d+)(?=\s*[（(]\s*星期)/u', '$1日', $s);
    $s = preg_replace('/、(?=(中華民國)?(\d+年)?\d+月\d+日)/u', "\n", $s);   // 「…12時33分、11月19日（星期三）…」
    return preg_replace('/(?<=[分時）)])(?=(中華民國)?(\d+年)?\d+月\d+日)/u', "\n", $s);
}

// 公報內文某頁起的議事錄文字：從標題那行到下一個會議標題（或 8 頁）為止
function body_text($gid, $page, $title, $max_pages)
{
    global $txt_dir;
    static $cache = [];
    if (!isset($cache[$gid])) {
        $cache = [$gid => explode("\f", file_get_contents("{$txt_dir}/{$gid}.txt"))];
    }
    $lines = explode("\n", implode("\f", array_slice($cache[$gid], $page - 1, $max_pages)));
    $norm = fn($s) => preg_replace('/\s+/u', '', $s);
    $want = $norm($title);
    $start = null;
    $buf = [];
    foreach ($lines as $i => $line) {
        $n = $norm($line);
        if (is_null($start)) {
            // 標題可能斷成兩行
            if ($n !== '' and ($n === $want or (strpos($want, $n) === 0 and $n . $norm($lines[$i + 1] ?? '') === $want))) {
                $start = $i;
                $buf[] = $title . "\n";
                if ($n !== $want) {
                    $lines[$i + 1] = '';
                }
            }
            continue;
        }
        if (preg_match('/^立法院第\d+屆第\d+會?期.*(紀錄|議事錄)$/u', $n)) {
            break;
        }
        $buf[] = str_replace("\f", "\n", $line) . "\n";
    }
    if (is_null($start)) {
        return null;
    }
    return implode('', $buf);
}

// 議事錄：標題後 8 頁內
function proceeding_text($gid, $page, $title)
{
    $text = body_text($gid, $page, $title, 8);
    if (is_null($text)) {
        return null;
    }
    // 傅崐萁的「崐」在早年公報 PDF 是造字（U+E8E4）
    // 「萁」常常抽成「傅」或抽不出來；「崐萁」兩個字都抽不出來時只剩名單裡單獨一個「傅」（前後是空白）
    // 名字被欄寬切開（「傅」在行尾、「崐萁」在下一行開頭）也接回來
    $text = preg_replace('/傅(\s*)\x{e8e4}[萁傅]?/u', '傅崐萁$1', $text);
    $text = preg_replace('/(?<=^|\s|：)傅(?=\s)/mu', '傅崐萁', $text);
    $text = fix_date($text);
    $file = tempnam(sys_get_temp_dir(), 'gzmeet');
    file_put_contents($file, $text);
    return $file;
}

// 議事錄開頭（出席委員之前）的每一個「時間：」欄：多天的會議一天一個「時間：」（中間可能夾「地點：」），
// 彙整和解析器都只抓第一個（「時間：100年5月25日…」「地點：…」「時間：100年5月26日…」）
function proceeding_all_times($gid, $page, $title)
{
    $text = body_text($gid, $page, $title, 8);
    if (is_null($text)) {
        return '';
    }
    $text = mb_convert_kana($text, 'n', 'UTF-8');
    $head = preg_split('/\n\s*出\s*席\s*委\s*員/u', $text, 2)[0];
    preg_match_all('/時\s*間\s*[：:]?\s*(.+?)(?=\n\s*(?:地\s*點|時\s*間|主\s*席|列\s*席)|$)/su', $head, $mm);
    // 每個時間欄可能斷成幾行（「下午2時51分至5時39分」在下一行），行內空白去掉（「100 年 5 月 25 日」）
    return implode("\n", array_map(fn($t) => preg_replace('/[ \t\x{3000}]+/u', '', trim($t)), $mm[1]));
}

// 紀錄內文裡後面幾天的開會日期：多天一次會的會議，紀錄開頭的「時間」只寫第一天，
// 後面的日子寫在內文「繼續開會」後面（「繼續開會（中華民國100年4月21日上午9時1分）」「繼續開會 100年4月21日（星期四）上午9時6分」）。
// 回傳 parseProceedingTime 看得懂的時間字串，一天一行；年份省略的用前一個日期的
function record_continue_times($gid, $page, $title, $first_year)
{
    $text = body_text($gid, $page, $title, 300);
    if (is_null($text)) {
        return '';
    }
    $text = preg_replace('/\s+/u', '', mb_convert_kana($text, 'n', 'UTF-8'));
    preg_match_all('/繼續開會[（(]?((?:中華民國)?(?:\d+年)?\d+月\d+日(?:[（(]星期.[）)])?(?:[上下]午|晚上)?(?:\d+時(?:\d+分)?)?)/u', $text, $mm);
    $out = [];
    $year = $first_year;
    foreach ($mm[1] as $t) {
        if (preg_match('/(\d+)年/u', $t, $y)) {
            $year = $y[1];
        } elseif ($year) {
            $t = "{$year}年" . preg_replace('/^中華民國/u', '', $t);
        }
        $out[] = $t;
    }
    return implode("\n", array_unique($out));
}

// 內文出現位置，依「公報編號:PDF 頁:body」（彙整的「來源」）找
$occ_at = [];
foreach (file("{$src}/term{$term}-occ.jsonl") as $l) {
    $r = json_decode($l);
    if ($r->位置 == 'body') {
        $occ_at["{$r->gid}:{$r->page}:body"][] = $r;
    }
}

$stat = ['會議' => 0, '已有 meet-data 跳過' => 0, '議事錄' => 0, '議事錄解析失敗' => 0, '沒有日期' => 0];
foreach (file("{$src}/term{$term}-meets.jsonl") as $l) {
    $m = json_decode($l);
    $id = $m->會議代碼;
    $stat['會議']++;
    if (file_exists(__DIR__ . "/meet-data/{$id}.json")) {
        $stat['已有 meet-data 跳過']++;
        continue;
    }
    $titles = $m->標題;
    $meet = (object)[
        'meet_id' => $id,
        'term' => $term,
        'meet_type' => MEET_TYPE[$m->種類],
        'committees' => $m->委員會代號 ?? null,
        'sessionPeriod' => $m->會期 ?? null,
        'sessionTimes' => $m->會次 ?? null,
        'title' => meet_title($titles[0]),
    ];
    if ($m->種類 == '黨團協商') {
        $meet->committees = [];
        $meet->title = $titles[0];
    }
    if (in_array($m->種類, ['院會', '臨時會院會', '委員會', '聯席會議', '全院委員會'])) {
        $meet->committees = in_array($m->種類, ['委員會', '聯席會議']) ? $m->委員會代號 : null;
    }

    // 議事錄（院會、委員會、聯席會議；parseAgendaWholeMeetingNote 只支援這三種）
    $sub = new StdClass;
    // 這場會議的內文出現位置：有會議代碼的比代碼，另外產生的（公聽會等）比標題
    $occs = [];
    foreach ($m->來源 as $at) {
        foreach ($occ_at[$at] ?? [] as $r) {
            if (($m->另外產生 ?? false) ? in_array($r->title, $titles) : $r->會議代碼 == $id) {
                $occs[] = $r;
            }
        }
    }
    if (in_array($meet->meet_type, ['院會', '委員會', '聯席會議']) and !($m->另外產生 ?? false)) {
        foreach ($occs as $r) {
            if ($r->kind != '議事錄') {
                continue;
            }
            $file = proceeding_text($r->gid, $r->page, $r->title);
            if (!$file) {
                continue;
            }
            try {
                ob_start();   // 解析器會印除錯訊息
                try {
                    $info = GazetteParser::parseAgendaWholeMeetingNote($file, $id, (object)[
                        'id' => $id, 'type' => $meet->meet_type, 'term' => $term, 'title' => $r->title, 'committees' => $m->委員會代號,
                    ]);
                } finally {
                    ob_end_clean();
                }
                $info->comYear = intval(substr($r->gid, 0, 3));
                $info->comVolume = intval(substr($r->gid, 3, 2));
                $info->comBookId = intval(substr($r->gid, 5, 2));
                $info->gazette_id = $r->gid;
                $info->page = $r->page;   // PDF 頁
                $sub->{'議事錄'} = $info;
            } catch (Exception $e) {
                error_log("{$id} {$r->gid}:{$r->page} 議事錄解析失敗：{$e->getMessage()}");
            } finally {
                unlink($file);
            }
            break;
        }
        if (isset($sub->{'議事錄'})) {
            $stat['議事錄']++;
        } elseif (array_filter($occs, fn($r) => $r->kind == '議事錄')) {
            $stat['議事錄解析失敗']++;
        }
    }

    // meet_data：內文標題後面的「時間」「地點」，議事錄優先、再用紀錄補沒有的日子（多天的會議紀錄常分在幾冊，
    // 每冊只有當天）；都沒有時刻的日子（黨團協商只有公報目次的日期、有些議事錄只寫日期）只放日期。
    // 一律在這裡算好，不讓 buildMeet 從議事錄補（議事錄解析失敗、或時間欄只抓到一天的會議也要有完整的日期）
    $rows = [];
    $kind_order = ['議事錄' => 0, '紀錄' => 1];
    usort($occs, fn($a, $b) => $kind_order[$a->kind] <=> $kind_order[$b->kind]);
    $expect_years = LYLib::sessionYears($term, $m->會期 ?? null);
    // 彙整日期前後 31 天內的才收（原文日期印錯、跳太遠的不要）；彙整日期以外的日子：議事錄時間欄後面幾天、紀錄內文的「繼續開會」
    $near = function ($date) use ($m) {
        foreach ($m->日期 ?? [] as $d) {
            if (abs(strtotime($date) - strtotime($d)) <= 31 * 86400) {
                return true;
            }
        }
        return false;
    };
    $score = fn($row) => ($row->startTime ? 1 : 0) + ($row->endTime ? 1 : 0) + ($row->meetingRoom ? 1 : 0);
    foreach ($occs as $r) {
        // 同一處內文可能有兩份時間欄：彙整時抓的（只到第一個換行）、議事錄解析器抓的（多天完整，但有時在欄寬處被切斷），兩份都解析
        $time_strs = [$r->時間 ?? ''];
        if ($r->kind == '議事錄' and isset($sub->{'議事錄'}->時間) and ($sub->{'議事錄'}->gazette_id ?? null) == $r->gid
            and ($sub->{'議事錄'}->page ?? null) == $r->page) {
            $time_strs[] = $sub->{'議事錄'}->時間;
        }
        if ($r->kind == '議事錄') {
            $time_strs[] = proceeding_all_times($r->gid, $r->page, $r->title);
        }
        if ($r->kind == '紀錄' and preg_match('/(\d+)\s*年/u', mb_convert_kana($r->時間 ?? '', 'n', 'UTF-8'), $fy)) {
            $time_strs[] = record_continue_times($r->gid, $r->page, $r->title, $fy[1]);
        }
        $cand = [];
        foreach (array_filter($time_strs) as $i => $times) {
            foreach (LYLib::meetDataFromProceeding((object)['時間' => fix_date($times), '地點' => $r->地點 ?? null], $meet->title, $expect_years) as $row) {
                // 紀錄開頭的時間欄只收彙整日期（彙整時同代碼的紀錄以議事錄為準，例如交通委員會第 1 次全體委員「秘密會議」紀錄另有日期）；
                // 彙整日期以外的日子只從議事錄時間欄、紀錄內文的「繼續開會」來，而且要在彙整日期前後 31 天內
                if (($r->kind == '紀錄' && $i == 0) ? !in_array($row->date, $m->日期 ?? []) : !$near($row->date)) {
                    continue;
                }
                if (!isset($cand[$row->date]) or $score($row) > $score($cand[$row->date])) {
                    $cand[$row->date] = $row;
                }
            }
        }
        foreach ($cand as $date => $row) {
            if (isset($rows[$date])) {
                continue;
            }
            $row->{'資料來源'} = $r->kind == '議事錄' ? '議事錄' : '公報紀錄';
            $rows[$date] = $row;
        }
    }
    foreach ($m->日期 ?? [] as $d) {
        if (!isset($rows[$d])) {
            $rows[$d] = (object)['meetingName' => $meet->title, 'date' => $d, 'startTime' => null, 'endTime' => null,
                'meetingRoom' => null, '資料來源' => $m->種類 == '黨團協商' ? '公報目次' : '公報'];
        }
    }
    ksort($rows);
    $meet->meet_data = array_values($rows);
    $src = array_unique(array_map(fn($row) => $row->{'資料來源'}, $meet->meet_data));
    foreach ($src as $k) {
        $stat["meet_data 有 {$k}"] = ($stat["meet_data 有 {$k}"] ?? 0) + 1;
    }
    if (!$rows) {
        $stat['沒有日期']++;
    }
    file_put_contents("{$out}/meet-data/{$id}.json", json_encode($meet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    file_put_contents("{$out}/meet-sub-data/{$id}.json", json_encode($sub, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
print_r($stat);
