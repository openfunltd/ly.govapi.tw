<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/IVodParser.php');
$crawled = 0;

// find latest gazette date
$gazette_list = glob(__DIR__ . '/../../cache/41-gazette-????.csv');
rsort($gazette_list);
$fp = fopen($gazette_list[0], 'r');
$cols = fgetcsv($fp);
$max_meeting_date = null;
while ($rows = fgetcsv($fp)) {
    if (count($rows) !== count($cols)) continue;
    $values = array_combine($cols, $rows);
    if (strlen($values['meetingDate']) == 14) {
        $values['meetingDate'] = substr($values['meetingDate'], 0, 7);
    }
    $max_meeting_date = max($max_meeting_date, intval($values['meetingDate']));
}
$max_meeting_date += 19110000;
$max_meeting_date = strtotime($max_meeting_date);

if ($_SERVER['argv'][1] ?? false) {
    $v = intval($_SERVER['argv'][1]);
} else {
    $v = max(intval(file_get_contents(__DIR__ . '/current-id')), 146312);
}
// days=N：只查開會在 N 天內的 Clip（每天排程用）。Clip 編號大致照時間遞增，從新往舊掃，
// 連續 500 支都比 N 天還舊就停，不必每次把 7 萬多支沒有公報的舊 Clip 全部重查
$since = getenv('days') ? time() - intval(getenv('days')) * 86400 : null;
$older = 0;
// load_wait=1：load1 > 25 或有降速旗標（/srv/config/slowdown）就暫停，降到 20 以下、旗標消失再繼續
$load_wait = function () {
    if (!getenv('load_wait')) return;
    $paused = false;
    while (sys_getloadavg()[0] > ($paused ? 20 : 25) or file_exists('/srv/config/slowdown')) {
        if (!$paused) error_log(sprintf('load1 %.1f 或降速中，暫停', sys_getloadavg()[0]));
        $paused = true;
        sleep(30);
    }
    if ($paused) error_log('繼續');
};
$error_name = [];
$c = 0;
for (; $v > 0; $v --) {
    //error_log($v);
    $url = sprintf("https://ivod.ly.gov.tw/Play/Clip/1M/%d", $v);
    $html_target = __DIR__ . "/html/clip-{$v}.html";   // 只處理 Clip；檔名用 IVOD 代碼
    if (!file_exists($html_target)) {
        continue;
    }
    $gazette_target = __DIR__ . '/ivod-gazette/clip-' . $v . '.json';
    if (file_exists($gazette_target)) {
        continue;
    }
    $ivod = IVodParser::parseHTML($v, file_get_contents($html_target));
    if ($since and strtotime($ivod->start_time) < $since) {
        if (++ $older >= 500) {
            break;
        }
        continue;
    }
    $older = 0;
    if (strtotime($ivod->start_time) > $max_meeting_date + 86400) {
        continue;
    }

    if (!$ivod = IVodParser::checkMeetFromIVOD($ivod, $error_name)) {
        error_log("{$v} can not find meet info");
        continue;
    }
    $load_wait();
    error_log("checking {$v}");
    try {
        $gazette = LYLib::getIVODGazette($ivod);
    } catch (Exception $e) {
        error_log("exception {$v}: " . $e->getMessage());
        continue;
    }
    if ($gazette->error ?? false) {
        error_log("failed {$v}: " . $gazette->message);
        if ($gazette->message == '無公報發言紀錄') {
            continue;
        }
        if (strtotime($ivod->end_time) - strtotime($ivod->start_time) < 40) {
            // Ex: https://ivod.ly.gov.tw/Play/Clip/1M/153252
            continue;
        }
        error_log(json_encode($ivod, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        continue;
        exit;
    }
    file_put_contents($gazette_target, json_encode($gazette, JSON_UNESCAPED_UNICODE));
}

