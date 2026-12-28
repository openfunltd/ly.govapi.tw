<?php

include(__DIR__ . '/../../init.inc.php');

$transnumber = function($s) {
    $s = str_replace('委', '', $s);
    $s = str_replace('院', '', $s);
    $s = str_replace(' ', '', $s);
    // 頁次前面多打的括號，例：1034401「（頁次：(３８３－４９４）」
    $s = preg_replace('#^[(（]+#u', '', $s);   // 不能用 ltrim：它逐 byte 比對，會把全形數字開頭的 byte 一起砍掉
    //全形數字轉半形
    $s = str_replace('０', '0', $s);
    $s = str_replace('１', '1', $s);
    $s = str_replace('２', '2', $s);
    $s = str_replace('３', '3', $s);
    $s = str_replace('４', '4', $s);
    $s = str_replace('５', '5', $s);
    $s = str_replace('６', '6', $s);
    $s = str_replace('７', '7', $s);
    $s = str_replace('８', '8', $s);
    $s = str_replace('９', '9', $s);
    if (!preg_match('#^[0-9]+$#', $s, $matches)) {
        throw new Exception("數字轉換錯誤 $s");
    }
    return intval($s);
};

// 公聽會名稱對不上 meet 的舊資料：公報議程編號 → meet_id，寫死在這裡，不為少數特例改 LYLib::findHearingMeet 的比對規則
// （公報目錄沒有開會日期，名稱寫法又跟會議資料不同，例如公報「公聽會第1場」、會議資料「公聽會（第 1 場）」）
$hearing_map = [
    '1112901_00005' => '公聽會-2022011001', // 第10屆修憲委員會公聽會第1場
    '1112901_00007' => '公聽會-2022011207', // 第10屆修憲委員會公聽會第2場
];
$hearing_by_map = function($agenda_id) use ($hearing_map) {
    if (!isset($hearing_map[$agenda_id])) {
        return null;
    }
    $ret = Elastic::dbQuery('/{prefix}meet/_doc/' . urlencode($hearing_map[$agenda_id]), 'GET');
    if (!($ret->found ?? false)) {
        throw new Exception("對照表的 {$hearing_map[$agenda_id]} 不存在");
    }
    $meet = $ret->_source;
    $obj = new StdClass;
    $obj->id = $meet->meet_id;
    $obj->type = '公聽會';
    $obj->term = intval($meet->term);
    $obj->sessionPeriod = isset($meet->sessionPeriod) ? intval($meet->sessionPeriod) : null;
    $obj->title = $meet->title;
    $obj->committees = (array)($meet->committees ?? []);
    $obj->tmpMeeting = null;
    return $obj;
};

// 發言紀錄索引的頁碼跟公報目錄對不上時（例：1137115 院會-11-1-22 續冊，索引寫「警察人員人事條例…」30～88 頁，
// 目錄的 1137115_00002 寫 30～151 頁；同一冊好幾個案子的目錄頁碼都拉到冊尾），改在同一冊公報裡找頁碼範圍涵蓋
// 索引起始頁、案由也對得上的目錄項目。案由比「─」前面那段（去掉開頭的「討論事項」等標題）：開頭相同至少 4 個字，
// 或索引的前 10 個字出現在目錄案由裡（委員會的目錄案由前面多了「○○委員會會議」）；最高分要唯一，否則不連。
// 只看頁碼會連錯：索引起始頁常剛好是前一案目錄的結束頁（例：10510401 院會-9-2-15 的「修正證券交易稅條例」會被連到「住宅法」）。
// 2026-12-26 試算 89 筆沒連上的紀錄：連上 48 筆（新增 35 份文件，多數是第 9 屆），其餘照舊
$match_by_page = function ($speech, $agendas) {
    $ps = intval($speech->page_start ?? 0);
    if (!$ps) return null;
    $head = fn($s) => preg_replace('#^(討論事項|報告事項|施政質詢|質詢事項)(?=.)#u', '', preg_replace('#\s+#u', '', explode('─', (string)$s)[0]));
    $want = $head($speech->content ?? '');
    $scores = [];
    foreach ($agendas as $a) {
        if ($a->gazette_id != $speech->gazette_id or !$a->agenda_lcidc_ids) continue;
        if (intval($a->pageStart) > $ps or $ps > intval($a->pageEnd)) continue;
        $got = $head($a->subject ?? '');
        $n = 0;
        while ($n < mb_strlen($want) and $n < mb_strlen($got) and mb_substr($want, $n, 1) === mb_substr($got, $n, 1)) $n ++;
        if (mb_strlen($want) >= 10 and mb_strpos($got, mb_substr($want, 0, 10)) !== false) $n = max($n, 10);
        $scores[] = [$n, $a];
    }
    usort($scores, fn($x, $y) => $y[0] <=> $x[0]);
    if (!$scores or $scores[0][0] < 4) return null;
    if (count($scores) > 1 and $scores[1][0] == $scores[0][0]) return null;
    return $scores[0][1];
};

