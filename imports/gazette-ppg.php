<?php
/**
 * 公報目錄從 ppg 公報網頁補齊（開放資料 41 有缺漏：整冊沒收、冊裡漏項目、修憲委員會整類沒收）。
 *
 * 1. 冊別清單：https://ppg.ly.gov.tw/ppg/api/v1/publication?queryType=0（每冊 id 如 115-92-01）
 * 2. 各冊網頁 gazette-detail-html/{gazette_id}.html（gazette.php 也會抓；這裡補抓開放資料沒有的冊，
 *    出版 30 天內的冊每天重抓一次，剛出版時網頁可能還沒列完）
 * 3. 網頁每一筆項目：分類（院會紀錄、委員會名、黨團協商…）、標題、頁次、PDF、WORD、會議影片（日期）。
 *    議程編號就是 PDF 檔名的編號（LCIDC01_1053601_00007.pdf → 1053601_00007），跟開放資料的 agendaNo 一致。
 * 4. 開放資料已有的議程不動；沒有的才寫一筆 source=ppg公報網頁 的議程。「附：本期委員發言紀錄索引」、目次不收（開放資料也不收）。
 *
 * 使用：
 *   php gazette-ppg.php              # 第 101 卷（2012）起
 *   year=2026 php gazette-ppg.php    # 只看 2026 年（第 115 卷）起的冊
 *   dry=1 php gazette-ppg.php        # 只列出會新增／修改的議程，不寫檔
 */

include(__DIR__ . '/../init.inc.php');
include(__DIR__ . '/Importer.php');

$dry = (bool)getenv('dry');
$min_year = getenv('year') ? intval(getenv('year')) - 1911 : 101;
$GZ = __DIR__ . '/gazette';

// ---- 1. 冊別清單（依出版日期新到舊，看到比 min_year 舊的就停） ----
$books = [];
for ($page = 1; ; $page ++) {
    $json = json_decode(Importer::getURL("https://ppg.ly.gov.tw/ppg/api/v1/publication?size=500&page={$page}&sortCode=01&queryType=0", 30));
    if (!$json or !$json->items) {
        break;
    }
    $older = false;
    foreach ($json->items as $item) {
        if (!preg_match('#^(\d+)-(\d+)-(\d+)$#', $item->id, $m)) {
            continue;
        }
        if (intval($m[1]) < $min_year) {
            $older = true;
            continue;
        }
        $gazette_id = sprintf('%03d%02d%02d', $m[1], $m[2], $m[3]);
        $books[$gazette_id] = [intval($m[1]), intval($m[2]), intval($m[3])];
    }
    if ($older or $page * 500 >= $json->totalItems) {
        break;
    }
    sleep(2);
}
error_log(count($books) . ' 冊');

// ---- 現有議程：開放資料的不動 ----
$existing = [];
foreach (glob("{$GZ}/gazette-agenda-data/*.json") as $f) {
    $a = json_decode(file_get_contents($f));
    $existing[$a->agenda_id] = $a;
}
$by_gazette = [];
foreach ($existing as $a) {
    if (($a->source ?? null) !== 'ppg公報網頁') {
        $by_gazette[$a->gazette_id][] = $a;
    }
}

// 網頁分類 → agendaType（依開放資料既有議程對照；委員會名、全院委員會等其他分類都是 3 委員會紀錄）
$section_type = [
    '院會紀錄' => 1, '國是論壇' => 2, '質詢事項' => 4, '議事錄' => 5, '勘誤' => 7, '黨團協商' => 8,
    '同意權之行使事項' => 9, '補刊' => 18, '附錄' => 19, '預備會議紀錄' => 24, '全院委員談話會紀錄' => 25,
];

// 沒有影片連結的公聽會：從公報全文（gazette-txt）同一場紀錄的標題（「…公聽會會議紀錄」，可能折成兩行）下面「時　　間　中華民國105年5月16日…」取日期。
// 同一場用標題「」裡的事由對；修憲委員會這種沒有事由的用「第○場」對
$hearing_dates = function ($gazette_id, $title) use ($GZ) {
    $txt_file = "{$GZ}/gazette-txt/{$gazette_id}.txt";
    if (!file_exists($txt_file) or strpos($title, '公聽會') === false) {
        return [];
    }
    $title = preg_replace('#\s+#u', '', $title);
    $keys = [];
    $no = preg_match('#公聽會[（(]?第(\d+)場#u', $title, $m) ? $m[1] : null;
    if (!$no and preg_match('#「(.+)」[^「」]*公聽會#u', $title, $m)) {
        preg_match_all('#「([^」]+)」#u', $m[0], $m);
        $keys = $m[1];
    }
    if (!$keys and !$no) {
        return [];
    }
    $lines = array_map(function ($l) {
        return preg_replace('#\s+#u', '', $l);
    }, explode("\n", str_replace("\x0c", '', file_get_contents($txt_file))));
    foreach ($lines as $i => $line) {
        $head = ($i > 0 ? $lines[$i - 1] : '') . $line;
        if (!preg_match('#公聽會.*紀錄$#u', $head)) {
            continue;
        }
        if ($keys) {
            foreach ($keys as $k) {
                if (strpos($head, "「{$k}」") === false) {
                    continue 2;
                }
            }
        } elseif (!preg_match('#公聽會[（(]?第(\d+)場[）)]?(會議)?紀錄$#u', $head, $mm) or $mm[1] != $no) {
            continue;
        }
        for ($j = $i + 1; $j < min($i + 6, count($lines)); $j ++) {
            if (strpos($lines[$j], '時間') !== 0) {
                continue;
            }
            preg_match_all('#(\d+)年(\d+)月(\d+)日#u', $lines[$j], $mm, PREG_SET_ORDER);
            return array_map(function ($d) {
                return sprintf('%04d-%02d-%02d', 1911 + $d[1], $d[2], $d[3]);
            }, $mm);
        }
    }
    return [];
};

