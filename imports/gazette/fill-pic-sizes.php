<?php
/**
 * 補公報圖片尺寸檔：agenda-pic 的每張圖記進所屬文件的 agenda-pic-thumb/{文件檔名}.size.json（LYLib::picSizePath），
 * 公報發言匯入（import-speech.php）就不用逐張讀圖檔。已經記過的圖不重讀，可以中斷後續跑。
 * 會大量讀 data-20t-1（ZFS）上的圖檔開頭，跑之前先跟管機器的人約時段。
 *
 *   php fill-pic-sizes.php                                # 全部
 *   prefix=LCIDC01_115 php fill-pic-sizes.php             # 只做檔名開頭符合的（例：115 年），多個用逗號分隔
 *   limit=100 php fill-pic-sizes.php                      # 最多讀幾張圖
 *   sleep_ms=20 php fill-pic-sizes.php                    # 每讀一張停幾毫秒（限速）
 */
include(__DIR__ . '/../../init.inc.php');

$dir = __DIR__ . '/agenda-pic';
$prefixes = array_map('trim', explode(',', getenv('prefix') ?: 'LCIDC01_'));
$limit = intval(getenv('limit') ?: 0);
$sleep_us = intval(getenv('sleep_ms') ?: 0) * 1000;

// 一次列目錄（單層二十幾萬個檔），依文件分組
$by_doc = [];
$dh = opendir($dir);
while (($f = readdir($dh)) !== false) {
    if ($f[0] === '.' or substr($f, -4) === '.tmp') continue;
    $hit = false;
    foreach ($prefixes as $p) {
        if (strpos($f, $p) === 0) { $hit = true; break; }
    }
    if (!$hit) continue;
    $doc = preg_replace('#-[0-9a-f]{32}(\.[^.]*)?$#', '', $f);
    $by_doc[$doc][] = $f;
}
closedir($dh);
ksort($by_doc);
error_log(sprintf('%d 份文件、%d 張圖', count($by_doc), array_sum(array_map('count', $by_doc))));

$read = $docs_done = $known = 0;
foreach ($by_doc as $doc => $files) {
    $size_path = LYLib::picSizePath("{$dir}/{$files[0]}");
    $sizes = LYLib::loadPicSizes($size_path);
    $changed = false;
    foreach ($files as $f) {
        if (isset($sizes[$f])) { $known ++; continue; }
        $sizes[$f] = LYLib::picSizeOf("{$dir}/{$f}");
        $changed = true;
        $read ++;
        if ($sleep_us) usleep($sleep_us);
        if ($limit and $read >= $limit) break;
    }
    if ($changed) LYLib::savePicSizes($size_path, $sizes);
    $docs_done ++;
    if ($docs_done % 500 == 0) error_log(sprintf('%s 文件 %d／%d，新讀 %d 張，已有 %d 張', date('H:i:s'), $docs_done, count($by_doc), $read, $known));
    if ($limit and $read >= $limit) break;
}
error_log(sprintf('完成：文件 %d，新讀 %d 張，已有 %d 張', $docs_done, $read, $known));
