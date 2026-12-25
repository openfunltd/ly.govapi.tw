<?php

include(__DIR__ . '/../../init.inc.php');

$ivod_latest_rettim_file = __DIR__ . '/../../cache/ivod-latest-rettim';
if (file_exists($ivod_latest_rettim_file)) {
    $time = intval(file_get_contents($ivod_latest_rettim_file));

    if (time() - $time < 30 * 60) {
        // 30 分鐘內有直播，就每分鐘都檢查是否有新影片
    } else {
        if (intval(date('i')) % 10 === 0) {
            // 每 10 分鐘檢查一次
        } else {
            if (($_SERVER['argv'][1] ?? false) !== 'force') {
                // 如果不是強制執行，就不檢查
                error_log("skip");
                exit;
            }
        }
    }
}

$current_id = intval(file_get_contents(__DIR__ . '/current-full-id'));
for ($v = max(4609, $current_id) - 20; ; $v ++) {
    if ($v > $current_id + 5) {
        break;
    }
    $html_target = __DIR__ . "/html/full-{$v}.html";   // 檔名用 IVOD 代碼（見 IVodParser::key）
    if (file_exists($html_target)) {
        $content = file_get_contents($html_target);
        if (strpos($content, '"rettim":null') === false) {
            if ($v > $current_id) {
                $current_id = $v;
                file_put_contents(__DIR__ . '/current-full-id', $v);
            }
            continue;
        }
    }
    $hit = false;
    foreach (['1M'] as $q) {
        $url = sprintf("https://ivod.ly.gov.tw/Play/Full/{$q}/%d", $v);
        error_log($url);
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 6.1; rv:8.0) Gecko/20100101 Firefox/8.0');
        // timeout 30 seconds
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);
        // ipv4 only
        curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        $content = curl_exec($curl);
        if (strpos($content, '"rettim":null') !== false) {
            // 如果有 rettime:null ，表示目前有正在直播的 ivod ，那就保持 1 分鐘檢查一次的頻率
            file_put_contents($ivod_latest_rettim_file, time());
            error_log("rettim not found {$url}");
            //continue 2;
        }
        if (!preg_match('#readyPlayer\("([^"]*)"#', $content, $matches)) {
            error_log("readyPlayer not found {$url}");
            continue 2;
        }
    }
    if ($v > $current_id) {
        file_put_contents(__DIR__ . '/current-full-id', $v);
    }
    file_put_contents($html_target, $content);
}

$current_id = intval(file_get_contents(__DIR__ . '/current-id'));
$error = 0;
for ($v = max($current_id, 146300); ; $v ++) {
    $url = sprintf("https://ivod.ly.gov.tw/Play/Clip/1M/%d", $v);
    $html_target = __DIR__ . "/html/clip-{$v}.html";
    if (file_exists($html_target)) {
        continue;
    }
    error_log($url);
    $curl = curl_init($url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 6.1; rv:8.0) Gecko/20100101 Firefox/8.0');
    // timeout 30 seconds
    curl_setopt($curl, CURLOPT_TIMEOUT, 30);
    // ipv4 only
    curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    $content = curl_exec($curl);
    if (!preg_match('#readyPlayer\("([^"]*)"#', $content, $matches)) {
        error_log("readyPlayer not found {$url}");
        $error ++;
        if ($error > 10) {
            error_log("too many errors, stop");
            break;
        }
        continue;
    }
    $error = 0;
    if ($v > $current_id) {
        file_put_contents(__DIR__ . '/current-id', $v);
    }
    file_put_contents($html_target, $content);
}
