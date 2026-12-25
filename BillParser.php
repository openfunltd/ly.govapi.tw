<?php

class BillParser
{
    public static function getListFromWeb($dir)
    {
        foreach (glob($dir . "/*.gz") as $f) {
		    yield [basename($f), filemtime($f)];
	    }
    }

    public static function getListFromFileAndDir($list_file, $dir)
    {
        $fp = fopen($list_file, 'r');
        while ($line = fgets($fp)) {
            $obj = json_decode($line);
            $id = $obj->id;
            if (!file_Exists($dir . "/{$id}.gz")) {
                continue;
            }

            $f = $dir . "/{$id}.gz";
		    yield [basename($f), filemtime($f), $obj];

        }
    }

    public static function parsePerson($person)
    {
        $persons = preg_split('#　　#u', $person);
        $persons = array_map(function($s) {
            return trim(str_replace('　', '', $s));
        }, $persons);
        $persons = array_values(array_filter($persons, 'strlen'));
        return $persons;
    }

    public static function parseOldBillDetail($billno, $doc)
    {
        $th_dom = $doc->getElementById('t1');
        $tbody_dom = $th_dom->parentNode;
        while ($tbody_dom->nodeName != 'tbody') {
            $tbody_dom = $tbody_dom->parentNode;
            if (!$tbody_dom) {
                throw new Exception($billno);
            }
        }
        $obj = new StdClass;
        $obj->billNo = $billno;

        foreach ($tbody_dom->childNodes as $tr_dom) {
            if ($tr_dom->nodeName != 'tr') {
                continue;
            }
            $th_dom = $tr_dom->getElementsByTagName('th')->item(0);
            $key = trim($th_dom->nodeValue);

            if (in_array($key, array('審查委員會', '議案名稱', '提案單位/提案委員', '議案狀態', '交付協商'))) {
                $td_dom = $tr_dom->getElementsByTagName('td')->item(0);
                $value = trim($td_dom->nodeValue);
                if ($key == '議案狀態' and preg_match('#三讀 (\d+/\d+/\d+通過) #', $value, $matches)) {
                    $value = '三讀';
                }
                $obj->{$key} = $value;
            } else if ($key == '相關附件') {
                $obj->{'相關附件'} = array();
                preg_match_all('/<a class="[^"]*"[^>]*href="([^"]*)"\s+title="([^"]*)"/', $doc->saveHTML($tr_dom), $matches);
                foreach ($matches[0] as $idx => $m) {
                    $o = new StdClass;
                    $o->{'網址'} = trim($matches[1][$idx]);
                    $o->{'名稱'} = trim($matches[2][$idx]);
                    $obj->{'相關附件'}[] = $o;
                }
            } else if ($key == '關連議案') {
                $obj->{'關連議案'} = array();
                foreach ($tr_dom->getElementsByTagName('a') as $a_dom) {
                    $name = preg_split("/\s+/", trim($a_dom->nodeValue));
                    $billno = explode("'", $a_dom->getAttribute('onclick'))[1];
                    $obj->{'關連議案'}[] = array(
                        'billNo' => $billno,
                        '提案人' => $name[0],
                        '議案名稱' => $name[1],
                    );
                }
            } else if ('提案人' == $key or '連署人' == $key) {
                $obj->{$key} = '';
                if (preg_match("/getLawMakerName\('([^']*)', '([^']*)'\);/", $doc->saveHTML($tr_dom), $matches)) {
                    $obj->{$key} = self::parsePerson(trim($matches[2]));
                }
            } else if ('議案流程' == $key) {
                $obj->{'議案流程'} = array();
                foreach ($tr_dom->getElementsByTagName('tbody')->item(0)->getElementsByTagName('tr') as $sub_tr_dom) {
                    $record = array();
                    $sub_td_doms = $sub_tr_dom->getElementsByTagName('td');
                    $record['會期'] = trim($sub_td_doms->item(0)->nodeValue);
                    $record['日期'] = array();
                    foreach ($sub_td_doms->item(1)->getElementsByTagName('div')->item(0)->childNodes as $dom) {
                        if ($dom->nodeName == 'a') {
                            $d = $dom->nodeValue;
                        } else if ($dom->nodeName == '#text' and trim($dom->nodeValue)) {
                            $d = $dom->nodeValue;
                        } else {
                            continue;
                        }
                        if (!preg_match('#(\d+)/(\d+)/(\d+)#', $d, $matches)) {
                            continue;
                        }
                        $record['日期'][] = sprintf("%04d-%02d-%02d", 1911 + intval($matches[1]), $matches[2], $matches[3]);
                    }
                    $record['院會/委員會'] = trim($sub_td_doms->item(2)->nodeValue);
                    $record['狀態'] = '';
                    foreach ($sub_td_doms->item(3)->childNodes as $n) {
                        if ($n->nodeName == '#text') {
                            $record['狀態'] .= trim($n->nodeValue);
                        }
                    }
                    $record['狀態'] = preg_replace('/\s+/', ' ', $record['狀態']);
                    $obj->{'議案流程'}[] = $record;
                }
            } else {
                $td_dom = $tr_dom->getElementsByTagName('td')->item(0);
                throw new Exception("{$key} 找不到");
            }
        }
        return $obj;
    }

