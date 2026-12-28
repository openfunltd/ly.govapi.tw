<?php

// 整冊 OCR 的第二個 cron 檔，跟 gazette-ocr-scan.php 輪流交接（run.php 看到同一個 cron 檔還在跑就不啟動，只有一個檔接不上手）。
require __DIR__ . '/gazette-ocr-scan.php';
