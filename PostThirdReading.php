<?php

/**
 * 三讀之後的流程：咨請公布 → （覆議）→ 總統公布
 *
 * 立法院只管到咨請公布，但 LYAPI／LawTrace 關心的是整個政府的進度，所以把三種來源對到議案和法律版本：
 * - 咨請公布：議事網「最新三讀通過」（imports/bill/crawl-third-reading-dispatch.php → cache/ppg-third-reading-dispatch.json）
 * - 覆議：議案類別=覆議案的議案（ES bill index）
 * - 總統公布：歐噴資料庫「總統令」（imports/law/crawl-president-orders.php → cache/president-orders.json）
 *
 * build() 算出：
 * - by_version：法律版本編號 => 歷程（進度=咨請公布／覆議／總統公布）
 * - by_bill：議案編號 => 議案流程（狀態=咨請公布／覆議／總統公布）
 * 結果由 imports/bill/map-post-third-reading.php 存到 cache/post-third-reading.json，
 * BillParser::addBillInfo 和 imports/law/import-law-content.php 都讀這份，兩邊一致。
 *
 * 讀議案用 ES 而不是 bill-data 檔：bill import 用 bill-data 的存取時間判斷要不要重做，讀檔會改到存取時間。
 */
class PostThirdReading
{
    const CACHE_FILE = __DIR__ . '/cache/post-third-reading.json';

    protected static $_cache = null;

    /**
     * 讀 build() 存下來的結果（沒有就回空的）
     */
    public static function getCache()
    {
        if (is_null(self::$_cache)) {
            self::$_cache = ['by_version' => [], 'by_bill' => []];
            if (file_exists(self::CACHE_FILE)) {
                self::$_cache = json_decode(file_get_contents(self::CACHE_FILE), true) ?: self::$_cache;
            }
        }
        return self::$_cache;
    }

    public static function getBillFlows($billNo)
    {
        return self::getCache()['by_bill'][$billNo] ?? [];
    }

    public static function getVersionHistories($version_id)
    {
        return self::getCache()['by_version'][$version_id] ?? [];
    }

    /**
     * 咨請公布清單，依發文日期排序
     */
    public static function getDispatchList()
    {
        $path = __DIR__ . '/cache/ppg-third-reading-dispatch.json';
        $list = file_exists($path) ? (json_decode(file_get_contents($path), true) ?: []) : [];
        $list = array_values(array_filter($list, fn($d) => !empty($d['發文日期'])));
        usort($list, fn($a, $b) => strcmp($a['發文日期'], $b['發文日期']) ?: strcmp($a['發文編號'], $b['發文編號']));
        return $list;
    }

    /**
     * 法律名稱與各版本日期（imports/law/law-data/laws-versions.csv）
     * @return array [law_id => 名稱], [law_id => [三讀日期 => version_id]]
     */
    public static function loadLaws()
    {
        include_once(__DIR__ . '/LawLib.php');
        $law_titles = [];
        $law_version_dates = [];
        $fp = fopen(__DIR__ . '/imports/law/law-data/laws-versions.csv', 'r');
        fgetcsv($fp);
        while ($rows = fgetcsv($fp)) {
            list($id, $title, $versions) = $rows;
            $law_titles[$id] = $title;
            try {
                $da = LawLib::getVersionIdFromString(explode(';', $versions)[0], $id);
                $law_version_dates[$id][$da['date']] = "{$id}:{$da['date']}-{$da['action']}";
            } catch (Exception $e) {
            }
        }
        fclose($fp);
        return [$law_titles, $law_version_dates];
    }

    /**
     * 從 ES 拿議案的 laws、議案流程、議案名稱、提案來源
     */
    public static function fetchBills($billNos)
    {
        $ret = [];
        foreach (array_chunk(array_values(array_unique($billNos)), 500) as $chunk) {
            $obj = Elastic::dbQuery("/{prefix}bill/_mget?_source_includes=" . urlencode('billNo,laws,議案流程,議案名稱,提案來源,first_time'), 'GET', json_encode([
                'ids' => $chunk,
            ]));
            foreach ($obj->docs ?? [] as $doc) {
                if ($doc->found ?? false) {
                    $ret[$doc->_id] = $doc->_source;
                }
            }
        }
        return $ret;
    }

