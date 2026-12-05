<?php

include(__DIR__ . "/../../init.inc.php");
$fp = fopen($_SERVER['argv'][1], 'r');
$seq = 0;
$total = 0;
while ($obj = json_decode(fgets($fp))) {
    $id = $obj->id;
    $total ++;
    if (file_exists(__DIR__ . "//bill-html/{$id}.gz") and filesize(__DIR__ . "/bill-html/{$id}.gz") < 9000) {
        $content = gzdecode(file_get_contents(__DIR__ . "/bill-html/{$id}.gz"));
        if (strpos($content, '此筆資料尚未建置')) {
            unlink(__DIR__ . "/bill-html/{$id}.gz");
        } elseif (stripos($content, '<html') === false) {
            // 之前存到的錯誤頁（upstream request timeout、Too Many Requests…），刪掉重抓
            error_log("{$id} bill-html 是錯誤頁，重抓: " . mb_substr(trim($content), 0, 50));
            unlink(__DIR__ . "/bill-html/{$id}.gz");
        }
    }
    if (!file_exists(__DIR__ . "/bill-html/{$id}.gz")) {
        $seq ++ ;
        sleep(1);
        error_log("{$seq}/{$total} fetching {$id}");
        $curl = curl_init("https://ppg.ly.gov.tw/ppg/bills/{$id}/details");
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        $content = curl_exec($curl);
        $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (!$content or $http_code != 200 or stripos($content, '<html') === false) {
            // 錯誤頁不存，下次再抓
            error_log("https://ppg.ly.gov.tw/ppg/bills/{$id}/details failed (HTTP {$http_code}): " . mb_substr(trim($content ?: ''), 0, 50));
            continue;
        }
        file_put_contents(__DIR__ . "/bill-html/{$id}.gz", gzencode($content));
    }
}
