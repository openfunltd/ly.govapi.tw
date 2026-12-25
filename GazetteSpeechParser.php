<?php

/**
 * 公報發言索引（speech index）第二階段：把一份公報子文件（LCIDC01_*.doc 的 tikahtml）切成「一次發言」一筆。
 *
 * 原則（2026-11-03 定案，見 PLAN.md「規劃中：會議屬性欄位與公報發言索引」）：
 * - 公報每個字都要落在某個 block，發言者可以是空的；所以全文搜尋在這一階段就有。
 *   例外：分冊排版標記「（前接第三冊）」不是內容，拿掉。
 * - 單位是「一次發言」不是「一句」。切分沿用 GazetteTranscriptParser::parse() 的 block。
 * - 區塊種類（kind）和發言者分開存：發言／主席程序／附件／議事錄／宣讀表決／標題。
 * - 時間先填規則就能確定的兩種來源：公報時鐘戳記（gazette-clock）與 Clip 起訖（clip），其他 block 用前一個
 *   錨點（interpolated）。ASR 對齊之後另外補，更新同一批欄位。
 */
class GazetteSpeechParser
{
    const VERSION = 8; // 8: 續冊（沒有時間行）的時鐘戳記用公報目錄日期，原本日期是空的、戳記都沒有時間（2026-12-24）。7: 院會報告事項議程項目拆成 agenda_items（案由、議事處意見、對到的議案編號）；宣讀的提案拆成 proposals（案由、提案人、連署人）、黨團共識拆成 consensus（條文、黨團代表）、宣讀表決連到 gazette_vote（vote_id）；解析標題區塊（時間、地點、主席、議程、與會人員名單），官員／其他發言者對回名單補 speaker_org（2026-12-10）。6: 主席發言在「宣告結果」後接「新動作」的地方拆成多則（block_part），段落切分才能把結果和下一案分開（2026-12-09）。5: 非發言者的「某某：」與連續附件併成一則、分冊標記、標題判斷、逐則公報頁次（2026-12-09）。2: 原住民族姓名（羅馬拼音、「．」）的委員／官員正規化、委員名對回 legislator 寫法

    // 「某某：」開頭但不是發言者的文件欄位（預算決議的提案人／連署人、公文的主旨／受文者、審查報告的案由／決議…）。
    // 比對前先去掉空白（「地　　點」「主 持 人」）。主持人、協商主持人是真的發言者，不放進來
    // tika HTML 的 <img src="embedded:image12.jpg"> 先換成這個文字標記跟著發言走，build() 最後再抽成 images 欄位
    const IMG_MARK = '#〔圖(image\d+\.\w+)〕#u';
    const VOLUME_MARK = '#^[（(](?:前接|後接|續接|接)第.{1,6}冊[）)]$#u';

    const NON_SPEAKER_LABELS = [
        '提案人', '連署人', '提案及連署人', '提案委員', '提案', '修正動議', '臨時提案',
        '議事處意見', '本院意見', '本部意見', '案由', '說明', '理由', '增刪理由', '凍結理由', '刪減或凍結理由',
        '決議', '決定', '決定事項', '本案決議', '主決議', '附帶決議', '協商結論', '審查結果', '審查會條文', '行政院提案條文',
        '審查', '繼續審查', '併案審查', '繼續併案審查', '問題', '執行成果',
        '主旨', '受文者', '速別', '密等及解密條件或保密期限', '發文字號', '發文日期', '正本', '副本',
        '附件', '附表', '附錄', '註', '※註', '資料來源',
        '時間', '地點', '在場人員', '協商代表',
        '單位', '單位名稱', '機關（單位）名稱', '單位、基金名稱', '基金名稱', '名稱', '科目', '科目名稱', '款項目', '款_項_目',
        '工作計畫', '分支計畫', '歲別', '單位預算書頁次', '本年度預算數',
    ];

    /**
     * 「某某：」的某某是不是文件欄位而不是發言者。是的話整段歸成附件，不另開一則發言。
     * 表決名單（一、贊成者：）不算，留給宣讀表決。
     */
    public static function isNonSpeakerLabel($label)
    {
        $label = preg_replace('#[\s　]+#u', '', $label);
        // 書面資料／書面意見有機關或人名，交給發言者那一支處理（區塊種類也是附件，但保留是誰的書面）
        if ($label === '' or preg_match('#贊成者|反對者|棄權者|表決|書面(?:資料|意見|報告|質詢)$#u', $label)) {
            return false;
        }
        if (in_array($label, self::NON_SPEAKER_LABELS, true)) {
            return true;
        }
        return (bool)preg_match('#^(?:'
            . '[（(][一二三四五六七八九十百千零〇\d]+[）)]'       // (一)… (1)歐洲司 (七十三)前期計畫…
            . '|[一二三四五六七八九十百]+、'                       // 一、審查結果
            . '|\d+[.．、]'                                     // 1.業務總收入 2.歐洲司
            . '|[①-⑳]'
            . '|【'                                             // 【V】歲出─【V】減列
            . '|(?:本項|本案)?(?:通過|新增)(?:臨時提案|決議)'      // 本項通過決議71項
            . '|本項|本案經'                                     // 本案經提本院第9屆第5會期第8次會議決定
            . '|第[一二三四五六七八九十百\d]+案$'
            . '|Q\d*$|註\d+$|表\d+$'
            . '|科目'
            . ')#u', $label)
            or preg_match('#(?:黨團|委員.{1,30}等(?:\d+人)?|共同)(?:再)?(?:提案|修正動議)(?:條文)?$|預算書頁次|預算數$|(?:包括|如下|如次|下列)$#u', $label);
    }

    // 官員／其他身分的職稱，放在姓和名之間（例：林部長佳龍、曾主任委員智勇）
    // 職稱前可加修飾（榮譽理事長、兼任副教授、常務理事、創會理事長、代理主任委員）
    const TITLE_MODIFIER = '(?:榮譽|名譽|創會|兼任|常務|代理|首席|資深|客座|特聘|助理|講座)?';
    const TITLE_PATTERN = self::TITLE_MODIFIER . '副?(?:主任委員|主任秘書|主任檢察官|委員長|監察委員|大法官|部長|次長|署長|局長|司長|處長|院長|秘書長|祕書長|總裁|董事長|總經理|主計長|人事長|審計長|參謀長|總談判代表|談判代表|高級管理師|管理師|執行長|執行秘書|廳長|校長|館長|所長|組長|科長|主任|代表|理事長|理事主席|理事|監事|董事|市長|縣長|檢察長|檢察官|法官|參謀總長|總長|司令|廠長|課長|專門委員|參事|顧問|研究員|召集人|幹事長|書記長|總召|總幹事|總監|發言人|會長|教授|講師|律師|醫師|建築師|會計師|技師|社工師|護理師|藥師|心理師|牧師|博士|秘書|祕書|經理|創辦人|負責人|記者|法務長|總督察長|督察長|教育長|執行官|指揮官|管制長|營運長|偵查員|偵察員|台長|場長|監察人|技正|視察|稽核|大隊長|隊長|督學|技監|主計官|總稽查|公使|大使|局長|先生|女士|小姐)';
    const NON_OFFICIAL_TITLES = ['教授', '講師', '律師', '醫師', '建築師', '會計師', '技師', '社工師', '護理師', '藥師', '心理師', '牧師', '博士', '先生', '女士', '小姐', '會長', '理事長', '理事主席', '理事', '監事', '董事', '代表', '召集人', '研究員', '經理', '創辦人', '負責人', '記者', '營運長', '監察人'];

    /**
     * 發言者原文 → [name, role, title]
     * role: 主席／委員／官員／其他
     */
    /**
     * 標題「主席」欄 → 主席姓名；不像名字的回 null。
     * 續冊開頭直接是「主席：照協商結論通過。」這種發言時，解析器會把那句話當成主席欄（院會-11-6-8 1159101_00004），
     * 有句讀標點或太長的就不是名字，交給同一場同一天其他文件的主席
     */
    public static function chairName($raw, $term = null)
    {
        $raw = trim(preg_replace('#[（(].*$#u', '', (string)$raw));
        // 多位主席取第一位；羅馬拼音字與字之間的空白不切（鄭天財Sra Kacaw）
        $raw = preg_split('#(?<![A-Za-z])[\s　]+|[\s　]+(?![A-Za-z])|[/、]+#u', $raw)[0] ?? '';
        if ($raw === '' or preg_match('#[。，：:？?！!；;「」『』]#u', $raw) or mb_strlen($raw) > 25) {
            return null;
        }
        [$name] = self::normalizeSpeaker($raw, null, $term);
        return ($name === '主席' or $name === '') ? null : $name;
    }

