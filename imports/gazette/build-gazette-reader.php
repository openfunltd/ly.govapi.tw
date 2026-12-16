<?php
/**
 * 公報閱讀器：整冊公報 PDF → 一頁一個靜態 HTML（gazette-reader/{公報編號}/{PDF 頁次}.html）
 *
 * - pdftohtml -c：文字以外（線條、圖片、掃描內容）畫成背景 JPG，文字照原位置疊上去，可以選取、複製
 * - 每頁只加 reader.css／reader.js；頁首列、翻頁、章節、連回公報網頁、下載 PDF 都由 reader.js 做，
 *   功能要改時只換 reader.js，不用重轉整批頁面
 * - index.json：reader.js 用的這冊資料（頁數、每頁印刷頁碼、目錄、章節 PDF），平常不用呼叫 LYAPI
 * - 先轉到 {公報編號}.tmp，完成才換上，轉到一半中斷不會留下不完整的冊
 *
 * 使用：
 *   php build-gazette-reader.php 1159003 1159201   # 指定冊
 *   year=2026 php build-gazette-reader.php          # 只轉第 115 卷（2026 年）
 *   php build-gazette-reader.php                    # 全部（已轉好、PDF 沒更新的冊跳過）
 *   force=1：已轉好的也重轉；sleep=N：每冊轉完停 N 秒
 *   index_only=1 php build-gazette-reader.php       # 只更新已轉好的冊的 index.json（目錄、章節 PDF 比頁面晚到時；cron 用，不轉頁面）
 *
 * 新公報由 crawl.php 下載 PDF 後呼叫這支轉頁面；index.json 要的章節清單（parse-sub-documents.py）在那之後才有，
 * 所以 cron 在 parse-sub-documents.py 之後再跑一次 index_only=1。
 */

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/GazettePageLocator.php');

$out_root = __DIR__ . '/gazette-reader';
$pdf_dir = __DIR__ . '/gazette-pdf';
$force = (bool)getenv('force');
$index_only = (bool)getenv('index_only');
$sleep = intval(getenv('sleep'));

// reader.js／reader.css／go.html（印刷頁碼轉址）每次都更新（很小）
foreach (['reader.js', 'reader.css', 'go.html'] as $f) {
    copy(__DIR__ . "/gazette-reader-src/{$f}", "{$out_root}/{$f}");
}

$ids = array_slice($_SERVER['argv'], 1);
if (!$ids) {
    $ids = array_map(fn($f) => basename($f, '.pdf'), glob("{$pdf_dir}/*.pdf"));
    if (getenv('year')) {
        $vol = intval(getenv('year')) - 1911;
        $ids = array_values(array_filter($ids, fn($g) => intval(substr($g, 0, 3)) === $vol));
    }
    // 新的先轉
    usort($ids, fn($a, $b) => [intval(substr($b, 0, 3)), intval(substr($b, 3, -2)), intval(substr($b, -2))]
        <=> [intval(substr($a, 0, 3)), intval(substr($a, 3, -2)), intval(substr($a, -2))]);
}

// 字型：公報用的字型使用者電腦多半沒有，換成同類字型（明體、黑體、楷體），字的位置不變
$font_map = [
    'MingLiU' => '"PMingLiU","MingLiU","Noto Serif TC","Noto Serif CJK TC","Source Han Serif TC","Songti TC",serif',
    'KaiShu' => '"DFKai-SB","BiauKai","Kaiti TC","Noto Serif TC",serif',
    'Kai' => '"DFKai-SB","BiauKai","Kaiti TC","Noto Serif TC",serif',
    'JhengHei' => '"Microsoft JhengHei","PingFang TC","Noto Sans TC","Noto Sans CJK TC",sans-serif',
    'Times' => '"Times New Roman",Times,"Noto Serif TC",serif',
];
$map_font = function ($name) use ($font_map) {
    foreach ($font_map as $k => $v) {
        if (stripos($name, $k) !== false) {
            return $v;
        }
    }
    return '"Noto Serif TC","Noto Serif CJK TC",serif';
};

// index.json：每頁的印刷頁碼（整冊文字是同一份 PDF 轉的，頁次一致）、目錄、章節 PDF
$build_index = function ($gid, $pages) {
    preg_match('#^(\d{3})(\d{2,3})(\d{2})$#', $gid, $m);
    [$vol, $issue, $book] = [intval($m[1]), intval($m[2]), intval($m[3])];
    $loc = GazettePageLocator::load($gid);
    $printed = [];
    for ($i = 0; $i < $pages; $i ++) {
        $printed[] = $loc['pages'][$i][1] ?? null;
    }
    $gdata = @json_decode(@file_get_contents(__DIR__ . "/gazette-data/{$gid}.json"));
    $agendas = [];
    foreach (glob(__DIR__ . "/gazette-agenda-data/{$gid}_*.json") as $f) {
        $a = json_decode(file_get_contents($f));
        $agendas[] = [
            'id' => $a->agenda_id,
            'subject' => trim(preg_replace('#\s+#u', ' ', (string)($a->subject ?? ''))),
            'page_start' => intval($a->pageStart ?? 0) ?: null,
            'page_end' => intval($a->pageEnd ?? 0) ?: null,
            'dates' => array_values((array)($a->meetingDate ?? [])),
        ];
    }
    usort($agendas, fn($a, $b) => [$a['page_start'] ?? 0, $a['id']] <=> [$b['page_start'] ?? 0, $b['id']]);
    $chapters = [];
    foreach ($gdata->sub_documents ?? [] as $s) {
        if (!empty($s->pdf_url) and !empty($s->page_start)) {
            $chapters[] = ['pdf_url' => $s->pdf_url, 'page_start' => intval($s->page_start), 'page_end' => intval($s->page_end ?? 0) ?: null];
        }
    }
    return [
        'id' => $gid,
        'title' => sprintf('立法院公報 第 %d 卷第 %d 期第 %d 冊', $vol, $issue, $book),
        'volume' => $vol, 'issue' => $issue, 'book' => $book,
        'published_at' => $gdata->published_at ?? null,
        'pages' => $pages,
        'printed' => $printed,
        'ppg_url' => sprintf('https://ppg.ly.gov.tw/ppg/publications/official-gazettes/%03d/%02d/%02d/details', $vol, $issue, $book),
        'pdf_url' => sprintf('https://ppg.ly.gov.tw/ppg/PublicationBulletinDetail/download/communique1/final/pdf/%d/%02d/LCIDC01_%s.pdf', $vol, $issue, $gid),
        'pdf_size' => filesize(__DIR__ . "/gazette-pdf/{$gid}.pdf"),
        'agendas' => $agendas,
        'chapters' => $chapters,
        'built_at' => date('c'),
    ];
};
$write_json = fn($file, $data) => file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

