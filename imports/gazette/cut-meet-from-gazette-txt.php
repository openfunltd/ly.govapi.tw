<?php
/**
 * 第 7 屆以前沒有公報章節 doc（agenda-tikahtml）：從整冊公報文字（gazette-txt）切出每場會議的紀錄，
 * 重排成一段一個 <p> 的 HTML，給 import-speech.php 當成公報子文件匯入發言。
 *
 * 用法：php cut-meet-from-gazette-txt.php term=7 [src=gazette-meet 目錄] [out=輸出目錄]
 * 輸入：restore-meet-from-gazette.py 的輸出（term{屆}-occ.jsonl 內文標題、term{屆}-meets.jsonl 會議、term{屆}-agendas.jsonl 目次）
 * 輸出：gztxt-html/{公報編號}_T{序號}.html，gztxt-html/index-{屆}.json（文件編號 → 會議代碼、公報編號、起始印刷頁碼、日期）
 *
 * 切法：從這場會議的紀錄標題切到下一場會議的紀錄標題（或書末「本期委員發言紀錄索引」），
 * 但不超過目次列的這場會議的最後一頁（黨團協商後面常接沒有標題的其他紀錄）。
 * 內文沒有自己標題的會議（接在前一份協商後面的黨團協商、補刊）照目次列的 PDF 頁切（index 記 by_toc）。
 * 一個標題寫兩場會議（委員會全體會議＋聯席會議）時同一份文件掛兩場（index 的 meet_ids）。
 * 會議紀錄裡宣讀的上次議事錄（標題也是「…議事錄」）不是邊界，跟第 8 屆以後的章節 doc 一樣留在紀錄裡。
 *
 * 重排：pdftotext -layout 的縮排，開頭 1 個空白是上一段的續行，2 個以上是新段落；頂格、上一行沒有句尾標點也夠長的也是續行。
 * 有些頁續行縮排 4、新段落 5（整頁沒有縮排 1 的行）：取這頁最常見的縮排當續行縮排，另外上一行沒排滿、
 * 上一行句末標點接條列開頭（「三、」「(二)」「第五條」）或「某某：」、頂格的時間地點等欄位行，都是新段落。
 * 被拆成好幾行的頁首（「立法院公報」「第97卷第16期」）略過。
 * 段首「某某：」不像發言者（「審查會：」「（照案通過）第二條…：」等條文對照表、函的內容）就把整段的冒號換成「︰」，免得被當成發言。
 */
include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/GazettePageLocator.php');

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    [$k, $v] = array_pad(explode('=', $a, 2), 2, null);
    $opts[$k] = $v;
}
$term = intval($opts['term'] ?? 0);
if (!$term) {
    throw new Exception('用法：php cut-meet-from-gazette-txt.php term=7 [src=gazette-meet 目錄]');
}
$src = $opts['src'] ?? __DIR__ . '/gazette-meet';
$out = $opts['out'] ?? __DIR__ . '/gztxt-html';
if (!file_exists($out)) mkdir($out, 0775, true);

