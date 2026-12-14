<?php
// 本機版的 v2 /gazette_agenda_doc/{lcidc}/parsed：用匯入端自己的 tikahtml 檔跑 GazetteTranscriptParser，印 JSON。
// 給 segment_meet.py 用，切分器就不必為了 parsed 打正式 API（parsed 要從 S3 抓 tikahtml 再切，是最重的一種請求）。
// 用法：php parsed.php 1154904_00004            （agenda-tikahtml/LCIDC01_{id}.doc.html）
//       php parsed.php dangtuan-LCIDC01_1152504_00008  （黨團協商紀錄 PDF，重排後解析）
//       php parsed.php --file path/to/x.html     （任何 tikahtml，例如 dangtuan-tikahtml/）
include(__DIR__ . '/../../init.inc.php');

$argv = $_SERVER['argv'];
if (($argv[1] ?? '') === '--file') {
    $path = $argv[2] ?? '';
} elseif (preg_match('#^dangtuan-(.+)$#', $argv[1] ?? '', $m)) {
    // 黨團協商紀錄 PDF（import-speech 的 dangtuan-{PDF 檔名}）：跟匯入發言一樣先 reflowPdfHtml 重排再解析，block 才對得回發言索引
    $path = (glob(__DIR__ . '/../gazette/dangtuan-tikahtml/' . $m[1] . '.[pP][dD][fF].html') ?: [''])[0];
    $reflow = true;
} else {
    $lcidc = $argv[1] ?? '';
    if (!preg_match('#^\d+_\d+$#', $lcidc)) {
        fwrite(STDERR, "usage: php parsed.php <lcidc_id> | --file <tikahtml>\n");
        exit(2);
    }
    $path = __DIR__ . "/../gazette/agenda-tikahtml/LCIDC01_{$lcidc}.doc.html";
}
if (!is_file($path) or filesize($path) < 100) {
    fwrite(STDERR, "no tikahtml: {$path}\n");
    exit(1);
}
if (!empty($reflow)) {
    $html = GazetteSpeechParser::reflowPdfHtml(file_get_contents($path));
    $html = preg_replace('#<img[^>]*src="embedded:(image\d+\.\w+)"[^>]*>#', '〔圖$1〕', $html);
    $ret = GazetteTranscriptParser::parse($html, null, null, false);
} else {
    $ret = GazetteTranscriptParser::parse(file_get_contents($path));
}
echo json_encode($ret, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
