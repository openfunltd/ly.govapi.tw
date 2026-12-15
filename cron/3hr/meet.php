<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../../imports/Importer.php');

$year = getenv('year');

if (!$year) {
    $year = date('Y');
    putenv('year=' . $year);
}

foreach ([
    'meet/crawl-meet.php',
    'meet/crawl-meet-ppg.php',   // PPG 開會日曆補足 open data 42 的延遲，合併寫回 42-meet.jsonl
    'meet/crawl-ppg-page.php',
    'meet/parse-meet-from-gazette.php',
    'meet/crawl-meet-proceeding.php',
    'meet/parse-meet-proceeding.php',
    'meet/crawl-meet-speechlist.php',
    'meet/parse-speech-from-gazette.php',
    'meet/enrich-gazette-pdf-links.php',
    'meet/link-meet.php',
    'gazette/crawl-dangtuan.php',  // 黨團協商紀錄 PDF（ppg 會議頁附件）→ dangtuan-tikahtml/，供 import-speech 用
    'gazette/align-speech-time.py',  // 公報發言 ↔ Full 影片 AI 逐字稿對齊發言時間（speech-time-align/），只重算輸入有變的文件；要在 import-speech 之前
    'gazette/import-speech.php',  // 公報發言索引（speech index），要在 link-meet 之後，靠 meet 的公報發言紀錄找文件
    'segment/run-segment.php',    // 單元 → 段的切分（meet_section index），要在 import-speech 之後，靠 speech-state 判斷哪些會議要重切
    'meet/enrich-signals.php',    // 把 ivod／speech／meet_section 的狀態訊號寫回 meet.signals，要在最後
] as $script) {
    $cmd = sprintf("%s %s",
        substr($script, -3) == '.py' ? 'python3' : 'php',
        escapeshellarg(__DIR__ . '/../../imports/' . $script)
    );
    system($cmd, $ret);
    if ($ret != 0) {
        throw new Exception("Failed to run $cmd");
    }
}
