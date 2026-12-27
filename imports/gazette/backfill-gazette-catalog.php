<?php
/**
 * 補齊 101 卷（2012）以前的公報（gazette）：開放資料和 ppg 冊別網頁只有 101 卷起，
 * ppg 目錄 API 從 40 卷（1951）起都有整冊 PDF（7,782 冊，2026-12-26）。
 *
 * - 冊別清單：https://ppg.ly.gov.tw/ppg/api/v1/publication?queryType=0，一次 500 冊、間隔 3 秒
 *   （存一份到 catalog 參數指定的檔案，重跑時給同一個檔就不再打 API）
 * - 公報編號：{卷:03d}{期:02d}{冊別:02d}（跟 LCIDC01_ 檔名一致；早年有冊別 00）
 * - 發布日期：gazette-txt/{公報編號}.txt 封面「中華民國100 年1 月12 日(星期三)出版」；
 *   還沒轉成文字或是掃描版（89 卷年中以前）就先空著，之後重跑會補上
 * - PDF網址（pdf_url）：目錄給的整冊 PDF 網址（早年是 .../pdf/lib/{編號}.pdf，2000～2006 年是 communique 不是 communique1，
 *   不能用規則組，所以照存）
 * - 寫 gazette-data/{公報編號}.json 和 ES gazette；已有且內容相同的跳過。
 *   101 卷起只補 pdf_url（ES 部分更新、gazette-data 加一個欄位），其他欄位由 gazette.php 處理
 *
 * 使用：
 *   dry=1 php backfill-gazette-catalog.php [catalog.jsonl]   # 只列出會新增／修改的
 *   php backfill-gazette-catalog.php [catalog.jsonl]
 */

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../Importer.php');

$dry = (bool)getenv('dry');
$catalog = $_SERVER['argv'][1] ?? null;
$data_dir = __DIR__ . '/gazette-data';
$txt_dir = __DIR__ . '/gazette-txt';

$books = [];
if ($catalog && file_exists($catalog)) {
    foreach (file($catalog) as $line) {
        $books[] = json_decode($line);
    }
} else {
    for ($page = 1; ; $page ++) {
        $json = json_decode(Importer::getURL("https://ppg.ly.gov.tw/ppg/api/v1/publication?size=500&page={$page}&sortCode=01&queryType=0", 60));
        foreach ($json->items as $item) {
            $books[] = (object)['id' => $item->id, 'title' => $item->title, 'tags' => $item->tags, 'pdf' => $item->attachments[0]->link ?? null];
        }
        if ($page >= $json->totalPages) {
            break;
        }
        sleep(3);
    }
    if ($catalog) {
        file_put_contents($catalog, implode('', array_map(fn($b) => json_encode($b, JSON_UNESCAPED_UNICODE) . "\n", $books)));
    }
}

$stat = ['new' => 0, 'update' => 0, 'same' => 0, 'with_date' => 0];
foreach ($books as $book) {
    if (!preg_match('#^(\d+)-(\d+)-(\d+)$#', $book->id, $m)) {
        error_log("看不懂的冊別：{$book->id}");
        continue;
    }
    [, $vol, $issue, $bk] = array_map('intval', $m);
    $gazette_id = sprintf('%03d%02d%02d', $vol, $issue, $bk);
    if ($vol >= 101) {
        $file = "{$data_dir}/{$gazette_id}.json";
        if (!$book->pdf or !file_exists($file)) {
            continue;
        }
        $old = json_decode(file_get_contents($file), true);
        if (($old['pdf_url'] ?? null) == $book->pdf) {
            $stat['same'] ++;
            continue;
        }
        $stat['update'] ++;
        if (!$dry) {
            $old['pdf_url'] = $book->pdf;
            file_put_contents($file, json_encode($old, JSON_UNESCAPED_UNICODE));
            Elastic::dbBulkInsert('gazette', $gazette_id, ['pdf_url' => $book->pdf]);
        }
        continue;
    }
    $gazette = ['comYear' => $vol, 'comVolume' => $issue, 'comBookId' => $bk, 'published_at' => null, 'pdf_url' => $book->pdf];
    $txt = "{$txt_dir}/{$gazette_id}.txt";
    if (file_exists($txt)) {
        // 只讀開頭 4000 bytes，可能切在 UTF-8 字元中間，先去掉不完整的字元，不然 /u 整段比對失敗
        $head = preg_replace('#\s+#u', '', mb_convert_encoding(file_get_contents($txt, false, null, 0, 4000), 'UTF-8', 'UTF-8'));
        if ($date = cover_date($head)) {
            $gazette['published_at'] = $date;
            $stat['with_date'] ++;
        }
    }
    $file = "{$data_dir}/{$gazette_id}.json";
    $old = file_exists($file) ? json_decode(file_get_contents($file), true) : null;
    if ($old == $gazette) {
        $stat['same'] ++;
        continue;
    }
    $stat[$old ? 'update' : 'new'] ++;
    if ($dry) {
        if ($stat['new'] + $stat['update'] <= 5) {
            echo "{$gazette_id} " . json_encode($gazette) . "\n";
        }
        continue;
    }
    file_put_contents($file, json_encode($gazette, JSON_UNESCAPED_UNICODE));
    Elastic::dbBulkInsert('gazette', $gazette_id, $gazette);
}
if (!$dry) {
    Elastic::dbBulkCommit();
}
echo json_encode($stat) . "\n";