    public static function normalizeSpeaker($raw, $chair_name = null, $term = null)
    {
        // 去空白，但羅馬拼音字與字之間的空白保留（Sra Kacaw、Kolas Yotaka）
        $raw = trim(preg_replace('#(?<![A-Za-z])[\s　]+|[\s　]+(?![A-Za-z])#u', '', $raw));
        if ($raw === '主席') {
            return [$chair_name ?: '主席', '主席', '主席'];
        }
        if (preg_match('#^主席[（(](.+?)代?[）)]$#u', $raw, $m)) {
            // 主席（賴委員惠員代）／主席（吳委員秉叡）
            [$name] = self::normalizeSpeaker($m[1], null, $term);
            return [$name, '主席', '主席'];
        }
        if (preg_match('#^委員(.+?)書面(質詢|意見)$#u', $raw, $m)) {
            return [self::legislatorName($m[1], $term), '委員', '書面' . $m[2]];
        }
        if (preg_match('#^(.{1,2})委員(.+)$#u', $raw, $m)) {
            // 「X委員Y」原則上是立委，但這兩種要對照這屆立委名單，對不到才改判（名單讀不到、沒給屆次就照舊當立委）：
            // - 委員長／副委員長：「徐委員長佳青」是僑委會委員長徐佳青，不是立委「徐長佳青」；「信副委員長世昌」
            // - NCC、公平會等合議制機關的委員也寫「X委員Y」：組起來是 2～4 字人名、又不像哪位立委的錯字（「丁委員手中」＝丁守中）
            // 名字後面還接字的（「林委員淑芬書面意見」「李委員桐豪等所提修正動議」）照舊當立委
            $name = $m[1] . $m[2];
            if (self::isLegislator($name, $term) === false) {
                if (preg_match('#^([\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}]{1,2}?)(副?委員長)([\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}]{1,3})$#u', $raw, $t)) {
                    return [$t[1] . $t[3], '官員', $t[2]];
                }
                // 「主任委員」漏字：「曾任委員銘宗」「馮主委員世寬」（曾銘宗、馮世寬）；「主任委員吉仲」只有名
                if (preg_match('#^([\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}]??)(主任|主|任)委員([\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}]{1,3})$#u', $raw, $t)) {
                    return [$t[1] . $t[3], '官員', '主任委員'];
                }
                if (preg_match('#^[\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}]{2,4}$#u', $name) and !str_starts_with($m[2], '會') and !preg_match('#^(提案|總召|召委|主委|參謀長)$#u', $m[2]) and !preg_match('#提案$#u', $name)
                    and self::notLegislatorTypo($name, $term)) {
                    return [$name, '官員', '委員'];
                }
            }
            return [self::legislatorName($name, $term), '委員', '委員'];
        }
        // 公聽會附的「兼任副教授李得全書面資料」「內政部書面資料」「秘書長彭揚凱書面資料」
        if (preg_match('#^(.+?)書面(資料|意見|報告)$#u', $raw, $m)) {
            [$name, $role] = self::normalizeSpeaker($m[1], $chair_name, $term);
            return [$name, $role, '書面' . $m[2]];
        }
        // 職稱在前、全名在後：「秘書長彭揚凱」「兼任副教授李得全」
        if (preg_match('#^(' . self::TITLE_PATTERN . ')([^\s]{2,4})$#u', $raw, $m) and !preg_match('#[A-Za-z．‧·]#u', $m[2])) {
            return [$m[2], self::titleRole($m[1]), $m[1]];
        }
        // 人事同意權案的「徐錫祥被提名人」：名字在前
        if (preg_match('#^(.{2,4})被提名人$#u', $raw, $m)) {
            return [$m[1], '其他', '被提名人'];
        }
        // 原住民族官員公報寫「夷將‧拔路兒主任委員」「羅赫踛Helu Chiu處長」：整個名字在前、職稱在後
        if (preg_match('#^(.{2,20}?)(' . self::TITLE_PATTERN . ')$#u', $raw, $m) and preg_match('#[A-Za-z．‧·]#u', $m[1])) {
            $title = $m[2];
            return [$m[1], self::titleRole($title), $title];
        }
        // 原住民族委員公報寫「鄭天財Sra Kacaw委員」「Kolas Yotaka委員」「伍麗華Saidhai．Tahovecahe委員」：整個名字在前、委員在後
        if (preg_match('#^(.+?)委員$#u', $raw, $m) and preg_match('#[A-Za-z．‧·]#u', $m[1])) {
            return [self::legislatorName($m[1], $term), '委員', '委員'];
        }
        if (preg_match('#^(.{1,3}?)(' . self::TITLE_PATTERN . ')(.{1,8})$#u', $raw, $m)) {
            $title = $m[2];
            return [$m[1] . $m[3], self::titleRole($title), $title];
        }
        return [$raw, '其他', null];
    }

    // 會議紀錄開頭的欄位：名單類的值一行一人，其餘照原文（多行以 \n 接起）
    const HEADER_FIELDS = ['時間', '地點', '主席', '秘書長', '副秘書長', '議程', '討論題綱', '討論提綱', '答詢官員', '列席官員', '出席官員',
        '出席委員', '列席委員', '請假委員', '專門委員', '主任秘書', '紀錄', '發言學者專家及機關團體代表', '出席學者專家及機關團體代表', '發言學者專家', '出席學者專家', '協商主題'];
    const HEADER_PERSON_FIELDS = ['答詢官員', '列席官員', '出席官員', '發言學者專家及機關團體代表', '出席學者專家及機關團體代表', '發言學者專家', '出席學者專家'];

    /**
     * 會議紀錄開頭（標題區塊）→ 結構化欄位。
     * 「時　　間　中華民國…」一行一欄，欄名字間可有空白，值可跨多行到下一個欄名為止；「繼續開會」是院會標題的結尾。
     * 回傳 ['會議名稱' => …, '時間' => …, '地點' => …, '主席' => …, '議程' => …, '與會人員' => [['分組' => 答詢官員, '原文' => …, '機關' => …, '職稱' => …, '姓名' => …, '備註' => …], …]]
     * 與會人員的「分組」照公報原文：答詢官員、發言學者專家及機關團體代表，名單內有「一、出席學者專家」小標時用小標，院會的秘書長、副秘書長也在內
     */
    /**
     * tika HTML 的圖片（image1.jpg…）對到 unoserver HTML 抽出來的圖片檔（agenda-pic/{檔名}-{md5}.{ext}）。
     * 兩邊圖片順序一樣，但 unoserver 多了繪圖物件的小 gif、文字也偶有不同（tika 會留下 MERGEFORMAT 之類的欄位碼）。
     * 做法：連續、中間沒有文字的圖片算一組，組跟組用「前文或後文相同」對齊（LCS），對上的組張數一樣就照順序配；
     * 夾在兩個對上的組之間、張數也一樣的組照順序配。回傳 [image12.jpg => 'LCIDC01_xxx.doc-{md5}.jpg']
     */
    public static function mapImages($tika_html, $lo_html)
    {
        $groups = function ($html, $re, $skip_small) {
            $out = [];
            $html = preg_replace('#<head\b.*?</head>#s', '', $html);
            if (!preg_match_all($re, $html, $ms, PREG_OFFSET_CAPTURE)) return $out;
            // 只比漢字：自動編號（tika 會輸出「1、」，unoserver 不會）、空白、標點兩邊常常不同
            $norm = fn($s) => preg_replace('#[^\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}]#u', '', html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'));
            $prev_end = 0;
            foreach ($ms[0] as $i => $m) {
                $between = $norm(mb_strcut($html, $prev_end, $m[1] - $prev_end));
                $prev_end = $m[1] + strlen($m[0]);
                if ($skip_small and preg_match('#width="(\d+)"[^>]*height="(\d+)"#', $m[0], $wh) and ($wh[1] < 100 or $wh[2] < 100)) {
                    continue;
                }
                if (!$out or $between !== '') {
                    $out[] = ['pre' => mb_substr($norm(mb_strcut($html, max(0, $m[1] - 3000), min(3000, $m[1]))), -10), 'post' => '', 'names' => []];
                }
                $g = count($out) - 1;
                $out[$g]['names'][] = $ms[1][$i][0];
                $out[$g]['post'] = mb_substr($norm(mb_strcut($html, $prev_end, 3000)), 0, 10);
            }
            return $out;
        };
        // tika 會把 Word 欄位碼（INCLUDEPICTURE "d:\\...\\頁面_03.jpg" \* MERGEFORMAT、SHAPE \* MERGEFORMAT）留成文字，夾在圖跟圖之間
        $tika_html = preg_replace('#\b(?:INCLUDEPICTURE|SHAPE|EMBED|LINK)\b[^<]*?MERGEFORMAT#', '', $tika_html);
        // 分冊排版標記「（後接第二冊）」只有 tika 版有
        $tika_html = preg_replace('#[（(](?:前接|後接|續接|接)第.{1,6}冊[）)]#u', '', $tika_html);
        $a = $groups($tika_html, '#<img[^>]*src="embedded:(image\d+\.\w+)"[^>]*>#', false);
        $b = $groups($lo_html, '#<img[^>]*src="pic://([^"]+)"[^>]*>#', true);
        $n = count($a); $m = count($b);
        if (!$n or !$m) return [];
        $eq = fn($x, $y) => ($x['pre'] !== '' and $x['pre'] === $y['pre']) or ($x['post'] !== '' and $x['post'] === $y['post']);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i --) {
            for ($j = $m - 1; $j >= 0; $j --) {
                $dp[$i][$j] = $eq($a[$i], $b[$j]) ? $dp[$i + 1][$j + 1] + 1 : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }
        $pairs = [];
        $i = $j = 0;
        while ($i < $n and $j < $m) {
            if ($eq($a[$i], $b[$j])) { $pairs[] = [$i, $j]; $i ++; $j ++; }
            elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) $i ++;
            else $j ++;
        }
        $map = [];
        $pair_up = function ($ga, $gb) use (&$map) {
            if (count($ga['names']) !== count($gb['names'])) return;
            foreach ($ga['names'] as $k => $name) $map[$name] = $gb['names'][$k];
        };
        $pi = $pj = -1;
        foreach (array_merge($pairs, [[$n, $m]]) as [$ci, $cj]) {
            if ($ci - $pi === $cj - $pj) {
                for ($k = 1; $k < $ci - $pi; $k ++) $pair_up($a[$pi + $k], $b[$pj + $k]);
            }
            if ($ci < $n) $pair_up($a[$ci], $b[$cj]);
            [$pi, $pj] = [$ci, $cj];
        }
        return $map;
    }

