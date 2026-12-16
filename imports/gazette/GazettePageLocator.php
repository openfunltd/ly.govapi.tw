<?php
/**
 * 公報發言 → PDF 頁次。
 *
 * gazette-txt/{公報編號}.txt 是整冊公報 PDF 轉出的文字（pdftotext），頁與頁之間有分頁符號 \f，
 * 每頁最後一行是印刷頁碼。對每則發言，用它開頭的文字在這冊裡往後找，找到的位置在第幾頁就是它的頁次：
 *   - page_start / page_end：印刷頁碼（PDF 下方印的頁碼，顯示給使用者看）
 *   - pdf_file / pdf_page：所在章節 PDF 的檔名與 PDF 內頁次（從 1 起算，給 #page= 用）
 *     章節 PDF 網址：https://ppg.ly.gov.tw/ppg/PublicationBulletinDetail/download/communique1/final/pdf/{卷}/{期}/{檔名}
 *     （卷、期就在檔名 LCIDC01_{卷3碼}{期2～3碼}{冊2碼}_{序號}.pdf 裡）
 *     沒有章節清單的冊（較舊的公報，立法院網站只有整冊 PDF）：pdf_file 是整冊 PDF LCIDC01_{公報編號}.pdf，pdf_page 是整冊 PDF 的頁次
 *
 * 比對時拿掉所有空白與每頁頁首「立法院公報 第 N 卷…」；先用前 80 字、再逐步縮短，只往後找（預算案常有重複句子，
 * 往回找會對到前面同樣的句子）。對不到的（「對。」「好。」這種短回答、發言者寫法跟公報不同）沿用前一則的頁次。
 */
class GazettePageLocator
{
    protected static $cache = [];

    protected static function norm($s)
    {
        return preg_replace('#[\s　]+#u', '', (string)$s);
    }