/**
 * 封面的出版日期。89～100 卷有三種寫法（2026-12-27 看 1,314 冊）：
 *   「中華民國100年3月22日(星期二)出版」、「出版日期中華民國97年8月7日（星期四）」、
 *   國字數字「中華民國九十三年九月十三日︵星期一︶」（直排括號，第一個日期就是封面；有「元月」「廿」「卅」、漏掉「日」、相容字㈨㈪、沒括號的）
 * 星期要對得上日期才採用，對不上就空著
 */
function cover_date($head)
{
    // 相容字（㆗、㈨、㈪）用 NFKC 轉回一般字，括號一律拿掉（有半形、全形、直排︵︶，也有沒括號的）
    $h = preg_replace('#[()]#u', '', Normalizer::normalize($head, Normalizer::FORM_KC));
    $cn = '〇○零一二三四五六七八九十百廿卅';
    if (!preg_match("#中華民國(\\d+)年(\\d+)月(\\d+)日星期(.)出版#u", $h, $m)
        and !preg_match("#出版日期中華民國(\\d+)年(\\d+)月(\\d+)日星期(.)#u", $h, $m)
        and !preg_match("#中華民國([{$cn}]+)年([元{$cn}]+)月([{$cn}]+)日?星期(.)#u", $h, $m)) {
        return null;
    }
    [$y, $mo, $d] = array_map(fn($x) => cn_number(str_replace(['元', '廿', '卅'], ['一', '二十', '三十'], $x)), [$m[1], $m[2], $m[3]]);
    if (!$y or !$mo or !$d or !checkdate($mo, $d, 1911 + $y)) {
        return null;
    }
    $date = sprintf('%04d-%02d-%02d', 1911 + $y, $mo, $d);
    $weekdays = ['日', '一', '二', '三', '四', '五', '六'];
    if ($weekdays[date('w', strtotime($date))] !== $m[4]) {
        return null;
    }
    return $date;
}

// 阿拉伯數字或國字數字（九十三、一百、一○一、十二）轉整數
function cn_number($s)
{
    if (ctype_digit($s)) {
        return intval($s);
    }
    $digits = ['〇' => 0, '○' => 0, '零' => 0, '一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    if (!in_array('十', $chars) and !in_array('百', $chars)) {
        // 逐字讀：一○一 = 101
        $n = 0;
        foreach ($chars as $c) {
            if (!isset($digits[$c])) return null;
            $n = $n * 10 + $digits[$c];
        }
        return $n;
    }
    $n = 0;
    $cur = 0;
    foreach ($chars as $c) {
        if (isset($digits[$c])) {
            $cur = $digits[$c];
        } elseif ($c === '十') {
            $n += ($cur ?: 1) * 10;
            $cur = 0;
        } elseif ($c === '百') {
            $n += ($cur ?: 1) * 100;
            $cur = 0;
        } else {
            return null;
        }
    }
    return $n + $cur;
}