    /**
     * 從標題找出提到的法律（較長的法名先比，比到就從標題拿掉，避免「中華民國刑法施行法」也算到「中華民國刑法」）
     */
    public static function lawsInTitle($title, $candidates, $law_titles)
    {
        $candidates = array_values(array_filter($candidates, fn($l) => isset($law_titles[$l])));
        usort($candidates, fn($a, $b) => mb_strlen($law_titles[$b]) <=> mb_strlen($law_titles[$a]));
        $ret = [];
        foreach ($candidates as $law_id) {
            if (mb_strpos($title, $law_titles[$law_id]) !== false) {
                $ret[] = $law_id;
                $title = str_replace($law_titles[$law_id], '', $title);
            }
        }
        return $ret;
    }

    /**
     * 預算名稱正規化，用來把預算類總統令對到咨請公布
     * 令：「…，公布中華民國115年度中央政府總預算。」 咨請：「本院通過中華民國115年度中央政府總預算案，咨請公布。」
     */
    public static function normalizeBudgetName($str)
    {
        // 兩邊寫法不一：「（106年度至107年度）」這類期間有時只有令有、「附屬單位預算及綜計表－營業及非營業部分」令寫「附屬單位預算營業及非營業部分」、
        // 「總預算案附屬單位預算」中間的「案」有時有有時沒有
        $str = preg_replace('#[\s　]#u', '', $str);
        $str = preg_replace('#[（(][^）)]*年[^）)]*[）)]#u', '', $str);
        $str = preg_replace('#[（(]([^）)]*)[）)]#u', '$1', $str);
        $str = str_replace(['中華民國', '及綜計表', '—', '─', '－', '-', '案'], '', $str);
        return $str;
    }

    /**
     * 覆議表決結果：議案流程沒寫時，從表決那次院會的議事錄找決議。
     * 議事錄寫法：「立法院職權行使法修正部分條文覆議案，贊成維持本院原決議者62人，超過…二分之一之人數，本院原決議予以維持。」
     * 或「公職人員選舉罷免法修正第七十六條…條文，贊成維持本院原決議者60人，…」；一次處理好幾案時，用法律名稱挑出這一案
     */
    public static function resultFromProceeding($meet_id, $law_title)
    {
        static $texts = [];
        if (!array_key_exists($meet_id, $texts)) {
            $texts[$meet_id] = null;
            $meet_file = __DIR__ . '/imports/meet/meet-data/' . $meet_id . '.json';
            $meet = file_exists($meet_file) ? json_decode(file_get_contents($meet_file)) : null;
            $lcidc_id = $meet->議事錄->agenda_lcidc_id ?? null;
            $html_file = $lcidc_id ? __DIR__ . "/imports/gazette/agenda-html/LCIDC01_{$lcidc_id}.doc.html" : null;
            if ($html_file and file_exists($html_file)) {
                $texts[$meet_id] = preg_replace('#\s+#u', '', strip_tags(file_get_contents($html_file)));
            }
        }
        if (!$texts[$meet_id]) {
            return null;
        }
        preg_match_all('#([^。：]{0,120})，贊成維持本院原決議者\d+人，[^。]*?(本院原決議予以維持|原決議失效)#u', $texts[$meet_id], $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            if (strpos($m[1], $law_title) !== false) {
                return $m[2] == '原決議失效' ? '原決議失效' : '維持原決議';
            }
        }
        return null;
    }

    protected static function inWindow($date, $base, $days)
    {
        return $date <= $base and $date >= date('Y-m-d', strtotime("{$base} -{$days} days"));
    }

