<?php

include(__DIR__ . '/../../init.inc.php');

foreach ([
    'crawl.php',
    'crawl-president-orders.php', // 歐噴資料庫的總統令
    '../bill/map-post-third-reading.php', // 咨請公布、覆議、總統公布對到議案和法律版本
    'import-law-content.php',
    'import-ocr-versions.php', // 三讀後沒有公布（不副署）的版本，用咨請公布文的 OCR 結果
    'import-law.php',
] as $filename) {
    system(sprintf("php %s", escapeshellarg(__DIR__ . '/../../imports/law/' . $filename)));
}
