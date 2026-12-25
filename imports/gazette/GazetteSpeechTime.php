<?php
/**
 * 把 align-speech-time.py 的對齊結果（speech-time-align/{lcidc}.json）套到公報發言上。
 *
 * - 對到的發言（block_line-block_part 相同、文字 md5 相同）：time_start 改成逐字稿裡的時間，time_source=ai-transcript，
 *   video 指向那支 Full 與秒數。
 * - 沒對到的「發言／主席程序／宣讀表決」：在前後兩個對到的點之間依字數內插（time_source=interpolated）；
 *   第一個對到的點之前用第一個點、最後一個之後用最後一個點。
 * - 公報時鐘戳記（gazette-clock）與 Clip 起點（clip）是另外的可靠來源：沒對到的不動；對到的改用 AI 時間（精確到秒），
 *   原本的時間留在 rule_time／rule_time_source。
 * 一份文件一個點都沒對到就完全不動（維持 parser 原本的時間）。
 */
class GazetteSpeechTime
{
    const SPOKEN = ['發言', '主席程序', '宣讀表決'];

    public static function path($lcidc_id)
    {
        return __DIR__ . "/speech-time-align/{$lcidc_id}.json";
    }

    /** 對齊結果；沒有檔案回傳 null */
    public static function load($lcidc_id)
    {
        $f = self::path($lcidc_id);
        if (!file_exists($f)) return null;
        $d = json_decode(file_get_contents($f), true);
        return ($d and !empty($d['items'])) ? $d : null;
    }

    /** 對齊結果的指紋：import-speech 的狀態檔記下來，結果有變才重匯 */
    // 套用規則改版就改 RULE，所有有對齊結果的文件會重匯（2：公報時鐘戳記也當內插錨點，2026-12-25）
    const RULE = 2;

    public static function fingerprint($align)
    {
        return $align ? md5(self::RULE . json_encode($align['items'])) : '';
    }

    public static function iso($ts)
    {
        return gmdate('Y-m-d\TH:i:s', $ts + 8 * 3600) . '+08:00';
    }

    public static function findFull($fulls, $ts)
    {
        foreach ($fulls as $full) {
            $s = strtotime($full['start']); $e = strtotime($full['end']);
            if ($s < 946684800 or $e <= $s) continue;
            if ($ts >= $s and $ts <= $e) {
                return ['ivod_id' => intval($full['id']), 'offset' => $ts - $s];
            }
        }
        return null;
    }

    /** 回傳 ['ai' => 對到的則數, 'interpolated' => 內插的則數] */
    public static function apply(array &$docs, $align, $fulls)
    {
        $stat = ['ai' => 0, 'interpolated' => 0];
        if (!$align) return $stat;
        $anchors = [];   // docs 索引 → epoch
        foreach ($docs as $i => &$d) {
            $key = ($d['block_line'] ?? '') . '-' . intval($d['block_part'] ?? 0);
            $it = $align['items'][$key] ?? null;
            if (!$it or substr(md5($d['text']), 0, 10) !== ($it['h'] ?? '')) continue;
            $ts = strtotime($it['t']);
            if (in_array($d['time_source'] ?? null, ['gazette-clock', 'clip'])) {
                // 公報時鐘／Clip 起點被 AI 時間取代時留一份：align-speech-time.py 用來限制對齊範圍（主席制式句不能對到戳記之外）
                $d['rule_time'] = $d['time_start'];
                $d['rule_time_source'] = $d['time_source'];
            }
            $d['time_start'] = self::iso($ts);
            $d['time_source'] = 'ai-transcript';
            $d['video'] = ['ivod_id' => intval($it['ivod_id']), 'offset' => intval($it['offset'])];
            $anchors[$i] = $ts;
            $stat['ai'] ++;
        }
        unset($d);
        if (!$anchors) return $stat;
        // 沒對到 AI 的公報時鐘戳記也當內插的錨點：只用 AI 點內插時，主席「現在依登記順序發言，首先請蔡其昌委員」
        // 會內插到下一則蔡其昌戳記（11:22）之後（院會-11-1-15 1134701_00002 第 92 則變 11:33）
        foreach ($docs as $i => $d) {
            if (!isset($anchors[$i]) and ($d['time_source'] ?? null) === 'gazette-clock' and !empty($d['time_start'])) {
                $anchors[$i] = strtotime($d['time_start']);
            }
        }
        ksort($anchors);

        // 累計字數（只算口說的），內插用
        $cum = []; $c = 0;
        foreach ($docs as $i => $d) {
            $cum[$i] = $c;
            if (in_array($d['kind'], self::SPOKEN)) $c += intval($d['chars'] ?? 0);
        }
        $idx = array_keys($anchors);
        foreach ($docs as $i => &$d) {
            if (isset($anchors[$i]) or !in_array($d['kind'], self::SPOKEN)) continue;
            if (in_array($d['time_source'] ?? null, ['gazette-clock', 'clip'])) continue;
            $k = 0;
            while ($k < count($idx) and $idx[$k] < $i) $k ++;
            $a = $k > 0 ? $idx[$k - 1] : null;
            $b = $k < count($idx) ? $idx[$k] : null;
            if (!is_null($a) and !is_null($b) and $anchors[$b] > $anchors[$a] and $cum[$b] > $cum[$a]) {
                $ts = intval(round($anchors[$a] + ($anchors[$b] - $anchors[$a]) * ($cum[$i] - $cum[$a]) / ($cum[$b] - $cum[$a])));
            } else {
                $ts = !is_null($a) ? $anchors[$a] : $anchors[$b];
            }
            $d['time_start'] = self::iso($ts);
            $d['time_source'] = 'interpolated';
            $d['video'] = self::findFull($fulls, $ts);
            $stat['interpolated'] ++;
        }
        unset($d);
        return $stat;
    }
}
