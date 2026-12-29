<?php
// 早年 Clip（編號 1～78339，2005～2014 年；backfill-clip-html.py 2026-12 補抓的網頁）匯入 ivod-data 與 ES。
// 早年會議名稱沒有固定寫法（只寫「第30次全體委員會議…」、院會名稱後面直接接議程、只寫事由…），
// 這些個案的處理放在這裡，不放進 IVodParser（Ronny 2026-12-27：IVodParser 只處理現在有命名規範的影片，免得影響新的 IVOD）。
// 網頁解析沿用 IVodParser::parseHTML（欄位格式早年跟現在一樣），只有找會議不同：
//   1. 依序試幾個名稱，交給 LYLib::meetNameToId 轉成會議代碼
//      a. 會議名稱第一個「或（之前的部分（跟 IVodParser 一樣）
//      b. 院會：名稱開頭的「第N屆第N會期（第N次臨時會）第N次（全院委員會）會議」，後面接的議程不要；
//         委員會同理，取到「X委員會第N次全體委員會議／聯席會議」為止
//      c. 單一委員會的全體委員會議（名稱沒有「聯席」）：用網頁上的「主辦單位」和「第N屆 第N會期」組成
//         「第N屆第N會期X委員會第N次全體委員會議」（名稱沒寫委員會、沒寫屆別、寫「本會」、第 6 屆舊委員會名稱都適用）
//   2. ES 有這場會議時，影片日期要落在會議第一天到最後一天之間才採用（會議沒有日期資料時，
//      名稱本身寫明屆、會期、會次的才採用，用主辦單位補的不採用）。
//      ES 還沒有這場會議時（第 7 屆以前），會議代碼是照規則從名稱算的，代碼的屆、會期跟網頁上的「第N屆 第N會期」一樣就先填
//      （Ronny 2026-12-27：之後從公報補上會議就連得起來）。都對不到就不填 meet（其他欄位照常匯入），
//      之後可以用 --relink 重跑，只更新 meet
// 早年 Clip 沒有 AI 逐字稿、公報對齊，不處理 transcript／gazette。已經有 ivod-data 的跳過（--relink 除外）。
// 寫入時（infra 2026-12-27）：
//   - 每寫 1,000 個檔看一次 sdc 忙碌度（/proc/diskstats 取 5 秒），超過 90% 就停 5 分鐘再看；
//     降速旗標（/srv/config/slowdown）亮著或 load1 > 25 也停，降到 20 以下再繼續
//   - 01:10～04:30（sdc 夜間批次）和 05:30～06:15（sdc 備份）不寫，等到時段結束
//   - ES 寫到 alias ivod（{prefix}ivod，目前指向 ivod_v2），不寫 index 名稱；遇到 429 等待時間加倍重試（5 秒起、最多 10 分鐘），
//     不讓整批失敗；其他錯誤記失敗數
// 用法：php import-old-clip.php [--dry] [--relink] [--from 78339] [--to 1]
//   --show：每支印出會議名稱和對到的會議代碼（檢查用）
//   --dry：只統計、印出對不到會議的會議名稱前 30 種，不寫檔、不寫 ES
include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/IVodParser.php');
include(__DIR__ . '/../../imports/Importer.php');

$opt = getopt('', ['dry', 'relink', 'show', 'from:', 'to:']);
$dry = isset($opt['dry']);
$relink = isset($opt['relink']);
$from = intval($opt['from'] ?? 78339);
$to = intval($opt['to'] ?? 1);

// 第 5～7 屆委員會舊名稱 → 同系統的現行名稱（委員會代碼沿用現行的；立法院 IVOD 網頁的「主辦單位」也是這樣換的）
const OLD_COMMITTEE = [
    '內政及民族' => '內政',
    '經濟及能源' => '經濟',
    '衛生環境及社會福利' => '社會福利及衛生環境',
    '衛生環境及勞工' => '社會福利及衛生環境',
];

$meet_cache = [];
function meet_dates($id)
{
    global $meet_cache;
    if (!array_key_exists($id, $meet_cache)) {
        $o = Elastic::dbQuery('/{prefix}meet/_doc/' . urlencode($id));
        $meet_cache[$id] = ($o->found ?? false) ? ($o->_source->dates ?? []) : null;
    }
    return $meet_cache[$id];
}