// 比對標題用：去掉空白；還原會議的標題已統一寫法（gazette_meet.py head_norm()：國字會次→數字、半形括號→全形），
// 公報內文也照同樣規則轉，兩邊才對得上
$CN = ['一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9, '十' => 10];
$norm = function ($s) use ($CN) {
    $s = preg_replace('/[\s　]+/u', '', $s);
    $s = preg_replace_callback('/第([一二三四五六七八九十]{1,3})次/u', function ($m) use ($CN) {
        $t = preg_split('//u', $m[1], -1, PREG_SPLIT_NO_EMPTY);
        if (count($t) == 1) $n = $CN[$t[0]];
        elseif ($t[0] == '十') $n = 10 + $CN[$t[1]];
        else $n = $CN[$t[0]] * 10 + (count($t) == 3 ? $CN[$t[2]] : 0);
        return "第{$n}次";
    }, $s);
    return str_replace(['(', ')'], ['（', '）'], $s);
};

// 目次：公報目錄編號 → 「公報編號:PDF 頁:body」（黨團協商等另外產生的會議，來源記的是目錄編號）
$agenda_page = [];
$agenda_rows = [];
foreach (file("{$src}/term{$term}-agendas.jsonl") as $l) {
    $a = json_decode($l);
    $agenda_rows[] = $a;
    if ($a->PDF頁[0] ?? null) $agenda_page[$a->公報議程編號] = "{$a->公報編號}:{$a->PDF頁[0]}:body";
}
// 另外產生的會議（公聽會、黨團協商、預算審查、談話會）在 occ 沒有會議代碼，用 meets 的來源對回
$by_src = [];
$meet_dates = [];
foreach (file("{$src}/term{$term}-meets.jsonl") as $l) {
    $m = json_decode($l);
    foreach ($m->來源 ?? [] as $s) $by_src[$agenda_page[$s] ?? $s] = $m->會議代碼;
    $meet_dates[$m->會議代碼] = $m->日期 ?? [];
}
// 目次裡這場會議在這冊的最後一頁（PDF 頁）
// 院會紀錄的目錄列（報告事項、各討論事項、臨時提案、國是論壇、質詢事項）沒對到會議的，沿用同一冊上一列院會紀錄的會議
// （例：0977501 有秘密會議，目錄用「壹、」「貳、」編號，「貳、…第14次會議紀錄」之後的列都沒對到，院會-7-2-14 只切到第 31 頁）
$toc_end = [];
$prev_plenary = [];
foreach ($agenda_rows as $a) {
    $code = $a->會議代碼 ?: ($by_src[$agenda_page[$a->公報議程編號] ?? ''] ?? null);
    if (strpos($a->案由, '發言紀錄索引') !== false) continue;     // 書末索引不屬於任何會議
    if (($a->分類 ?? null) == '院會紀錄') {
        if (!$code and isset($prev_plenary[$a->公報編號])) $code = $prev_plenary[$a->公報編號];
        if ($code) $prev_plenary[$a->公報編號] = $code;
    }
    if ($code and ($a->PDF頁[1] ?? null)) {
        $toc_end[$a->公報編號][$code] = max($toc_end[$a->公報編號][$code] ?? 0, $a->PDF頁[1]);
    }
}
// 每冊的會議紀錄標題（內文、kind=紀錄）
$heads = [];
foreach (file("{$src}/term{$term}-occ.jsonl") as $l) {
    $o = json_decode($l);
    if ($o->位置 != 'body' or $o->kind != '紀錄') continue;
    if (!$o->會議代碼) $o->會議代碼 = $by_src["{$o->gid}:{$o->page}:body"] ?? null;
    if ($o->會議代碼) $heads[$o->gid][] = $o;
}

function book_lines($gid)
{
    $lines = [];
    foreach (explode("\f", file_get_contents(__DIR__ . "/gazette-txt/{$gid}.txt")) as $i => $page) {
        foreach (explode("\n", $page) as $line) $lines[] = [$i + 1, rtrim($line)];
    }
    return $lines;
}

// 標題在第幾行：標題那頁（或下一頁）從某行開始連接 1～3 行（去空白）等於標題
function find_title($lines, $page, $title)
{
    global $norm;
    $t = $norm($title);
    foreach ($lines as $i => [$p, $line]) {
        if ($p < $page or $p > $page + 1 or trim($line) === '') continue;
        $acc = '';
        for ($j = $i; $j < $i + 3 and isset($lines[$j]); $j++) {
            $x = $norm($lines[$j][1]);
            if ($j == $i) $x = preg_replace('/^[一二三四五六七八九十壹貳參肆伍陸柒捌玖拾]+、(?=立法院第)/u', '', $x);
            $acc .= $x;
            if ($acc === $t) return $i;
            if (strpos($t, $acc) !== 0) break;
        }
    }
    return null;
}

// 段首「某某：」的某某像不像發言者：有標點、數字、括號，太長，或是文件欄位名稱（審查會、說明、決議…）就不像
function is_speaker($x)
{
    if (preg_match('/[，。、；（）()「」『』\d０-９︰:．.]/u', $x) and !preg_match('/^[\x{4e00}-\x{9fff}]+．[\x{4e00}-\x{9fff}]+/u', $x)) return false;
    if (mb_strlen($x) > 14 or (mb_strlen($x) < 3 and $x !== '主席')) return false;
    // 條文對照表、表格的欄位內容：「司法院草案條文」「第二條本署掌理下列事項」「審查會通過」「研議中」「委員王進士等」
    if (preg_match('/下列|如下|如左|條文|通過|基金|決議|名稱|時間|地點|主張|簽署|協商|中$|^第.+條|^本(法|案|院|會|部|署)|^但|^委員.+等$/u', $x)) return false;
    return !preg_match('/^(審查會|審查意見|說明|決議|決定|案由|理由|提案人|連署人|附註|備註|主旨|辦法|結論|項目|註|附件|事由|議題|題綱|日期|時間|地點|名稱|發言者|記錄|紀錄|主辦單位|協辦單位|議程|宣讀|報告|列席人員|出席人員|處理情形|辦理情形|查照|復議|受文者|副本|正本|發文日期|發文字號|檢送|討論事項|報告事項|審查結果|審查經過|修正理由|現行條文|修正條文|條文|增訂條文|本院同意|答復|質詢|附表|表決結果|贊成|反對|棄權|贊成者|反對者|棄權者|.{0,6}(提案|意見|條例|法|草案|規定|條|款|項|目|表|案|會議|機關|單位))$/u', $x);
}

function reflow($lines)
{
    // 續行的縮排每冊不一定：多數是 1 個空白（新段落 2 個以上），有些冊續行 4 個、新段落 5 個（例：0990503 黨團協商）。
    // 一頁裡有 3 行以上縮排 1 的，就是一般排法（續行 1、新段落 2 以上）；整頁沒有縮排 1 的（同一份文件也會兩種混用），
    // 取這頁縮排 2～6 裡最常見的當續行縮排（要有 5 行以上），比它多的是新段落
    // 頁首（「立法院公報 第97卷 第16期 院會紀錄」，有時被拆成好幾行）、頁碼
    $skip = fn($line) => trim($line) === '' or preg_match('/^\s*立法院公報\s*第\s*\d+\s*卷/u', $line) or preg_match('/^\s*\d{1,4}\s*$/u', $line)
        or preg_match('/^(立法院公報|第\d+卷第\d+期|院會紀錄|委員會紀錄|黨團協商會議紀錄|第\d+卷第\d+期(院會紀錄|委員會紀錄|黨團協商會議紀錄))$/u', preg_replace('/\s+/u', '', $line));
    $cnt = [];
    foreach ($lines as [$p, $line]) {
        if ($skip($line)) continue;
        $n = strlen($line) - strlen(ltrim($line, ' '));
        if ($n > 0 and $n <= 6) $cnt[$p][$n] = ($cnt[$p][$n] ?? 0) + 1;
    }
    $cont_indent = [];
    foreach ($cnt as $p => $c) {
        if (($c[1] ?? 0) >= 3) continue;
        unset($c[1]);
        arsort($c);
        $k = array_key_first($c);
        if ($k and $c[$k] >= 5) $cont_indent[$p] = $k;
    }
    // 這種排法新段落常跟續行同樣縮排，只能看上一行：中文排版段落中間的行都排滿，上一行沒排滿（行尾比這頁最右邊的行尾少 3 個中文字以上）就是段落結束
    $width = [];
    foreach ($lines as [$p, $line]) {
        if (!isset($cont_indent[$p]) or $skip($line)) continue;
        $width[$p] = max($width[$p] ?? 0, mb_strwidth(rtrim($line)));   // 行尾所在的欄（中文 2、英數 1，含縮排）
    }
    $paras = [];
    $prev = '';
    $prev_p = null;
    $prev_w = 0;
    foreach ($lines as [$p, $line]) {
        if ($skip($line)) continue;
        preg_match('/^( *)/', $line, $m);
        $indent = strlen($m[1]);
        $ci = $cont_indent[$p] ?? 1;
        // 中文字之間的排版空白去掉（英文字之間的保留）
        $text = preg_replace('/(?<![A-Za-z])[ \t]+|[ \t]+(?![A-Za-z])/u', '', trim($line));
        // 頂格的欄位行（時間、地點、主持人…）一定是新段落
        $field = $indent == 0 && preg_match('/^(時間|地點|主席|主持人|協商主題|出席|列席|請假|記錄|紀錄|秘書長|散會)/u', $text);
        // 上一行以句號、冒號等結尾，這一行又是條列開頭（「三、」「(二)」「16.」「第五條」）也是新段落
        $ended = isset($cont_indent[$p]) && (($prev_p === $p && $prev_w <= ($width[$p] ?? 0) - 6)
            || (preg_match('/[。：︰；！？」）)]$/u', $prev) && preg_match('/^([（(]?[一二三四五六七八九十]+[、）)]|[（(][\d０-９]+[）)]|[\d０-９]+[\.．、]|第[一二三四五六七八九十百]+條)/u', $text))
            || (preg_match('/[。！？」）)…]$/u', $prev) && preg_match('/^[^：，、。；\s]{2,20}[：︰]/u', $text)));   // 「主席：」「程序委員會意見：」
        $cont = ($paras && !$field && !$ended && ($indent == $ci || ($indent == 0 && !preg_match('/^[^：，、。；\s]{2,20}：/u', $text)
            && !preg_match('/[。！？：」）]$/u', $prev) && mb_strlen($prev) >= 20)));
        if ($cont) {
            $paras[count($paras) - 1] .= $text;
        } else {
            $paras[] = $text;
            $i = count($paras) - 1;
            if ($i > 0 and preg_match('/^([^：]{1,40})：/u', $paras[$i - 1], $mm) and !is_speaker($mm[1])) {
                $paras[$i - 1] = str_replace('：', '︰', $paras[$i - 1]);
            }
        }
        $prev = $text;
        $prev_p = $p;
        $prev_w = mb_strwidth(rtrim($line));
    }
    $i = count($paras) - 1;
    if ($i >= 0 and preg_match('/^([^：]{1,40})：/u', $paras[$i], $mm) and !is_speaker($mm[1])) {
        $paras[$i] = str_replace('：', '︰', $paras[$i]);
    }
    return $paras;
}

$index = [];
$stat = ['冊' => 0, '標題' => 0, '找不到標題' => 0, '文件' => 0];
foreach ($heads as $gid => $list) {
    if (!file_exists(__DIR__ . "/gazette-txt/{$gid}.txt")) continue;
    $stat['冊']++;
    $lines = book_lines($gid);
    $vol = GazettePageLocator::load($gid);
    $printed = [];
    foreach ($vol['pages'] ?? [] as $p) $printed[$p[2]] = $p[1];
    $pos = [];
    $seen = [];
    foreach ($list as $h) {
        // 同一個標題出現兩次：toc 與 body 重複，或一個標題寫兩場會議（「…第10次全體委員會議、…第1次聯席委員會議紀錄」，
        // occ 拆成兩筆）→ 同一份文件掛兩場會議
        if (isset($seen["{$h->page}:{$h->title}"])) {
            $k = $seen["{$h->page}:{$h->title}"];
            if ($k !== false and !in_array($h->會議代碼, $pos[$k][1])) $pos[$k][1][] = $h->會議代碼;
            continue;
        }
        $seen["{$h->page}:{$h->title}"] = false;
        $stat['標題']++;
        $i = find_title($lines, $h->page, $h->title);
        if (is_null($i)) {
            $stat['找不到標題']++;
            error_log("找不到標題 {$gid} p{$h->page} {$h->title}");
            continue;
        }
        $seen["{$h->page}:{$h->title}"] = count($pos);
        $pos[] = [$i, [$h->會議代碼], $h];
    }
    foreach ($lines as $i => [$p, $line]) {
        if (preg_match('/^\s*本期委員發言紀錄索引\s*$/u', $line)) $pos[] = [$i, [], null];
    }
    usort($pos, fn($a, $b) => $a[0] <=> $b[0]);
    $seq = 0;
    foreach ($pos as $k => [$i, $codes, $h]) {
        if (!$codes) continue;
        $code = $codes[0];
        $end = $pos[$k + 1][0] ?? count($lines);
        $last = max(array_map(fn($c) => $toc_end[$gid][$c] ?? 0, $codes)) ?: null;
        // 目次的結束頁不含跟下一場共用的那一頁（下一場的標題在頁中間）：下一場的標題就在結束頁的下一頁時切到標題為止
        if ($last and !(isset($lines[$end]) and $lines[$end][0] <= $last + 1)) {
            for ($j = $i; $j < $end; $j++) {
                if ($lines[$j][0] > $last) {
                    $end = $j;
                    break;
                }
            }
        }
        if ($end <= $i) continue;
        $paras = reflow(array_slice($lines, $i, $end - $i));
        $seq++;
        $id = sprintf('%s_T%02d', $gid, $seq);
        $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>';
        foreach ($paras as $para) $html .= '<p>' . htmlspecialchars($para, ENT_QUOTES, 'UTF-8') . "</p>\n";
        file_put_contents("{$out}/{$id}.html", $html . '</body></html>');
        $index[$id] = [
            'meet_id' => $code,
            'meet_ids' => $codes,
            'gazette_id' => $gid,
            'title' => $h->title,
            'pdf_page_start' => $lines[$i][0],
            'pdf_page_end' => $lines[$end - 1][0],
            'page_start' => $printed[$lines[$i][0]] ?? null,
            'page_end' => $printed[$lines[$end - 1][0]] ?? null,
            'date' => ($h->日期 ?? null) ?: ($meet_dates[$code] ?? []),
        ];
        $stat['文件']++;
    }
}
// 內文沒有自己標題的會議（院長召集的黨團協商常接在前一份協商紀錄後面、補刊）：照目次列的 PDF 頁切
$covered = [];
foreach ($index as $row) foreach ($row['meet_ids'] as $c) $covered[$c] = true;
$fallback = [];
foreach ($agenda_rows as $a) {
    $code = $a->會議代碼 ?: ($by_src[$agenda_page[$a->公報議程編號] ?? ''] ?? null);
    if (!$code or isset($covered[$code]) or !isset($meet_dates[$code])) continue;
    [$p1, $p2] = $a->PDF頁 + [null, null];
    if (!$p1 or !$p2 or $p2 < $p1) continue;      // 目次頁碼印錯（例：0983001 教育及文化委員會第20次 250～249）
    $fallback[$a->公報編號][] = [$code, $p1, $p2, $a->案由];
}
foreach ($fallback as $gid => $rows) {
    if (!file_exists(__DIR__ . "/gazette-txt/{$gid}.txt")) continue;
    $lines = book_lines($gid);
    $vol = GazettePageLocator::load($gid);
    $printed = [];
    foreach ($vol['pages'] ?? [] as $p) $printed[$p[2]] = $p[1];
    $seq = count(array_filter(array_keys($index), fn($k) => str_starts_with($k, "{$gid}_T")));
    foreach ($rows as [$code, $p1, $p2, $title]) {
        $sel = array_keys(array_filter($lines, fn($x) => $x[0] >= $p1 and $x[0] <= $p2));
        if (!$sel) continue;
        $i = $sel[0];
        $end = end($sel) + 1;
        $paras = reflow(array_slice($lines, $i, $end - $i));
        $seq++;
        $id = sprintf('%s_T%02d', $gid, $seq);
        $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>';
        foreach ($paras as $para) $html .= '<p>' . htmlspecialchars($para, ENT_QUOTES, 'UTF-8') . "</p>\n";
        file_put_contents("{$out}/{$id}.html", $html . '</body></html>');
        $index[$id] = [
            'meet_id' => $code, 'meet_ids' => [$code], 'gazette_id' => $gid, 'title' => $title, 'by_toc' => true,
            'pdf_page_start' => $p1, 'pdf_page_end' => $p2,
            'page_start' => $printed[$p1] ?? null, 'page_end' => $printed[$p2] ?? null,
            'date' => $meet_dates[$code] ?? [],
        ];
        $stat['照目次頁切'] = ($stat['照目次頁切'] ?? 0) + 1;
        $stat['文件']++;
        $covered[$code] = true;
    }
}
ksort($index);
file_put_contents("{$out}/index-{$term}.json", json_encode($index, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo json_encode($stat, JSON_UNESCAPED_UNICODE), "\n";