    public static function parseHeader(array $lines)
    {
        $lines = array_values(array_filter(array_map(fn($l) => trim(preg_replace(self::IMG_MARK, '', $l)), $lines), fn($l) => $l !== ''));
        static $key_re = null;
        if (is_null($key_re)) {
            $alts = [];
            $fields = self::HEADER_FIELDS;
            usort($fields, fn($a, $b) => mb_strlen($b) - mb_strlen($a));
            foreach ($fields as $f) {
                $alts[] = implode('[\s　]*', preg_split('//u', $f, -1, PREG_SPLIT_NO_EMPTY));
            }
            $key_re = '#^(' . implode('|', $alts) . ')(?:[\s　：:]+|$)(.*)$#u';
        }
        $ret = [];
        $field = null;
        $title = [];
        foreach ($lines as $line) {
            $line = trim($line);
            $m = [];
            if ($line === '') continue;
            if (preg_match('#^繼續開會$#u', preg_replace('#[\s　]#u', '', $line))) break;
            // 黨團協商紀錄（PDF 轉出）欄名與值之間沒有空白：「時間中華民國…」「地點本院…」「主席韓院長國瑜」
            if (preg_match('#^(時間)(中華民國.*)$|^(地點)(本院.*)$|^(主席)(.{1,4}(?:院長|委員).*)$|^(協商主題)(.*)$#u', $line, $mm)) {
                $mm = array_values(array_filter(array_slice($mm, 1), fn($x) => $x !== ''));
                $m = [null, $mm[0], $mm[1] ?? ''];
            }
            if (isset($m[1]) or preg_match($key_re, $line, $m)) {
                $field = preg_replace('#[\s　]#u', '', $m[1]);
                $ret[$field] = $ret[$field] ?? [];
                if (trim($m[2]) !== '') $ret[$field][] = trim($m[2]);
                continue;
            }
            if (is_null($field)) {
                $title[] = $line;
            } else {
                $ret[$field][] = $line;
            }
        }
        $out = [];
        // 「委員會紀錄」是公報分類標題，不是會議名稱
        $title = array_values(array_filter($title, fn($l) => !preg_match('#^(委員會|院會|公聽會|黨團協商)?紀錄$#u', $l)));
        if ($title) $out['會議名稱'] = implode('', $title);
        foreach ($ret as $f => $vals) {
            if (in_array($f, self::HEADER_PERSON_FIELDS)) {
                $persons = [];
                $group = null;
                $pending = '';
                foreach ($vals as $v) {
                    // 2 個以上空白分人；但「李　　綱」是兩字名中間排版空白：單一個字的片段接回前一段
                    $parts = [];
                    foreach (preg_split('#[\s　]{2,}#u', $v) as $p) {
                        if ($parts and mb_strlen(trim($p)) == 1 and !preg_match('#^[一二三四五六七八九十]$#u', trim($p))) {
                            $parts[count($parts) - 1] .= trim($p);
                        } elseif ($parts and mb_strlen(end($parts)) == 1 and !preg_match('#^[一二三四五六七八九十]$#u', end($parts))) {
                            $parts[count($parts) - 1] .= trim($p);
                        } else {
                            $parts[] = $p;
                        }
                    }
                    foreach ($parts as $p) {
                        $p = trim($p);
                        if ($p === '') continue;
                        if (preg_match('#^(?:[一二三四五六七八九十]+、)?((?:出席|列席|發言)?(?:學者專家|政府機關代表|機關代表|機關團體代表|團體代表)(?:及機關團體代表)?)$#u', $p, $gm)) {
                            $group = $gm[1];
                            continue;
                        }
                        if (preg_match('#^[一二三四五六七八九十]+$#u', $p)) continue;
                        $person = self::parsePerson($pending . $p);
                        if (is_null($person['姓名']) and $pending === '' and preg_match('#' . self::PERSON_TITLE_PATTERN . '$#u', $p)) {
                            // 「…基金主持人」換行接「實施平均地權基金基金主持人董建宏」：同一人
                            $pending = $p;
                            continue;
                        }
                        $pending = '';
                        $persons[] = ['分組' => $group ?? $f] + $person;
                    }
                }
                if ($pending !== '') $persons[] = ['分組' => $group ?? $f] + self::parsePerson($pending);
                $out['與會人員'] = array_merge($out['與會人員'] ?? [], $persons);
            } elseif (in_array($f, ['秘書長', '副秘書長'])) {
                // 院會的「秘書長　周萬來」：立法院的幕僚，也放進與會人員
                foreach ($vals as $v) {
                    $out['與會人員'][] = ['分組' => $f, '原文' => $f . $v, '機關' => '立法院', '職稱' => $f, '姓名' => preg_replace('#[\s　]#u', '', $v)];
                }
            } else {
                $out[$f] = implode("\n", $vals);
            }
        }
        return $out;
    }

    // 名單裡的職稱（比發言者職稱多幾種只出現在全稱的）
    const PERSON_TITLE_PATTERN = '(?:政務|常務|主持|兼任|專任|代理|榮譽|名譽|創會|常務|首席|資深|客座|特聘|助理|講座)?副?(?:主任委員|主任秘書|主任檢察官|委員長|監察委員|大法官|部長|次長|署長|局長|司長|處長|院長|秘書長|祕書長|總裁|董事長|總經理|主計長|人事長|審計長|參謀長|參謀總長|總長|總談判代表|談判代表|執行長|執行官|執行秘書|廳長|校長|館長|所長|組長|科長|主任|代表|理事長|理事主席|理事|監事|董事|市長|縣長|檢察總長|檢察長|檢察官|法官|司令|廠長|課長|專門委員|參事|顧問|研究員|召集人|幹事長|書記長|總幹事|總監|發言人|會長|教授|教師|講師|律師|醫師|建築師|會計師|技師|社工師|護理師|藥師|心理師|牧師|博士|秘書|祕書|經理|創辦人|負責人|記者|總編輯|主委|委員|政務委員|特派員|警政署長|總裁|行長|主秘|專員|分析師|工程師|研究助理|學生|代表人|副總裁|總主筆|主持人|法務長|簡任視察|視察|總督察長|督察長|教育長|教練|運動教練|簡任稽核|稽核|簡任技正|技正|簡任正工程司|正工程司|工程司|共同發起人|發起人|大隊長|隊長|偵查員|偵察員|少將|中將|上將|總管理師|管理師|督導|特助|導師|簡任秘書|簡任編審|編審|專門委員|技監|主計官|審計官|稽察|秘書長|召集委員|召委|常務監事|理監事|社長|董事長|執行董事|理事長特助|總經理|副理|協理|處長|室主任|營運長|議員|議長|場長|台長|管制長|警政監|參議|指揮官|總士官長|督學|聘任督學|承辦人|業務承辦人|消費者保護官|保護官|副總|主席|研究專員|專案經理|秘書長|總召集人|調查官|警務正|警監|科員|股長|課長|站長|處長|隊員|分局長|館員|院士|作家|導演|醫事檢驗師|營養師|物理治療師|職能治療師|農民|漁民|居民|家長|代言人|理事|會員)';

