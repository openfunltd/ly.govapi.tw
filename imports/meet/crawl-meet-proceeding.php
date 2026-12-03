<?php

include(__DIR__ . '/../../init.inc.php');

$fp = fopen(__DIR__ . '/../../cache/42-meet.jsonl', 'r');
$meet_map = new StdClass;
$ids = [];
while ($line = fgets($fp)) {
    $meet = json_decode($line);
    $meet = LYLib::filterMeetData($meet);
    if (empty($meet->date)) continue;
    $o = new StdClass;
    $o->meet_data = [$meet];
    $meet = LYLib::buildMeet($o)->meet_data[0];
    if (getenv('year') and date('Y', strtotime($meet->date)) != getenv('year')) {
        continue;
    }
    try {
        $meet_obj = LYLib::meetNameToId($meet->meetingName);
        if (!$meet_obj) {
            continue;;
        }
    } catch (Exception $e) {
        continue;
    }
    if (getenv('term') and $meet_obj->term != getenv('term')) {
        continue;
    }
    if ($meet_obj->type == '院會') { // 因為院會是 PDF ，這邊無法處理
        continue;
    }
    $doc_target = __DIR__ . "/meet-proceeding-doc/{$meet_obj->id}.doc";
    if (!file_exists($doc_target) or filesize($doc_target) < 100) {
        $url = "https://ppg.ly.gov.tw/ppg/api/v1/getProceedingsList?meetingNo=" . urlencode($meet->meetingNo);
        error_log($url);
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        // IPv4
        curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        $json = curl_exec($curl);
        $obj = json_decode($json);
        if (!$obj or !property_exists($obj, 'doc') or !$obj->doc) {
            continue;
        }
        $url = $obj->doc;
        if ($meet->meetingNo == '2020022715') {
            $url = 'https://ppg.ly.gov.tw/ppg/SittingAttachment/download/2020022715/File_276599.doc';
        } elseif ($meet->meetingNo == '2020022501') {
            $url = 'https://ppg.ly.gov.tw/ppg/SittingAttachment/download/2020022501/File_256227.doc';
        } elseif ($meet->meetingNo == '2020052203') {
            $url = 'https://ppg.ly.gov.tw/ppg/SittingAttachment/download/2020052203/File_264987.doc';
        } elseif ($meet->meetingNo == '2020092917') {
            $url = 'https://ppg.ly.gov.tw/ppg/SittingAttachment/download/2020092917/File_278705.doc';
        } elseif ($meet->meetingNo == '2021031119') {
            $url = 'https://ppg.ly.gov.tw/ppg/SittingAttachment/download/2021031119/File_1657437.doc';
        }
        if (strpos($url, ',')) {
            $urls = explode(',', $url);
            $urls = array_values(array_filter($urls, function($url_title) {
                list($url, $title) = explode(';', $url_title, 2);
                if (strpos($title, '召委會議議事錄') !== false) {
                    return false;
                }
                if (strpos($title, '召集委員會議議事錄') !== false) {
                    return false;
                }
                return true;
            }));
            if (count($urls) != 1) {
                print_r(explode(',', $url));
                print_r($meet);
                //readline('continue');
                continue;
            }
            error_log("{$url} => {$urls[0]}");
            $url = $urls[0];
        }
        echo $url . "\n";
        $url = explode(';', $url)[0];
        $cmd = sprintf("curl --user-agent %s -o %s -4 %s",
            escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
            escapeshellarg(__DIR__ . '/tmp.doc'),
            escapeshellarg($url)
        );
        system($cmd, $ret);
        if ($ret != 0) {
            throw new Exception("Error: $cmd");
        }
        copy(__DIR__ . '/tmp.doc', $doc_target);
        unlink(__DIR__ . '/tmp.doc');
    }

    // tika 轉文字與 HTML；轉檔服務回錯誤（429、503…）時不寫檔，下次 cron 再轉，不影響其他會議
    foreach (['txt' => 'text/plain', 'html' => 'text/html'] as $ext => $accept) {
        $target = __DIR__ . "/meet-proceeding-{$ext}/{$meet_obj->id}.{$ext}";
        if (file_exists($target) and !tikaFailed($target)) {
            continue;
        }
        $tmp = __DIR__ . "/tmp.{$ext}";
        $cmd = sprintf("env https_proxy= http_proxy= curl -sS -f -T %s -H %s -H %s https://tika.api.openfun.dev/tika -o %s",
            escapeshellarg($doc_target),
            escapeshellarg('X-Api-Key: ' . getenv('OPENFUN_API_KEY')),
            escapeshellarg('Accept: ' . $accept),
            escapeshellarg($tmp)
        );
        system($cmd, $ret);
        if ($ret or !file_exists($tmp) or tikaFailed($tmp)) {
            error_log("轉檔失敗，下次再試: {$doc_target} ({$ext})");
            @unlink($tmp);
            continue;
        }
        rename($tmp, $target);
    }
}

/** 之前 curl 沒加 -f 時把轉檔服務的錯誤頁存成結果，這些要重轉 */
function tikaFailed($file)
{
    if (filesize($file) > 2000) {
        return false;
    }
    $content = file_get_contents($file);
    foreach (['503 Service', 'error code: 520', 'Proxy Error', 'Too Many Requests'] as $error) {
        if (strpos($content, $error) !== false) {
            return true;
        }
    }
    return false;
}
