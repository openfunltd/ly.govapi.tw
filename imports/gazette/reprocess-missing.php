<?php
// 補跑指定屆期缺少轉檔的 gazette-agenda 文件（agenda-html、agenda-tikahtml、agenda-txt）
// 用法：php reprocess-missing.php
//       prefix=113 php reprocess-missing.php   # 指定屆期前綴
//       only_ids=1157404_00008,1147101_00002 php reprocess-missing.php   # 只處理指定文件（不看 prefix）
// agenda-txt 缺檔、或內容是轉檔服務的錯誤回應（Too Many Requests、error code: 524…）也會重轉；
// doc 本身是錯誤回應（不是 OLE2／zip 檔頭）會重新下載

include(__DIR__ . '/../../init.inc.php');

$prefix = getenv('prefix') ?: '115';

$only_ids = array_filter(explode(',', getenv('only_ids') ?: ''));
$docfiles = $only_ids
    ? array_map(fn($id) => __DIR__ . "/docfile/LCIDC01_{$id}.doc", $only_ids)
    : glob(__DIR__ . "/docfile/LCIDC01_{$prefix}*.doc");
$done_txt = 0;
$total = count($docfiles);
$done_tika = 0;
$done_html = 0;
$skip = 0;
$fail = 0;

foreach ($docfiles as $idx => $docfilepath) {
    $docfilename = basename($docfilepath);
    $tikapath    = __DIR__ . "/agenda-tikahtml/{$docfilename}.html";
    $htmlpath    = __DIR__ . "/agenda-html/{$docfilename}.html";
    $docxpath    = __DIR__ . "/agenda-docx/{$docfilename}";

    $txtpath     = __DIR__ . "/agenda-txt/{$docfilename}";

    // doc 是錯誤回應（限流等）：先重新下載，後面的轉檔才有東西可轉
    $need_doc = !file_exists($docfilepath) || GazetteParser::isBadDoc($docfilepath);
    $need_txt = !file_exists($txtpath) || filesize($txtpath) < 10
        || (filesize($txtpath) < 5000 && GazetteParser::isErrorText(file_get_contents($txtpath)));
    $need_tika = !file_exists($tikapath) || filesize($tikapath) < 1000;
    $need_html = !file_exists($htmlpath) || filesize($htmlpath) == 0;

    if ($need_doc || $need_txt) {
        // 下載 doc（需要時）與轉 agenda-txt：GazetteParser::getAgendaDocHTMLs 處理重試、doc 太大改用 docx／tikahtml
        error_log(sprintf("[%d/%d] %s (doc=%s txt=%s)", $idx + 1, $total, $docfilename, $need_doc ? '壞' : 'ok', $need_txt ? '缺' : 'ok'));
        if (!preg_match('#^LCIDC01_(\d{3})(\d+)(\d{2})_\d+\.doc$#', $docfilename, $m)) {
            error_log("  檔名看不懂，略過");
            $fail++;
            continue;
        }
        $agenda = (object)['docUrls' => [sprintf('https://ppg.ly.gov.tw/ppg/download/communique1/work/%d/%d/%s', $m[1], $m[2], $docfilename)]];
        try {
            GazetteParser::getAgendaDocHTMLs($agenda);
            clearstatcache();
            if (file_exists($txtpath) && filesize($txtpath) >= 10) {
                error_log("  txt ok（" . filesize($txtpath) . " bytes）");
                $done_txt++;
            }
        } catch (Exception $e) {
            error_log("  txt 失敗: " . $e->getMessage());
            $fail++;
        }
        sleep(2);   // 不要連續打 tika
        clearstatcache();
        $need_tika = !file_exists($tikapath) || filesize($tikapath) < 1000;
    }

    if (!$need_tika && !$need_html) {
        $skip++;
        continue;
    }

    error_log(sprintf("[%d/%d] %s (tika=%s html=%s)", $idx + 1, $total, $docfilename, $need_tika ? '缺' : 'ok', $need_html ? '缺' : 'ok'));

    // 確保 agenda-doc/ 有這個檔案，讓 getAgendaHTML 不重新下載
    $agenda_docfile = __DIR__ . "/agenda-doc/{$docfilename}";
    if (!file_exists($agenda_docfile)) {
        copy($docfilepath, $agenda_docfile);
    }

    // agenda-html：透過 getAgendaHTML（DOC→DOCX→HTML via unoserver），同時產生 agenda-docx/
    if ($need_html) {
        try {
            LYLib::getAgendaHTML("https://ppg.ly.gov.tw/placeholder/{$docfilename}");
            clearstatcache();
            if (file_exists($htmlpath) && filesize($htmlpath) > 0) {
                error_log("  html ok");
                $done_html++;
            } else {
                error_log("  html 轉換後仍為空（可能是大檔 unoserver 轉換失敗）");
            }
        } catch (Exception $e) {
            error_log("  html 失敗: " . $e->getMessage());
            $fail++;
        }
    }

    // agenda-tikahtml：優先用 DOCX（大檔 DOC 直接送 Tika 會失敗），DOCX 不存在才退回 DOC
    if ($need_tika) {
        clearstatcache();
        $source = (file_exists($docxpath) && filesize($docxpath) >= 1000) ? $docxpath : $docfilepath;
        error_log("  tika from " . basename($source));
        $cmd = sprintf(
            "env https_proxy= curl -s -T %s -H %s -H 'Accept: text/html' https://tika.api.openfun.dev/tika -o %s",
            escapeshellarg($source),
            escapeshellarg('X-Api-Key: ' . getenv('OPENFUN_API_KEY')),
            escapeshellarg(__DIR__ . '/tmp-reprocess.html')
        );
        system($cmd, $ret);
        clearstatcache();
        if ($ret || !file_exists(__DIR__ . '/tmp-reprocess.html') || filesize(__DIR__ . '/tmp-reprocess.html') < 100) {
            error_log("  tika 失敗: ret=$ret");
            $fail++;
            @unlink(__DIR__ . '/tmp-reprocess.html');
        } else {
            rename(__DIR__ . '/tmp-reprocess.html', $tikapath);
            error_log("  tika ok");
            $done_tika++;
        }
    }
}

error_log(sprintf("完成：txt 補轉 %d，tika 補轉 %d，html 補轉 %d，跳過 %d，失敗 %d（共 %d 個）",
    $done_txt, $done_tika, $done_html, $skip, $fail, $total));
