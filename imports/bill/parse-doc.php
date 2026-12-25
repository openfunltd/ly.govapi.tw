<?php

include(__DIR__ . '/../../init.inc.php');

if (!file_exists(__DIR__ . "/bill-doc-parsed/tikahtml")) {
	mkdir(__DIR__ . "/bill-doc-parsed/tikahtml");
}
if (!file_exists(__DIR__ . "/bill-doc-parsed/html")) {
    mkdir(__DIR__ . "/bill-doc-parsed/html");
}

$list = BillParser::getListFromFileAndDir($_SERVER['argv'][1], __DIR__ . "/bill-html");
foreach ($list as $idx => $v) {
    list($filename, $time, $obj) = $v;
    $billNo = $obj->id;
    $input_file = __DIR__ . "/bill-docgz/{$billNo}.doc.gz";
    $pdf_files = glob(__DIR__ . "/bill-docgz/{$billNo}-*.pdf");
    natsort($pdf_files);
    if ((!file_exists($input_file) or filesize($input_file) < 1000) and $pdf_files) {
        // 只有 PDF 的議案（crawl-doc.php 抓的）：轉成 tika 格式的 HTML，import-bill 照 tikahtml 讀
        $out = __DIR__ . "/bill-doc-parsed/tikahtml/{$billNo}.doc.gz";
        if (file_exists($out) and filesize($out) > 1000) {
            continue;
        }
        error_log("pdf-to-html {$billNo}");
        $cmd = sprintf("python3 %s %s", escapeshellarg(__DIR__ . '/pdf-to-html.py'), implode(' ', array_map('escapeshellarg', $pdf_files)));
        $html = shell_exec($cmd);
        if (!$html or strlen($html) < 1000) {
            error_log("pdf-to-html {$billNo} failed");
            continue;
        }
        file_put_contents($out, gzencode($html));
        continue;
    }
    if (file_exists($input_file) and filesize($input_file) == 5 and file_get_contents($input_file) == 'array') {
        $input_files = glob(__DIR__ . "/bill-docgz/{$billNo}-*.doc.gz");
        if (!count($input_files)) {
            continue;
        }
    } else if (!file_exists($input_file) or filesize($input_file) < 1000) {
        continue;
    } else {
        $input_files = [$input_file];
    }
    foreach ($input_files as $input_file) {
        $filename = basename($input_file);
        $billno = explode('.', $filename)[0];

        if (file_exists(__DIR__ . "/bill-doc-parsed/tikahtml/{$filename}") and filesize(__DIR__ . "/bill-doc-parsed/tikahtml/{$filename}") > 1000) {
        } else {
            error_log($input_file);
            $cmd = sprintf("zcat %s > %s", escapeshellarg($input_file), escapeshellarg(__DIR__ . '/tmp.doc'));
            system($cmd);

            $cmd = (sprintf("env https_proxy= curl -T %s -H %s -H 'Accept: text/html' https://tika.api.openfun.dev/tika > %s", escapeshellarg(__DIR__ . '/tmp.doc'), escapeshellarg('X-Api-Key: ' . getenv('OPENFUN_API_KEY')), escapeshellarg(__DIR__ . '/tmp.html')));
            error_log($cmd);
            system($cmd, $ret);
            if ($ret) {
                throw new Exception('curl failed');
            }
            file_put_contents(__DIR__ . "/bill-doc-parsed/tikahtml/{$filename}", gzencode(file_get_Contents(__DIR__ . '/tmp.html')));
        }
    }
}
