<?php
/**
 * 補產生公報圖片縮圖（agenda-pic-thumb/*.jpg）；新抽出的圖片在 LYLib::parseDoc() 寫檔時就會產生。
 *   prefix=LCIDC01_115 php make-pic-thumbs.php   # 只做檔名開頭符合的（例：115 年）
 *   limit=100 php make-pic-thumbs.php
 */
include(__DIR__ . '/../../init.inc.php');

$dir = __DIR__ . '/agenda-pic';
$prefix = getenv('prefix') ?: 'LCIDC01_';
$limit = intval(getenv('limit') ?: 0);
$made = $skipped = $small = 0;
foreach (glob("{$dir}/" . str_replace(['*', '?', '['], '', $prefix) . '*') as $src) {
    $thumb = LYLib::picThumbPath($src);
    if (file_exists($thumb)) {
        $skipped ++;
        continue;
    }
    if (LYLib::makePicThumb($src)) {
        $made ++;
        if ($limit and $made >= $limit) break;
        if ($made % 1000 == 0) error_log("縮圖 {$made}");
    } else {
        $small ++;
    }
}
error_log("縮圖完成：新產生 {$made}，已有 {$skipped}，太小或失敗 {$small}");
