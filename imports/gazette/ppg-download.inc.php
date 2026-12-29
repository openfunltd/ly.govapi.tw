<?php
// 從立法院公報網（ppg.ly.gov.tw）下載檔案，crawl.php（整冊 PDF）、crawl-doc.php（各章節 doc）共用。
// 公報網忙碌時回 HTTP 429，內容是純文字「Too Many Requests」，curl 照樣成功結束，
// 原本會把這段文字存成 .pdf／.doc，後面轉檔失敗（2026-12-29 15:08 1159502 整冊 PDF）。
// 回應不是 200 時：不寫入 $target，在 ppg-download-error.log 追加一行（時間、HTTP 狀態、網址、內容開頭），
// 回傳 false，呼叫端跳過這個檔，下一輪再下載。遇到 429 可以換 proxy 再跑一次（Ronny 2026-12-29）
const PPG_DOWNLOAD_ERROR_LOG = __DIR__ . '/ppg-download-error.log';

function ppg_download($url, $target)
{
    $tmp = $target . '.tmp';
    $code = exec(sprintf("curl --user-agent %s -4 -s -o %s -w '%%{http_code}' %s",
        escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
        escapeshellarg($tmp),
        escapeshellarg($url)), $output, $ret);
    if ($ret == 0 and $code === '200') {
        rename($tmp, $target);
        return true;
    }
    $head = file_exists($tmp) ? (string)file_get_contents($tmp, false, null, 0, 200) : '';
    @unlink($tmp);
    $line = sprintf("%s\tHTTP %s\tcurl %d\t%s\t%s",
        date('Y-m-d H:i:s'), $code ?: '-', $ret, $url,
        mb_substr(preg_replace('#\s+#u', ' ', mb_convert_encoding($head, 'UTF-8', 'UTF-8')), 0, 100));
    file_put_contents(PPG_DOWNLOAD_ERROR_LOG, $line . "\n", FILE_APPEND | LOCK_EX);
    error_log("公報網下載失敗，跳過，下一輪再試: {$line}");
    return false;
}