    public static function parseBillDetail($billno, $content)
    {
        $doc = new DOMDocument;
        $content = str_replace('<head>', '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8">', $content);
        @$doc->loadHTML($content);
        if ($th_dom = $doc->getElementById('t1')) {
            return self::parseOldBillDetail($billno, $doc);
        }
        $h4_dom = $doc->getElementsByTagName('h4')->item(0);
        if (!$h4_dom) {
            foreach ($doc->getElementsByTagName('span') as $span_dom) {
                if ($span_dom->getAttribute('class') == 'card-title fs-5 mb-3') {
                    $h4_dom = $span_dom;
                    break;
                }
            }
        }
        if (!$h4_dom) {
            throw new Exception("unknown {$billno}: h4 not found");
        }
        $obj = new StdClass;
        $obj->billNo = $billno;
        $obj->{'相關附件'} = [];
        $obj->{'議案流程'} = [];
        $obj->{'關連議案'} = [];
        $obj->{'議案名稱'} = $h4_dom->nodeValue;
        $dom = $h4_dom;
        while ($dom = $dom->nextSibling) {
            if ($dom->nodeName == 'div' and $dom->getAttribute('class') == 'row' and $h6_dom = $dom->getElementsByTagName('h6')->item(0)) {
                $obj->{'提案單位/提案委員'} = $h6_dom->nodeValue;
                break;
            }
        }
        if (!$dom) {
            foreach ($h4_dom->parentNode->getElementsByTagName('span') as $span_dom) { 
                if (strpos($span_dom->getAttribute('class'), 'text-grey mb-2') === 0) {
                    $dom = $span_dom;
                    $obj->{'提案單位/提案委員'} = $span_dom->nodeValue;
                    break;
                }
            }
        }
        if (!$dom) {
            throw new Exception("unknown {$billno}: no 提案單位");
        }
        while ($dom = $dom->nextSibling) {
            if ($dom->nodeName == 'div' and $span_dom = $dom->getElementsByTagName('span')->item(0) and (strpos($span_dom->getAttribute('class'), 'fw-bolder') !== false)) {
                $obj->{'議案狀態'} = $span_dom->nodeValue;
                break;
            }
        }
        if (!$dom) {
            foreach ($h4_dom->parentNode->getElementsByTagName('span') as $span_dom) { 
                if (strpos($span_dom->getAttribute('class'), 'mb-2  fw-bolder') !== false) {
                    $dom = $span_dom->parentNode;
                    $obj->{'議案狀態'} = $span_dom->nodeValue;
                    break;
                }
            }
        }
        if (preg_match('#三讀 \(\d+/\d+/\d+通過\)#', $obj->{'議案狀態'}, $matches)) {
            $obj->{'議案狀態'} = '三讀';
        }
        if (!$dom) {
            throw new Exception("unknown {$billno}: no 議案狀態");
        }
        foreach ($dom->parentNode->getElementsByTagName('a') as $a_dom) {
            if (strpos($a_dom->getAttribute('class'), 'Ur-BadgeLink') !== false) {
                $f = new StdClass;
                $f->{'名稱'} = trim($a_dom->nodeValue);
                $f->{'網址'} = $a_dom->getAttribute('href');
                $obj->{'相關附件'}[] = $f;
            }
        }

        // 「審查報告 發文附件」按鈕：點了才用 getDpaperList 取附件網址。2026 年 4 月底起議事網在參數後面多了 $event、
        // 屬性改成 v-on:click.prevent 並換行，原本的寫法比對不到，之後的審查報告都沒抓到附件
        if (preg_match('#handleClick\(&\#39;(\d+)&\#39;,\s*&\#39;(\d+)&\#39;[^)]*\)"[^>]*?title="([^"]*)"#', $content, $matches)) {
            $billNo = $matches[1];
            $docuNo = $matches[2];
            $doc_title = $matches[3];
            $target = __DIR__ . "/imports/bill/bill-html/dpaper-list/{$billNo}-{$docuNo}.json";
            if (!file_exists($target)) {
                $url = "https://ppg.ly.gov.tw/ppg/api/v1/getDpaperList?billNo={$billNo}&docuNo={$docuNo}";
                error_log("download {$url}");
                $curl = curl_init($url);
                curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                // ipv4
                curl_setopt($curl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                $content = curl_exec($curl);
                sleep(1);   // 一次補很多議案時不要連續打議事網
                // 失敗（被擋、逾時）不要存，不然之後永遠讀到空的
                if ($content and is_object(json_decode($content))) {
                    file_put_contents($target, $content);
                }
            }

            if ($doc_title == '審查報告 發文附件' and file_exists($target)) {
                $doc_obj = json_decode(file_get_contents($target));
                // 如果另外有審查報告，那就把原先的審查報告移除
                $obj->{'相關附件'} = array_values(array_filter($obj->{'相關附件'}, function($f) {
                    return strpos($f->{'名稱'}, '含審查報告') === false;
                }));

                foreach ($doc_obj as $type => $urls) {
                    foreach (array_values(array_filter(explode(',', (string)$urls))) as $idx => $url) {
                        $f = new StdClass;
                        $f->{'名稱'} = "關係文書(含審查報告)" . strtoupper($type) . ($idx + 1);
                        $f->{'網址'} = $url;
                        $obj->{'相關附件'}[] = $f;
                    }
                }
            }
        }

        $list_groups = [];
        foreach ($doc->getElementsByTagName('h3') as $h3_dom) {
            $list_groups[] = $h3_dom;
        }

        if (!$list_groups) {
            foreach ($doc->getElementsByTagName('span') as $span_dom) {
                if (strpos($span_dom->getAttribute('class'), 'text-lagoon') === false) {
                    continue;
                }
                $dom = $span_dom;
                while ($dom = $dom->parentNode) {
                    if ($dom->nodeName == 'article') {
                        $list_groups[] = $span_dom;
                        break;
                    }
                }
            }
        }

        foreach ($list_groups as $h3_dom) {
            if ($h3_dom->nodeValue == '關聯議案') {
                $dom = $h3_dom->parentNode;
                foreach ($dom->getElementsByTagName('a') as $a_dom) {
                    if (!preg_match('#/ppg/bills/(.*)/details#', $a_dom->getAttribute('href'), $matches)) {
                        throw new Exception("unknown {$billno}: wrong link " . $a_dom->getAttribute('href'));
                    }
                    $b = new StdClass;
                    $b->billNo = $matches[1];
                    $b->{'議案名稱'} = $a_dom->nodeValue;
                    $obj->{'關連議案'}[] = $b;
                }
            } else if (in_array($h3_dom->nodeValue, ['提案人', '連署人'])) {
                $type = $h3_dom->nodeValue;
                $obj->{$type} = [];
                foreach ($h3_dom->parentNode->getElementsByTagName('a') as $a_dom) {
                    $obj->{$type}[] = $a_dom->nodeValue;
                }
            } else if ($h3_dom->nodeValue == '審議進度') {
                $dom = $h3_dom->parentNode;
                foreach ($dom->getElementsByTagName('dl') as $dl_dom) {
                    $p = new StdClass;
                    $p->{'日期'} = [];
                    $dt_dom = $dl_dom->getElementsByTagName('dt')->item(0);
                    if ($dt_dom->nodeValue == '') {
                        continue;
                    }
                    if ($dt_dom->getElementsByTagName('h5')->length) {
                        $p->{'狀態'} = $dt_dom->getElementsByTagName('h5')->item(0)->nodeValue;
                    } else {
                        $p->{'狀態'} = $dt_dom->getElementsByTagName('span')->item(0)->nodeValue;
                    }

                    $dd_dom = $dl_dom->getElementsByTagName('dd')->item(0);
                    $text = '';
                    if ($dd_dom->getElementsByTagName('h5')->length) {
                        $text = trim($dd_dom->getElementsByTagName('h5')->item(0)->nodeValue);
                    } else {
                        $text = trim($dd_dom->getElementsByTagName('span')->item(0)->nodeValue);
                    }
                    if ($text == '') {
                        // TODO: 委員會發文？
                    } else if (preg_match('#^(.*) (\d*-.*)$#', $text, $matches)) {
                        $p->{'會期'} = $matches[2];
                        $p->{'院會/委員會'} = trim($matches[1]);
                    } elseif (in_array($text, ['議事處', '資訊處']) or preg_match('#^[^\s]+委員會$#u', trim($text))) {
                        $p->{'院會/委員會'} = trim($text);
                    } else {
                        //throw new Exception("unknown {$billno}: wrong text {$text}");
                    }
                    foreach ($dl_dom->getElementsByTagName('p') as $p_dom) {
                        if (strpos($p_dom->getAttribute('class'), 'card-text') !== false) {
                            if (preg_match('#(\d+)年(\d+)月(\d+)日#', $p_dom->nodeValue, $matches)) {
                                if ($matches[1] > 150) {
                                    $p->{'日期'}[] = sprintf("%04d-%02d-%02d", $matches[1], $matches[2], $matches[3]);
                                } else {
                                    $p->{'日期'}[] = sprintf("%04d-%02d-%02d", 1911 + intval($matches[1]), $matches[2], $matches[3]); 
                                }
                            } else {
                                throw new Exception("unknown {$billno}: wrong date {$p_dom->nodeValue}");
                            }
                        }
                    }

                    $obj->{'議案流程'}[] = $p;
                }
            }
        }

        // check 協商會議
        foreach ($doc->getElementsByTagName('a') as $a_dom) {
            if (!preg_match('#^(\d+)/(\d+)/(\d+) 協商會議#', $a_dom->nodeValue, $matches)) {
                continue;
            }

            $href = $a_dom->getAttribute('href');
            if (!preg_match('#consult-among-political-parties/(\d+)#', $href, $matches2)) {
                continue;
            }
            $p = new StdClass;
            $p->{'日期'} = [sprintf("%04d-%02d-%02d", 1911 + intval($matches[1]), $matches[2], $matches[3])];
            $p->{'狀態'} = '黨團協商';
            $p->{'院會/委員會'} = '黨團協商';
            $p->{'會議代碼'} = '黨團協商-' . $matches2[1];
            $obj->{'議案流程'}[] = $p;
        }

        return $obj;
    }

    public static function onlystr($str)
    {
        return preg_Replace('/\s+/', '', $str);
    }

    public static function parseTikaBillDoc($billNo, $content, $obj, $date = null)
    {
        $record = new StdClass;
        $record->billNo = $billNo;

        $doc = new DOMDocument;
        if (!$content) {
            throw new Exception("{$billNo} no content");
        }
        $content = str_replace('<head>', '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8">', $content);
        @$doc->loadHTML($content);

        if ($obj->proposalType != 3) {
            // 處理院總號
            foreach ($doc->getElementsByTagName('p') as $p_dom) {
                if ($p_dom->getAttribute('class') == '院總號') {
                    $record->{'字號'} = preg_replace('#\s#', '', $p_dom->parentNode->parentNode->nodeValue);
                }
            }
        }

        if (in_array($obj->proposalType, [1, 2])) { // 政府提案 or 委員提案
            foreach ($doc->getElementsByTagName('p') as $p_dom) {
                $text = ltrim($p_dom->nodeValue);
                if (preg_match('#立法院第(\d+)屆第(\d+)會期第(\d+)次會議議案關係文書#', $text, $matches)) {
                    $record->term = intval($matches[1]);
                    $record->sessionPeriod = intval($matches[2]);
                    $record->sessionTimes = intval($matches[3]);
                } elseif (preg_match('#立法院第(\d+)屆第(\d+)會期第(\d+)次臨時會第(\d+)次會議議案關係文書#', $text, $matches)) {
                    $record->term = intval($matches[1]);
                    $record->sessionPeriod = intval($matches[2]);
                    $record->sessionTimes = intval($matches[3]);
                } elseif (preg_match('#立法院第(\d+)屆第(\d+)會期第(\d+)次全院委員會議案關係文書#', $text, $matches)) {
                    $record->term = intval($matches[1]);
                    $record->sessionPeriod = intval($matches[2]);
                    $record->sessionTimes = intval($matches[3]);
                } else if (strpos($text, '案由：') === 0) {
                    $record->{'案由'} = trim(mb_substr($text, 3));
                } elseif (strpos($text, '說明：') === 0) {
                    $record->{'說明'} = trim(mb_substr($text, 3));
                    while ($p_dom = $p_dom->nextSibling) {
                        if ($p_dom->nodeName != 'p') {
                            continue;
                        }
                        if (strpos($p_dom->getAttribute('class'), '說明') === 0) {
                            $record->{'說明'} .= "\n" . trim($p_dom->nodeValue);
                        }
                    }
                    $record->{'說明'} = trim($record->{'說明'});
                } elseif ($obj->proposalType == 2 and (strpos($text, '提案人：') === 0 or strpos($text, '連署人：') === 0)) {
                    $type = explode('：', $text)[0];
                    if ($record->term) {
                        $term = $record->term;
                    } elseif ($obj->term) {
                        $term = $obj->term;
                    } else {
                        throw new Exception("{$billNo} no term");
                    }
                    $record->{$type} = GazetteParser::parsePeople(mb_substr($text, 3), $term, '提案');
                }
            }
        }

        $skip_table = false;
        $tables = [];
        // 有的時候同一個表格會被拆成好幾個 table ，因此需要合併起來
        for ($i = 0; $i < $doc->getElementsByTagName('table')->length; $i ++) {
            $table_dom = $doc->getElementsByTagName('table')->item($i);

            if (!$table_dom->getElementsByTagName('td')->length) {
                continue;
            }
            $parent_dom = $table_dom;
            // 跳過 table 內的 table
            while ($parent_dom = $parent_dom->parentNode) {
                if ($parent_dom->nodeName == 'table') {
                    continue 2;
                }
            }

            // 如果是最上面的院組號表格就跳過
            $title = self::tableTitle($table_dom->getElementsByTagName('td')->item(0)->nodeValue);
            $title = str_replace('　', '', $title);
            if ($p_dom = $table_dom->getElementsByTagName('p')->item(0)) {
                if ($p_dom->getAttribute('class') == '院總號') {
                    continue;
                }
                if ($p_dom->getAttribute('class') == '官員提案') {
                    continue;
                }
                if ($p_dom->getAttribute('class') == '表格內文頂頭') {
                    error_log("skip $title");
                    continue;
                }
            }
            if (strpos($title, '附表：') === 0 or strpos($title, '院總第') === 0) {
                continue;
            }
            $table_data = new StdClass;
            $table_data->title = $title;
            $table_data->tr_doms = [];
            $tr_dom = $table_dom->getElementsByTagName('tr')->item(0);
            $first_td_doms = $tr_dom->getElementsByTagName('td');
            $table_data->first_td_doms = $first_td_doms;
            foreach ($table_dom->getElementsByTagName('tr') as $tr_dom) {
                $table_data->tr_doms[] = $tr_dom;
            }

            // 檢查跟下個 table 之間還有沒有文字
            $check_table_dom = $table_dom;
            while (true) {
                $has_text = false;
                while ($check_table_dom = $check_table_dom->nextSibling) {
                    if ($check_table_dom->nodeName == '#text'
                        and trim($check_table_dom->nodeValue) == '') {
                        continue;
                    } elseif ($check_table_dom->nodeName == 'table') {
                        error_log("check next table" . $check_table_dom->getElementsByTagName('td')->item(0)->nodeValue);
                        break;
                    } elseif ($check_table_dom->nodeName == 'p' and trim($check_table_dom->nodeValue) == '') {
                        continue;
                    } elseif ($check_table_dom->nodeName == 'div' and $check_table_dom->getAttribute('class') == 'footer') {
                        continue;
                    } else {
                        error_log("check text: " . $doc->saveHTML($check_table_dom));
                        $has_text = true;
                        break 2;
                    }
                }

                if (!$has_text and $check_table_dom and $check_table_dom->nodeName == 'table') {
                    foreach ($check_table_dom->getElementsByTagName('tr') as $tr_dom) {
                        $table_data->tr_doms[] = $tr_dom;
                    }
                    $i ++;
                    continue;
                }
                break;
            }

            $tables[] = $table_data;
        }

        // 跨頁的對照表有時被拆成兩張、中間夾了文字，上面的合併沒接上：第二張沒有標題列（第一列就是條文、欄數跟前一張的資料列一樣），
        // 接到前一張後面（202110209190000 資源回收再利用法：第一張 12 列、接續的 55 列原本被跳過）
        $merged = [];
        foreach ($tables as $table_data) {
            $prev = end($merged);
            if ($prev and $table_data->first_td_doms->length > 1 and count($prev->tr_doms) > 1) {
                $prev_last = $prev->tr_doms[count($prev->tr_doms) - 1]->getElementsByTagName('td')->length;
                if ($prev_last == $table_data->first_td_doms->length
                    and !preg_match('#(對照表|條文|說明)$#u', $table_data->title)) {
                    foreach ($table_data->tr_doms as $tr_dom) {
                        $prev->tr_doms[] = $tr_dom;
                    }
                    continue;
                }
            }
            $merged[] = $table_data;
        }
        $tables = $merged;

        foreach ($tables as $table_data) {
            // 每張表用自己的標題判斷（原本用的是迴圈最後一張表的標題：對照表被拆成兩張、第二張開頭是條文內容時，
            // 第一張也被跳過，例：202110209190000 資源回收再利用法）
            $title = $table_data->title;
            $tr_doms = $table_data->tr_doms;
            $first_td_doms = $table_data->first_td_doms;

            if ($first_td_doms->length == 1) {
                if (preg_match('#.*(草案|草案對照表|條文對照表)$#u', $title)) {
                    $skip_table = false;
                } elseif (strpos($title, '審查會通過條文') !== false and strpos($title, '條文對照表') !== false) {
                    $skip_table = false;
                } elseif (preg_match('#委員.*擬具.*案#u', $title)) {
                    $skip_table = false;
                } else {
                    $skip_table = true;
                    error_log('skip: ' . $title);
                    continue;
                }
            }

            if ($skip_table) {
                continue;
            }

            if ($tr_doms) {
                $record->{'對照表'} = $record->{'對照表'} ?? [];
                try {
                    foreach (self::getDiffTableFromTrs($tr_doms, $doc, $billNo, $date, $obj->title ?? null) as $diff) {
                        if (!is_null($diff)) {
                            $record->{'對照表'}[] = $diff;
                        }
                    }
                } catch (Exception $e) {
                    error_log("{$billNo} {$e->getMessage()}");
                }
            }
        }


        return $record;
    }

    /**
     * 對照表標題格的文字。tika 有時會把下一列的欄位名稱（例如「現行條文」）塞進標題格，
     * 變成「條文對照表 現行條文」，標題就對不到「…條文對照表」整張表被跳過
     * （203110273290000 公教人員保險法審查報告），所以去掉標題後面多出來的欄位名稱。
     */
    public static function tableTitle($text)
    {
        $title = trim($text);
        return preg_replace('#\s+(審查會通過條文|再修正條文|修正條文|增訂條文|現行條文|說明)$#u', '', $title);
    }

    /**
     * 對照表沒有標題列（表格第一列就是「增訂條文｜說明」這種表頭）時，用議案名稱「」裡的法案名稱當標題
     * （例：1050923070200500「長期照顧服務法增訂第十三條之一條文草案」、1090707070200200）
     */
    protected static function fallbackDiff($fallback_title, $billNo, $date)
    {
        if (!$fallback_title or !preg_match('#「([^」]+)」#u', $fallback_title, $m)) {
            throw new Exception("{$billNo} 沒有標題");
        }
        $diff = new StdClass;
        $diff->title = $m[1];
        $names = [];
        $diff->law_id = self::parseLaws("「{$m[1]}」", $names, $date)[0] ?? null;
        $diff->law_name = $names[0] ?? null;
        $diff->{'立法種類'} = null;
        return $diff;
    }

    public static function getDiffTableFromTrs($tr_doms, $doc, $billNo, $date, $fallback_title = null)
    {
        if (in_array($billNo, [
            "1010224070100900", // 缺少欄位？
            "1000309070100300", 
            "1000331070100400",
            "1101206070200300",
        ])) {
            return;
        }
        $diff = null;
        $diff_type = '一般';
        $cols = null;

        $lineno = 0;
        while (count($tr_doms)) {
            $lineno ++;
            $tr_dom = array_shift($tr_doms);
            $td_doms = $tr_dom->getElementsByTagName('td');

            if ($td_doms->length == 1) {
                $title = self::tableTitle($td_doms->item(0)->nodeValue);
                if (!is_null($diff) and !is_null($diff->{'立法種類'})) {
                    yield $diff;
                }
                if (strpos($title, '審查通過') !== false or strpos($title, '審查會通過') !== false) {
                    $title = '審查會通過';
                }
                $diff = new StdClass;
                $diff->title = $title;
                $names = [];
                $diff->law_id = self::parseLaws("「{$title}」", $names, $date)[0];
                $diff->law_name = $names[0];
                $diff->{'立法種類'} = null;
                continue;
            }

            $values = [];
            foreach ($td_doms as $td_dom) {
                $v = trim($td_dom->nodeValue);
                $v = preg_replace('#（.*）#u', '', $v);
                $v = trim($v);
                $v = str_replace('　', '', $v);
                $values[] = $v;
            }
            if (implode('', $values) == '') {
                continue;
            }

            // 表頭比對前去掉所有空白（1060306070200200 的表頭是「說 明」，中間夾半形空白）
            switch (implode(',', array_map(fn($v) => preg_replace('#\s+#u', '', $v), $values))) {
            case '再修正條文,修正條文,現行條文,說明':
                if (!is_null($diff->{'立法種類'})) {
                    yield $diff;
                    $title = $diff->title;
                    $diff = new StdClass;
                    $diff->title = $title;
                }
                $diff->{'立法種類'} = '再修正條文';
                $cols = ['再修正', '修正', '現行', '說明'];
                continue 2;

            case '修正條文,現行條文,說明':
            case '修正後條文,現行條文,說明':
            case '修正條文,現行條文,修正說明':
            case '修正條文,原條文,說明':   // 1090928070200800
            case '修正條文,現行規定,說明':
            case '修正規定,現行規定,說明':
            case '修正前言,現行前言,說明':
            case '修正條文,現行公布條文,說明':
            case '修正草案,現行條文,說明':
                if ($billNo == '1050225070201400') {
                    $diff = new StdClass;
                    $diff->title = '立法院職權行使法部分條文修正草案對照表';
                } else if (is_null($diff)) {
                    $diff = self::fallbackDiff($fallback_title, $billNo, $date);
                }
                if (!is_null($diff->{'立法種類'})) {
                    yield $diff;
                    $title = $diff->title;
                    $diff = new StdClass;
                    $diff->title = $title;
                }
                $diff->{'立法種類'} = '修正條文';
                $cols = ['修正', '現行', '說明'];
                continue 2;
            case '增訂條文,說明':
            case '條文,說明':
                if ($billNo == '1010307070200700') {
                    $diff = new StdClass;
                    $diff->title = '立法院職權行使法增訂第八條之一及第八條之二條文草案';
                } else if (is_null($diff)) {
                    $diff = self::fallbackDiff($fallback_title, $billNo, $date);
                }
                if (!is_null($diff->{'立法種類'})) {
                    yield $diff;
                    $title = $diff->title;
                    $diff = new StdClass;
                    $diff->title = $title;
                    $diff->law_id = self::parseLaws("「{$title}」", $names, $date)[0];
                    $diff->law_name = $names[0];
                }
                $diff->{'立法種類'} = '增訂條文';
                $cols = ['增訂', '說明'];
                continue 2;
            case '名稱,說明':
                if (is_null($diff)) {
                    $diff = self::fallbackDiff($fallback_title, $billNo, $date);
                }
                if (!is_null($diff->{'立法種類'})) {
                    yield $diff;
                    $title = $diff->title;
                    $diff = new StdClass;
                    $diff->title = $title;
                }
                $diff->{'立法種類'} = '增訂條文名稱';
                $cols = ['名稱', '說明'];
                continue 2;

            case '修正名稱,現行名稱,說明':
            case '修正名稱,法案名稱,說明':
            case '修正名稱,現行條文,說明':
                if (!is_null($diff->{'立法種類'})) {
                    yield $diff;
                    $title = $diff->title;
                    $diff = new StdClass;
                    $diff->title = $title;
                }
                $diff->{'立法種類'} = '修正名稱';
                $cols = ['修正', '現行', '說明'];
                continue 2;
            }

            if (is_null($cols) and in_array('說明', $values) and (
                in_array('審查會通過條文', $values)
                or in_array('審查會通過', $values)
                or in_array('審查會條文', $values)
            )) {
                $col_pos = [
                    '說明' => array_search('說明', $values),
                ];
                // 表頭欄數，以及第一個提案欄（行政院提案、各委員提案條文…）的位置
                // 資料列的提案欄常被拆成好幾格，位在提案欄之後的欄位（現行法、說明）要往後位移
                $header_count = count($values);
                $header_values = $values;
                $proposal_pos = null;
                foreach ($values as $idx => $v) {
                    if ($idx > 0 and strpos($v, '提案') !== false) {
                        $proposal_pos = $idx;
                        break;
                    }
                }
                if (is_null($diff)) {
                    $diff = new StdClass;
                    $diff->title = '審查會通過條文';
                }
                $diff_type = '審查會通過條文';
                if (in_array('現行法', $values)) {
                    $col_pos['現行法'] = array_search('現行法', $values);
                    $diff->{'立法種類'} = '修正條文';
                    $cols = ['修正', '現行法', '說明'];
                } elseif (in_array('現行條文', $values)) {
                    $col_pos['現行法'] = array_search('現行條文', $values);
                    $diff->{'立法種類'} = '修正條文';
                    $cols = ['修正', '現行法', '說明'];
                } elseif (in_array('現行法條文', $values)) {   // 1060503070300200（PDF 轉的審查報告）
                    $col_pos['現行法'] = array_search('現行法條文', $values);
                    $diff->{'立法種類'} = '修正條文';
                    $cols = ['修正', '現行法', '說明'];
                } else {
                    $diff->{'立法種類'} = '增訂條文';
                    $cols = ['增訂', '說明'];
                }
                if (in_array('審查會通過條文', $values)) {
                    $col_pos[$cols[0]] = array_search('審查會通過條文', $values);
                } elseif (in_array('審查會通過', $values)) {
                    $col_pos[$cols[0]] = array_search('審查會通過', $values);
                } elseif (in_array('審查會條文', $values)) {
                    $col_pos[$cols[0]] = array_search('審查會條文', $values);
                }
                continue;
            }

            if (is_null($cols)) {
                if (!in_array('說明', $values)) {
                    continue;
                } elseif (trim($values[0]) == '') {
                    continue;
                }
                error_log("{$billNo} unknown cols: " . implode(',', $values));
                throw new Exception("{$billNo} no cols: " . implode(',', $values));
            }


            if ($diff_type == '審查會通過條文') {
                $origin_values = $values;
                $values = [];
                $extra = $td_doms->length - $header_count;
                $used_pos = [];
                foreach ($col_pos as $k => $pos) {
                    if ($extra > 0 and !is_null($proposal_pos)) {
                        // 資料列比表頭多幾格，表示提案欄被拆成好幾格，提案欄之後的欄位跟著位移
                        if ($pos > $proposal_pos) {
                            $pos += $extra;
                        }
                    } elseif ($col_pos['說明'] != $td_doms->length - 1) {
                        // 如果說明所在的位置不是最後一欄，表示可能欄位有合併儲存格
                        if ($k == '說明' or $k == '現行法') {
                            $pos ++;
                        }
                    }
                    $used_pos[] = $pos;
                    $v = trim($td_doms->item($pos)->nodeValue);
                    $v = preg_replace("#\n +#", '', $v);
                    if ($k == '說明') {
                        $values[$k] = '';
                        foreach ($td_doms->item($pos)->childNodes as $n) {
                            $values[$k] .= $doc->saveHTML($n);
                        }
                    } else if ($k == $cols[0] and preg_match('#^\(([^\)]*)\)(.*)$#us', $v, $matches)) {
                        $values["審查會通過條文:備註"] = trim($matches[1]);
                        $values[$k] = trim($matches[2]);
                    } else if ($k == $cols[0] and preg_match('#^（([^）]*)）(.*)$#us', $v, $matches)) {
                        $values["審查會通過條文:備註"] = trim($matches[1]);
                        $values[$k] = trim($matches[2]);
                    } else {
                        $values[$k] = $v;
                    }
                }
                // 處理說明只留下審查會說明
                $lines = explode("\n", $values['說明']);
                $readme_doc = new DOMDocument;
                $readme_doc->loadHTML("<html><head><meta http-equiv='Content-Type' content='text/html; charset=utf-8'></head><body>{$values['說明']}</body></html>");
                // utf-8
                $readme_doc->encoding = 'utf-8';
                $p_doms = [];
                foreach ($readme_doc->getElementsByTagName('p') as $p_dom) {
                    $p_doms[] = $p_dom;
                }

                $values['說明'] = '';
                while ($p_dom = array_shift($p_doms)) {
                    if ($p_dom->getElementsByTagName('b')->item(0) and strpos($p_dom->nodeValue, '審查會：') !== false) {
                        break;
                    }
                }
                while ($p_dom = array_shift($p_doms)) {
                    if ($p_dom->getElementsByTagName('b')->item(0) and strpos($p_dom->nodeValue, '：') !== false) {
                        break;
                    }
                    $values['說明'] .= $p_dom->nodeValue;
                }
                $values['說明'] = trim($values['說明']);
                if ((!array_key_exists('現行法', $values) or !$values['現行法'])
                    and preg_match('#^(第[^　\s]+條(之[^　\s]+)?)[　\s]#u', $values[$cols[0]] ?? '', $matches)) {
                    // 審查會條文有寫條號就用審查會的
                    $values['條號'] = $matches[1];
                } elseif (!array_key_exists('現行法', $values) or !$values['現行法']) {
                    $content = '';
                    // 從說明和增訂以外的欄位取得條號
                    foreach ($td_doms as $pos => $td_dom) {
                        if (in_array($pos, $col_pos) and ($pos == $col_pos[$cols[0]] or $pos == $col_pos['說明'])) {
                            continue;
                        }
                        $part_content = '';
                        foreach ($td_dom->getElementsByTagName('p') as $p_dom) {
                            if ($p_dom->getElementsByTagName('b')->item(0)) {
                                $part_content .= $p_dom->getElementsByTagName('b')->item(0)->nodeValue;
                            } else {
                                $part_content .= $p_dom->nodeValue;
                            }
                        }
                        if (strpos($part_content, '第') === 0) {
                            $part_content = "版本：" . $part_content;
                        }
                        $content .= $part_content;
                    }
                    if (strpos($content, '法案名稱：') === 0) {
                        $values['條號'] = '名稱';
                    } else {
                        preg_match_all('#：([^　]*)#u', $content, $matches);
                        $ruleno_values = array_count_values($matches[1]);
                        arsort($ruleno_values);
                        $values['條號'] = is_null(key($ruleno_values)) ? null : trim(key($ruleno_values));
                        if (strpos(trim($values['條號']), '名稱：') === 0) {
                            $values['條號'] = '名稱';
                        }
                    }
                } else {
                    $values['條號'] = explode('　', $values['現行法'])[0];
                }

                if ($values['增訂'] ?? false and strpos($values['增訂'], '名稱：') !== false) {
                    if ($diff->title == '條文對照表') {
                        $diff->title = $title = explode('：', $values['增訂'])[1] . '草案';
                        $diff->law_id = self::parseLaws("「{$title}」", $names, $date)[0];
                        $diff->law_name = $names[0];
                    }
                }

                // 提案對應：這一列在各提案（委員XX等N人提案、行政院提案、修正動議…）中是哪幾條
                $values['提案對應'] = [];
                foreach ($td_doms as $pos => $td_dom) {
                    if (in_array($pos, $used_pos)) {
                        continue;
                    }
                    // 欄位內沒寫「XX提案：」時，用表頭當提案名稱（例：表頭「行政院提案」「委員林俊憲等23人提案」）
                    $header_label = null;
                    if (!is_null($proposal_pos)) {
                        if ($pos <= $proposal_pos) {
                            $header_idx = $pos;
                        } elseif ($pos - max($extra, 0) > $proposal_pos) {
                            $header_idx = $pos - max($extra, 0);
                        } else {
                            $header_idx = $proposal_pos + 1;
                        }
                        $header_label = preg_replace('#\s#u', '', $header_values[$header_idx] ?? '');
                        if (substr_count($header_label, '提案') != 1 or !preg_match('#提案(條文)?$#u', $header_label)
                            or preg_match('#^(各)?委員(等)?提案(條文)?$#u', $header_label)) {
                            $header_label = null;
                        } else {
                            $header_label = preg_replace('#條文$#u', '', $header_label);
                        }
                    }
                    foreach (self::parseProposalCell($td_dom, $header_label) as $label => $rule_nos) {
                        $values['提案對應'][$label] = array_values(array_unique(array_merge($values['提案對應'][$label] ?? [], $rule_nos)));
                    }
                }
                $values['提案對應'] = array_map(function ($label, $rule_nos) {
                    return ['提案' => $label, '條號' => $rule_nos];
                }, array_keys($values['提案對應']), array_values($values['提案對應']));

                // 審查報告列號：這一列在審查報告對照表（去掉標頭）中是第幾列，從 1 開始
                // 保留送院會等沒有審查會條號的列，可以靠列號維持順序、對應各提案條文
                $values['審查報告列號'] = count($diff->rows ?? []) + 1;
                $diff->rows[] = $values;
            } else {
                if ($td_doms->length != count($cols)) {
                    continue;
                    echo implode(',', $cols) . "\n";
                    echo $doc->saveHTML($tr_dom);
                    throw new Exception("{$billNo} unknown td length");
                }
                $values = [];
                foreach ($td_doms as $td_dom) {
                    $v = trim($td_dom->nodeValue);
                    $v = preg_replace("#\n +#", '', $v);
                    $values[] = $v;
                }
                $diff->rows[] = array_combine($cols, $values);
            }
        }
        if (!is_null($diff) and !is_null($diff->{'立法種類'})) {
            yield $diff;
        }
    }

    /**
     * 解析審查報告對照表中的提案欄位，回傳 [提案 => [條號...]]
     * 欄位內容是「委員XX等N人提案：」接著該提案的條文，一個欄位可能有好幾個提案
     */
    public static function parseProposalCell($td_dom, $default_label = null)
    {
        $ret = [];
        $label = $default_label;
        $lines = [];
        foreach ($td_dom->getElementsByTagName('p') as $p_dom) {
            $lines[] = $p_dom->nodeValue;
        }
        if (!$lines) {
            $lines = explode("\n", $td_dom->nodeValue);
        }
        // 名稱列有時寫成「法案名稱：」接著各提案的名稱
        $name_cell = false;
        foreach ($lines as $line) {
            $line = trim(preg_replace('#\s+#u', ' ', $line));
            if ($line === '') {
                continue;
            }
            if (($label === $default_label) and !count($ret[$label] ?? []) and preg_match('#^(法案)?名稱[：:]$#u', $line)) {
                $name_cell = true;
                continue;
            }
            if (preg_match('#^(.{2,80}?(提案|修正動議))[：:]\s*(.*)$#u', $line, $matches)) {
                $label = trim(str_replace(' ', '', $matches[1]));
                $ret[$label] = $ret[$label] ?? [];
                $line = trim($matches[3]);
                if ($line === '') {
                    continue;
                }
            }
            if (is_null($label)) {
                continue;
            }
            if ($name_cell or preg_match('#^(法案)?名稱[：:]#u', $line)) {
                $ret[$label][] = '名稱';
            } elseif (preg_match('#^(第[^ 　]+?條(之[^ 　]+)?)[ 　]#u', $line, $matches)) {
                $ret[$label][] = $matches[1];
            } elseif (preg_match('#^(第[^ 　]+?[章節目](之[^ 　]+)?)[ 　]#u', $line, $matches)) {
                $ret[$label][] = $matches[1];
            }
        }
        return array_filter(array_map('array_unique', $ret));
    }

    /**
     * 把審查報告對照表「提案對應」中的提案（委員XX等N人提案）對到關連議案的議案編號
     */
    public static function linkProposalBills($values)
    {
        if (!($values->{'對照表'} ?? false) or !($values->{'關連議案'} ?? false)) {
            return $values;
        }
        $bills = [];
        $bill_names = [];
        foreach ($values->{'關連議案'} as $bill) {
            $billNo = $bill->billNo ?? $bill->{'議案編號'} ?? null;
            $name = $bill->{'議案名稱'} ?? '';
            if (!$billNo) {
                continue;
            }
            if (preg_match('#^(本院)?([^「]+)「#u', $name, $matches)) {
                $key = preg_replace('#\s#u', '', $matches[2]);
            } elseif (preg_match('#^(行政院|司法院|考試院|監察院)#u', $name, $matches)) {
                // 「行政院兵役法施行法第四十五條修正草案」這種沒有「」的寫法
                $key = $matches[1];
            } else {
                continue;
            }
            $bills[$key][] = $billNo;
            $bill_names[$billNo] = $name;
        }
        foreach ($values->{'對照表'} as $diff) {
            // 一份審查報告審好幾部法時，只採用議案名稱有提到這張對照表法律名稱的議案
            $law_name = $diff->law_name ?? null;
            $law_billnos = null;
            if ($law_name) {
                $law_billnos = array_keys(array_filter($bill_names, function ($name) use ($law_name) {
                    return strpos($name, $law_name) !== false;
                }));
                if (!$law_billnos) {
                    $law_billnos = null;
                }
            }
            foreach ($diff->rows ?? [] as $idx => $row) {
                $is_obj = is_object($row);
                $mapping = $is_obj ? ($row->{'提案對應'} ?? null) : ($row['提案對應'] ?? null);
                if (!$mapping) {
                    continue;
                }
                foreach ($mapping as $i => $m) {
                    $m = (object)$m;
                    $label = $m->{'提案'};
                    $code = null;
                    if (preg_match('#[\(（](\d{8})[\)）]#u', $label, $matches)) {
                        $code = $matches[1];
                    }
                    $key = preg_replace('#[\(（][^\)）]*[\)）]#u', '', $label);
                    $key = preg_replace('#(所提)?(提案|修正動議)$#u', '', $key);
                    $key = preg_replace('#^本院#u', '', $key);
                    $key = preg_replace('#^(委員)+#u', '委員', $key);
                    // 「盧秀燕委員等23人」→「委員盧秀燕等23人」
                    $key = preg_replace('#^([^委等]+)委員等#u', '委員$1等', $key);
                    $candidates = $bills[$key] ?? [];
                    if (!$candidates) {
                        // 人數不同或沒寫人數（委員侯彩鳳等26人 / 等27人、委員X等提案）：只比第一位提案人，唯一才採用
                        // 黨團名稱寫法不同（民眾黨黨團 / 台灣民眾黨黨團）：互相包含，唯一才採用
                        $name = preg_match('#^委員(.+?)等#u', $key, $matches) ? $matches[1] : null;
                        $hits = [];
                        foreach ($bills as $bill_key => $billnos) {
                            if (!is_null($name)) {
                                if (preg_match('#^委員(.+?)等#u', $bill_key, $matches) and $matches[1] == $name) {
                                    $hits = array_merge($hits, $billnos);
                                }
                            } elseif (strpos($key, '黨團') !== false and (strpos($bill_key, $key) !== false or strpos($key, $bill_key) !== false)) {
                                $hits = array_merge($hits, $billnos);
                            }
                        }
                        $candidates = $hits;
                    }
                    if ($code) {
                        // 標籤中的 (11021870) 是議案編號第 4~11 碼，名字寫法不同（例：鄭天財 / 鄭天財Sra Kacaw）時也可以靠它對
                        $all_billnos = $candidates ?: array_merge(...array_values($bills));
                        $candidates = array_values(array_filter($all_billnos, function ($b) use ($code) {
                            return substr($b, 3, 8) == $code;
                        }));
                    }
                    $candidates = array_values(array_unique($candidates));
                    if (!is_null($law_billnos)) {
                        $candidates = array_values(array_intersect($candidates, $law_billnos));
                    }
                    if (count($candidates) > 1) {
                        // 同一提案人有好幾案（例：委員洪孟楷等17人分別提鐵路法第四條、第四十條修正案），用議案名稱中的條號挑
                        $hits = array_values(array_filter($candidates, function ($b) use ($bill_names, $m) {
                            foreach ($m->{'條號'} as $rule_no) {
                                if (preg_match('#' . preg_quote($rule_no, '#') . '(?!之)#u', $bill_names[$b] ?? '')) {
                                    return true;
                                }
                            }
                            return false;
                        }));
                        if (count($hits) == 1) {
                            $candidates = $hits;
                        }
                    }
                    $m->{'議案編號'} = count($candidates) == 1 ? $candidates[0] : null;
                    $mapping[$i] = (array)$m;
                }
                if ($is_obj) {
                    $diff->rows[$idx]->{'提案對應'} = $mapping;
                } else {
                    $diff->rows[$idx]['提案對應'] = $mapping;
                }
            }
        }
        return $values;
    }

    public static function parseBillDoc($billNo, $content, $obj = null, $date = null)
    {
        if (strpos($content, 'org.apache.tika.parser.CompositeParser')) {
            return self::parseTikaBillDoc($billNo, $content, $obj, $date);
        }
        $record = new StdClass;
        $record->billNo = $billNo;

        $doc = new DOMDocument;
        if (!$content) {
            throw new Exception("{$billNo} no content");
        }
        $content = preg_replace('#<img src="([^"]*)" name="DW\d+" alt="DW\d+" align="left" hspace="12" width="610"/>\n#', '', $content);
        @$doc->loadHTML($content);
        foreach ($doc->getElementsByTagName('meta') as $meta_dom) {
            if ($meta_dom->getAttribute('name') == 'created') {
                $record->created_at = $meta_dom->getAttribute('content');
            }
        }
        file_put_contents("tmp.html", $content);
        foreach ($doc->getElementsByTagName('p') as $p_dom) {
            if (strpos(trim($p_dom->nodeValue), '院總第') === 0) {
                $tr_dom = $p_dom->parentNode;
                while ('tr' != $tr_dom->nodeName) {
                    $tr_dom = $tr_dom->parentNode;
                }
                // TODO: 審查報告的字號可能會有多筆
                $record->{'字號'} = self::onlystr($tr_dom->nodeValue);
            } else if (strpos(trim($p_dom->nodeValue), '案由：') === 0) {
                $record->{'案由'} = preg_replace('/^案由：/u', '', trim($p_dom->nodeValue));
            } else if (strpos(trim($p_dom->nodeValue), '提案人：') === 0) {
                $record->{'提案人'} = preg_replace('/^提案人：/u', '', trim($p_dom->nodeValue));
            } else if (strpos(trim($p_dom->nodeValue), '連署人：') === 0) {
                $record->{'連署人'} = preg_replace('/^連署人：/u', '', trim($p_dom->nodeValue));
            } else if (in_array(self::onlystr($p_dom->nodeValue), array('修正條文', '增訂條文', '條文', '審查會通過條文', '審查會通過', '審查會條文'))) {
                if (in_array(self::onlystr($p_dom->nodeValue), array('審查會通過', '審查會條文', '審查會通過條文'))) {
                    $record->{'立法種類'} = '審查會版本';
                    // TODO: 審查會通過條文 (處理多筆字號)
                    unset($record->{'字號'});
                }
                //往上找 table 位置
                $table_dom = $p_dom->parentNode;
                while ('table' != $table_dom->nodeName) {
                    $table_dom = $table_dom->parentNode;
                    if (!$table_dom) {
                        continue 2;
                        throw new Exception("table not found");
                    }
                }
                $record->{'修正記錄'} = array();
                $tr_doms = array();
                foreach ($table_dom->childNodes as $tbody_dom) {
                    if ('tbody' == $tbody_dom->nodeName) {
                        foreach ($tbody_dom->childNodes as $tr_dom) {
                            if ('tr' != $tr_dom->nodeName) {
                                continue;
                            }
                            $tr_doms[] = $tr_dom;
                        }
                    } else if ('tr' == $tbody_dom->nodeName) {
                        $tr_doms[] = $tbody_dom;
                    }
                }
                $columns = array();
                while ($tr_dom = array_shift($tr_doms)) {
                    $td_doms = array();
                    $only_first = true;
                    foreach ($tr_dom->childNodes as $td_dom) {
                        if ('td' != $td_dom->nodeName) {
                            continue;
                        }
                        if (!count($td_doms) and trim($td_dom->nodeValue) == '') {
                            continue;
                        }
                        if (count($td_doms) and trim($td_dom->nodeValue) != '') {
                            $only_first = false;
                        }
                        if ($td_dom->getAttribute('rowspan')) {
                            for ($i = 0; $i < $td_dom->getAttribute('rowspan') - 1; $i ++) {
                                array_shift($tr_doms);
                            }
                            continue 2;
                        }
                        $td_doms[] = $td_dom;
                    }
                    if (!count($td_doms)) {
                        continue;
                    }
                    if ($only_first) {
                        $record->{'對照表標題'} = self::onlystr($td_doms[0]->nodeValue);
                    } else if (in_array(self::onlystr($td_doms[0]->nodeValue), array('審查會通過條文', '審查會通過', '審查會條文'))) {
                        // TODO: 審查會通過條文 (處理多筆字號)
                        unset($record->{'字號'});
                        foreach ($td_doms as $idx => $td_dom) {
                            if (in_array(self::onlystr($td_dom->nodeValue), array('審查會通過條文', '審查會通過', '審查會條文'))) {
                                $columns['審查會通過條文'] = $idx;
                            } else if (in_array(self::onlystr($td_dom->nodeValue), array('現行條文', '現行法條文', '現行法'))) {
                                $columns['現行條文'] = $idx;
                            } else if (self::onlystr($td_dom->nodeValue) == '說明') {
                                $columns['說明'] = $idx;
                            }
                        }
                        $record->{'立法種類'} = '審查會版本';
                        if (!array_key_exists('審查會通過條文', $columns) or !array_key_exists('說明', $columns)) {
                            throw new Exception("找不到審查會通過條文和說明欄位");
                            //echo $doc->saveHTML($tr_dom);
                            //echo json_encode($columns, JSON_UNESCAPED_UNICODE) . "\n";
                            //exit;
                        }
                    } else if (count($td_doms) >= 2 and trim($td_doms[0]->nodeValue) == '修正條文') {
                        $record->{'立法種類'} = '修正條文';
                    } else if (count($td_doms) == 2 and self::onlystr($td_doms[0]->nodeValue) == '增訂條文') {
                        $record->{'立法種類'} = '增訂條文';
                    } else if (count($td_doms) == 3 and self::onlystr($td_doms[0]->nodeValue) == '條文' and trim($td_doms[1]->nodeValue) == '現行條文') {
                        $record->{'立法種類'} = '修正條文';
                    } else if (count($td_doms) == 3 and self::onlystr($td_doms[0]->nodeValue) == '條文' and self::onlystr($td_doms[1]->nodeValue) == '參考條文' and self::onlystr($td_doms[2]->nodeValue) == '說明') {
                        $record->{'立法種類'} = '制定條文';
                        $columns['條文'] = 0;
                        $columns['說明'] = 2;
                    } else if (count($td_doms) == 2 and self::onlystr($td_doms[0]->nodeValue) == '條文') {
                        $record->{'立法種類'} = '制定條文';
                        $columns['條文'] = 0;
                        $columns['說明'] = 1;
                    } else if (count($td_doms) == 3 and trim($td_doms[0]->nodeValue) == '修正名稱') {
                        $tr_dom = array_shift($tr_doms);
                        $td_doms = $tr_dom->getElementsByTagName('td');
                        $record->{'名稱修正'} = array(
                            '修正名稱' => trim($td_doms->item(0)->nodeValue),
                            '現行名稱' => trim($td_doms->item(1)->nodeValue),
                            '說明' => str_replace("\t", "", trim($td_doms->item(2)->nodeValue)),
                        );

                    } else if (count($td_doms) == 2 and in_array(trim($td_doms[0]->nodeValue), array('名稱', '法案名稱'))) {
                        $tr_dom = array_shift($tr_doms);
                        $td_doms = $tr_dom->getElementsByTagName('td');
                        $record->{'名稱說明'} = str_replace("\t", "", trim($td_doms->item(1)->nodeValue));
                    } else if ('審查會版本' == $record->{'立法種類'}) {
                        $record->{'修正記錄'}[] = array(
                            '修正條文' => str_replace("\t", "", trim($td_doms[$columns['審查會通過條文']]->nodeValue)),
                            '現行條文' => array_key_exists('現行條文', $columns) ? str_replace("\t", "", trim($td_doms[$columns['現行條文']]->nodeValue)) : '',
                            '說明' => str_replace("\t", "", trim($td_doms[$columns['說明']]->nodeValue)),
                        );
                    } else if ('修正條文' == $record->{'立法種類'}) { // and $td_doms->length == 3) {
                        $record->{'修正記錄'}[] = array(
                            '修正條文' => str_replace("\t", "", trim($td_doms[0]->nodeValue)),
                            '現行條文' => str_replace("\t", "", trim($td_doms[1]->nodeValue)),
                            '說明' => str_replace("\t", "", trim($td_doms[2]->nodeValue)),
                        );
                    } else if ('增訂條文' == $record->{'立法種類'} and count($td_doms) == 2) {
                        $record->{'修正記錄'}[] = array(
                            '增訂條文' => str_replace("\t", "", trim($td_doms[0]->nodeValue)),
                            '說明' => str_replace("\t", "", trim($td_doms[1]->nodeValue)),
                        );
                    } else if ('制定條文' == $record->{'立法種類'}) {
                        $record->{'修正記錄'}[] = array(
                            '條文' => str_replace("\t", "", trim($td_doms[$columns['條文']]->nodeValue)),
                            '說明' => str_replace("\t", "", trim($td_doms[$columns['說明']]->nodeValue)),
                        );
                    } else {
                        if ($record->{'立法種類'} == '審查會版本') {
                           // == '1070321070300100') {
                            continue;
                        }
                        continue;
                        echo $doc->saveHTML($tr_dom);
                        echo 'trim($td_doms[0]->nodeValue) => ' .trim($td_doms[0]->nodeValue) . "\n";
                        throw new Exception("error");
                        exit;
                    }
                }
            }
        }

        $record->{'總說明'} = '';
        if (property_exists($record, '對照表標題')) {
            foreach ($doc->getElementsByTagName('span') as $span_dom) {
                if ($span_dom->nodeValue == $record->{'對照表標題'} . '總說明') {
                    $p_dom = $span_dom;
                    while ($p_dom = $p_dom->parentNode) {
                        if ($p_dom->nodeName == 'p') {
                            break;
                        }
                    }
                    if ($p_dom) {
                        while ($p_dom = $p_dom->nextSibling) {
                            if ($p_dom->nodeName == '#text') {
                                continue;
                            }
                            if ($p_dom->nodeName != 'p') {
                                break;
                            }
                            $record->{'總說明'} .= trim($p_dom->nodeValue) . "\n";
                        }
                    }
                }
            }
            $record->{'總說明'} = trim($record->{'總說明'});
        }

        return $record;
    }

    public static function getBillTypes()
    {
        // https://data.ly.gov.tw/odw/BillNo.pdf
        return [
            '10' => '修憲案',
            '11' => '不信任案',
            '12' => '覆議案',
            '13' => '緊急命令等',
            '20' => '法律案',
            '21' => '一般提案',
            '22' => '臨時提案',
            '23' => '質詢答復',
            '30' => '中央政府總預算案',
            '31' => '預(決) 算決議案、定期報告',
            '32' => '法人預(決)算案',
            '40' => '條約案',
            '50' => '同意權案',
            '60' => '--',
            '70' => '行政命令(層級)',
            '80' => '請願案',
            '90' => '院內單位來文',
            '99' => '其他',
        ];
    }

    public static function getBillSources()
    {
        return [
            '1' => '政府提案',
            '2' => '委員提案',
            '3' => '審查報告',
            '4' => '請願案',
        ];
    }

    protected static $_law_names = null;
    public static function searchLaw($s, $date = null)
    {
        if (is_null(self::$_law_names)) {
            $cmd = [
                'query' => [
                    'bool' => [
                        'must' => [
                            ['term' => ['type.keyword' => '母法']],
                        ],
                    ],
                ],
                'size' => 10000,
            ];
            $obj = Elastic::dbQuery("/{prefix}law/_search", 'GET', json_encode($cmd));
            self::$_law_names = [];
            foreach ($obj->hits->hits as $hit) {
                $source = $hit->_source;
                $id = $source->id;
                $name = $source->name;
                $name_other = $source->name_other;
                foreach (array_merge([$name], $name_other) as $n) {
                    if (!array_key_exists($n, self::$_law_names)) {
                        self::$_law_names[$n] = [];
                    }
                    self::$_law_names[$n][$id] = $source->latest_version ?? null;
                }
            }
        }
        for ($i = 0; $i < mb_strlen($s); $i ++) {
            if ($i == 0) {
                $cs = $s;
            } else {
                $cs = mb_substr($s, 0, -1 * $i);
            }
            if (!array_key_exists($cs, self::$_law_names)) {
                continue;
            }
            $ids = array_keys(self::$_law_names[$cs]);
            IF (count($ids) == 1) {
                return [array_values($ids)[0], $cs];
            }
            $date = strtotime($date);
            $names = self::$_law_names[$cs];
            $names = array_filter($names, function ($v) use ($date) {
                if ($v->action != '廢止') {
                    return true;
                }

                if ($date > strtotime($v->date)) {
                    return false;
                }
                return true;
            });
            if (count($names) == 1) {
                return [array_keys($names)[0], $cs];
            }
            error_log("{$s} 有多個可能的法律名稱: " . implode(',', $ids));
            return null;
            throw new Exception("{$s} 有多個可能的法律名稱: " . implode(',', $ids));
        }
        if (!in_array($s, [
            '條文對照表',
            '審查會通過',
            '審查會通過條文',
        ])) {
            file_put_contents(__DIR__ . '/imports/bill/missing_law.txt', $s . "\n", FILE_APPEND);
        }
        return null;
    }

    public static function parseLaws($name, &$names = 'empty', $date = null)
    {
        $ret = [];
        if ($names != 'empty') {
            $names = [];
        }
        preg_match_all('#「([^」]+)」#u', $name, $matches);
        foreach ($matches[1] as $n) {
            if ($terms = self::searchLaw($n, $date)) {
                $ret[] = $terms[0];
                $names[] = $terms[1];
            } else {
                $names[] = $n;
            }
        }
        $ret = array_values(array_unique($ret));
        return $ret;
    }

    public static function addBillInfo($values)
    {
        $types = self::getBillTypes();
        $sources = self::getBillSources();
        $billNo = $values->billNo;
        if (strlen($billNo) == 15) {
            $type = substr($billNo, 0, 2);
            $source = substr($billNo, 2, 1);
            $term = substr($billNo, 3, 2);
            $no = substr($billNo, 5, 6);
            $subno1 = substr($billNo, 11, 2);
            $subno2 = substr($billNo, 13, 2);
            if (array_key_exists($type, $types) and array_key_exists($source, $sources)) {
                $values->{'議案類別'} = $types[$type];
                $values->{'提案來源'} = $sources[$source];
            }
        }

        if (property_exists($values, '議案流程') and $values->{'議案流程'}) {
            $first_period = null;
            foreach ($values->{'議案流程'} as $idx => $flow) {
                $period = null;
                if (is_object($flow)) {
                    $date = $flow->{'日期'};
                    if (property_exists($flow, '會期')) {
                        $period = $flow->{'會期'};
                    }
                } else {
                    $date = $flow['日期'];
                    if (array_key_exists('會期', $flow)) {
                        $period = $flow['會期'];
                    }
                }
                if ($period) {
                    $terms = explode('-', $period);
                    if (count($terms) > 0 and intval($terms[0]) > 0) {
                        $values->{'屆期'} = intval($terms[0]);
                    }
                    if (count($terms) > 1 and intval($terms[1])) {
                        $values->{'會期'} = intval($terms[1]);
                    }
                    if (is_null($first_period)) {
                        $first_period = $period;
                    }
                }
                if ($date and !($values->{'議案流程'}[$idx]->會議代碼 ?? false)) {
                    $ret = LYLib::getMeetsByDate($date[0], $flow->{'院會/委員會'});
                    if (count($ret)) {
                        $values->{'議案流程'}[$idx]->會議代碼 = $ret[0]->會議代碼;
                    }
                    foreach ($date as $d) {
                        if (!property_exists($values, 'first_time')) {
                            $values->first_time = $d;
                        }
                        $values->last_time = $d;
                    }
                }
            }

            if (!is_null($first_period)) {
                if (preg_match('#^\d+-\d+-\d+$#', $first_period)) {
                    $first_period = implode('-', array_map('intval', explode('-', $first_period)));
                    $values->meet_id = '院會-' . $first_period;
                } elseif (preg_match('#^\d+-\d+-\d+-\d+$#', $first_period)) {
                    $first_period = implode('-', array_map('intval', explode('-', $first_period)));
                    $values->meet_id = '臨時會院會-' . $first_period;
                } elseif (preg_match('#^\d+-\d+-T\d+\.\d+$#', $first_period)) { // 09-03-T02.01
                    $first_period = str_replace('T', '', $first_period);
                    $first_period = str_replace('.', '-', $first_period);
                    $first_period = implode('-', array_map('intval', explode('-', $first_period)));
                    $values->meet_id = '臨時會院會-' . $first_period;
                } else {
                    //print_r($first_period);
                    //exit;
                }
            }
        }

        // 處理提案人、連署人
        foreach (['提案人', '連署人'] as $k) {
            if (property_exists($values, $k)) {
                $values->{$k} = self::filterPerson($values->{$k}, $values->{'屆期'});
            }
        }

        // 處理法案
        if ($values->{'議案類別'} == '法律案' or $values->{'議案類別'} == '--') {
            $values->laws = self::parseLaws($values->{'議案名稱'}, $names, $values->first_time);
        }

        if (!$values->{'屆期'}) {
            if (preg_match('#^203#', $billNo)) {
                $values->{'屆期'} = intval(substr($billNo, 3, 2));
            } elseif (($values->first_time ?? '') >= '2012-02-01') {
                // 舊編號議案的流程沒有「會期」時（例：1051122070300200 審查報告只有一筆委員會發文）用第一筆流程日期推屆
                // （LYLib::termByDate 只適用第 8 屆起）
                $values->{'屆期'} = LYLib::termByDate($values->first_time);
            }
        }

        if ($values->{'提案來源'} == '審查報告' and !count($values->相關附件)) {
            // 如果審查報告找不到相關附件的話，可以去關聯議案找
            foreach ($values->關連議案 as $bill) {
                $billNo = $bill->billNo;
                if (file_exists(__DIR__ . "/imports/bill/bill-data/{$billNo}.json.gz")) {
                    $related = json_decode(gzdecode(file_get_contents(__DIR__ . "/imports/bill/bill-data/{$billNo}.json.gz")));
                    foreach ($related->相關附件 as $a) {
                        if (strpos($a->{'名稱'}, '含審查報告')) {
                            $values->相關附件[] = $a;
                        }
                    }
                    if (count($values->相關附件)) {
                        break;
                    }
                }
            }
        }

        $values = self::fillReportType($values);

        // 如果國會圖書館議事及發言系統有三讀紀錄，就在這邊更新
        // 注意欄位是「議案狀態」（舊版誤寫成「狀態」，流程多了一筆三讀但狀態沒改）
        if ($date = self::checkLISCLosedBill($billNo) and strpos($values->{'議案狀態'} ?? '', '三讀') === false) {
            $values->{'議案狀態'} = '三讀';
            $values->{'議案流程'}[] = [
                '日期' => [date('Y-m-d', strtotime($date))],
                '狀態' => '三讀',
                '院會/委員會' => '院會',
            ];
        }

        // 三讀之後的流程：咨請公布、覆議、總統公布（PostThirdReading，見 imports/bill/map-post-third-reading.php）
        foreach (PostThirdReading::getBillFlows($billNo) as $flow) {
            $values->{'議案流程'}[] = $flow;
        }

        return $values;
    }

    /**
     * 審查報告的議案類別：議事網把審查報告的議案類別代碼給 60（沒有名稱，顯示成「--」），
     * 第 8、9 屆的審查報告全部是這樣，用「議案類別=法律案」查不到。改用被審查的議案（關連議案）的類別，
     * 類別不只一種取最多的（一樣多時法律案優先）；沒有關連議案或關連議案也沒類別的，議案名稱有「○○法／條例…草案」算法律案；
     * 都判斷不了的維持「--」。
     * 2026-12-24 驗證：第 10、11 屆本來就有類別的審查報告，法律案 481 筆用關連議案推出來 478 筆相同。
     */
    public static function fillReportType($values)
    {
        if (($values->{'提案來源'} ?? null) != '審查報告' or ($values->{'議案類別'} ?? null) != '--') {
            return $values;
        }
        $cats = [];
        foreach ($values->關連議案 ?? [] as $bill) {
            $bill = (object)$bill;
            $f = __DIR__ . "/imports/bill/bill-data/{$bill->billNo}.json.gz";
            if (!file_exists($f)) {
                continue;
            }
            $related = json_decode(gzdecode(file_get_contents($f)));
            $cat = $related->{'議案類別'} ?? null;
            if ($cat and $cat != '--') {
                $cats[$cat] = ($cats[$cat] ?? 0) + 1;
            }
        }
        if ($cats) {
            uksort($cats, function($a, $b) use ($cats) {
                if ($cats[$a] != $cats[$b]) return $cats[$b] - $cats[$a];
                return ($b == '法律案') - ($a == '法律案');
            });
            $values->{'議案類別'} = array_key_first($cats);
        } elseif (preg_match('#(法|條例|通則|規程)[^」]*草案#u', $values->{'議案名稱'} ?? '')) {
            $values->{'議案類別'} = '法律案';
        }
        return $values;
    }

    /**
     * 對照表標題只有「條文對照表」沒寫法律名稱時（審查報告常見，例：203110273280000），
     * 議案名稱只提到一部法律就用那部法律；提到好幾部（一份報告審好幾部法）不猜，維持 null。
     */
    public static function fillTableLawFromBillName($values)
    {
        if (!($values->{'對照表'} ?? false) or !($values->{'議案名稱'} ?? false)) {
            return $values;
        }
        $law_ids = null;
        foreach ($values->{'對照表'} as $diff) {
            if ($diff->law_id ?? false) {
                continue;
            }
            if (self::parseLaws("「{$diff->title}」", $title_names, $values->first_time ?? null)) {
                continue;
            }
            if (is_null($law_ids)) {
                $law_ids = self::parseLaws($values->{'議案名稱'}, $bill_names, $values->first_time ?? null);
                $bill_names = array_values(array_unique($bill_names));
            }
            if (count($law_ids) != 1 or count($bill_names) != 1) {
                continue;
            }
            $diff->law_id = $law_ids[0];
            $diff->law_name = $bill_names[0];
        }
        return $values;
    }

    public static function linkToLawContent($data)
    {
        $tables = $data->{'對照表'} ?? false;
        $billNo = $data->billNo;
        if (!$tables) {
            // TODO: 需要處理沒有對照表的
            return $data;
        }
        $first_time = $data->first_time;
        $changed = false;
        foreach ($tables as $table_idx => $table) {
            $law_id = BillParser::parseLaws("「{$table->title}」", $names, $data->first_time);
            if (!$law_id and ($table->law_id ?? false)) {
                $law_id = [$table->law_id];  // fillTableLawFromBillName 從議案名稱補的
            }
            if (!$law_id) {
                if (getenv('LOG_RESULT')) {
                    file_put_contents(__DIR__ . '/cache/log-' . getenv('LOG_RESULT'), json_encode([
                        'status' => 'error',
                        'message' => '法案對照表中找不到對應的法律',
                        'billNo' => $billNo,
                        'title' => $table->title,
                    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                }
                error_log("{$billNo} 的法案對照表中找不到對應的法律");
                continue;
            }
            $law_id = $law_id[0];
            foreach ($table->rows as $row_idx => $row) {
                if (array_key_exists('現行', $row) and $row['現行']) {
                    $rule_no = explode('　', $row['現行'], 2)[0];
                    try {
                        $law_content_id = self::findLawContentID($law_id, $row['現行'], $first_time);
                        $data->{'對照表'}[$table_idx]->rows[$row_idx]['law_content_id'] = $law_content_id;
                        $changed = true;
                        if (getenv('LOG_RESULT')) {
                            file_put_contents(__DIR__ . '/cache/log-' . getenv('LOG_RESULT'), json_encode([
                                'status' => 'ok',
                                'billNo' => $billNo,
                                'title' => $table->title,
                                'law_id' => $law_id,
                                'rule_no' => $rule_no,
                                'law_content_id' => $law_content_id,
                            ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                        }
                    } catch (Exception $e) {
                        error_log("連結失敗：{$billNo} title={$table->title} law_id={$law_id} rule_no={$rule_no} error={$e->getMessage()}");
                        if (getenv('LOG_RESULT')) {
                            file_put_contents(__DIR__ . '/cache/log-' . getenv('LOG_RESULT'), json_encode([
                                'status' => 'error',
                                'billNo' => $billNo,
                                'title' => $table->title,
                                'law_id' => $law_id,
                                'rule_no' => $rule_no,
                                'error' => $e->getMessage(),
                            ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                        }
                        continue;
                    }
                    $rule_no = explode('　', $row['現行'], 2)[0];
                } elseif (array_key_exists('現行', $row) and $row['現行'] == '') {
                    // do nothing
                } elseif (array_key_exists('增訂', $row)) {
                    // do nothing
                } else {
                    error_log("{$billNo} 的法案對照表中找不到現行法");
                    if (getenv('LOG_RESULT')) {
                        file_put_contents(__DIR__ . '/cache/log-' . getenv('LOG_RESULT'), json_encode([
                            'status' => 'error',
                            'message' => '法案對照表中找不到現行法',
                            'billNo' => $billNo,
                            'title' => $table->title,
                        ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
                    }
                    continue;
                }
            }
        }
        return $data;
    }

    public static function filterPerson($names, $term)
    {
        if (!is_array($names)) {
            if ($names === '') {
                return [];
            }
            var_dump($names);
            throw new Exception('提案人不是陣列');
        }
        return GazetteParser::parsePeople(implode('', $names), $term, '提案');
    }

    protected static $law_rule_cache = [];

    protected static function stdLawContentText($str)
    {
        $str = preg_replace('/\s+/', '', $str);
        $str = str_replace('　', '', $str);
        $str = preg_replace('#\[附表[^]]+\]#', '', $str);
        return $str;
    }

    protected static function getLawHistory($law_id, $rule_no)
    {
        if (array_key_exists("{$law_id}:{$rule_no}", self::$law_rule_cache)) {
            return self::$law_rule_cache["{$law_id}:{$rule_no}"];
        }

        $history = [];

        foreach (glob(__DIR__ . "/imports/law/law-data/laws-result/{$law_id}:*") as $f) {
            $obj = json_decode(file_get_contents($f));
            foreach ($obj->contents as $content) {
                if (($content->rule_no ?? false) != $rule_no) {
                    continue;
                }
                if ($content->version_trace != 'new') {
                    continue;
                }
                $content->std_content = self::stdLawContentText($content->content);
                $history[] = $content;
            }
        }
        usort($history, function ($a, $b) {
            return $a->version_id <=> $b->version_id;
        });
        if (!$history) {
            throw new Exception("{$law_id}:{$rule_no} not found");
        }
        self::$law_rule_cache["{$law_id}:{$rule_no}"] = $history;
        return $history;
    }

    public static function searchLawVersion($history, $content)
    {
        $matches = [];
        $std_content = self::stdLawContentText($content);
        foreach ($history as $version) {
            $similarity = similar_text($version->std_content, $std_content, $percent);
            $matches[] = [
                $version,
                $similarity,
                $percent,
            ];
        }

        usort($matches, function ($a, $b) {
            return ($b[2]  - $a[2]) * 10000;
        });

        if ($matches[0][2] == 100) {
            return $matches[0][0]->law_content_id;
        }
        foreach ($matches as $match) {
            echo "====== percent: {$match[2]}\n";
            echo "bill    : $std_content\n";
            echo "law     : {$match[0]->std_content}\n";
            echo "======\n";
        }
        //readline('press any key to continue');
        throw new Exception("not found match");
    }

    public static function findLawContentID($law_id, $content, $first_time)
    {
        list($rule_no, $content) = explode('　', $content, 2);
        $history = self::getLawHistory($law_id, $rule_no);
        $version_id = self::searchLawVersion($history, $content);

        return $version_id;
    }

    protected static $_lis_cache = null;
    /**
     * checkLISCLosedBill 從 cache/lis-cache.json 檢查這個議案是不是在國會圖書館議事及發言系統已經被
     * 三讀通過，如果是的話，要把狀態改成三讀
     */
    public static function checkLISCLosedBill($billno_or_law)
    {
        if (is_null(self::$_lis_cache)) {
            self::$_lis_cache = [];
            $obj = json_decode(file_get_contents(__DIR__ . '/cache/lis-cache.json'));
            foreach ($obj->bills as $bill) {
                self::$_lis_cache[$bill->議案編號] = $bill->進度;
                self::$_lis_cache[$bill->法律編號] = $bill->進度;
            }
        }
        if (array_key_exists($billno_or_law, self::$_lis_cache)) {
            return self::$_lis_cache[$billno_or_law];
        }
        return null;
    }
}
