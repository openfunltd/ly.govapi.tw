<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../../imports/Importer.php');

// nolog=1：批次回補（例如會議編號規則修正後一次多出上千場）不寫匯入紀錄，不會貼到 Slack
$add_import_log = function ($data) {
    if (getenv('nolog')) {
        return;
    }
    Importer::addImportLog($data);
};

$fp = fopen(__DIR__ . '/../../cache/42-meet.jsonl', 'r');
$meet_map = new StdClass;
while ($line = fgets($fp)) {
    $meet_data = json_decode($line);
    $meet_data = LYLib::filterMeetData($meet_data);
    if (empty($meet_data->date)) continue; // 日期解析不了的列跳過
    $meet_obj = LYLib::meetToId('meet_data', $meet_data);
    if (!$meet_obj) {
        continue;
    }
    if (!property_exists($meet_map, $meet_obj->id)) {
        $meet = new StdClass;
        $meet->meet_id = $meet_obj->id;
        $meet->meet_data = [];
        $meet->term = $meet_obj->term;
        $meet->meet_type = $meet_obj->type;
        $meet->committees = $meet_obj->committees ?? null;
        $meet->sessionPeriod = $meet_obj->sessionPeriod;
        $meet->sessionTimes = $meet_obj->sessionTimes ?? null;
        $meet->title = $meet_obj->title;

        $meet_map->{$meet_obj->id} = $meet;
    }
    $meet_map->{$meet_obj->id}->meet_data[] = $meet_data;
}

// 不在 42-meet.jsonl（開放資料 42＋PPG）的會議：開放資料缺第 8 屆早期很多場（第 1 會期只有 191 列、第 3 會期 0 列），
// 這些會議 2024-10 從議事錄建進 ES，meet-data/ 有檔。照樣合併 meet-sub-data 寫回，公報發言紀錄等後來補的資料才接得上
// （2026-12-29 第 8 屆公報發言紀錄回補時發現）。只處理 meet-data/ 已有的，不從 sub-data 新建會議
foreach (glob(__DIR__ . '/meet-data/*.json') as $file) {
    $meet_id = basename($file, '.json');
    if (property_exists($meet_map, $meet_id) or !file_exists(__DIR__ . "/meet-sub-data/{$meet_id}.json")) {
        continue;
    }
    $old = json_decode(file_get_contents($file));
    // 欄位順序跟上面一樣；以前在清單裡、後來不在的會議保留原本的 meet_data（開會資料），不然 dates、ppg_data 會跟著消失
    $meet = new StdClass;
    foreach (['meet_id', 'meet_data', 'term', 'meet_type', 'committees', 'sessionPeriod', 'sessionTimes', 'title'] as $k) {
        if ($k == 'meet_data' and !property_exists($old, 'meet_data')) {
            continue;
        }
        $meet->{$k} = $old->{$k} ?? null;
    }
    $meet_map->{$meet_id} = $meet;
}