if ($index_only) {
    $n = 0;
    foreach (glob("{$out_root}/*/index.json") as $f) {
        $gid = basename(dirname($f));
        if (!preg_match('#^\d{7,8}$#', $gid)) {
            continue;
        }
        $t = filemtime($f);
        $inputs = array_merge([__DIR__ . "/gazette-data/{$gid}.json", __DIR__ . "/gazette-txt/{$gid}.txt"], glob(__DIR__ . "/gazette-agenda-data/{$gid}_*.json"));
        if (!array_filter($inputs, fn($x) => file_exists($x) and filemtime($x) > $t)) {
            continue;
        }
        $old = json_decode(file_get_contents($f));
        $write_json("{$f}.tmp", $build_index($gid, intval($old->pages)));
        rename("{$f}.tmp", $f);
        $n ++;
    }
    error_log("index.json 更新 {$n} 冊");
    exit;
}

$done = $skipped = 0;
foreach ($ids as $gid) {
    $pdf = "{$pdf_dir}/{$gid}.pdf";
    $out = "{$out_root}/{$gid}";
    if (!preg_match('#^(\d{3})(\d{2,3})(\d{2})$#', $gid, $m) or !file_exists($pdf) or filesize($pdf) < 1000) {
        error_log("{$gid}: 沒有 PDF，略過");
        $skipped ++;
        continue;
    }
    if (GazettePageLocator::misnumbered($gid)) {
        error_log("{$gid}: 公報編號跟封面卷期對不上（開放資料編錯號的重複冊），略過");
        $skipped ++;
        continue;
    }
    if (!$force and file_exists("{$out}/index.json") and filemtime("{$out}/index.json") >= filemtime($pdf)) {
        $skipped ++;
        continue;
    }
    $tmp = "{$out_root}/{$gid}.tmp";
    if (is_dir($tmp)) {
        system('rm -rf ' . escapeshellarg($tmp));
    }
    mkdir($tmp);
    $t0 = microtime(true);
    system(sprintf('pdftohtml -q -c -fmt jpg -zoom 1.5 %s %s', escapeshellarg($pdf), escapeshellarg("{$tmp}/p")), $ret);
    if ($ret) {
        error_log("{$gid}: pdftohtml 失敗 ({$ret})");
        system('rm -rf ' . escapeshellarg($tmp));
        continue;
    }
    @unlink("{$tmp}/p.html");
    @unlink("{$tmp}/p_ind.html");
    $title = sprintf('立法院公報 第 %d 卷第 %d 期第 %d 冊', intval($m[1]), intval($m[2]), intval($m[3]));
    $pages = 0;
    foreach (glob("{$tmp}/p-*.html") as $f) {
        if (!preg_match('#/p-(\d+)\.html$#', $f, $pm)) {
            continue;
        }
        $n = intval($pm[1]);
        $pages = max($pages, $n);
        $html = file_get_contents($f);
        $html = preg_replace_callback('#font-family:([^;]+);#', fn($fm) => 'font-family:' . $map_font($fm[1]) . ';', $html);
        $html = preg_replace('#<title>.*?</title>#s', '<title>' . htmlspecialchars("{$title} 第 {$n} 頁") . '</title>', $html, 1);
        $html = str_replace('<html xmlns="http://www.w3.org/1999/xhtml" lang="" xml:lang="">', '<html lang="zh-Hant">', $html);
        $html = preg_replace('#</head>#', '<meta name="viewport" content="width=device-width, initial-scale=1"/>'
            . '<link rel="stylesheet" href="../reader.css"/><script src="../reader.js" defer></script></head>', $html, 1);
        $html = str_replace('<body bgcolor="#A0A0A0" vlink="blue" link="blue">', '<body>', $html);
        file_put_contents("{$tmp}/{$n}.html", $html);
        unlink($f);
    }

    $write_json("{$tmp}/index.json", $build_index($gid, $pages));

    // 換上：舊的先移開再刪，避免換到一半有一段時間整冊不見
    if (is_dir($out)) {
        rename($out, "{$out}.old");
        rename($tmp, $out);
        system('rm -rf ' . escapeshellarg("{$out}.old"));
    } else {
        rename($tmp, $out);
    }
    $done ++;
    error_log(sprintf('%s: %d 頁，%.1f 秒', $gid, $pages, microtime(true) - $t0));
    if ($sleep) {
        sleep($sleep);
    }
}
error_log("完成 {$done} 冊，略過 {$skipped} 冊");