    /**
     * 名單的一人：「內政部部長劉世芳」→ ['原文' => …, '機關' => 內政部, '職稱' => 部長, '姓名' => 劉世芳]。
     * 名字取最後 3、2、4 個字（原住民族名含 ‧．· 或拉丁字母時整段取），前面要剛好以職稱結尾；職稱前面的都算機關。
     */
    public static function parsePerson($raw)
    {
        $s = preg_replace('#[\s　]+(?![A-Za-z])|(?<![A-Za-z])[\s　]+#u', '', trim($raw));
        // 名字後的備註：「（退休）」「（兼海巡署署長）」「（上午）」、軍階、先生女士
        $note = [];
        while (preg_match('#^(.+?)([（(][^（）()]*[）)]|中將|少將|上將|先生|女士)$#u', $s, $nm)) {
            array_unshift($note, trim($nm[2], '（）()'));
            $s = $nm[1];
        }
        $ret = self::parsePersonCore($raw, $s);
        if ($note) $ret['備註'] = implode('、', $note);
        return $ret;
    }

    protected static function parsePersonCore($raw, $s)
    {
        // 原住民族名含拉丁字母或音節點（「…主任委員曾智勇Ljaucu．Zingrur」「…主任委員夷將‧拔路兒」「…處長羅赫踛Helu CHiu」）：
        // 從第一個拉丁字母／音節點起都是名字，前面再接 0–4 個漢字，剩下的要剛好以職稱結尾
        if (preg_match('#^(.*?)([A-Za-z．‧·].*)$#u', $s, $lm)) {
            foreach ([3, 2, 4, 1, 0] as $n) {
                if (mb_strlen($lm[1]) <= $n) continue;
                $rest = mb_substr($lm[1], 0, mb_strlen($lm[1]) - $n);
                if (preg_match('#^(.*?)(' . self::PERSON_TITLE_PATTERN . ')$#u', $rest, $m)) {
                    return ['原文' => $raw, '機關' => $m[1], '職稱' => $m[2], '姓名' => mb_substr($lm[1], mb_strlen($rest)) . $lm[2]];
                }
            }
        }
        foreach ([3, 2, 4] as $n) {
            if (mb_strlen($s) <= $n) continue;
            $name = mb_substr($s, -$n);
            $rest = mb_substr($s, 0, -$n);
            if (preg_match('#^(.*?)(' . self::PERSON_TITLE_PATTERN . ')$#u', $rest, $m)) {
                return ['原文' => $raw, '機關' => $m[1], '職稱' => $m[2], '姓名' => $name];
            }
        }
        return ['原文' => $raw, '機關' => null, '職稱' => null, '姓名' => null];
    }

    /**
     * 發言者（「洪部長申翰」）對回標題區塊的名單（答詢官員、發言學者專家…），回傳名單的那一人或 null。
     * 先比姓名；同名多人再比職稱；姓名對不到（公報打錯字）時，同姓、同職稱且唯一也算。
     */
    public static function matchPerson($name, $title, array $persons)
    {
        $key = self::nameKey($name);
        if ($key === '') return null;
        // 名單寫「曾智勇Ljaucu．Zingrur」、發言者寫「曾主任委員智勇」：漢名相同、後面接拉丁拼音也算
        $hits = array_values(array_filter($persons, function ($p) use ($key) {
            if (!$p['姓名']) return false;
            $pk = self::nameKey($p['姓名']);
            return $pk === $key or (str_starts_with($pk, $key) and preg_match('#^[a-z]#', substr($pk, strlen($key))));
        }));
        if (count($hits) > 1 and $title) {
            $t = array_values(array_filter($hits, fn($p) => str_ends_with((string)$p['職稱'], $title)));
            if ($t) $hits = $t;
        }
        if (count($hits) >= 1) return $hits[0];
        if (!$title) return null;
        $first = mb_substr($name, 0, 1);
        $hits = array_values(array_filter($persons, fn($p) => $p['姓名'] and mb_substr($p['姓名'], 0, 1) === $first and str_ends_with((string)$p['職稱'], $title)));
        return count($hits) == 1 ? $hits[0] : null;
    }

    /** 跨場次的名單索引：nameKey(姓名) → [[機關, 職稱, 日期], …]（import-speech 從各文件狀態檔的 header 建） */
    public static $person_index = [];

    public static function indexPersons(array $persons, $date)
    {
        foreach ($persons as $p) {
            if (empty($p['姓名']) or empty($p['機關']) or empty($p['職稱'])) continue;
            // 原住民族名只用漢名當 key（發言者寫「曾主任委員智勇」）
            $k = preg_replace('#[a-z].*$#', '', self::nameKey($p['姓名'])) ?: self::nameKey($p['姓名']);
            self::$person_index[$k][] = [$p['機關'], $p['職稱'], (string)$date];
        }
    }

    /** 本場名單對不到時查別場：同姓名、職稱相同（結尾相同），取日期最接近的那場的機關 */
    public static function matchPersonIndex($name, $title, $date)
    {
        if (!$title) return null;
        $k = self::nameKey($name);
        $best = null; $best_diff = null;
        foreach (self::$person_index[$k] ?? [] as [$org, $ptitle, $pdate]) {
            if (!str_ends_with($ptitle, $title)) continue;
            $diff = ($date and $pdate) ? abs(strtotime($date) - strtotime($pdate)) : PHP_INT_MAX;
            if (is_null($best) or $diff < $best_diff) { $best = $org; $best_diff = $diff; }
        }
        return $best;
    }

    // 職稱 → 身分：政府機關的職稱算官員，學者、專業人士、民間團體算其他
    public static function titleRole($title)
    {
        $base = preg_replace('#^' . self::TITLE_MODIFIER . '副?#u', '', $title);
        return in_array($base, self::NON_OFFICIAL_TITLES) ? '其他' : '官員';
    }

    // 姓名比對用的 key：去空白、音節點、括號，英文轉小寫（IVOD 寫「鄭天財Sra．Kacaw」「鄭天財(Sra．Kacaw)」，公報寫「鄭天財Sra Kacaw」）
    public static function nameKey($name)
    {
        // NFC：公報偶爾用 CJK 相容表意字（「李」U+F9E1），看起來一樣但對不到名單
        $name = (string)$name;
        if (class_exists('Normalizer')) $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        return strtolower(preg_replace('#[\s　．‧·()（）]+#u', '', $name));
    }

    protected static $_legislator_keys = [];

    /** 是不是這屆的立委（含別名）；沒有屆次或名單讀不到回 null（呼叫端照舊處理） */
    public static function isLegislator($name, $term)
    {
        if (!$term) return null;
        self::legislatorName('', $term);   // 載入名單
        $keys = self::$_legislator_keys[$term] ?? [];
        if (!$keys) return null;
        $q = self::nameKey($name);
        return isset($keys[$q]) or self::legislatorName($name, $term) !== $name;
    }

    protected static $_officials = null;

    /**
     * 公報裡以官員身分出現過 3 次以上的名字（「王部長美花」→ 王美花）：跟立委只差一個字（王美惠）也不是錯字。
     * 讀 ES speech 一次、整個 process 共用；讀不到回 false（照舊用錯字判斷）
     */
    public static function isKnownOfficial($name)
    {
        if (is_null(self::$_officials)) {
            self::$_officials = [];
            try {
                $after = null;
                do {
                    $comp = ['size' => 5000, 'sources' => [['n' => ['terms' => ['field' => 'speaker_name']]]]];
                    if ($after) $comp['after'] = $after;
                    $r = Elastic::dbQuery('/{prefix}speech/_search', 'GET', json_encode(['size' => 0,
                        'query' => ['term' => ['speaker_role' => '官員']], 'aggs' => ['c' => ['composite' => $comp]]]));
                    foreach ($r->aggregations->c->buckets as $b) {
                        if ($b->doc_count >= 3) self::$_officials[self::nameKey($b->key->n)] = true;
                    }
                    $after = $r->aggregations->c->after_key ?? null;
                } while ($after and count($r->aggregations->c->buckets));
            } catch (Throwable $e) {
            }
        }
        return isset(self::$_officials[self::nameKey($name)]);
    }

    /**
     * 不像這屆立委名字的錯字；像的話，名字本身當過官員（王美花≒立委王美惠）而那位立委沒當過官員才算不是錯字
     * （李俊挹≒李俊俋：李俊俋後來也當官，公報的錯字也出現在官員發言裡，仍當錯字）
     */
    public static function notLegislatorTypo($name, $term)
    {
        $near = self::nearLegislator($name, $term);
        if (!$near) return true;
        if (!self::isKnownOfficial($name)) return false;
        foreach ($near as $full) {
            if (self::isKnownOfficial($full)) return false;
        }
        return true;
    }

