<?php
/**
 * 補產生公報圖片縮圖（agenda-pic-thumb/*.jpg）；新抽出的圖片在 LYLib::parseDoc() 寫檔時就會產生。
 *   prefix=LCIDC01_115 php make-pic-thumbs.php   # 只做檔名開頭符合的（例：115 年），多個用逗號分隔
 *   limit=100 php make-pic-thumbs.php
 */
include(__DIR__ . '/../../init.inc.php');

$dir = __DIR__ . '/agenda-pic';
// prefix 可以用逗號分隔多個（平行跑時各分一段，例：prefix=LCIDC01_1156,LCIDC01_1157）
$prefixes = explode(',', getenv('prefix') ?: 'LCIDC01_');
$limit = intval(getenv('limit') ?: 0);
$made = $skipped = $small = 0;
$files = [];
foreach ($prefixes as $prefix) {
    $files = array_merge($files, glob("{$dir}/" . str_replace(['*', '?', '['], '', trim($prefix)) . '*') ?: []);
}
// 新產生縮圖的圖，把所屬文件 size.json 的「有縮圖」改成 true（LYLib::picSizePath）
$mark_thumb = function ($src) {
    $p = LYLib::picSizePath($src);
    $sizes = LYLib::loadPicSizes($p);
    $f = basename($src);
    $sizes[$f] = LYLib::picSizeOf($src);
    LYLib::savePicSizes($p, $sizes);
};
foreach ($files as $src) {
    $thumb = LYLib::picThumbPath($src);
    if (file_exists($thumb)) {
        $skipped ++;
        continue;
    }
    if (LYLib::makePicThumb($src)) {
        $mark_thumb($src);
        $made ++;
        if ($limit and $made >= $limit) break;
        if ($made % 1000 == 0) error_log("縮圖 {$made}");
    } else {
        $small ++;
    }
}
error_log("縮圖完成：新產生 {$made}，已有 {$skipped}，太小或失敗 {$small}");