    public static function build()
    {
        list($law_titles, $law_version_dates) = self::loadLaws();
        $all_law_ids = array_keys($law_titles);
        $title_to_id = array_flip($law_titles);
        $dispatches = self::getDispatchList();
        $dispatch_by_id = [];
        foreach ($dispatches as $d) {
            $dispatch_by_id[$d['發文編號']] = $d;
        }

        $by_version = [];
        $by_bill = [];
        $stat = [];

        // ── 1. 咨請公布 ──
        $bills = self::fetchBills(array_merge(...array_map(fn($d) => $d['關聯議案'], $dispatches)));
        $dispatch_laws = [];    // 發文編號 => [law_id]
        $dispatch_version = []; // 發文編號 => [version_id]
        $redispatch_re = '#本院於(\d+)年(\d+)月(\d+)日咨請公布.*再咨請#u';
        foreach ($dispatches as $d) {
            $flow = [
                '日期' => [$d['發文日期']],
                '狀態' => '咨請公布',
                '院會/委員會' => '議事處',
                '發文字號' => $d['發文字號'],
                '網址' => $d['網址'],
            ];
            if ($d['公布狀態']) {
                $flow['公布狀態'] = implode('、', $d['公布狀態']);
            }
            foreach ($d['關聯議案'] as $billNo) {
                $by_bill[$billNo][] = $flow;
            }
            if (preg_match($redispatch_re, $d['標題'])) {
                continue; // 再咨請公布：法律版本跟著原咨請，後面處理
            }

            $laws = [];
            $third_dates = [];
            foreach ($d['關聯議案'] as $billNo) {
                foreach ($bills[$billNo]->laws ?? [] as $law_id) {
                    $laws[$law_id] = true;
                }
                foreach ($bills[$billNo]->議案流程 ?? [] as $f) {
                    if (($f->狀態 ?? '') == '三讀') {
                        foreach ($f->日期 ?? [] as $date) {
                            $third_dates[$date] = true;
                        }
                    }
                }
            }
            $laws = self::lawsInTitle($d['標題'], array_keys($laws), $law_titles);
            if (!$laws) {
                $laws = array_slice(self::lawsInTitle($d['標題'], $all_law_ids, $law_titles), 0, 1);
            }
            if (!$laws) {
                @$stat['咨請公布']['沒有法律（預算案等）']++;
                continue;
            }
            $dispatch_laws[$d['發文編號']] = $laws;
            foreach ($laws as $law_id) {
                // 關聯議案的三讀日剛好是版本日期就用它；否則取發文日期之前 60 天內最近的版本
                $hit = null;
                foreach (array_keys($third_dates) as $date) {
                    if ($date <= $d['發文日期'] and isset($law_version_dates[$law_id][$date])) {
                        $hit = $law_version_dates[$law_id][$date];
                    }
                }
                if (!$hit) {
                    $best = null;
                    foreach ($law_version_dates[$law_id] ?? [] as $date => $version_id) {
                        if (self::inWindow($date, $d['發文日期'], 60) and (!$best or $date > $best[0])) {
                            $best = [$date, $version_id];
                        }
                    }
                    $hit = $best[1] ?? null;
                }
                if (!$hit) {
                    @$stat['咨請公布']['找不到版本']++; // 三讀了但沒公布的（例：不副署未公布），法律系統不會有版本
                    continue;
                }
                @$stat['咨請公布']['對到版本']++;
                $dispatch_version[$d['發文編號']][] = $hit;
            }
        }
        // 再咨請公布：「本院於114年11月18日咨請公布之修正財政收支劃分法部分條文，再咨請公布」
        $redispatch_orig = []; // 再咨請發文編號 => 原咨請發文編號
        foreach ($dispatches as $d) {
            if (!preg_match($redispatch_re, $d['標題'], $m)) {
                continue;
            }
            $orig_date = sprintf('%04d-%02d-%02d', $m[1] + 1911, $m[2], $m[3]);
            foreach ($dispatches as $orig) {
                if ($orig['發文日期'] != $orig_date) {
                    continue;
                }
                $laws = $dispatch_laws[$orig['發文編號']] ?? [];
                if (!$laws or !self::lawsInTitle($d['標題'], $laws, $law_titles)) {
                    continue;
                }
                $redispatch_orig[$d['發文編號']] = $orig['發文編號'];
                $dispatch_laws[$d['發文編號']] = $laws;
                $dispatch_version[$d['發文編號']] = $dispatch_version[$orig['發文編號']] ?? [];
                // 再咨請公布也記到原本三讀的議案上
                foreach ($orig['關聯議案'] as $billNo) {
                    $by_bill[$billNo][] = end($by_bill[$d['關聯議案'][0]]);
                }
                @$stat['咨請公布']['再咨請']++;
            }
        }
        foreach ($dispatches as $d) {
            foreach ($dispatch_version[$d['發文編號']] ?? [] as $version_id) {
                $h = [
                    '進度' => '咨請公布',
                    '會議日期' => $d['發文日期'],
                    '發文字號' => $d['發文字號'],
                    '網址' => $d['網址'],
                ];
                if ($d['公布狀態']) {
                    $h['公布狀態'] = implode('、', $d['公布狀態']);
                }
                if ($d['三讀通過條文']) {
                    $h['三讀通過條文'] = $d['三讀通過條文'][0];
                }
                $by_version[$version_id][] = $h;
            }
        }

        // ── 2. 覆議 ──
        // 一次覆議在議案系統裡通常有三筆覆議案：行政院函、總統核可移請覆議的函、審查報告，都沒有法律編號。
        // 用標題比對法名；提到同一部法律、30 天內的算同一次（一筆提到兩次的就合併）。
        $obj = Elastic::dbQuery("/{prefix}bill/_search", 'GET', json_encode([
            'query' => ['term' => ['議案類別.keyword' => '覆議案']],
            'size' => 1000,
            '_source' => ['billNo', '議案名稱', '議案流程', '提案來源', 'first_time'],
        ]));
        $rbills = [];
        foreach ($obj->hits->hits ?? [] as $hit) {
            $bill = $hit->_source;
            $date = ($bill->first_time ?? null) ? date('Y-m-d', strtotime($bill->first_time)) : ($bill->議案流程[0]->日期[0] ?? null);
            if ($date) {
                $rbills[] = [$date, $bill, self::lawsInTitle($bill->議案名稱, $all_law_ids, $law_titles)];
            }
        }
        usort($rbills, fn($a, $b) => strcmp($a[0], $b[0]));
        $events = [];
        foreach ($rbills as [$date, $bill, $bill_laws]) {
            $new = [$date, [$bill], $bill_laws];
            foreach ($events as $idx => $event) {
                if (array_intersect($event[2], $bill_laws) and strtotime($date) - strtotime($event[0]) <= 30 * 86400) {
                    $new = [min($new[0], $event[0]), array_merge($event[1], $new[1]), array_values(array_unique(array_merge($event[2], $new[2])))];
                    unset($events[$idx]);
                }
            }
            $events[] = $new;
        }
        foreach ($events as [$date, $ebills, $event_laws]) {
            if (!$event_laws) {
                @$stat['覆議']['沒有法律（預算案等）']++;
                continue;
            }
            $laws = array_fill_keys($event_laws, null); // law_id => 覆議範圍
            $billNos = [];
            $vote = null;
            $result = null;
            foreach ($ebills as $bill) {
                $billNos[] = $bill->billNo;
                // 「修正「○○法」部分條文，其中第八條、第十六條之一及第三十條條文，經研議…」只覆議部分條文
                preg_match_all('#「([^」]+)」([^「]*)#u', $bill->議案名稱, $matches, PREG_SET_ORDER);
                foreach ($matches as $m) {
                    if (isset($title_to_id[$m[1]]) and preg_match('#^[^「]*?其中(第.+?)(條文)?，#u', $m[2], $mm)) {
                        $laws[$title_to_id[$m[1]]] = $mm[1];
                    }
                }
                foreach ($bill->議案流程 ?? [] as $f) {
                    if (in_array($f->狀態 ?? '', ['維持原決議', '原決議失效'])) {
                        $result = $f->狀態;
                    }
                    if (($bill->提案來源 ?? '') == '審查報告' and ($f->{'院會/委員會'} ?? '') == '院會' and ($f->會議代碼 ?? false)) {
                        $vote = ['日期' => $f->日期[0], '會議代碼' => $f->會議代碼];
                    }
                }
            }
            sort($billNos);
            // 覆議後的再咨請公布（關聯議案就是這次的覆議案）
            $redispatch = null;
            foreach ($dispatches as $d) {
                if (array_intersect($d['關聯議案'], $billNos) and preg_match('#再咨請#u', $d['標題'])) {
                    $redispatch = $d;
                    if (strpos($d['標題'], '原決議予以維持') !== false) {
                        $result = '維持原決議';
                    }
                }
            }
            foreach ($laws as $law_id => $articles) {
                // 被覆議的那次咨請公布：有再咨請的照它寫的日期；否則取覆議提出日之前該法律最近一次
                $orig = null;
                if ($redispatch and isset($redispatch_orig[$redispatch['發文編號']])) {
                    $orig = $dispatch_by_id[$redispatch_orig[$redispatch['發文編號']]];
                }
                if (!$orig) {
                    foreach ($dispatches as $d) {
                        if ($d['發文日期'] <= $date and !preg_match('#再咨請#u', $d['標題'])
                            and in_array($law_id, $dispatch_laws[$d['發文編號']] ?? [])) {
                            $orig = $d;
                        }
                    }
                }
                if (!$orig) {
                    @$stat['覆議']['找不到咨請公布']++;
                    continue;
                }
                $h = [
                    '進度' => '覆議',
                    '會議日期' => $date,
                    '覆議範圍' => $articles ?: '全案',
                    '被覆議發文字號' => $orig['發文字號'],
                    '關係文書' => array_map(fn($no) => ['billNo' => $no, '類型' => '覆議案'], $billNos),
                ];
                $flow = [
                    '日期' => [$date],
                    '狀態' => '覆議',
                    '院會/委員會' => '院會',
                    '覆議範圍' => $h['覆議範圍'],
                    '被覆議發文字號' => $orig['發文字號'],
                    '覆議案' => $billNos,
                ];
                if ($vote) {
                    $h['表決日期'] = $flow['表決日期'] = $vote['日期'];
                    $h['會議代碼'] = $flow['會議代碼'] = $vote['會議代碼'];
                }
                $law_result = $result;
                if (!$law_result and $vote) {
                    $law_result = self::resultFromProceeding($vote['會議代碼'], $law_titles[$law_id]);
                    @$stat['覆議'][$law_result ? '結果取自議事錄' : '沒有覆議結果']++;
                }
                if ($law_result) {
                    $h['覆議結果'] = $flow['覆議結果'] = $law_result;
                }
                foreach ($orig['關聯議案'] as $billNo) {
                    $by_bill[$billNo][] = $flow;
                }
                $versions = array_filter($dispatch_version[$orig['發文編號']] ?? [], fn($v) => strpos($v, "{$law_id}:") === 0);
                foreach ($versions as $version_id) {
                    $by_version[$version_id][] = $h;
                }
                @$stat['覆議'][$versions ? '對到版本' : '只對到議案']++;
            }
        }

        // ── 3. 總統公布 ──
        $orders_path = __DIR__ . '/cache/president-orders.json';
        $orders = file_exists($orders_path) ? (json_decode(file_get_contents($orders_path)) ?: []) : [];
        $dispatch_by_law = [];
        $budget_dispatches = [];
        foreach ($dispatches as $d) {
            if ($d['公布狀態']) {
                continue; // 不副署未公布的那次不會有總統令
            }
            foreach ($dispatch_laws[$d['發文編號']] ?? [] as $law_id) {
                $dispatch_by_law[$law_id][] = $d;
            }
            if (preg_match('#^本院通過(.+?)，咨請#u', $d['標題'], $m)) {
                $budget_dispatches[self::normalizeBudgetName($m[1])][] = $d;
            }
        }
        foreach ($orders as $order) {
            $date = $order->令文日期 ?? $order->公布日期;
            $h = [
                '進度' => '總統公布',
                '會議日期' => $date,
                '總統令字號' => $order->字號 ?? null,
                '令id' => $order->令id,
                '公報網址' => $order->公報網址 ?? null,
            ];
            $flow = [
                '日期' => [$date],
                '狀態' => '總統公布',
                '院會/委員會' => '總統府',
                '總統令字號' => $h['總統令字號'],
                '令id' => $order->令id,
                '公報網址' => $h['公報網址'],
            ];
            if (!$h['總統令字號']) {
                unset($h['總統令字號'], $flow['總統令字號']);
            }

            if ($order->種類 == '預算') {
                // 「茲依○○預算案審查報告（修正本），公布○○預算。」對到「本院通過○○預算案，咨請公布。」
                $hit = null;
                if (preg_match('#公布(.+?)。#u', $order->令文, $m)) {
                    foreach ($budget_dispatches[self::normalizeBudgetName($m[1])] ?? [] as $d) {
                        if (self::inWindow($d['發文日期'], $date, 120)) {
                            $hit = $d;
                        }
                    }
                }
                if ($hit) {
                    foreach ($hit['關聯議案'] as $billNo) {
                        $by_bill[$billNo][] = $flow;
                    }
                    @$stat['總統公布（預算）']['對到議案']++;
                } else {
                    @$stat['總統公布（預算）']['對不到']++;
                }
                continue;
            }

            foreach ($order->法律資料 ?? [] as $law) {
                // 總統令的立法院法律代碼是 8 碼（母法 = 5 碼 + 000），LYAPI 法律編號取前 5 碼
                if (!preg_match('#^(\d{5})000$#', $law->立法院法律代碼 ?? '', $m)) {
                    @$stat['總統公布（法律）']['沒有法律代碼']++;
                    continue;
                }
                $law_id = $m[1];
                $dispatch = null;
                foreach ($dispatch_by_law[$law_id] ?? [] as $d) {
                    if (self::inWindow($d['發文日期'], $date, 120)) {
                        $dispatch = $d; // 依發文日期排序，留最後一筆
                    }
                }
                $versions = [];
                if ($dispatch) {
                    $versions = array_values(array_filter($dispatch_version[$dispatch['發文編號']] ?? [], fn($v) => strpos($v, "{$law_id}:") === 0));
                    $bill_targets = $dispatch['關聯議案'];
                    if (isset($redispatch_orig[$dispatch['發文編號']])) {
                        $bill_targets = $dispatch_by_id[$redispatch_orig[$dispatch['發文編號']]]['關聯議案'];
                    }
                    foreach ($bill_targets as $billNo) {
                        $by_bill[$billNo][] = $flow;
                    }
                } elseif ($date < '2010-06-01') {
                    // 民國 99 年以前沒有咨請公布資料：取令文日期之前 60 天內最近的版本
                    $best = null;
                    foreach ($law_version_dates[$law_id] ?? [] as $vdate => $version_id) {
                        if (self::inWindow($vdate, $date, 60) and (!$best or $vdate > $best[0])) {
                            $best = [$vdate, $version_id];
                        }
                    }
                    if ($best) {
                        $versions = [$best[1]];
                    }
                }
                foreach ($versions as $version_id) {
                    $by_version[$version_id][] = $h;
                }
                @$stat['總統公布（法律）'][$versions ? ($dispatch ? '經咨請公布對到版本' : '依三讀日對到版本') : ($dispatch ? '只對到議案' : '對不到')]++;
            }
        }

        // 依日期排序；同一天依 覆議 → 咨請公布（再咨請）→ 總統公布
        $order = ['覆議' => 0, '咨請公布' => 1, '總統公布' => 2];
        foreach ($by_version as $version_id => $list) {
            usort($list, fn($a, $b) => [$a['會議日期'], $order[$a['進度']]] <=> [$b['會議日期'], $order[$b['進度']]]);
            $by_version[$version_id] = $list;
        }
        foreach ($by_bill as $billNo => $list) {
            $list = array_values(array_unique($list, SORT_REGULAR));
            usort($list, fn($a, $b) => [$a['日期'][0], $order[$a['狀態']]] <=> [$b['日期'][0], $order[$b['狀態']]]);
            $by_bill[$billNo] = $list;
        }
        ksort($by_version);
        ksort($by_bill);

        return ['by_version' => $by_version, 'by_bill' => $by_bill, 'stat' => $stat];
    }
}