$start = date('Y');
for ($y = $start; $y >= 2012; $y --) {
    if (getenv('year') and $y < getenv('year')) {
        break;
    }
    error_log($y);
    $ret = Elastic::dbQuery('/{prefix}gazette_agenda/_search', 'GET', json_encode([
        'query' => ['term' => ['comYear' => $y - 1911]],
        'size' => 10000,
    ]));
    $agendas = [];
    $covered_agendas = [];
    foreach ($ret->hits->hits as $hit) {
        $source = $hit->_source;
        $agenda_lcidc_ids = [];
        foreach ($source->docUrls as $docUrl) {
            if (!preg_match('#LCIDC01_(\d+_\d+)\.doc#', $docUrl, $matches)) {
                print_r($source);
                throw new Exception("{$source->gazette_id} 檔名不對");
            }
            $agenda_lcidc_ids[] = $matches[1];
        }
        $source->agenda_lcidc_ids = $agenda_lcidc_ids;
        $agendas["{$source->gazette_id}_{$source->pageStart}_{$source->pageEnd}"] = $source;
    }

    foreach (glob(__DIR__ . sprintf("/../gazette/gazette-txt/%3d*", $y - 1911)) as $txtfile) {
        $cmd = sprintf("grep '發言紀錄索引' %s", escapeshellarg($txtfile));
        $ret = trim(`$cmd`);
        if (!strlen($ret)) {
            continue;
        }

        // 舊公報有的只在內文提到「發言紀錄索引」、沒有「本期委員發言紀錄索引」這一節，略過不要讓整支掛掉
        if (!preg_match('#^\s*本期委員發言紀錄索引\s*$#mu', str_replace("\x0c", '', file_get_contents($txtfile)))) {
            error_log("{$txtfile} 沒有「本期委員發言紀錄索引」，略過");
            continue;
        }

        $empty = true;
        foreach (GazetteParser::getSpeechFromGazette($txtfile) as $idx => $speech) {
            $empty = false;
            $speech->speakers = str_replace('（主席）', '', $speech->speakers);
            $speech->speakers = str_replace('發言者', '', $speech->speakers);
            try {
                $meet_obj = LYLib::meetNameToId($speech->meet_name);
            } catch (Exception $e) {
                $meet_obj = null;
            }
            if (!$speech->content) {
                if (!$speech->meet_name or !$meet_obj) {
                    // 名稱對不到的以前就在這之前略過了，不要因為改成往下找其他會議而變成例外
                    continue;
                }
                var_dump($speech);
                throw new Exception("{$speech->meet_name} {$speech->speakers} {$speech->content}");
            }
            if (!$meet_obj and strpos($speech->meet_name, '公聽會') !== false) {
                // 公聽會的 meet_id 是「公聽會-會議編號」，名稱裡沒有，要靠公報目錄的日期和事由去對
                $dates = [];
                if (preg_match('#[\(（]頁次：?(.*?)[─－-]([^）]*)#us', $speech->content, $pm)) {
                    try {
                        $key = basename($txtfile, '.txt') . '_' . $transnumber($pm[1]) . '_' . $transnumber($pm[2]);
                        $dates = $agendas[$key]->meetingDate ?? [];
                        if (isset($agendas[$key])) {
                            $meet_obj = $hearing_by_map($agendas[$key]->agenda_id);
                        }
                    } catch (Exception $e) {
                    }
                }
                if (!$meet_obj) {
                    $meet_obj = LYLib::findHearingMeet($speech->meet_name, $dates);
                }
            }
            if (!$meet_obj and $speech->content and strpos($speech->meet_name, '公聽會') === false) {
                // 名稱規則對不到的（調閱專案小組、召集委員會議、國發基金調查委員會…）建成 其他會議-{meetingNo}，用公報目錄的日期找同一天的
                if (preg_match('#[\(（]頁次：?(.*?)[─－-]([^）]*)#us', $speech->content, $pm)) {
                    try {
                        $key = basename($txtfile, '.txt') . '_' . $transnumber($pm[1]) . '_' . $transnumber($pm[2]);
                        $meet_obj = LYLib::findOtherMeet($speech->meet_name, $agendas[$key]->meetingDate ?? []);
                    } catch (Exception $e) {
                    }
                }
            }
            if (!$meet_obj) {
                error_log("找不到 {$speech->meet_name}");
                continue;
            }
            if (intval($meet_obj->term) < 8) {
                // 第 7 屆的會議還沒進 ES（1010101 有第 7 屆最後的臨時會），等第 7 屆匯入再一起接
                continue;
            }
            unset($speech->line);
            error_log($txtfile);
            try {
                $speech->speakers = GazetteParser::parsePeople($speech->speakers, $meet_obj->term);
            } catch (Exception $e) {
                // 發言者名單認不出（名字沒有空格分開黏成一串、把「本期發言紀錄索引」當人名…），略過這一筆，不要整支停掉
                error_log("發言者認不出，略過 {$txtfile} {$speech->meet_name}: " . $e->getMessage());
                continue;
            }
            $speech->meet_id = $meet_obj->id;

            $speech->gazette_id = basename($txtfile, '.txt');
            if (preg_match('#(.*)[\(（]頁次：?(.*)[─－-]([^）]*)#us', $speech->content, $matches)) {
                try {
                    $speech->page_start = $transnumber($matches[2]);
                    $speech->page_end = $transnumber($matches[3]);
                } catch (Exception $e) {
                    error_log("頁次格式不對，略過 {$txtfile} {$speech->meet_name}: " . $e->getMessage());
                    continue;
                }
            } else if (preg_match('#(.*)（頁次：([^－]*)）$#us', $speech->content, $matches)) {
                $speech->page_start = $transnumber($matches[2]);
                $speech->page_end = $transnumber($matches[2]);
            } else {
                // 抓不到頁次（「附錄」、少了左括號、索引換行斷錯…）照 2016 年以後的作法記一筆、不連議程。
                // 原本 2016 年以前遇到就整支結束，從今年往回跑時卡在 2014 年，2012～2014（第 8 屆第 1～6 會期）一直沒接上
                error_log("找不到頁次 {$txtfile} {$speech->content}");
            }
            $agenda_id = "{$speech->gazette_id}_{$speech->page_start}_{$speech->page_end}";
            $hit_agenda = $agendas[$agenda_id] ?? $match_by_page($speech, $agendas);
            if ($hit_agenda) {
                $covered_agendas[$hit_agenda->agenda_id] = true;
                $speech->agenda_id = $hit_agenda->agenda_id;
                $speech->agenda_lcidc_ids = $hit_agenda->agenda_lcidc_ids;
                $speech->meetingDate = $hit_agenda->meetingDate;
            } else {
                error_log("找不到議程 {$agenda_id}");
            }
            $data_key = "公報發言紀錄:" . basename($txtfile, '.txt') . ':' . $idx;

            $speech->content = rtrim($matches[1]);

            $meet_data_file = __DIR__ . sprintf("/../meet/meet-sub-data/%s.json", $meet_obj->id);
            if (!file_exists($meet_data_file)) {
                $meet_data = new StdClass;
            } else {
                $meet_data = json_decode(file_get_contents($meet_data_file));
            }

            if (!property_exists($meet_data, $data_key) or json_encode($speech) != json_encode($meet_data->{$data_key})) {
                error_log("{$txtfile} {$meet_obj->id} {$data_key}");
                $meet_data->{$data_key} = $speech;
                file_put_contents($meet_data_file, json_encode($meet_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
    }

    // 有些公聽會的公報沒列進「本期委員發言紀錄索引」，但公報目錄（委員會紀錄）有，直接從目錄補一筆
    foreach ($agendas as $agenda) {
        if (($agenda->agendaType ?? null) != 3 or strpos($agenda->subject ?? '', '公聽會') === false) {
            continue;
        }
        if (isset($covered_agendas[$agenda->agenda_id]) or !$agenda->agenda_lcidc_ids) {
            continue;
        }
        $meet_obj = $hearing_by_map($agenda->agenda_id)
            ?: LYLib::findHearingMeet("第{$agenda->term}屆" . $agenda->subject, $agenda->meetingDate ?? []);
        if (!$meet_obj) {
            error_log("找不到公聽會 {$agenda->agenda_id} {$agenda->subject}");
            continue;
        }
        $speech = new StdClass;
        $speech->meet_name = $agenda->subject;
        $speech->content = $agenda->subject;
        $speech->speakers = [];
        $speech->meet_id = $meet_obj->id;
        $speech->gazette_id = $agenda->gazette_id;
        $speech->page_start = intval($agenda->pageStart);
        $speech->page_end = intval($agenda->pageEnd);
        $speech->agenda_id = $agenda->agenda_id;
        $speech->agenda_lcidc_ids = $agenda->agenda_lcidc_ids;
        $speech->meetingDate = $agenda->meetingDate;
        $speech->source = '公報目錄';
        $data_key = "公報發言紀錄:{$agenda->gazette_id}:agenda:{$agenda->agendaNo}";

        $meet_data_file = __DIR__ . sprintf("/../meet/meet-sub-data/%s.json", $meet_obj->id);
        $meet_data = file_exists($meet_data_file) ? json_decode(file_get_contents($meet_data_file)) : new StdClass;
        if (!property_exists($meet_data, $data_key) or json_encode($speech) != json_encode($meet_data->{$data_key})) {
            error_log("公報目錄 {$agenda->agenda_id} {$meet_obj->id} {$data_key}");
            $meet_data->{$data_key} = $speech;
            file_put_contents($meet_data_file, json_encode($meet_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}