// 同一期分好幾冊時，續冊（例：教育及文化委員會第18次會議…（第三冊））網頁沒有影片連結，日期用同一期「其他冊」同一場會議的；
// 標題要有「第○次…會議」才比（只寫「教育及文化委員會會議」的是不同場）
$sibling_dates = function ($com_year, $com_volume, $agenda_id, $title) use (&$existing) {
    if (!preg_match('#^(.*?第\d+次(全體委員|聯席)?會議)#u', preg_replace('#\s+#u', '', $title), $m)) {
        return [];
    }
    $key = $m[1];
    $gazette_id = substr($agenda_id, 0, strpos($agenda_id, '_'));
    foreach ($existing as $a) {
        if ($a->gazette_id !== $gazette_id and $a->comYear == $com_year and $a->comVolume == $com_volume
            and !empty($a->meetingDate) and strpos(preg_replace('#\s+#u', '', $a->subject), $key) === 0) {
            return (array)$a->meetingDate;
        }
    }
    return [];
};

// 網頁 → 項目
$parse_items = function ($html) {
    $html = preg_replace('#<!--.*?-->#s', '', $html);
    $parts = preg_split('#<h3 class="fs-4 text-goldtan">(.*?)</h3>#s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $items = [];
    for ($k = 1; $k < count($parts); $k += 2) {
        $section = trim(html_entity_decode(strip_tags($parts[$k])));
        $chunks = preg_split('#<span class="card-title fs-6 fw-bolder">#', $parts[$k + 1]);
        array_shift($chunks);
        foreach ($chunks as $chunk) {
            if (!preg_match('#<span title="(.*?)"\s*>#s', $chunk, $m)) {
                continue;
            }
            $item = [
                'section' => $section,
                'title' => trim(html_entity_decode($m[1], ENT_QUOTES)),
                'pages' => null, 'no' => null, 'docs' => [], 'dates' => [],
            ];
            if (preg_match('#<span class="text-grey mb-1">\s*(\d+)(?:-(\d+))?頁#', $chunk, $m)) {
                $item['pages'] = [intval($m[1]), intval($m[2] ?: $m[1])];
            }
            if (preg_match('#/LCIDC01_\d+_(\d+)\.pdf#', $chunk, $m)) {
                $item['no'] = intval($m[1]);
            }
            preg_match_all('#/communique1/work/(\d+)/(\d+)/(LCIDC01_\d+_\d+\.doc)"#', $chunk, $mm, PREG_SET_ORDER);
            foreach ($mm as $d) {
                // 跟開放資料同一種網址
                $item['docs'][] = "https://ppg.ly.gov.tw/ppg/download/communique1/work/{$d[1]}/{$d[2]}/{$d[3]}";
            }
            $item['docs'] = array_values(array_unique($item['docs']));
            preg_match_all('#Querydate=(\d{4})(\d{2})(\d{2})&#', $chunk, $mm, PREG_SET_ORDER);
            foreach ($mm as $d) {
                $item['dates'][] = "{$d[1]}-{$d[2]}-{$d[3]}";
            }
            $item['dates'] = array_values(array_unique($item['dates']));
            sort($item['dates']);
            $items[] = $item;
        }
    }
    return $items;
};

// ---- 2～4. 各冊 ----
$added = $updated = $fetched = 0;
foreach ($books as $gazette_id => list($com_year, $com_volume, $com_book)) {
    $detail_file = "{$GZ}/gazette-detail-html/{$gazette_id}.html";
    $gazette_file = "{$GZ}/gazette-data/{$gazette_id}.json";
    $published_at = file_exists($gazette_file) ? (json_decode(file_get_contents($gazette_file))->published_at ?? null) : null;
    $recent = (!$published_at || strtotime($published_at) > time() - 30 * 86400);
    if (!file_exists($detail_file) or filesize($detail_file) < 1000
        or ($recent and filemtime($detail_file) < time() - 86400)) {
        $url = sprintf("https://ppg.ly.gov.tw/ppg/publications/official-gazettes/%03d/%02d/%02d/details", $com_year, $com_volume, $com_book);
        try {
            $content = Importer::getURL($url, 30);
        } catch (Exception $e) {
            error_log("抓不到 {$url}");
            continue;
        }
        if (!$dry) {
            file_put_contents($detail_file, $content);
        }
        $fetched ++;
        sleep(2);
    } else {
        $content = file_get_contents($detail_file);
    }

    // 開放資料沒有的冊：補 gazette
    if (!file_exists($gazette_file)) {
        $gazette = ['comYear' => $com_year, 'comVolume' => $com_volume, 'comBookId' => $com_book, 'published_at' => null,
            'pdf_url' => sprintf('https://ppg.ly.gov.tw/ppg/PublicationOfficialGazettes/download/communique1/final/pdf/%d/%02d/LCIDC01_%03d%02d%02d.pdf', $com_year, $com_volume, $com_year, $com_volume, $com_book)];
        if (preg_match('#出版日期.*?(\d{3})年(\d{1,2})月(\d{1,2})日#su', $content, $m)) {
            $gazette['published_at'] = sprintf('%04d-%02d-%02d', 1911 + $m[1], $m[2], $m[3]);
        }
        error_log("補公報 {$gazette_id} " . json_encode($gazette));
        if (!$dry) {
            file_put_contents($gazette_file, json_encode($gazette, JSON_UNESCAPED_UNICODE));
            Elastic::dbBulkInsert('gazette', $gazette_id, $gazette);
        }
    }

    // 屆期、會期：同一冊開放資料的議程，沒有就找同卷同期的其他冊，再沒有就用日期推屆、會期留空
    $base = $by_gazette[$gazette_id][0] ?? null;
    if (!$base) {
        foreach ($by_gazette as $gid => $list) {
            if (substr($gid, 0, 5) === substr($gazette_id, 0, 5) and strlen($gid) == strlen($gazette_id)) {
                $base = $list[0];
                break;
            }
        }
    }

    foreach ($parse_items($content) as $item) {
        if (!$item['no'] or !$item['pages'] or strpos($item['title'], '發言紀錄索引') !== false) {
            continue;
        }
        $agenda_id = sprintf('%s_%05d', $gazette_id, $item['no']);
        $old = $existing[$agenda_id] ?? null;
        if ($old and ($old->source ?? null) !== 'ppg公報網頁') {
            continue;  // 開放資料有
        }
        $dates = $item['dates'] ?: $hearing_dates($gazette_id, $item['title']) ?: $sibling_dates($com_year, $com_volume, $agenda_id, $item['title']);
        if ($base) {
            $term = intval($base->term);
            $session_period = $base->sessionPeriod;
            $select_term = $base->selectTerm ?? null;
        } else {
            $term = LYLib::termByDate($dates[0] ?? ($published_at ?: sprintf('%04d-06-01', 1911 + $com_year)));
            $session_period = null;
            $select_term = null;
        }
        $agenda = [
            'comYear' => $com_year,
            'comVolume' => $com_volume,
            'comBookId' => $com_book,
            'term' => $term,
            'sessionPeriod' => $session_period,
            'sessionTimes' => null,
            'meetingTimes' => null,
            'agendaNo' => $item['no'],
            'agendaType' => $section_type[$item['section']] ?? 3,
            'meetingDate' => $dates,
            'subject' => $item['title'],
            'pageStart' => $item['pages'][0],
            'pageEnd' => $item['pages'][1],
            'selectTerm' => $select_term,
            'agenda_id' => $agenda_id,
            'gazette_id' => $gazette_id,
            'source' => 'ppg公報網頁',
            'section' => $item['section'],
            'docUrls' => $item['docs'],
        ];
        $data_file = "{$GZ}/gazette-agenda-data/{$agenda_id}.json";
        $new_json = json_encode($agenda, JSON_UNESCAPED_UNICODE);
        if (file_exists($data_file) and file_get_contents($data_file) === $new_json) {
            continue;
        }
        if ($old) {
            $updated ++;
        } else {
            $added ++;
        }
        error_log(sprintf("%s %s p%d-%d [%s] %s %s", $old ? '更新' : '新增', $agenda_id, $item['pages'][0], $item['pages'][1],
            $item['section'], implode(',', $dates), mb_substr($item['title'], 0, 40)));
        if (!$dry) {
            file_put_contents($data_file, $new_json);
            Elastic::dbBulkInsert('gazette_agenda', $agenda_id, $agenda);
            $existing[$agenda_id] = json_decode($new_json);
        }
    }
}
if (!$dry) {
    Elastic::dbBulkCommit();
}
error_log("抓網頁 {$fetched} 冊；議程新增 {$added}、更新 {$updated}");