    /**
     * 載入一冊：回傳 ['text' => 去空白後的全文, 'pages' => [[起始位置, 印刷頁碼, PDF 頁次], ...], 'subs' => 章節]
     * 沒有 txt 回 null
     */
    public static function load($gazette_id)
    {
        if (array_key_exists($gazette_id, self::$cache)) {
            return self::$cache[$gazette_id];
        }
        if (count(self::$cache) > 20) {
            self::$cache = [];
        }
        $file = __DIR__ . "/gazette-txt/{$gazette_id}.txt";
        if (!preg_match('#^\d{7}$#', (string)$gazette_id) or !file_exists($file)) {
            return self::$cache[$gazette_id] = null;
        }
        $text = '';
        $pages = [];
        $diffs = [];
        foreach (explode("\f", file_get_contents($file)) as $i => $page) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $page)), 'strlen'));
            $printed = null;
            if ($lines and preg_match('#^\d{1,4}$#', end($lines))) {
                $printed = intval(end($lines));
                $diffs[] = ($i + 1) - $printed;
            }
            $body = preg_replace('#^\s*立法院公報\s*第\s*\d+\s*卷.*$#mu', '', $page);
            $pages[] = [strlen($text), $printed, $i + 1];
            $text .= self::norm($body);
        }
        // 頁尾沒有頁碼的頁（封面、目次、整頁表格）：用最常見的「PDF 頁次 − 印刷頁碼」推回去
        if ($diffs) {
            $mode = array_search(max($c = array_count_values($diffs)), $c);
            foreach ($pages as &$p) {
                if (is_null($p[1]) and $p[2] - $mode >= 1) {
                    $p[1] = $p[2] - $mode;
                }
            }
            unset($p);
        }
        $subs = [];
        $data_file = __DIR__ . "/gazette-data/{$gazette_id}.json";
        if (file_exists($data_file)) {
            foreach (json_decode(file_get_contents($data_file))->sub_documents ?? [] as $s) {
                if (!empty($s->pdf_url) and !empty($s->page_start)) {
                    $subs[] = ['file' => basename(parse_url($s->pdf_url, PHP_URL_PATH)), 'start' => intval($s->page_start)];
                }
            }
            usort($subs, fn($a, $b) => $a['start'] <=> $b['start']);
        }
        return self::$cache[$gazette_id] = ['text' => $text, 'pages' => $pages, 'subs' => $subs];
    }

    /**
     * 算頁次用到的輸入（整冊文字、章節清單）的指紋：import-speech 存在狀態檔，章節清單或整冊文字晚到時重匯
     */
    public static function fingerprint($gazette_id)
    {
        $txt = __DIR__ . "/gazette-txt/{$gazette_id}.txt";
        $data_file = __DIR__ . "/gazette-data/{$gazette_id}.json";
        $subs = [];
        if (file_exists($data_file)) {
            foreach (json_decode(file_get_contents($data_file))->sub_documents ?? [] as $s) {
                $subs[] = [$s->pdf_url ?? null, $s->page_start ?? null];
            }
        }
        return md5(json_encode([file_exists($txt) ? filesize($txt) : null, $subs]));
    }

    protected static function pageAt(array $pages, $pos)
    {
        $lo = 0;
        $hi = count($pages) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($pages[$mid][0] <= $pos) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $pages[$lo];
    }

    /** 印刷頁碼 → 章節 PDF 檔名與 PDF 內頁次（章節從那頁開始，取最後一個起始頁 <= 印刷頁碼的章節） */
    public static function subPage(array $subs, $printed)
    {
        $hit = null;
        foreach ($subs as $s) {
            if ($s['start'] <= $printed) {
                $hit = $s;
            }
        }
        return $hit ? [$hit['file'], $printed - $hit['start'] + 1] : [null, null];
    }

    /**
     * 公報編號跟這冊封面印的「第 N 卷第 M 期」對不上：開放資料編錯號的重複冊（例 1120752 其實是第 112 卷第 52 期 = 1125201，
     * 開放資料寫成 112 卷 7 期 52 冊），同一份紀錄會用兩個編號各匯一次。沒有整冊文字或封面找不到卷期時當作沒問題
     */
    public static function misnumbered($gazette_id)
    {
        static $memo = [];
        if (!array_key_exists($gazette_id, $memo)) {
            $memo[$gazette_id] = false;
            $file = __DIR__ . "/gazette-txt/{$gazette_id}.txt";
            if (preg_match('#^(\d{3})(\d{2,3})\d{2}$#', (string)$gazette_id, $id) and file_exists($file)
                and preg_match('#第\s*(\d+)\s*卷\s*第\s*(\d+)\s*期#u', (string)file_get_contents($file, false, null, 0, 3000), $m)) {
                $memo[$gazette_id] = [intval($m[1]), intval($m[2])] !== [intval($id[1]), intval($id[2])];
            }
        }
        return $memo[$gazette_id];
    }

    /** 沒有章節清單時：印刷頁碼 → 整冊 PDF 檔名與 PDF 頁次（整冊文字就是整冊 PDF 轉的，頁次一致） */
    public static function wholePage(array $pages, $gazette_id, $printed)
    {
        foreach ($pages as $p) {
            if ($p[1] == $printed) {
                return ["LCIDC01_{$gazette_id}.pdf", $p[2]];
            }
        }
        return [null, null];
    }

    /**
     * 幫一份公報文件（GazetteSpeechParser::build 的輸出）的每則填上 page_start/page_end/pdf_file/pdf_page。
     * $page_hint：這份文件在公報的起始印刷頁（從那頁開始找，避免對到同一冊前面的重複句子）
     * 回傳統計 ['hit' => 對到的則數, 'fill' => 沿用前後的則數]；沒有 txt 回 null（欄位維持原值）
     */
    public static function locate(array &$docs, $gazette_id, $page_hint = null)
    {
        $vol = self::load($gazette_id);
        if (!$vol) {
            return null;
        }
        $text = $vol['text'];
        $cur = 0;
        if ($page_hint) {
            foreach ($vol['pages'] as $p) {
                if ($p[1] === intval($page_hint)) {
                    $cur = $p[0];
                    break;
                }
            }
        }
        $stat = ['hit' => 0, 'fill' => 0];
        $found = [];
        foreach ($docs as $i => $d) {
            $t = self::norm($d['text']);
            $t2 = preg_replace('#^[^：]{1,12}：#u', '', $t);
            $lab = $d['speaker_raw'] ? self::norm($d['speaker_raw']) . '：' : '';
            $pos = false;
            $len = 0;
            foreach ([[$lab, $t, 80], ['', $t, 80], ['', $t2, 80], [$lab, $t, 25], ['', $t, 25], ['', $t2, 25], ['', $t2, 14]] as [$l, $s, $n]) {
                $key = $l . mb_substr($s, 0, $n);
                if (mb_strlen($key) < 6) {
                    continue;
                }
                $pos = strpos($text, $key, $cur);
                if ($pos !== false) {
                    $len = strlen($l);
                    break;
                }
            }
            if ($pos === false) {
                continue;
            }
            $cur = $pos;
            $start = self::pageAt($vol['pages'], $pos);
            // 結束頁：這則最後一段文字的位置（找不到就當同一頁）
            $end = $start;
            $tail = mb_substr($t, -20);
            if (mb_strlen($tail) >= 6) {
                $epos = strpos($text, $tail, $pos + $len);
                if ($epos !== false and $epos - $pos < strlen($t) * 2 + 2000) {
                    $end = self::pageAt($vol['pages'], $epos);
                }
            }
            $found[$i] = [$start[1], $end[1]];
            $stat['hit'] ++;
        }
        // 對不到的沿用前一則（文件開頭就對不到的用後面第一則）
        $prev = null;
        $first = $found ? reset($found) : null;
        foreach ($docs as $i => &$d) {
            if (isset($found[$i])) {
                [$ps, $pe] = $found[$i];
                $prev = $pe ?? $ps;
            } else {
                $ps = $pe = $prev ?? ($first[0] ?? null);
                if (is_null($ps)) {
                    continue;
                }
                $stat['fill'] ++;
            }
            if (is_null($ps)) {
                continue;
            }
            $d['page_start'] = $ps;
            $d['page_end'] = max($ps, $pe ?? $ps);
            [$d['pdf_file'], $d['pdf_page']] = $vol['subs'] ? self::subPage($vol['subs'], $ps) : self::wholePage($vol['pages'], $gazette_id, $ps);
        }
        unset($d);
        return $stat;
    }
}