$diff_function = function($a, $b, $path = '.') use (&$diff_function) {
    $diff = [];
    if (is_scalar($a) and is_scalar($b)) {
        if ($a != $b) {
            $diff[] = json_encode(['diff', $path, $a, $b], JSON_UNESCAPED_UNICODE) . "\n";
        }
        return $diff;
    }
    if (is_scalar($a) or is_scalar($b)) {
        $diff[] = json_encode(['diff', $path, $a, $b], JSON_UNESCAPED_UNICODE) . "\n";
        return $diff;
    }
    if (is_null($a) and is_null($b)) {
        return $diff;
    }
    if (is_null($a)) {
        $diff[] = json_encode(['diff', $path, $a, $b], JSON_UNESCAPED_UNICODE) . "\n";
        return $diff;
    }
    $showed = [];
    foreach ($a as $k => $v) {
        $showed[$k] = true;
        if (!property_exists($b, $k)) {
            if (in_array($k, [
                "\t列席官員",
                '口頭質詢',
                '書面質詢',
            ])) {
                // XXX: 舊資料有這個欄位，但是新資料沒有
                continue;
            }
            $diff[] = json_encode(['miss', $path, $k, $v], JSON_UNESCAPED_UNICODE) . "\n";
            continue;
        }
        if (is_scalar($v) and is_scalar($b->{$k})) {
            if ($k == 'title') {
                $va = $v;
                $vb = $b->{$k};
                $va = str_replace('立法院', '', $va);
                $vb = str_replace('立法院', '', $vb);
                $va = str_replace('會議', '', $va);
                $vb = str_replace('會議', '', $vb);
                // XXX: title 有可能有「立法院」字串，但是不影響內容
                if ($va == $vb) {
                    continue;
                }
            }
            if ($k == '列席官員') {
                continue;
            }
            if ($v != $b->{$k}) {
                $diff[] = json_encode(['diff', $path, $k, $v, $b->{$k}], JSON_UNESCAPED_UNICODE) . "\n";
            }
            continue;
        }
        if (is_scalar($v) or is_scalar($b->{$k})) {
            $diff[] = json_encode(['diff', $path, $k, $v, $b->{$k}], JSON_UNESCAPED_UNICODE) . "\n";
            continue;
        }
        if (is_array($v) and is_array($b->{$k})) {
            if (count($v) != count($b->{$k})) {
                $diff[] = json_encode(['diff-array-count', $path, $k, $v, $b->{$k}], JSON_UNESCAPED_UNICODE) . "\n";
                continue;
            }
            for ($i = 0; $i < count($v); $i++) {
                $diff = array_merge($diff, $diff_function($v[$i], $b->{$k}[$i], $path . '.' . $k . '.' . $i));
            }
            continue;
        }
        $diff = array_merge($diff, $diff_function($v, $b->{$k}, $path . '.' . $k));
    }

    foreach ($b as $k => $v) {
        if (isset($showed[$k])) {
            continue;
        }
        if ($path == '..議事錄' and $k == '列席官員') {
            continue;
        }
        $diff[] = json_encode(['add', $path, $k, $v], JSON_UNESCAPED_UNICODE) . "\n";
    }
    return $diff;
};

// 三讀議案 → 院會：bill 的議案流程「三讀」那一步只有日期沒有會議代碼，用日期對院會的開會日；
// 對不到任何院會日期的（少數）退用 bill 的 meet_id（最後一次排入的院會）。
$plenary_dates = [];
foreach ($meet_map as $meet_id => $meet) {
    if ($meet->meet_type != '院會') {
        continue;
    }
    foreach ($meet->meet_data ?? [] as $md) {   // 不在 42-meet.jsonl 的會議沒有 meet_data
        $plenary_dates[$md->date] = true;
    }
}
$third_by_date = [];
$third_by_meet = [];
$ret = Elastic::dbQuery('/{prefix}bill/_search?scroll=5m', 'POST', json_encode([
    'size' => 1000,
    'query' => ['term' => ['議案流程.狀態.keyword' => '三讀']],
    '_source' => ['billNo', '議案名稱', 'laws', '議案流程', 'meet_id'],
]));
while (count($ret->hits->hits)) {
    foreach ($ret->hits->hits as $hit) {
        $bill = $hit->_source;
        $record = ['billNo' => $bill->billNo, 'title' => $bill->{'議案名稱'} ?? null, 'laws' => $bill->laws ?? []];
        $matched = false;
        foreach ($bill->{'議案流程'} as $flow) {
            if (($flow->{'狀態'} ?? '') != '三讀') {
                continue;
            }
            foreach ((array)($flow->{'日期'} ?? []) as $date) {
                if (isset($plenary_dates[$date])) {
                    $third_by_date[$date][$bill->billNo] = $record;
                    $matched = true;
                }
            }
            break;
        }
        if (!$matched and !empty($bill->meet_id)) {
            $third_by_meet[$bill->meet_id][$bill->billNo] = $record;
        }
    }
    $ret = Elastic::dbQuery('/_search/scroll', 'POST', json_encode(['scroll' => '5m', 'scroll_id' => $ret->_scroll_id]));
}