    /**
     * 像不像這屆某位立委的名字寫錯：只差一次增、刪、改或相鄰兩字對調（「丁手中」丁守中、「林福德」林德福、
     * 「鐘佳濱」鍾佳濱、「吳怡玎那」吳怡玎、「你呂玉玲」呂玉玲）
     */
    public static function nearLegislator($name, $term)
    {
        $a = mb_str_split(self::nameKey($name));
        $out = [];
        foreach (self::$_legislator_keys[$term] ?? [] as $k => $full) {
            $b = mb_str_split($k);
            if (abs(count($a) - count($b)) > 1) continue;
            if (self::editDistance($a, $b) <= 1) $out[$full] = $full;
        }
        return array_values($out);   // 像的那幾位立委（空陣列＝都不像）
    }

    /** 編輯距離（增、刪、改、相鄰對調各算 1） */
    protected static function editDistance(array $a, array $b)
    {
        $n = count($a); $m = count($b); $d = [];
        for ($i = 0; $i <= $n; $i ++) $d[$i][0] = $i;
        for ($j = 0; $j <= $m; $j ++) $d[0][$j] = $j;
        for ($i = 1; $i <= $n; $i ++) {
            for ($j = 1; $j <= $m; $j ++) {
                $c = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $c);
                if ($i > 1 and $j > 1 and $a[$i - 1] === $b[$j - 2] and $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }
        return $d[$n][$m];
    }

    /**
     * 委員姓名對回 legislator 資料的寫法（GazetteParser::getNameList 含別名）；對不到就原樣回傳。
     * 羅馬拼音的名字公報有時只寫拼音（Kolas Yotaka）或只寫漢名，所以 key 相互為前綴／後綴且唯一也算對到。
     */
    public static function legislatorName($name, $term)
    {
        if (!$term) return $name;
        if (!isset(self::$_legislator_keys[$term])) {
            $keys = [];
            try {
                foreach (GazetteParser::getNameList($term) as $alias => $full) {
                    $keys[self::nameKey($alias)] = $full;
                }
            } catch (Throwable $e) {
                // 沒有 ES（離線測試）就不對照
            }
            self::$_legislator_keys[$term] = $keys;
        }
        $keys = self::$_legislator_keys[$term];
        $q = self::nameKey($name);
        if ($q === '') return $name;
        if (isset($keys[$q])) return $keys[$q];
        if (preg_match('#[a-z]#', $q)) {
            $found = [];
            foreach ($keys as $k => $full) {
                if (str_starts_with($k, $q) or str_ends_with($k, $q) or str_starts_with($q, $k) or str_ends_with($q, $k)) {
                    $found[$full] = true;
                }
            }
            if (count($found) == 1) return array_key_first($found);
        }
        return $name;
    }

    protected static $_name_index = [];

    /**
     * 提案人／連署人／黨團代表一行拆成委員姓名：去掉空白後用這屆名單（含別名）由長到短比對
     * （公報名字中間常夾全形空白，如「范　雲」；名字之間的分隔也不一定是兩個全形空白）。
     * 「XX立法院黨團」整段當黨團。回傳 ['names' => 正規化後的姓名, 'caucus' => 黨團或 null, 'rest' => 對不到的字]
     */
    public static function splitNames($str, $term)
    {
        if (!isset(self::$_name_index[$term])) {
            $idx = [];
            try {
                foreach (GazetteParser::getNameList($term) as $alias => $full) {
                    $k = preg_replace('#[\s　．‧·]+#u', '', $alias);
                    if (mb_strlen($k) >= 2) $idx[$k] = $full;
                }
            } catch (Throwable $e) {
            }
            uksort($idx, fn($a, $b) => mb_strlen($b) - mb_strlen($a) ?: strcmp($a, $b));
            self::$_name_index[$term] = $idx;
        }
        $idx = self::$_name_index[$term];
        $rest = preg_replace('#[\s　．‧·、，,]+#u', '', (string)$str);
        $names = [];
        $caucus = null;
        $junk = '';
        while ($rest !== '') {
            if (preg_match('#^(.{2,8}?立法院黨團)#u', $rest, $m)) {
                $caucus = $m[1];
                $rest = substr($rest, strlen($m[1]));
                continue;
            }
            foreach ($idx as $k => $full) {
                if (strncasecmp($rest, $k, strlen($k)) === 0) {
                    $names[] = $full;
                    $rest = substr($rest, strlen($k));
                    continue 2;
                }
            }
            $junk .= mb_substr($rest, 0, 1);
            $rest = mb_substr($rest, 1);
        }
        return ['names' => $names, 'caucus' => $caucus, 'rest' => $junk];
    }

    /**
     * 附件裡宣讀的提案（「XX黨團提案：／案由：…／提案人：…／連署人：…」，一則常包好幾案）拆成一案一筆。
     * 每個「案由」開一案，案由前最多兩行短標題（「民進黨黨團提案：」「院會提案」）當標題、副標。
     * 有任何一案沒有提案人／連署人就整則不拆（回空陣列），免得把別的東西當提案。
     * 行號是這則 text 以 \n 切開後的索引（含頭含尾）。
     */
    public static function parseProposals($text, $term)
    {
        $lines = explode("\n", (string)$text);
        $starts = [];
        foreach ($lines as $i => $l) {
            if (preg_match('#^\s*案\s*由[：:]#u', $l)) $starts[] = $i;
        }
        if (!$starts) return [];
        $is_people = fn($l) => (bool)preg_match('#^\s*(提案人|連署人)[：:]#u', $l);
        $is_head = fn($l) => trim($l) !== '' and mb_strlen(trim($l)) <= 30 and mb_strpos($l, '。') === false and !preg_match('#^\s*(提案人|連署人)[：:]#u', $l);
        $card_start = [];
        $floor = 0;
        foreach ($starts as $j) {
            $k = $j;
            while ($k - 1 >= $floor and $k - 1 >= $j - 2 and $is_head($lines[$k - 1])) $k--;
            $card_start[] = $k;
            $floor = $j + 1;
        }
        $ret = [];
        foreach ($starts as $n => $j) {
            $end = ($card_start[$n + 1] ?? count($lines)) - 1;
            while ($end > $j and trim($lines[$end]) === '') $end--;
            $heads = array_values(array_map(fn($l) => rtrim(trim($l), '：:'), array_slice($lines, $card_start[$n], $j - $card_start[$n])));
            $reason = trim(preg_replace('#^\s*案\s*由[：:]#u', '', $lines[$j]));
            $other = [];
            $people = ['提案人' => '', '連署人' => ''];
            $cur = null;
            for ($i = $j + 1; $i <= $end; $i++) {
                $l = trim($lines[$i]);
                if ($l === '') continue;
                if ($is_people($l)) {
                    $cur = mb_substr($l, 0, 3);
                    $people[$cur] .= '　' . preg_replace('#^(提案人|連署人)[：:]#u', '', $l);
                } elseif ($cur and mb_strpos($l, '：') === false and mb_strpos($l, '。') === false) {
                    $people[$cur] .= '　' . $l;   // 連署人名單換行
                } else {
                    $cur = null;
                    $other[] = $l;
                }
            }
            if (trim($people['提案人'], '　') === '' and trim($people['連署人'], '　') === '') return [];
            $p = self::splitNames($people['提案人'], $term);
            $c = self::splitNames($people['連署人'], $term);
            $ret[] = [
                'title' => $heads[0] ?? null,
                'subtitle' => $heads[1] ?? null,
                'reason' => $reason,
                'other_text' => $other ? implode("\n", $other) : null,
                'caucus' => $p['caucus'],
                'proposers' => $p['names'],
                'cosigners' => $c['names'],
                'proposers_raw' => trim($people['提案人'], '　') ?: null,
                'cosigners_raw' => trim($people['連署人'], '　') ?: null,
                'line_start' => $card_start[$n],
                'line_end' => $end,
            ];
        }
        return $ret;
    }

    /**
     * 院會報告事項的議程項目：「一、本院委員盧縣一等16人擬具「…草案」，請審議案。」接著「議事處意見：擬請院會將本案交…審查。」。
     * 會出現在附件（「項目：二、…」）或主席發言裡（「增列報告事項／一、…」「…無異議，通過。／七十四、…」）。
     * 只認後面三行內有「議事處意見」的，免得把一般條列當議程。議案編號（陣列）之後由 import-speech 對議案補上。
     */
    public static function parseAgendaItems($text)
    {
        $lines = explode("\n", (string)$text);
        $ret = [];
        for ($i = 0; $i < count($lines); $i++) {
            if (!preg_match('#^\s*(?:項目：)?([一二三四五六七八九十百○零]+)、(.+)$#u', $lines[$i], $m)) continue;
            $body = trim($m[2]);
            $op = null;
            for ($j = $i + 1; $j < min($i + 4, count($lines)); $j++) {
                $l = trim($lines[$j]);
                if (preg_match('#^議事處意見[：:](.*)$#u', $l, $o)) { $op = $j; break; }
                if (preg_match('#^(?:項目：)?[一二三四五六七八九十百○零]+、#u', $l)) break;
                $body .= $l;
            }
            if (is_null($op)) continue;
            $ret[] = [
                'number' => GazetteTranscriptParser::parseNumber($m[1]),
                'text' => $body,
                'opinion' => trim($o[1]),
                'bill_no' => [],    // 一個議程項目可能對到多筆議案（行政院一案送多部法律）
                'bill_type' => [],
                'line_start' => $i,
                'line_end' => $op,
            ];
            $i = $op;
        }
        return $ret;
    }

    /**
     * 發言裡附的「黨團共識」／「協商結論」：一行標題，接著條列，最後一行全是委員姓名（黨團代表）。
     * 名單那行要整行都對得到人、至少兩人，不然不算（回 null）。
     */
    public static function parseConsensus($text, $term)
    {
        $lines = explode("\n", (string)$text);
        $head = null;
        foreach ($lines as $i => $l) {
            if (preg_match('#^\s*((?:黨團)?(?:共識|協商結論))\s*[：:]?\s*$#u', $l)) { $head = $i; break; }
        }
        if (is_null($head)) return null;
        for ($i = $head + 1; $i < count($lines); $i++) {
            $l = trim($lines[$i]);
            if ($l === '') continue;
            $r = self::splitNames($l, $term);
            if ($r['rest'] === '' and !$r['caucus'] and count($r['names']) >= 2) {
                if ($i === $head + 1) return null;
                return [
                    'title' => trim($lines[$head], " 　：:"),
                    'items' => array_values(array_filter(array_map('trim', array_slice($lines, $head + 1, $i - $head - 1)), 'strlen')),
                    'representatives' => $r['names'],
                    'line_start' => $head,
                    'line_end' => $i,
                ];
            }
        }
        return null;
    }

    /**
     * PDF 經 tika 轉出的 HTML（黨團協商紀錄：ppg 會議頁的附件或公報分冊 PDF）重排成 .doc 轉出的樣子，
     * 讓 GazetteTranscriptParser::parse 吃得下。PDF 版是 <div class="page"> 包著一行一個 <p>，
     * 有「協 1」「黨團協商紀錄」這類頁首頁尾，數字前後還會多空白（113年 2 月 5日）。
     * 作法：去頁首頁尾、去中文與數字之間的空白、把實體行接回段落
     * （「某某：」開頭的行另起一段；上一行比整頁常見寬度短表示段落結束）。
     */
    public static function reflowPdfHtml($html)
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $lines = [];
        foreach ($doc->getElementsByTagName('p') as $p) {
          // 一個 <p> 偶爾包了好幾個實體行（中間是換行；dangtuan-2020092514_1），要拆開，
          // 不然常見行寬被算成兩行寬，每一行都像段落結尾，「某某：」也落在段落中間認不到
          foreach (preg_split('#\R#u', $p->textContent) as $raw) {
            $line = trim(preg_replace('#[\x{0}\x{a0}\x{3000}]+#u', ' ', $raw));
            // 羅馬拼音字之間的空白保留，其餘（中文、數字、標點之間）去掉
            $line = trim(preg_replace('#(?<![A-Za-z])[ \t]+|[ \t]+(?![A-Za-z])#u', '', $line));
            if ($line === '') continue;
            // 頁首頁尾：「協1」「黨團協商紀錄」「立法院公報 第115卷 第78期 黨團協商紀錄」、純頁碼
            if (preg_match('#^(協|委|院)?\d{1,4}$#u', $line)) continue;
            if (preg_match('#^(立法院公報.*)?黨團協商紀錄$#u', $line)) continue;
            $lines[] = $line;
          }
        }
        if (!$lines) return '<html><body></body></html>';
        // 常見行寬：取各行長度的眾數附近（最長的幾行），短於它 2 個字以上的行視為段落結尾
        $lens = array_map('mb_strlen', $lines);
        rsort($lens);
        $width = $lens[min(intdiv(count($lens), 10), count($lens) - 1)];
        $paras = [];
        $cur = '';
        $prev_short = true;
        foreach ($lines as $line) {
            $starts_new = $prev_short
                or preg_match('#^(主席|[^：，、。；]{2,20})：#u', $line)
                or preg_match('#^(時間|地點|主席|出席|列席|協商主題|決議|決定|協商結論|散會)#u', $line);
            if ($starts_new and $cur !== '') {
                $paras[] = $cur;
                $cur = '';
            }
            $cur .= $line;
            $prev_short = mb_strlen($line) < $width - 2;
        }
        if ($cur !== '') $paras[] = $cur;
        // 第一段發言之前是標頭（時間、地點、主席、協商主題），「協商主題：…」的冒號不能被當成發言人。
        // 第一段發言不一定是「主席：」：共同主持時主席用本名發言（LCIDC01_1097101_00007「林委員奕華：」），
        // 只認「主席：」的話整份都被換掉、一段發言都沒有。所以「主席：」或「某某委員／院長…：」都算，
        // 但「出席委員：」「列席…：」「協商…：」這類標頭不算
        foreach ($paras as $i => $para) {
            if (preg_match('#^主席：#u', $para)) break;
            if (preg_match('#^[^：，、。；]{0,8}(委員|院長|部長|長)[^：，、。；]{0,8}：#u', $para)
                and !preg_match('#^(出席|列席|協商|時間|地點|紀錄|記錄|主席\s)#u', $para)) break;
            $paras[$i] = str_replace('：', '︰', $para);
        }
        $out = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>';
        foreach ($paras as $para) {
            $out .= '<p>' . htmlspecialchars($para, ENT_QUOTES, 'UTF-8') . "</p>\n";
        }
        return $out . '</body></html>';
    }