function candidate_names($html, $name)
{
    $name = preg_replace('#\s+#u', '', $name);
    $out = [];
    if (preg_match('#^[^「（]*#u', $name, $m) and $m[0] !== '') {
        $n = $m[0];
        if (strpos($n, '法院') === 0) $n = '立' . $n;
        $out[] = str_replace('(變更議程)', '', $n);
    }
    if (preg_match('#^(立法院)?第\d+屆第\d+會期(第\d+次臨時會)?第\d+次(全院委員會)?會議#u', $name, $m)) {
        $out[] = $m[0];
    }
    if (preg_match('#^(立法院)?第\d+屆第\d+會期[^第]*?委員會第\d+次(全體委員|聯席)會議#u', $name, $m)) {
        $out[] = $m[0];
    }
    // 單一委員會的全體委員會議（名稱沒有「聯席」）：名稱寫法很多，組成「第N屆第N會期X委員會第N次全體委員會議」：
    //   委員會：名稱有寫就用名稱的（第 6 屆舊名稱換成同系統的現行名稱，見 OLD_COMMITTEE）；名稱沒寫或寫「本會」才用網頁的「主辦單位」
    //   （主辦單位是立法院換過的名稱，第 6 屆不一致：國防委員會有的寫「國防」有的寫「外交及國防」，所以名稱有寫時不用它）
    //   屆、會期：名稱有寫就用名稱的，沒寫用網頁的「第N屆 第N會期」
    if (strpos($name, '聯席') === false and preg_match('#第(\d+)次全體委員會議?#u', $name, $m, PREG_OFFSET_CAPTURE)
        and preg_match('#<h3>主辦單位 ：([^<]*)</h3>\s*<p>第(\d+)屆 第(\d+)會期</p>#u', $html, $h)) {
        $times = $m[1][0];
        $before = substr($name, 0, $m[0][1]);
        $term = $h[2];
        $sess = $h[3];
        if (preg_match('#第(\d+)屆第(\d+)會期#u', $before, $ts)) {
            [, $term, $sess] = $ts;
        }
        $comt = null;
        if (preg_match('#([^第屆期院本，、：:）)]+)委員會$#u', $before, $c)) {
            $comt = strtr($c[1], OLD_COMMITTEE) . '委員會';
        } elseif (preg_match('#委員會$#u', trim($h[1])) and trim($h[1]) !== '全院委員會') {
            $comt = trim($h[1]);
        }
        if ($comt) {
            $out[] = sprintf('第%d屆第%d會期%s第%d次全體委員會議', $term, $sess, $comt, $times);
        }
    }
    // 聯席會議等名稱裡的第 6 屆舊委員會名稱也換成現行名稱，委員會代碼才查得到
    return array_unique(array_map(fn($n) => strtr($n, OLD_COMMITTEE), $out));
}

// 第 7 屆委員會審查總預算案的會議（公報標題「X委員會審查98年度中央政府總預算案第1次會議」）另外編次，
// 會議代碼是「委員會預算審查-{第一天}-{委員會代號}」，不能從名稱算（IVOD 名稱又常寫成「…第9次全體委員會議」，
// 照一般規則會算成不存在的「委員會-7-2-35-9」）。改用委員會＋影片日期在 ES 的預算審查會議裡找
function budget_meets()
{
    static $list = null;
    if (is_null($list)) {
        $list = [];
        $o = Elastic::dbQuery('/{prefix}meet/_search', 'GET', json_encode([
            'size' => 1000, 'query' => ['prefix' => ['meet_id.keyword' => '委員會預算審查-']],
            '_source' => ['meet_id', 'term', 'sessionPeriod', 'committees', 'name'],
        ]));
        foreach ($o->hits->hits ?? [] as $h) {
            $list[] = $h->_source;
        }
    }
    return $list;
}

function find_budget_meet($html, $ivod)
{
    $name = preg_replace('#\s+#u', '', $ivod->{'會議名稱'});
    // 名稱前段（「（事由：」之前）寫「審查N年度中央政府總預算」的才算；前段只寫委員會、沒寫會次的，事由裡寫了也算
    // （「外交及國防委員會（事由：…外交及國防委員會審查101年度中央政府總預算案…）」）。
    // 前段是一般的「第N次全體委員會議」、只是事由在審預算的，照一般規則
    $head = preg_split('#[（(]事由#u', $name, 2)[0];
    $budget = '#審查(中華民國)?\d+年度中央政府總預算#u';
    if (strpos($name, '聯席') !== false
        or !(preg_match($budget, $head) or (!preg_match('#第\d+次#u', $head) and preg_match($budget, $name)))) {
        return null;
    }
    $comt = null;
    if (preg_match('#([^第屆期院本，、：:）)]+)委員會審查#u', $name, $c)) {
        $comt = strtr($c[1], OLD_COMMITTEE);
    } elseif (preg_match('#<h3>主辦單位 ：([^<]*)委員會</h3>#u', $html, $h) and trim($h[1]) !== '全院') {
        $comt = trim($h[1]);
    }
    try {
        $code = $comt ? LYLib::getCommitteeId($comt) : null;
    } catch (Exception $e) {
        return null;
    }
    if (!$code) return null;
    foreach (budget_meets() as $m) {
        if (!in_array($code, (array)$m->committees)) continue;
        $dates = meet_dates($m->meet_id);
        if ($dates and $ivod->date >= min($dates) and $ivod->date <= max($dates)) {
            return (object)['tmpMeeting' => null, 'title' => $m->name ?? null, 'term' => $m->term, 'type' => '委員會',
                'sessionPeriod' => $m->sessionPeriod ?? null, 'sessionTimes' => null, 'committees' => (array)$m->committees, 'id' => $m->meet_id];
        }
    }
    return null;
}