foreach ($meet_map as $meet_id => $meet_data) {
    $meet_data_file = __DIR__ . "/meet-data/{$meet_id}.json";

    if (property_exists($meet_data, 'meet_data')) {
        $meet_data = MeetParser::addPageData($meet_data, __DIR__);
    }

    $meet_sub_data_file = __DIR__ . "/meet-sub-data/{$meet_id}.json";
    if (file_exists($meet_sub_data_file)) {
        $meet_sub_data_file = json_decode(file_get_contents($meet_sub_data_file));
        foreach ($meet_sub_data_file as $k => $v) {
            if (strpos($k, ':') === false) {
                $meet_data->{$k} = $v;
                continue;
            }
            list($k1, $k2) = explode(':', $k);
            if (!property_exists($meet_data, $k1)) {
                $meet_data->{$k1} = [];
            }
            $meet_data->{$k1}[] = $v;
        }
    }
    $meet_data = LYLib::buildMeet($meet_data, 'db');
    $third = [];
    if ($meet_data->meet_type == '院會') {
        foreach ($meet_data->dates as $date) {
            $third += $third_by_date[$date] ?? [];
        }
        $third += $third_by_meet[$meet_id] ?? [];
        ksort($third);
    }
    $meet_data = LYLib::buildMeetCategories($meet_data, $third);
    if (!file_exists($meet_data_file)) {
        error_log("meet new: {$meet_id}");
        $add_import_log([
            'event' => 'meet-new',
            'group' => 'meet',
            'message' => sprintf("新增會議 %s", $meet_data->title),
            'data' => json_encode([
                'meet_id' => $meet_id,
                'title' => $meet_data->title,
            ], JSON_UNESCAPED_UNICODE),
        ]);
    } else {
        $source = json_decode(file_get_contents($meet_data_file));
        if (json_encode($source) == json_encode($meet_data)) {
            continue;
        }
        $changes = [];
        $checked = [];
        foreach ($source as $k => $v) {
            if ($k == '發言紀錄') {
                foreach ($v as &$record) {
                    sort($record->legislatorNameList);
                }
                if (is_array($meet_data->{$k})) {
                    foreach ($meet_data->{$k} as &$record) {
                        sort($record->legislatorNameList);
                    }
                }
            }
            if (json_encode($v) != json_encode($meet_data->{$k} ?? null)) {
                //error_log("====={$meet_id} {$k}=====");
                //error_log(json_encode($v, JSON_UNESCAPED_UNICODE));
                //error_log(json_encode($meet_data->{$k}, JSON_UNESCAPED_UNICODE));
                $changes[] = $k;
            }
            $checked[$k] = true;
        }
        foreach ($meet_data as $k => $v) {
            if (isset($checked[$k])) {
                continue;
            }
            $changes[] = $k;
        }
        if (!$changes) {
            continue;
        }
        // categories / third_reading_bills / agencies 是從其他欄位推導的，單獨變動（例如規則調整、三讀回填）不值得通知
        if (!array_diff($changes, ['categories', 'third_reading_bills', 'agencies'])) {
            file_put_contents($meet_data_file, json_encode($meet_data, JSON_UNESCAPED_UNICODE));
            Elastic::dbBulkInsert('meet', $meet_id, $meet_data);
            continue;
        }
        error_log("meet change: {$meet_id} " . json_encode($changes, JSON_UNESCAPED_UNICODE));
        $add_import_log([
            'event' => 'meet-change',
            'group' => 'meet',
            'message' => sprintf("會議變更 %s", $meet_data->title),
            'data' => json_encode([
                'meet_id' => $meet_id,
                'title' => $meet_data->title,
                'changes' => $changes,
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }
    file_put_contents($meet_data_file, json_encode($meet_data, JSON_UNESCAPED_UNICODE));
    Elastic::dbBulkInsert('meet', $meet_id, $meet_data);
    /*
    $diff = $diff_function($source, $meet_data);

    if ($diff) {
        echo 'db:  ' . json_encode($source, JSON_UNESCAPED_UNICODE) . "\n";
        echo 'file:' . json_encode($meet_data, JSON_UNESCAPED_UNICODE) . "\n";
        echo "======\n";
        $diff = arraY_map(function($line) {
            return mb_strimwidth($line, 0, 150, '...', 'UTF-8');
        }, $diff);
        echo implode("\n", $diff) . "\n";
        echo $meet_id . "\n";
        readline('continue?');
    }
     */
}
Elastic::dbBulkCommit();