    /**
     * @param string $html   tikahtml 內容
     * @param array  $meta   [
     *   'meet_id' => '委員會-11-5-20-18', 'meet_type' => '委員會', 'term' => 11, 'sessionPeriod' => 5,
     *   'committees' => [20], 'date' => '2026-06-10'（沒給就用公報文件的時間行）,
     *   'clips' => [['id' => 169894, 'name' => '林德福', 'start' => '2026-06-10T09:21:33+08:00', 'end' => '...'], ...],
     *   'fulls' => [['id' => 17504, 'start' => '...', 'end' => '...'], ...],
     * ]
     * @return array [docs(list of array), info(array)]
     */
    // 主席同一個 block 連講好幾件事（「…本案照案通過。」「現在處理第二案…」），在「宣告結果」之後接「開始新動作」的地方切成多則，
    // 段落切分才能把結果留在前一案、新動作放到下一案（2026-12-09）
    const CHAIR_DONE = '#(通過|無異議|沒有異議|處理完畢|宣讀完畢|列入紀錄|列入公報紀錄|照案處理)[^，。：:？]{0,6}[。！]?$#u';
    const CHAIR_NEXT = '#^(報告院會[，,]\s*)?(?!現在作以下|我們(?:就)?作以下)(現在|我們|接著|繼續|再來|下面|進行|先處理|在進行|請議事人員|請宣讀|請秘書長)#u';

    const FORUM_START = '#^(報告院會[，,]\s*)?(現在)?(開始)?進行國是論壇#u';

    public static function splitChairLines($lines)
    {
        $parts = [[]];
        foreach ($lines as $i => $l) {
            // 國是論壇的開場白（「卓院長、鄭副院長…早安」）跟「進行國是論壇，首先請○○委員發言」分開，開場才能自成一段（2026-12-14）
            if ($i > 0 and (preg_match(self::CHAIR_DONE, $lines[$i - 1]) and preg_match(self::CHAIR_NEXT, $l)
                or preg_match(self::FORUM_START, $l))) {
                $parts[] = [];
            }
            $parts[count($parts) - 1][] = $l;
        }
        return $parts;
    }