function find_meet($html, $ivod)
{
    if ($meet = find_budget_meet($html, $ivod)) {
        return $meet;
    }
    $names = candidate_names($html, $ivod->{'會議名稱'});
    foreach ($names as $n) {
        $filled = ($n === end($names) and strpos($n, '全體委員會議') !== false and strpos($ivod->{'會議名稱'}, $n) === false);   // 用主辦單位組的
        try {
            $meet = LYLib::meetNameToId($n);
        } catch (Exception $e) {
            continue;
        }
        if (empty($meet->id)) continue;
        $dates = meet_dates($meet->id);
        if ($dates === null) {
            // ES 還沒有這場會議（第 7 屆以前）：會議代碼是照規則從名稱算出來的，先填代碼，之後從公報補上會議就連得起來。
            // 沒有會議日期可以對，改用網頁上的「第N屆 第N會期」對代碼的屆、會期，對得上才採用
            if (preg_match('#<p>第(\d+)屆 第(\d+)會期</p>#u', $html, $h)
                and intval($h[1]) === intval($meet->term ?? 0) and intval($h[2]) === intval($meet->sessionPeriod ?? 0)) {
                $meet->_no_entry = true;
                return $meet;
            }
            continue;
        }
        if (!$dates) {
            if (!$filled) return $meet;             // 會議沒有日期資料：名稱本身寫明屆、會期、會次就採用
            continue;
        }
        // 多天的會議 ES 有時只記了其中幾天（例：委員會-8-4-19-7 開 10/28、30、31，dates 只有 28、31），落在第一天到最後一天之間就算
        if ($ivod->date >= min($dates) and $ivod->date <= max($dates)) {
            return $meet;
        }
    }
    return null;
}

$pauses = ['sdc' => 0, 'load' => 0, 'window' => 0, 'es429' => 0];

// sdc 忙碌度：5 秒內 io_ticks（/proc/diskstats 第 13 欄，毫秒）增加多少
function sdc_util()
{
    $ticks = function () {
        foreach (file('/proc/diskstats') as $l) {
            $f = preg_split('#\s+#', trim($l));
            if ($f[2] === 'sdc') return intval($f[12]);
        }
        return null;
    };
    $a = $ticks();
    sleep(5);
    $b = $ticks();
    return ($a === null or $b === null) ? 0 : ($b - $a) / 5000;
}

function in_quiet_window()
{
    $hm = date('H:i');
    return ($hm >= '01:10' and $hm < '04:30') or ($hm >= '05:30' and $hm < '06:15');
}

function wait_ok()
{
    global $pauses;
    while (in_quiet_window()) {
        $pauses['window']++;
        error_log(date('H:i:s') . ' 01:10～04:30／05:30～06:15 不寫，等時段結束');
        while (in_quiet_window()) sleep(60);
    }
    $th = 25;
    while (file_exists('/srv/config/slowdown') or sys_getloadavg()[0] > $th) {
        if ($th == 25) {
            $pauses['load']++;
            error_log(date('H:i:s') . ' 降速旗標或 load1 > 25，暫停');
        }
        $th = 20;
        sleep(30);
    }
    while (($u = sdc_util()) > 0.9) {
        $pauses['sdc']++;
        error_log(date('H:i:s') . sprintf(' sdc 忙碌 %.0f%%，停 5 分鐘', $u * 100));
        sleep(300);
    }
}

