<?php

include(__DIR__ . '/../../init.inc.php');

$cmd = [
    'size' => 10000,
    'sort' => [
        'comYear' => 'desc',
        'comVolume' => 'desc',
        'comBookId' => 'desc',
        'agendaNo' => 'desc',
    ],
];
// source=ppg公報網頁：只處理這個來源的議程（平常只看最新 10000 筆，補進來的舊議程輪不到）
if (getenv('source')) {
    $cmd['query'] = ['match_phrase' => ['source' => getenv('source')]];
}
$obj = Elastic::dbQuery("/{prefix}gazette_agenda/_search", 'GET', json_encode($cmd));
foreach ($obj->hits->hits as $hit) {
    if (getenv('year') and $hit->_source->comYear + 1911 < getenv('year')) {
        continue;
    }
    $source = $hit->_source;
    $source = LYLib::buildGazetteAgenda($source);
    if (strpos($source->subject, '質詢事項') !== false or
        strpos($source->subject, '行政院答復部分') !== false or
        strpos($source->subject, '本院委員質詢部分') !== false or
        false) {
        // 質詢相關另外在 interpellation 處理
        continue;
    }
    if (strpos($source->subject, '本期委員發言紀錄索引') !== false) {
        // 發言索引不處理
        continue;
    }
    foreach ($source->docUrls as $docUrl) {
        // mem_log=1：記下上一份檔案的 PHP 記憶體高峰（觀察大檔轉 HTML 的用量）
        if (getenv('mem_log') and isset($mem_doc)) {
            error_log(sprintf("記憶體高峰 %s %dMB", $mem_doc, memory_get_peak_usage(true) / 1048576));
            memory_reset_peak_usage();
        }
        $docfilename = basename($docUrl);
        $mem_doc = $docfilename;

        // 源頭 doc 損壞，無法轉換，跳過整個檔案
        $broken_docs = [
            'LCIDC01_1056401_00006.doc',
            'LCIDC01_1156904_00001.doc', // 404：communique1/work 不存在此黨團協商文件
        ];
        if (in_array($docfilename, $broken_docs)) {
            continue;
        }

        $docfilepath = __DIR__ . "/docfile/{$docfilename}";
        $download_doc = function () use ($docfilepath, $docUrl, $source) {
            system(sprintf("curl --user-agent %s -4 -o %s %s",
                escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
                escapeshellarg(__DIR__ . "/tmp.doc"), escapeshellarg($docUrl)), $ret);
            if ($ret) {
                print_r($source);
                throw new Exception('curl failed');
            }
            copy(__DIR__ . "/tmp.doc", $docfilepath);
            unlink(__DIR__ . "/tmp.doc");
        };
        if (!file_exists($docfilepath) or filesize($docfilepath) < 1000) {
            $download_doc();
        }

        $agenda_html_path = __DIR__ . "/agenda-html/{$docfilename}.html";
        // unoserver 轉檔失敗（例如 330MB 的 doc 上傳逾時 408）只略過這個檔，下次 cron 再試，不要讓整批停下來
        try {
            // max_html_mb=N：doc 超過 N MB 就不轉 agenda-html（大檔轉 HTML 時整份連圖片 base64 讀進記憶體，464MB 的 doc 跑到一半主機當機）；tika 文字照轉
            // skip_html=1：全部只轉 tika 文字（agenda-html 會寫 docx、圖片、縮圖，IO 量大，留到離峰另外跑）
            if (getenv('skip_html') or (getenv('max_html_mb') and filesize($docfilepath) > intval(getenv('max_html_mb')) * 1048576)) {
                if (!file_exists($agenda_html_path) and !getenv('skip_html')) {
                    error_log("doc 太大，不轉 agenda-html: {$docfilename} " . round(filesize($docfilepath) / 1048576) . "MB");
                }
            } elseif (!file_exists($agenda_html_path) or filesize($agenda_html_path) == 0) {
                LYLib::getAgendaHTML($docUrl);
                // doc_sleep=N：每轉完一份 agenda-html 停 N 秒，讓磁碟 IO 喘口氣
                if (getenv('doc_sleep')) {
                    sleep(intval(getenv('doc_sleep')));
                }
            } elseif (filesize($agenda_html_path) < 1000) {
                $html_content = file_get_contents($agenda_html_path);
                if (strpos($html_content, 'Failed to convert') !== false or
                    strpos($html_content, 'upstream connect error') !== false) {
                    unlink($agenda_html_path);
                    LYLib::getAgendaHTML($docUrl);
                }
            }
        } catch (Exception $e) {
            error_log("agenda-html 轉檔失敗，略過: {$docfilename}: " . mb_substr($e->getMessage(), 0, 200));
        }
        if (!file_exists(__DIR__ . "/agenda-tikahtml/{$docfilename}.html") or filesize(__DIR__ . "/agenda-tikahtml/{$docfilename}.html") < 1000){
            error_log("tika " . $docfilename);
            // tika 422 = doc 無法解析。本機的可能是立法院換檔前的舊檔（下載過就不會再抓），刪掉重新下載一次再轉；還是 422 就跳過
            for ($try = 0; $try < 2; $try ++) {
                $cmd = sprintf("env https_proxy= curl -s -o %s -w '%%{http_code}' -T %s -H %s -H 'Accept: text/html' https://tika.api.openfun.dev/tika", escapeshellarg(__DIR__ . '/tmp.txt'), escapeshellarg($docfilepath), escapeshellarg('X-Api-Key: ' . getenv('OPENFUN_API_KEY')));
                $http_code = intval(exec($cmd, $_out, $ret));
                if ($ret) {
                    throw new Exception('tika failed');
                }
                if ($http_code != 422) {
                    break;
                }
                unlink(__DIR__ . '/tmp.txt');
                if ($try == 0) {
                    error_log("tika 422，重新下載 doc: " . $docfilename);
                    unlink($docfilepath);
                    $download_doc();
                }
            }
            if ($http_code == 422) {
                error_log("tika 轉檔失敗（doc 損壞 HTTP 422，已重新下載）: " . $docfilename);
                continue;
            }
            rename(__DIR__ . '/tmp.txt', __DIR__ . "/agenda-tikahtml/{$docfilename}.html");
        }
        continue;

        try {
            LYLib::parseTxtFile($docfilename, __DIR__);
        } catch (Exception $e) {
            print_r($source);
            throw $e;
        }

        $txtfile = __DIR__ . "/txtfile/{$docfilename}";
        if (!file_exists($txtfile)) {
            continue;
        }
        $info = GazetteParser::parse(file_get_contents($txtfile));
        $info->blocks = array_slice($info->blocks, 0, 3);
        if (!property_exists($info, 'subject')) {
            $info->title = $source->subject;
        }
        unset($info->block_lines);
        echo json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        echo json_encode($source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        readline('continue');
    }
}