    public static function build($html, $meta)
    {
        // 不解析表決（parseVote 遇到人名對不上會丟例外，表決另有 gazette_vote index）
        $html = preg_replace('#<img[^>]*src="embedded:(image\d+\.\w+)"[^>]*>#', '〔圖$1〕', $html);
        $ret = GazetteTranscriptParser::parse($html, null, null, false);
        // 續冊沒有「時間：」行時用匯入端給的公報目錄日期（fallback_date），不然時鐘戳記全部沒有時間
        $date = $meta['date'] ?? ($ret->date ?? ($meta['fallback_date'] ?? null));
        $chair_raw = $ret->{'主席'} ?? null;
        $chair_name = null;
        if ($chair_raw) {
            // 「吳委員秉叡」「吳委員秉叡（召集委員）」
            $chair_name = self::chairName($chair_raw, $meta['term'] ?? null);
        }
        $persons = (array)($ret->person_count ?? []);

        $clips = $meta['clips'] ?? [];
        $fulls = $meta['fulls'] ?? [];
        $used_clips = [];
        $find_full = function($time) use ($fulls) {
            if (!$time) return null;
            $t = strtotime($time);
            foreach ($fulls as $full) {
                $s = strtotime($full['start']); $e = strtotime($full['end']);
                // 來源偶有壞掉的開始時間（ivod 13762 年份是 0021、一批舊影片是 1970），這種 Full 不採用；
                // 跨日的 Full（例如 2020-07 臨時會通宵審國民法官法的 12999）是真的，不設長度上限
                if ($s < 946684800 or $e <= $s) continue;
                if ($t >= $s and $t <= $e) {
                    return ['ivod_id' => intval($full['id']), 'offset' => $t - $s];
                }
            }
            return null;
        };
        $find_clip = function($name, $anchor) use ($clips, &$used_clips, $date) {
            $best = null; $best_diff = null;
            $name_key = self::nameKey($name);
            foreach ($clips as $clip) {
                if (self::nameKey($clip['name']) !== $name_key) continue;
                if ($date and substr($clip['start'], 0, 10) !== $date) continue;
                if (isset($used_clips[$clip['id']])) continue;
                $diff = $anchor ? abs(strtotime($clip['start']) - strtotime($anchor)) : 0;
                if (is_null($best) or $diff < $best_diff) { $best = $clip; $best_diff = $diff; }
            }
            // 時鐘錨點和 Clip 開始差超過 30 分鐘就不認（同一位委員一天可能質詢兩輪）
            if ($best and $anchor and $best_diff > 1800) return null;
            if ($best) $used_clips[$best['id']] = true;
            return $best;
        };
        $clock_to_time = function($h, $m) use ($date) {
            if (!$date) return null;
            return sprintf('%sT%02d:%02d:00+08:00', $date, intval($h), intval($m));
        };

        $docs = [];
        $header = null;
        $first_seen = false;
        $seq = 0;
        $section = null;
        $in_minutes = false;
        $turn_seq = 0; $turn_speaker = null; $turn_clock = null; $turn_first = false; $turn_clip = null;
        $anchor = null;           // 最近一個確定時間
        $anchor_source = null;
        $counts = ['gazette-clock' => 0, 'clip' => 0, 'interpolated' => 0, 'none' => 0];
        $turns_with_clip = 0;

        $blocks = $ret->blocks;
        // 分冊排版標記「（前接第三冊）」「（後接第二十四冊）」不是公報內容，整行拿掉
        foreach ($blocks as $i => $ls) {
            $blocks[$i] = array_values(array_filter($ls, fn($l) => !preg_match(self::VOLUME_MARK, trim($l))));
        }
        // 標題區塊最後的「立法院財政委員會函」是下一段公文的開頭（下一行就是「受文者：」），移到下一個 block
        $bkeys = array_keys($blocks);
        if (count($bkeys) > 1) {
            [$k0, $k1] = $bkeys;
            $moved = [];
            while ($blocks[$k0]) {
                $l = trim(end($blocks[$k0]));
                if ($l === '') { array_pop($blocks[$k0]); continue; }
                if (!preg_match('#函$#u', $l) or count($blocks[$k0]) <= 1) break;
                array_unshift($moved, array_pop($blocks[$k0]));
            }
            if ($moved) $blocks[$k1] = array_merge($moved, $blocks[$k1]);
        }

        foreach ($blocks as $block_idx => $lines) {
            $lines = array_values(array_filter(array_map('trim', $lines), fn($l) => $l !== ''));
            if (!count($lines)) continue;
            $first = $lines[0];

            // 段落標記（parser 合成的，不是公報文字）：更新狀態，不產生 doc
            if (strpos($first, '段落：') === 0 and count($lines) == 1) {
                $label = mb_substr($first, 3);
                if (preg_match('#^質詢：(.+)：(\d+):(\d+)$#u', $label, $m)) {
                    $turn_seq ++;
                    [$turn_speaker] = self::normalizeSpeaker($m[1], $chair_name, $meta['term'] ?? null);
                    $turn_clock = $clock_to_time($m[2], $m[3]);
                    $turn_first = true;
                    $turn_clip = $find_clip($turn_speaker, $turn_clock);
                    if ($turn_clip) $turns_with_clip ++;
                    if ($turn_clock) { $anchor = $turn_clock; $anchor_source = 'gazette-clock'; }
                    elseif ($turn_clip) { $anchor = $turn_clip['start']; $anchor_source = 'clip'; }
                    $in_minutes = false;
                } elseif ($label === '質詢結束') {
                    $turn_speaker = null; $turn_clip = null;
                } elseif (strpos($label, '議事錄：') === 0) {
                    $in_minutes = true;
                    $section = mb_substr($label, 4);
                } else {
                    $section = $label;
                }
                continue;
            }

            $kind = null; $speaker_raw = null; $speaker_name = null; $speaker_role = null; $speaker_title = null;
            $time = null; $time_source = null; $clip_id = null;
            $text_lines = $lines;

            if (!$first_seen and !count($docs)) {
                // 第一個內容區塊（前面可能有「段落：國是論壇」標記區塊，所以不看 block_idx）
                // 有會議標題、時間、地點、主席才是標題；沒有的（續冊開頭直接是審查結果、預算表）是附件
                $first_seen = true;
                // 「主席：請召集委員…」是續冊開頭的發言、不是標題的主席欄（標題寫「主　　席　韓院長國瑜」，沒有冒號）；
                // 當成標題會把發言吃掉、解析出假的標題（1150106_00005 等 161 份）
                $kind = (preg_grep('#紀錄|議事錄|^時[\s　]*間(?![\s　]*[：:])|^地[\s　]*點(?![\s　]*[：:])|^主[\s　]*席(?![\s　]*[：:])|^繼續開會#u', $lines)) ? '標題' : '附件';
                if ($kind === '標題') {
                    $header = self::parseHeader($lines);
                }
                // 解析器只讀第一個區塊的主席欄，前面插了「段落：國是論壇」標記區塊就讀不到（院會-11-6-6 國是論壇）：
                // 用標題區塊的主席；續冊沒有標題，用匯入端給的同一場同一天其他文件的主席
                if (!$chair_name) {
                    $chair_name = self::chairName($header['主席'] ?? '', $meta['term'] ?? null);
                    if (!$chair_name and !empty($meta['chair'])) {
                        $chair_name = $meta['chair'];
                    }
                }
            } elseif (strpos($first, '段落：議事錄：') === 0) {
                $kind = '議事錄';
                $in_minutes = true;
                $section = mb_substr($first, 7);
                array_shift($text_lines);
            } elseif (preg_match('#^([^：]{1,40})：#u', $first, $m) and self::isNonSpeakerLabel($m[1])
                and !preg_match('#表決結果|記名表決|贊成者|反對者|棄權者|表決時間|表決議題#u', implode("\n", $lines))) {
                // 提案人／連署人／主旨／(一)… 這類文件欄位：整段是附件（議事錄裡的就還是議事錄），文字原樣保留
                $kind = $in_minutes ? '議事錄' : '附件';
            } elseif (preg_match('#^([^：]{1,25})：(.*)$#us', $first, $m) and (array_key_exists($m[1], $persons)
                // 「副教授仉桂美書面資料：」的粗體標籤在 tika 裡帶換行（<b>…：\n</b>），persons 的 key 對不上；書面資料一律當成標籤
                or preg_match('#書面(?:資料|意見|報告|質詢)$#u', $m[1]))) {
                $speaker_raw = $m[1];
                [$speaker_name, $speaker_role, $speaker_title] = self::normalizeSpeaker($speaker_raw, $chair_name, $meta['term'] ?? null);
                $body = $m[2];
                // 公報時鐘戳記：「林委員德福：（9時21分）謝謝主席」
                if (preg_match('#^[（(](\d+)時(\d+)分[）)]#u', $body, $t)) {
                    $time = $clock_to_time($t[1], $t[2]);
                    $time_source = 'gazette-clock';
                    $body = preg_replace('#^[（(]\d+時\d+分[）)]#u', '', $body);
                } elseif (preg_match('#^[（(](\d+)時[）)]#u', $body, $t)) {
                    $time = $clock_to_time($t[1], 0);
                    $time_source = 'gazette-clock';
                    $body = preg_replace('#^[（(]\d+時[）)]#u', '', $body);
                }
                $body = str_replace('（發言結束）', '', $body);
                $text_lines[0] = trim($body);
                $in_minutes = false;
                if ($speaker_title and strpos($speaker_title, '書面') === 0) {
                    $kind = '附件';
                } elseif ($speaker_role === '主席' and mb_strlen(preg_replace(self::IMG_MARK, '', implode('', $text_lines))) <= 60) {
                    $kind = '主席程序';
                } else {
                    $kind = '發言';
                }
                // 這一輪質詢的第一個 block：沒有公報戳記就用 Clip 起點
                if ($turn_first and $speaker_name === $turn_speaker) {
                    $turn_first = false;
                    if (!$time and $turn_clip) { $time = $turn_clip['start']; $time_source = 'clip'; }
                }
                if ($turn_clip and $turn_speaker) {
                    $clip_id = intval($turn_clip['id']);
                }
            } else {
                $prev = count($docs) ? $docs[count($docs) - 1] : null;
                if ($in_minutes) {
                    $kind = '議事錄';
                } elseif (preg_match('#表決結果|記名表決|贊成者|反對者|棄權者|表決時間|表決議題#u', implode("\n", $lines))) {
                    $kind = '宣讀表決';
                } elseif ($prev and $prev['speaker_raw'] and in_array($prev['kind'], ['發言', '附件'])) {
                    // 同一人發言被報告內的小標題切開（例：央行總裁報告的「四、金融業務檢查」），接續前一個 block 的發言者
                    $kind = $prev['kind'];
                    $speaker_raw = $prev['speaker_raw']; $speaker_name = $prev['speaker_name'];
                    $speaker_role = $prev['speaker_role']; $speaker_title = $prev['speaker_title'];
                    $clip_id = $prev['clip_id'];
                } else {
                    $kind = '附件';
                }
            }

            // 休息／繼續開會／散會的時鐘也是錨點
            foreach ($lines as $l) {
                if (preg_match('#^(休息|繼續開會|散會|現在開會|開會)[（(](\d+)時(\d+)分[）)]#u', $l, $t)) {
                    $clock = $clock_to_time($t[2], $t[3]);
                    if ($clock) { $anchor = $clock; $anchor_source = 'gazette-clock'; }
                    if (!$time and $kind !== '附件' and $kind !== '議事錄') { $time = $clock; $time_source = 'gazette-clock'; }
                }
            }
            if ($time) {
                $anchor = $time; $anchor_source = $time_source;
            } elseif ($anchor and in_array($kind, ['發言', '主席程序', '宣讀表決'])) {
                $time = $anchor; $time_source = 'interpolated';
            }
            $parts = [$text_lines];
            if ($speaker_role === '主席' and in_array($kind, ['發言', '主席程序']) and count($text_lines) > 1) {
                $parts = self::splitChairLines($text_lines);
            }
            $block_kind = $kind;
            foreach ($parts as $part_idx => $text_lines) {
            if (count($parts) > 1) {
                $kind = mb_strlen(preg_replace(self::IMG_MARK, '', implode('', $text_lines))) <= 60 ? '主席程序' : '發言';
            }
            $counts[$time_source ?? 'none'] ++;

            $text = implode("\n", $text_lines);
            $doc = [
                'id' => sprintf('%s-%04d', $meta['lcidc_id'], $seq),
                'lcidc_id' => $meta['lcidc_id'],
                'gazette_id' => $meta['gazette_id'] ?? null,
                'agenda_id' => $meta['agenda_id'] ?? null,
                'meet_id' => $meta['meet_id'] ?? null,
                'meet_type' => $meta['meet_type'] ?? null,
                'term' => $meta['term'] ?? null,
                'sessionPeriod' => $meta['sessionPeriod'] ?? null,
                'committees' => $meta['committees'] ?? [],
                'date' => $date,
                'seq' => $seq,
                'block_line' => $ret->block_lines[$block_idx] ?? null,
                'block_part' => $part_idx,
                'kind' => $kind,
                'section' => $section,
                'speaker_raw' => $speaker_raw,
                'speaker_name' => $speaker_name,
                'speaker_role' => $speaker_role,
                'speaker_title' => $speaker_title,
                'turn_seq' => $turn_speaker ? $turn_seq : null,
                'turn_speaker' => $turn_speaker,
                'text' => $text,
                'chars' => mb_strlen(preg_replace('#\s#u', '', $text)),
                'time_start' => $time,
                'time_source' => $time_source,
                'clip_id' => $clip_id,
                'video' => $find_full($time),
                'page_start' => $meta['page_start'] ?? null,
                'page_end' => $meta['page_end'] ?? null,
                'source_url' => $meta['source_url'] ?? null,
            ];
            // 連續、沒有發言者的附件（預算決議全文、公文…）併成一則：附件裡的「提案人：」「(一)」不該切成上千則
            $last = count($docs) - 1;
            if ($kind === '附件' and is_null($speaker_raw) and $last >= 0 and $docs[$last]['kind'] === '附件'
                and is_null($docs[$last]['speaker_raw']) and $docs[$last]['section'] === $section) {
                $docs[$last]['text'] .= "\n" . $text;
                $docs[$last]['chars'] += $doc['chars'];
                $counts[$time_source ?? 'none'] --;
                continue;
            }
            $docs[] = $doc;
            $seq ++;
            }
            $kind = $block_kind;
        }

        // 圖片標記抽成 images（$meta['images']：tika 圖名 → 網址、縮圖、寬高；對不到或太小的圖直接拿掉）
        $img_stat = ['hit' => 0, 'miss' => 0];
        foreach ($docs as &$d) {
            $d['images'] = [];
            if (strpos($d['text'], '〔圖') === false) continue;
            preg_match_all(self::IMG_MARK, $d['text'], $ms);
            foreach ($ms[1] as $name) {
                if ($img = $meta['images'][$name] ?? null) {
                    $d['images'][] = $img;
                    $img_stat['hit'] ++;
                } else {
                    $img_stat['miss'] ++;
                }
            }
            $d['text'] = trim(preg_replace("#\n{2,}#", "\n", preg_replace(self::IMG_MARK, '', $d['text'])));
            $d['chars'] = mb_strlen(preg_replace('#\s#u', '', $d['text']));
        }
        unset($d);

        // 宣讀的提案（附件）、發言裡附的黨團共識拆成結構（2026-12-10，第 7 版）
        foreach ($docs as &$d) {
            $d['proposals'] = $d['kind'] === '附件' ? self::parseProposals($d['text'], $meta['term'] ?? null) : [];
            $d['consensus'] = self::parseConsensus($d['text'], $meta['term'] ?? null);
            $d['agenda_items'] = ($meta['meet_type'] ?? null) === '院會' ? self::parseAgendaItems($d['text']) : [];
        }
        unset($d);

        // 官員、其他身分的發言者對回名單補機關：先看這份文件的標題區塊，再看同一場其他文件的（$meta['persons']，多天會議的續篇沒有名單）
        $persons = array_merge($header['與會人員'] ?? [], $meta['persons'] ?? []);
        $org_stat = ['list' => 0, 'index' => 0, 'staff' => 0, 'none' => 0];
        $org_cache = [];
        foreach ($docs as &$d) {
            $d['speaker_org'] = null;
            if (!in_array($d['speaker_role'], ['官員', '其他']) or !$d['speaker_name']) continue;
            $title = preg_replace('#^書面.*$#u', '', (string)$d['speaker_title']) ?: null;
            $ck = $d['speaker_name'] . '|' . $title;
            if (!array_key_exists($ck, $org_cache)) {
                $p = self::matchPerson($d['speaker_name'], $title, $persons);
                if ($p and $p['機關']) {
                    $org_cache[$ck] = [$p['機關'], 'list'];
                } elseif ($org = self::matchPersonIndex($d['speaker_name'], $title, $date)) {
                    // 這份文件開頭沒有名單（有些委員會紀錄只有時間地點主席），用別場名單裡同姓名同職稱的人
                    $org_cache[$ck] = [$org, 'index'];
                } elseif ($d['speaker_role'] === '官員' and in_array($title, ['主任秘書', '秘書長', '副秘書長', '專門委員'])) {
                    // 名單上沒有的主任秘書、秘書長是立法院自己的幕僚（委員會主任秘書、院會秘書長）
                    $org_cache[$ck] = ['立法院', 'staff'];
                } else {
                    $org_cache[$ck] = [null, 'none'];
                }
            }
            [$d['speaker_org'], $how] = $org_cache[$ck];
            $org_stat[$how] ++;
        }
        unset($d);

        $info = [
            'header' => $header,
            'org' => $org_stat,
            'img' => $img_stat,
            'title' => $ret->title ?? null,
            'date' => $date,
            'chair' => $chair_name,
            'blocks' => count($docs),
            'turns' => $turn_seq,
            'turns_with_clip' => $turns_with_clip,
            'time' => $counts,
            'kinds' => array_count_values(array_column($docs, 'kind')),
        ];
        return [$docs, $info];
    }
}