// ES bulk 寫到 alias {prefix}ivod；429（整批或單筆）等待加倍重試，其他錯誤記失敗
$bulk = [];
function bulk_commit()
{
    global $bulk, $stat, $pauses;
    $wait = 5;
    while ($bulk) {
        $body = '';
        foreach ($bulk as $id => $doc) {
            $body .= json_encode(['update' => ['_id' => $id]], JSON_UNESCAPED_UNICODE) . "\n"
                . json_encode(['doc' => $doc, 'doc_as_upsert' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        try {
            $ret = Elastic::dbQuery('/{prefix}ivod/_bulk', 'PUT', $body);
        } catch (Exception $e) {
            if (strpos($e->getMessage(), '429') === false and strpos($e->getMessage(), 'rejected') === false) throw $e;
            $pauses['es429']++;
            error_log(date('H:i:s') . " ES 429，等 {$wait} 秒");
            sleep($wait);
            $wait = min($wait * 2, 600);
            continue;
        }
        $retry = [];
        foreach ($ret->items as $item) {
            $r = $item->update;
            if ($r->status == 200 or $r->status == 201) {
                $stat['es_ok']++;
            } elseif ($r->status == 429) {
                $retry[$r->_id] = $bulk[$r->_id];
            } else {
                $stat['es_fail']++;
                error_log("{$r->_id}: ES 寫入失敗 " . json_encode($r->error ?? null, JSON_UNESCAPED_UNICODE));
            }
        }
        $bulk = $retry;
        if ($bulk) {
            $pauses['es429']++;
            error_log(date('H:i:s') . ' ES 429（' . count($bulk) . " 筆），等 {$wait} 秒");
            sleep($wait);
            $wait = min($wait * 2, 600);
        }
    }
}

$t0 = time();
$stat = ['es_ok' => 0, 'es_fail' => 0, 'parsed' => 0, 'meet_code_only' => 0, 'meet' => 0, 'no_meet' => 0, 'skip_exists' => 0, 'parse_error' => 0, 'written' => 0];
$no_meet_names = [];
for ($v = $from; $v >= $to; $v--) {
    $k = IVodParser::key('Clip', $v);
    $html_file = __DIR__ . "/html/{$k}.html";
    $data_file = __DIR__ . "/ivod-data/{$k}.json";
    if (!file_exists($html_file)) continue;
    if (file_exists($data_file) and !$relink) {
        $stat['skip_exists']++;
        continue;
    }
    $html = file_get_contents($html_file);
    try {
        $ivod = IVodParser::parseHTML($v, $html, 'Clip');
    } catch (Exception $e) {
        $stat['parse_error']++;
        error_log("{$k}: " . $e->getMessage());
        continue;
    }
    $stat['parsed']++;
    if ($meet = find_meet($html, $ivod)) {
        if (!empty($meet->_no_entry)) {
            unset($meet->_no_entry);
            $stat['meet_code_only']++;
        }
        $ivod->meet = $meet;
        $stat['meet']++;
        if (isset($opt['show'])) echo "{$v}\t{$ivod->date}\t{$meet->id}\t" . mb_substr(preg_replace('#\s+#u', '', $ivod->{'會議名稱'}), 0, 45) . "\n";
    } else {
        $stat['no_meet']++;
        $key = mb_substr(preg_replace('#\s+#u', '', $ivod->{'會議名稱'}), 0, 30);
        $no_meet_names[$key] = ($no_meet_names[$key] ?? 0) + 1;
    }
    $ivod->features = [];
    if ($relink and file_exists($data_file)) {
        $old = json_decode(file_get_contents($data_file));
        if (json_encode($old->meet ?? null) === json_encode($ivod->meet ?? null)) continue;
        $old->meet = $ivod->meet ?? null;
        $ivod = $old;
    }
    if ($dry) continue;
    if ($stat['written'] % 1000 == 0) {
        wait_ok();
    }
    file_put_contents($data_file, json_encode($ivod, JSON_UNESCAPED_UNICODE));
    $bulk[$ivod->key] = $ivod;
    $stat['written']++;
    if ($stat['written'] % 1000 == 0) {
        bulk_commit();
        error_log(date('H:i:s') . " 到 {$k}：" . json_encode($stat, JSON_UNESCAPED_UNICODE) . ' 暫停 ' . json_encode($pauses));
    }
}
if (!$dry) {
    bulk_commit();
    $stat['seconds'] = time() - $t0;
    $stat['pauses'] = $pauses;
    Importer::addImportLog([
        'event' => 'ivod-add',
        'group' => 'ivod',
        'message' => sprintf('早年 Clip 匯入（%d～%d）：寫入 %d 支，其中 %d 支有會議', $from, $to, $stat['written'], $stat['meet']),
        'data' => json_encode($stat, JSON_UNESCAPED_UNICODE),
    ], $commit = true);
}
echo json_encode($stat, JSON_UNESCAPED_UNICODE), "\n";
if ($dry) {
    arsort($no_meet_names);
    foreach (array_slice($no_meet_names, 0, 30, true) as $n => $c) echo "  {$c}\t{$n}\n";
}
