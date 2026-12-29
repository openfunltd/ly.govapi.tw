<?php

class LYLib
{
    public static function callLYAPI($url)
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . getenv('OPENFUN_DATA_TOKEN'),
                'Content-Type: application/json',
            ],
        ]);
        $response = curl_exec($curl);
        $info = curl_getinfo($curl);
        if ($info['http_code'] != 200) {
            throw new Exception("API request failed with status code {$info['http_code']}: {$response}");
        }
        $err = curl_error($curl);
        curl_close($curl);
        $response_obj = json_decode($response);
        return $response_obj;
    }

    protected static $_committeeIdMap = null;
    public static function getCommitteeIdMap()
    {
        if (is_null(self::$_committeeIdMap)) {
            $cmd = [
                'size' => 100,
                // without source data
                '_source' => false,
                'fields' => ['comtCd', 'comtName'],
            ];
            $obj = Elastic::dbQuery("/{prefix}committee/_search", 'POST', json_encode($cmd));
            self::$_committeeIdMap = [];
            foreach ($obj->hits->hits as $hit) {
                $comtCd = $hit->fields->comtCd[0];
                $comtName = str_replace('委員會', '', $hit->fields->comtName[0]);
                self::$_committeeIdMap[$comtName] = intval($comtCd);
            }
        }
        return self::$_committeeIdMap;
    }

    public static function getCommitteeId($name)
    {
        $committeeIdMap = self::getCommitteeIdMap();
        $name =  str_replace('委員會', '', $name);
        if (!isset($committeeIdMap[$name])) {
            throw new Exception("找不到 {$name} 的委員會代碼");
        }
        return $committeeIdMap[$name];
    }

    public static function filterMeetData($meet)
    {
        if ($meet->attendLegislator == '') {
            $meet->attendLegislator = [];
        } else {
            $meet->attendLegislator = array_values(array_unique(explode(',', $meet->attendLegislator)));
        }
        if (preg_match('#^第(\d+)屆第(\d+)會期第(\d+)次全體委員會#', $meet->meetingName, $matches)) {
            $meet->meetingName = sprintf("第%d屆第%d會期%s第%d次全體委員會", $matches[1], $matches[2], $meet->meetingUnit, $matches[3]);
        }
        $meet->meetingName = str_replace('(變更議程)', '', $meet->meetingName);
        $meet->meetingName = str_replace('立', '立', $meet->meetingName);
        $meet->meetingName = str_replace('會體委員會議', '全體委員會議', $meet->meetingName);
        $meet->meetingName = preg_replace('#全體委$#', '全體委員會', $meet->meetingName);
        $meet->meetingName = str_replace('社會福利及衛生環境及經濟', '社會福利及衛生環境、經濟', $meet->meetingName);
        $meet->meetingName = preg_replace_callback('#第(\d+)期#', function ($matches) {
            return '第' . intval($matches[1]) . '會期';
        }, $meet->meetingName);
        $meet->meetingName = preg_replace_callback('#第(\d+)全體委員會議#', function ($matches) {
            return '第' . intval($matches[1]) . '次全體委員會議';
        }, $meet->meetingName);
        $meet->meetingName = trim($meet->meetingName);

        // 2026-10-28：open data 的 meetingDateDesc 開始帶尾端空白（"103/10/31 09:00-18:00 "），regex 比對失敗後
        // $matches 是空的，mktime(0,0,0,null,null,1911) 在 PHP 8 會用「今天」的月日，477 場日期變成 1911-10-28。
        // 先 trim；真的比對不到就丟例外，不要產生垃圾日期（cron 下 readline 也只會立刻回傳）
        // 不鎖結尾：有些列後面黏了備註（"115/10/28 14:00-15:00若當日議程尚未結束，待議程結束後接續召開"）
        if (!preg_match('#^(\d+)/(\d+)/(\d+) (\d+):(\d+)-?((\d+):(\d+))?#', trim($meet->meetingDateDesc ?? ''), $matches)) {
            error_log("filterMeetData: meetingDateDesc 格式不正確，略過 {$meet->meetingNo} " . json_encode($meet->meetingDateDesc, JSON_UNESCAPED_UNICODE));
            $meet->date = $meet->startTime = $meet->endTime = null; // 呼叫端看到 date 是 null 要跳過這列
            return $meet;
        }
        $meet->date = date('Y-m-d', mktime(0, 0, 0, $matches[2], $matches[3], $matches[1] + 1911));
        $meet->startTime = date('Y-m-d\TH:i:s', mktime($matches[4], $matches[5], 0, $matches[2], $matches[3], $matches[1] + 1911));
        if (isset($matches[6])) {
            $meet->endTime = date('Y-m-d\TH:i:s', mktime($matches[7], $matches[8], 0, $matches[2], $matches[3], $matches[1] + 1911));
        } else {
            $meet->endTime = null;
        }
        $meet->term = intval($meet->term);
        $meet->sessionPeriod = intval($meet->sessionPeriod);

        if (is_null($meet->meetingNo)) {
            $meet->meetingNo = date('YmdHi', strtotime($meet->startTime));

            if (preg_match('#紅樓(\d+)#', $meet->meetingRoom, $matches)) {
                $meet->meetingNo .= sprintf("01%03d", $matches[1]);
            } elseif (preg_match('#群賢樓(\d+)#', $meet->meetingRoom, $matches)) {
                $meet->meetingNo .= sprintf("02%03d", $matches[1]);
            } elseif (preg_match('#請願接待室$#', $meet->meetingRoom, $matches)) {
                $meet->meetingNo .= sprintf("03%03d", 0);
            } elseif (preg_match('#青島三館(\d+)會議室$#', $meet->meetingRoom, $matches)) {
                $meet->meetingNo .= sprintf("04%04d", $matches[1]);
            } else {
                echo $meet->meetingRoom . "\n";
                throw new Exception("{$meet->meetingRoom} 有問題");
            }
            $meet->meetingType = '其他會議'; // Ex: 公聽會 記者會 座談會 等等
            return $meet;
        }

        return $meet;
    }

    public static $consult_meets = null;
    public static function getConsultMeets()
    {
        if (is_null(self::$consult_meets)) {
            $cmd = [
                'size' => 10000,
                'query' => [
                    'bool' => [
                        'must' => [
                            ['terms' => ['meet_type.keyword' => [
                                '黨團協商', '公聽會'
                            ]]],
                        ],
                    ],
                ],
            ];
            $obj = Elastic::dbQuery("/{prefix}meet/_search", 'POST', json_encode($cmd));
            self::$consult_meets = [];
            foreach ($obj->hits->hits as $hit) {
                self::$consult_meets[$hit->_id] = $hit->_source;
            }
        }
        return self::$consult_meets;
    }
    /**
     * 公聽會／考察的會議標題。事由（meetingContent）通常是「舉行「○○」公聽會」，比會議名稱（「立法院○○委員會公聽會」）有內容，
     * 但公聽會有的事由是討論提綱（修憲委員會「討論提綱\r\n一、…」）、開會單位（「立法院第11屆第4會期教育及文化委員會」）、
     * 行業別清單（服貿協議公聽會），題目反而在會議名稱；也有題目拆成多行的。公聽會依序取：
     *   1. 事由第一行含「公聽會」
     *   2. 事由接成一行後，前 80 字內出現「公聽會」：取到「公聽會」為止（後面緊接的「（第○場）」也留著）
     *   3. 事由不是題目（討論提綱／題綱／議題、立法院第…、行業別、一、）且會議名稱含「公聽會」：會議名稱
     *   4. 事由（接成一行）、會議名稱
     * 考察的事由常是多行行程（上午考察…、下午考察…），維持用整段事由。空白收成一格，結尾的標點去掉。
     */
    public static function hearingTitle($content, $name, $type = '公聽會')
    {
        $norm = fn($s) => preg_replace('#[：:。，,；;\s]+$#u', '', trim(preg_replace('#\s+#u', ' ', (string)$s)));
        $content = trim(str_replace("\r", '', (string)$content));
        $name = $norm($name);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $content)), 'strlen'));
        $joined = $norm(implode($type === '考察' ? ' ' : '', $lines));
        if ($type === '公聽會') {
            $kw = '公聽會';
            if ($lines and mb_strpos($lines[0], $kw) !== false) {
                return $norm($lines[0]);
            }
            $p = mb_strpos($joined, $kw);
            if ($p !== false and $p < 80) {
                $rest = mb_substr($joined, $p + mb_strlen($kw));
                return mb_substr($joined, 0, $p + mb_strlen($kw)) . (preg_match('#^[（(]第.{1,3}場[）)]#u', $rest, $m) ? $m[0] : '');
            }
            if (mb_strpos($name, $kw) !== false and ($joined === '' or preg_match('#^(討論(提綱|題綱|議題)|立法院第|行業別|一、)#u', $joined))) {
                return $name;
            }
        }
        if ($joined !== '') {
            return $joined;
        }
        return $name !== '' ? $name : null;
    }

    /**
     * consultToId 處理把黨團協商轉換成 id
     */
    public static function consultToId($from, $data, $type = '黨團協商')
    {
        $ret = new StdClass;
        $ret->tmpMeeting = null;
        $ret->committees = [];
        if ($type == '黨團協商') {
            $ret->type = $type;
            $ret->title = '立法院朝野黨團協商';
        } elseif (in_array($type, ['公聽會', '考察'])) {
            $ret->type = $type;
            if (property_exists($data, 'meetingName')) {
                $ret->title = $data->meetingName;
            } elseif (property_exists($data, '會議名稱')) {
                $ret->title = $data->會議名稱;
            } else {
                // title 只能從 meet_data 抓
                print_r($data);
                throw new Exception("公聽會抓不到名稱");
            }
        } else {
            print_r($data);
            exit;
        }

        if ($from == 'meet_data') { // 處理來自 open data
            $ret->id = "{$ret->type}-{$data->meetingNo}";
            $ret->term = intval(substr($data->selectTerm, 0, 2));
            $ret->sessionPeriod = intval(substr($data->selectTerm, 2, 2));
            if ($ret->type == '黨團協商') {
                if ($data->meetingUnit == '朝野黨團協商') {
                } elseif (preg_match('#^朝野黨團協商\(.*黨團\)$#', $data->meetingUnit)) {
                } elseif (preg_match('#^朝野黨團協商\((.*委員會)\)$#', $data->meetingUnit, $matches)) {
                    $committee_id = self::getCommitteeId($matches[1]);
                    $ret->committees[] = $committee_id;
                } else {
                    print_r($data);
                    print_r($ret);
                    throw new Exception("{$data->meetingUnit} 有問題");
                }
            } elseif (in_array($ret->type, ['公聽會', '考察'])) {
                if (strpos($data->meetingUnit, '委員會') and $data->meetingUnit != '全院委員會') {
                    try {
                        $ret->committees[] = self::getCommitteeId($data->meetingUnit);
                    } catch (Exception $e) {
                    }
                }
                $title = self::hearingTitle($data->meetingContent ?? null, $data->meetingName ?? null, $ret->type);
                if (is_null($title)) {
                    print_r($data);
                    exit;
                }
                $ret->title = $title;
                // TODO: 處理會議相關法律
            } else {
                print_r($data);
                exit;
            }
            return $ret;
        } elseif ('ivod' == $from) {
            $meets = self::getConsultMeets();
            $data->{'會議名稱'} = str_replace("\n", '', $data->{'會議名稱'});
            $data->{'會議名稱'} = str_replace("\r", '', $data->{'會議名稱'});
            $data->{'會議名稱'} = str_replace(' ', '', $data->{'會議名稱'});
            $data->{'會議名稱'} = str_replace('　', '', $data->{'會議名稱'});
            $data->{'會議名稱'} = str_replace('(變更議程)', '', $data->{'會議名稱'});
            if (preg_match('#立法院(朝野)?黨團協商（事由：(.*)）$#um', $data->{'會議名稱'}, $matches)) {
                $title = $matches[2];
            } elseif (preg_match('#立法院第\d+屆第\d+會期.*委員會公聽會（事由：(.*)）#um', $data->{'會議名稱'}, $matches)) {
                $title = $matches[1];
            } else {
                throw new Exception("{$data->{'會議名稱'}} 有問題");
            }

            $title = preg_replace('#\([^(]*提議\)$#', '', $title);
            $title = preg_replace('#。$#u', '', $title);

            $match_meets = [];
            $mismatch_meets = [];
            foreach ($meets as $meet) {
                foreach ($meet->meet_data as $meet_data) {
                    if ($meet_data->date != $data->date) {
                        continue;
                    }
                    $meet_data->meetingContent = str_replace("\n", '', $meet_data->meetingContent);
                    $meet_data->meetingContent = str_replace("\r", '', $meet_data->meetingContent);
                    $meet_data->meetingContent = str_replace(' ', '', $meet_data->meetingContent);  
                    $meet_data->meetingContent = str_replace('　', '', $meet_data->meetingContent);
                    // 繼續研商「農業部組織法草案」等>案(如附表)(民進黨黨團提議) => 
                    //   繼續研商「農業部組織法草案」等>案(如附表)
                    $meet_data->meetingContent = preg_replace('#\([^(]*提議\)$#', '', $meet_data->meetingContent);
                    $meet_data->meetingContent = preg_replace('#。$#u', '', $meet_data->meetingContent);
                    if ($meet_data->meetingContent != $title) {
                        $mismatch_meets[] = $meet_data->meetingContent;
                        continue;
                    }
                    $match_meets[] = $meet;
                    break;
                }
            }
            if (count($match_meets) != 1) {
                echo "match_meets=" . json_encode($match_meets, JSON_UNESCAPED_UNICODE) . "\n";
                echo "mismatch_meets=" . json_encode($mismatch_meets, JSON_UNESCAPED_UNICODE) . "\n";
                echo "data=" . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n";
                echo "title={$title}\n";
                //exit;
                throw new Exception("對應到的黨團協商不是一個");
            }
            $meet = $match_meets[0];
            $ret->id = $meet->meet_id;
            $ret->committees = $meet->committees;
            $ret->term = $meet->term;
            $ret->sessionPeriod = $meet->sessionPeriod;
            return $ret;
        }
        return null;
    }

    protected static $_meet_id_map = null;

    /**
     * imports/meet/meet-id-map.json：名稱規則對不到的列用 meetingNo 人工指定（rename 改名、skip 不建會議）
     */
    public static function getMeetIdMap()
    {
        if (is_null(self::$_meet_id_map)) {
            self::$_meet_id_map = json_decode(file_get_contents(__DIR__ . '/imports/meet/meet-id-map.json'));
        }
        return self::$_meet_id_map;
    }

    public static function meetToId($type, $meet)
    {
        if ($type == 'meet_data') {
            $no = strval($meet->meetingNo ?? '');
            $map = self::getMeetIdMap();
            if ($no !== '' and property_exists($map->skip, $no)) {
                return null;
            }
            if ($no !== '' and property_exists($map->rename, $no)) {
                $meet = clone $meet;
                $meet->meetingName = $map->rename->{$no}->name;
            }
        }
        // strpos 要比 !== false：「考察臺中地區…」這種開頭就是關鍵字的回傳 0，以前被當成沒有而丟掉；會議名稱有「考察」的也算
        if (strpos($meet->meetingName , '黨團協商') !== false) {
            return LYLib::consultToId($type, $meet, '黨團協商');
        } elseif (strpos($meet->meetingName, '公聽會') !== false) {
            return LYLib::consultToId($type, $meet, '公聽會');
        } elseif (strpos($meet->meetingName, '次全體') !== false) {
            // do nothing
            // Ex: 第11屆第2會期財政委員會第5次全體委員會議 的 meetingContent 包含「公聽會」
        } elseif (strpos((string)$meet->meetingContent, '公聽會') !== false) {
            return LYLib::consultToId($type, $meet, '公聽會');
        } elseif (strpos((string)$meet->meetingContent, '考察') !== false or strpos($meet->meetingName, '考察') !== false) {
            return LYLib::consultToId($type, $meet, '考察');
        }

        $meet_obj = null;
        if ($type == 'meet_data') {
            try {
                $meet_obj = LYLib::meetNameToId($meet->meetingName);
            } catch (Exception $e) {
                $meet_obj = null;
            }
            if (!$meet_obj and strval($meet->meetingNo ?? '') !== '') {
                // 規則對不到、meet-id-map.json 也沒指定的（調閱專案小組、召集委員會議、預備會議、聽證會…）
                $meet_obj = new StdClass;
                $meet_obj->id = '其他會議-' . $meet->meetingNo;
                $meet_obj->type = '其他會議';
                $meet_obj->title = trim(preg_replace('#\s+#u', '', $meet->meetingName));
                $meet_obj->term = intval($meet->term ?? 0) ?: null;
                $meet_obj->sessionPeriod = intval($meet->sessionPeriod ?? 0) ?: null;
                $meet_obj->sessionTimes = null;
                $meet_obj->tmpMeeting = null;
                try {
                    $meet_obj->committees = [self::getCommitteeId(preg_replace('#委員會$#u', '', trim($meet->meetingUnit ?? '')))];
                } catch (Exception $e) {
                    $meet_obj->committees = null;
                }
            }
        }
        return $meet_obj;
    }

    public static function meetNameToId($oname, $extra_data = null)
    {
        $ret = new StdClass;
        $ret->tmpMeeting = null;

        $committees = [];
        $name = $oname;
        $name = str_replace(' ', '', $name);
        $name = str_replace('：', '', $name);
        $name = str_replace(':', '', $name);
        $name = preg_replace('#（.*）$#', '', $name);
        $name = preg_replace('#\(.*\)$#', '', $name);
        $name = preg_replace('#【.*】$#', '', $name);
        //$name = preg_replace('#「.*」#', '', $name);
        $name = preg_replace('#議事日程$#', '', $name);
        $name = str_replace('第六次', '第6次', $name);
        $name = preg_replace('#^立法院#', '', $name);
        $name = preg_replace('#議事錄$#', '', $name);
        $name = preg_replace('#會議紀錄$#', '會議', $name);

        $ret->title = '立法院' . $name;
        // 第8屆第5會期第4次會議 -> all-8-5-4
        // 第8屆第1會期第1次全院委員會會議 -> all-8-1-1
        // 第8屆第1會期第1次臨時會第1次會議 -> temp-8-1-1-1
        // 立法院第8屆第5會期交通委員會第4次全體委員會議 -> committee-8-5-23-4
        // 立法院第8屆第1會期財政、經濟委員會第1次聯席會議 -> committees-8-1-19,20-1
        // 第8屆第4會期第2次全院委員會議
        // 第11屆第5會期第2次全院委員會（PPG 開會日曆沒有結尾的「會議」）
        if (preg_match('/^第(\d+)屆第(\d+)會期第(\d+)次(?:(全院委員會?)(?:會議)?|會議)$/u', $name, $matches)) {
            $ret->title = $matches[0];
            if (count($matches) > 4 and $matches[4]) {
                $ret->id = '全院委員會-' . $matches[1] . '-' . $matches[2] . '-' . $matches[3];
                $ret->type = '全院委員會';
                $ret->term = intval($matches[1]);
                $ret->sessionPeriod = intval($matches[2]);
                $ret->sessionTimes = intval($matches[3]);
                return $ret;
            } else {
                $ret->id = '院會-' . $matches[1] . '-' . $matches[2] . '-' . $matches[3];
                $ret->type = '院會';
                $ret->term = intval($matches[1]);
                $ret->sessionPeriod = intval($matches[2]);
                $ret->sessionTimes = intval($matches[3]);
                return $ret;
            }
        }

        if (preg_match('/^第(\d+)屆第(\d+)會期第(\d+)次臨時會第(\d+)次(全院委員會)?(會議)?$/', $name, $matches)) {
            $ret->title = $matches[0];
            if ($matches[5]) {
                $ret->id = '臨時會全院委員會-' . $matches[1] . '-' . $matches[2] . '-' . $matches[3] . '-' . $matches[4];
                $ret->type = '全院委員會';
                $ret->term = intval($matches[1]);
                $ret->sessionPeriod = intval($matches[2]);
                $ret->tmpMeeting = intval($matches[3]);
                $ret->sessionTimes = intval($matches[4]);
                return $ret;

            } else {
                $ret->id = '臨時會院會-' . $matches[1] . '-' . $matches[2] . '-' . $matches[3] . '-' . $matches[4];
                $ret->type = '院會';
                $ret->term = intval($matches[1]);
                $ret->sessionPeriod = intval($matches[2]);
                $ret->tmpMeeting = intval($matches[3]);
                $ret->sessionTimes = intval($matches[4]);
                return $ret;
            }
        }
        // 立法院第8屆第2會期財政委員會第5次全體委員會議
        // 立法院第8屆第5會期第2次臨時會內政委員會第1次全體委員會議
        // 立法院第8屆第6會期財政委員會第6次全體委員會議
        // 立法院第9屆第1會期社會福利及衛生環境委員會31次全體委員會議
        // 第10屆第3會期程序委員會第6次會議
        if (preg_match('/^程序委員會第(\d+)屆第(\d+)會期第(\d+)次會議/u', $name, $matches) or
            preg_match('/^第(\d+)屆第(\d+)會期程序委員會第(\d+)次會議/u', $name, $matches)
        ) {
            $committee_id = self::getCommitteeId('程序');
            $ret->type = '委員會';
            $ret->title = $matches[0];
            $ret->term = intval($matches[1]);
            $ret->sessionPeriod = intval($matches[2]);
            $ret->sessionTimes = intval($matches[3]);
            $ret->committees[] = $committee_id;
            $ret->id = '委員會-' . $matches[1] . '-' . $matches[2] . '-' . $committee_id . '-' . $matches[3];
            return $ret;
        }
        // 第121屆經費稽核委員會第7次會議
        if (preg_match('/^第(\d+)屆經費稽核委員會第(\d+)次會議/u', $name, $matches)) {
            $committee_id = self::getCommitteeId('經費稽核');
            $ret->title = $matches[0];
            $ret->committees[] = $committee_id;
            $ret->type = '委員會';
            if ($matches[1] >= 129) {
                $ret->term = 11;
            } elseif ($matches[1] >= 125) {
                $ret->term = 10;
            } elseif ($matches[1] >= 121) {
                $ret->term = 9;
            } else {
                throw new Exception("unknown term: {$matches[1]}");
            }
            $ret->sessionPeriod = 0;
            $ret->sessionTimes = intval($matches[2]);

            $ret->id = '委員會-' . $ret->term . '-' . $matches[1] . '-' . $committee_id . '-' . $matches[2];
            return $ret;
        }

        if (preg_match('/^第(\d+)屆第(\d+)會期(第(\d+)次臨時會)?([^第0-9]*)第?(\d+)次全體委員會議?/u', $name, $matches)) {
            $committeeIdMap = self::getCommitteeIdMap();
            $ret->title = $matches[0];
            try {
                $committee_id = self::getCommitteeId($matches[5]);
                $ret->term = intval($matches[1]);
                $ret->type = '委員會';
                $ret->sessionPeriod = intval($matches[2]);
                $ret->sessionTimes = intval($matches[6]);
                $ret->committees[] = $committee_id;
                if ($matches[3]) {
                    $ret->tmpMeeting = intval($matches[4]);
                    $ret->id = '臨時會委員會-' . $matches[1] . '-' . $matches[2] . '-' . $matches[4] . '-' . $committee_id . '-' . $matches[6]; 
                } else {
                    $ret->id = '委員會-' . $matches[1] . '-' . $matches[2] . '-' . $committee_id . '-' . $matches[6];
                }
                return $ret;
            } catch (Exception $e) {
            }
        }
        // 立法院第8屆修憲委員會第1次全體委員會議
        if (preg_match('/^第(\d+)屆([^第]*)委員會第(\d+)次全體委員會議?/u', $name, $matches)) {
            $ret->title = $matches[0];
            $committeeIdMap = self::getCommitteeIdMap();
            $ret->type = '委員會';
            $ret->term = intval($matches[1]);
            try {
                $committee_id = self::getCommitteeId($matches[2]);
                $ret->committees[] = $committee_id;
                $ret->sessionTimes = intval($matches[3]);
                $ret->id = '委員會-' . $matches[1] . '-' . $committee_id . '-' . $matches[3];
                return $ret;
            } catch (Exception $e) {
            }
        }
        // 立法院第8屆第5會期第1次臨時會經濟、財政、內政三委員會第1次聯席會議
        // 立法院第8屆第6會期社會福利及衛生環境、司法及法制二委員會第1次聯席會議
        // 立法院第9屆第4會期社會福利及衛生環境及經濟二委員會第1次聯席會議
        if (preg_match('/^第(\d+)屆第(\d+)會期(第(\d+)次臨時會)?(.*)第(\d+)次(聯席|全體委員)會議?/u', $name, $matches)) {
            $ret->title = $matches[0];
            $ret->type = '聯席會議';
            $ret->term = intval($matches[1]);
            $ret->sessionPeriod = intval($matches[2]);
            $ret->sessionTimes = intval($matches[6]);
            $committeeIdMap = self::getCommitteeIdMap();
            $committee_ids = [];
            foreach (explode('、', $matches[5]) as $committee_name) {
                $committee_name = str_replace('兩委員會', '', $committee_name);
                $committee_name = str_replace('二委員會', '', $committee_name);
                $committee_name = str_replace('三委員會', '', $committee_name);
                $committee_name = str_replace('五委員會', '', $committee_name);
                $committee_name = str_replace('六委員會', '', $committee_name);
                $committee_name = str_replace('８委員會', '', $committee_name);
                $committee_name = str_replace('8委員會', '', $committee_name);
                $committee_ids[] = self::getCommitteeId($committee_name);
            }
            if (count($committee_ids) < 2) {
                throw new Exception("{$name} 有問題");
            }
            $ret->committees = $committee_ids;
            if ($matches[3]) {
                $ret->tmpMeeting = intval($matches[4]);
                $ret->id = '臨時會聯席會議-' . $matches[1] . '-' . $matches[2] . '-' . $matches[4] . '-' . implode(',', $committee_ids) . '-' . $matches[6];
            } else {
                $ret->id = '聯席會議-' . $matches[1] . '-' . $matches[2] . '-' . implode(',', $committee_ids) . '-' . $matches[6];
            }
            return $ret;
        }
        if (strpos($name, '公聽會') !== false) {
            return null;
        }
        if (strpos($name, '考察') !== false) {
            return null;
        }
        if (strpos($name, '參訪') !== false) {
            return null;
        }
        if ($name == '') {
            return null;
        }
        if (strpos($name, '黨團協商') !== false) {
            if (!($extra_data['meetingNo'] ?? false)) {
                throw new Exception("{$oname} 有問題");
            }
            $ret->title = $oname;
            $ret->type = '黨團協商';
            $ret->id = '黨團協商-' . $extra_data['meetingNo'];
            if ($extra_data['meetingUnit'] ?? false) {
                if ($extra_data['meetingUnit'] == '朝野黨團協商') {
                } elseif (preg_match('#^朝野黨團協商\((.*委員會)\)$#', $extra_data['meetingUnit'], $matches)) {
                    $committee_id = self::getCommitteeId($matches[1]);
                    $ret->committees[] = $committee_id;
                } else {
                    throw new Exception("{$extra_data['meetingUnit']} 有問題");
                }
            }
            return $ret;
        }
        throw new Exception("{$oname} 有問題");
    }

    /**
     * 日期（Y-m-d）是第幾屆：第 8 屆起每屆 4 年，都從 2 月 1 日就職（第 8 屆 2012-02-01、第 11 屆 2024-02-01）
     */
    public static function termByDate($date)
    {
        $year = intval(substr($date, 0, 4));
        if (substr($date, 5, 5) < '02-01') {
            $year--;
        }
        return 8 + intdiv($year - 2012, 4);
    }

    /**
     * 公聽會的公報紀錄標題對回 meet（公聽會的 meet_id 是「公聽會-會議編號」，名稱裡沒有編號，
     * 要靠屆、委員會、日期（公報目錄的 meetingDate）和「」內的事由相似度去對）。
     * 例：立法院第11屆第6會期內政委員會「都市危險及老舊建築物加速重建條例」及「都市更新條例」修法公聽會紀錄
     * 對不到回 null。
     */
    public static function findHearingMeet($name, $dates = [])
    {
        $name = preg_replace('#\s+#u', '', $name);
        if (!preg_match('#第(\d+)屆#u', $name, $m)) {
            return null;
        }
        $term = intval($m[1]);
        $committee_ids = [];
        // 去掉「第11屆第6會期第1次臨時會」之後、「」之前的就是委員會名
        $head = preg_replace('#^(立法院)?(第\d+屆)?(第\d+會期)?(第\d+次臨時會)?#u', '', $name);
        if (preg_match('#^([^「]*?)[兩二三]?委員會#u', $head, $m) and $m[1] !== '') {
            // 「司法及法制」是一個委員會、「外交及國防、司法及法制」是兩個：先整段試，不行再用「、」切
            $names = [$m[1]];
            if (strpos($m[1], '、') !== false or strpos($m[1], '，') !== false) {
                $names = preg_split('#[、，]#u', $m[1]);
            }
            foreach ($names as $cname) {
                try {
                    $committee_ids[] = self::getCommitteeId($cname);
                } catch (Exception $e) {
                }
            }
        }
        preg_match_all('#「([^」]+)」#u', $name, $m);
        $subject = implode('', $m[1]);
        if ($subject === '') {
            $subject = preg_replace('#^.*委員會(舉行|召開)?|公聽會紀錄?$#u', '', $name);
        }
        $normalize = function($t) {
            $t = str_replace(['（', '）', '─', '—', '–'], ['(', ')', '-', '-', '-'], (string)$t);
            $t = preg_replace('#\s+|^立法院|(會議)?紀錄$#u', '', $t);
            return $t;
        };
        $norm_name = $normalize($name);

        $dates = array_values(array_filter((array)$dates));
        $best = null;
        $best_score = 0;
        // 第一輪只看同一天；跨兩天的公聽會 meet 只記第一天，所以第二輪放寬到前後 7 天但事由要更像
        foreach ([0, 7] as $slack) {
            if ($slack and !$dates) break;
            $filter = [
                ['term' => ['term' => $term]],
                ['term' => ['meet_type.keyword' => '公聽會']],
            ];
            if ($dates and !$slack) {
                $filter[] = ['terms' => ['dates' => $dates]];
            } elseif ($dates) {
                $filter[] = ['range' => ['dates' => ['gte' => date('Y-m-d', strtotime(min($dates) . " -{$slack} days")), 'lte' => date('Y-m-d', strtotime(max($dates) . " +{$slack} days"))]]];
            }
            $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode([
                'size' => 1000,
                'query' => ['bool' => ['filter' => $filter]],
                '_source' => ['meet_id', 'committees', 'dates', 'title', 'sessionPeriod', 'meet_data.meetingName', 'meet_data.meetingContent'],
            ]));
            foreach ($ret->hits->hits as $hit) {
                $meet = $hit->_source;
                $meet_committees = (array)($meet->committees ?? []);
                // 委員會對得到就要有交集（聯合公聽會 meet 可能只記其中一個委員會）
                if ($committee_ids and $meet_committees and !array_intersect($committee_ids, $meet_committees)) {
                    continue;
                }
                $texts = [$meet->title ?? ''];
                foreach ($meet->meet_data ?? [] as $md) {
                    $texts[] = $md->meetingName ?? '';
                    $texts[] = $md->meetingContent ?? '';
                }
                $score = 0;
                foreach ($texts as $t) {
                    if ($t === '') continue;
                    // 「立法院第11屆修憲委員會公聽會（第6場）」「第11屆第2會期第2次全院委員會公聽會」這種沒有「」事由的，
                    // 整個名稱相同（meet 的標題去掉「」事由後）就算
                    if ($normalize($t) === $norm_name or $normalize(preg_replace('#「[^」]*」#u', '', $t)) === $norm_name) {
                        $score = 1;
                        break;
                    }
                    $t = preg_replace('#\s+#u', '', $t);
                    $a = preg_split('//u', $subject, -1, PREG_SPLIT_NO_EMPTY);
                    $b = preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY);
                    $common = count(array_intersect($a, $b));
                    $score = max($score, $common / max(count($a), 1));
                }
                if ($score > $best_score) {
                    $best_score = $score;
                    $best = $meet;
                }
            }
            $threshold = $slack ? 0.9 : ($dates ? 0.5 : 0.8);
            if ($best and $best_score >= $threshold) {
                break;
            }
            $best = null;
            $best_score = 0;
        }
        if ($best) {
            $obj = new StdClass;
            $obj->id = $best->meet_id;
            $obj->type = '公聽會';
            $obj->term = $term;
            $obj->sessionPeriod = isset($best->sessionPeriod) ? intval($best->sessionPeriod) : null;
            $obj->title = $best->title;
            $obj->committees = (array)($best->committees ?? []);
            $obj->tmpMeeting = null;
            $obj->score = round($best_score, 2);
            return $obj;
        }
        return null;
    }

    /**
     * 公報上名稱規則對不到的會議（調閱專案小組、召集委員會議、國發基金調查委員會、預備會議、聽證會…），
     * 用公報目錄的開會日期找同一天的「其他會議-{meetingNo}」，再比名稱：公報名稱的雙字組有多少出現在會議名稱裡
     */
    public static function findOtherMeet($name, $dates)
    {
        $dates = array_values(array_filter((array)$dates));
        $normalize = function($t) {
            $t = preg_replace('#\s+#u', '', (string)$t);
            $t = str_replace(['（', '）'], ['(', ')'], $t);
            $t = preg_replace('#^(立法院)+#u', '', $t);
            // 屆別、會期每場都一樣，留著會讓「第11屆第1會期黨團協商」跟同會期的召集委員會議看起來很像
            $t = preg_replace('#^(第\d+屆)?(第?\d+(會)?期)?(第\d+次臨時會)?#u', '', $t);
            $t = preg_replace('#(會議)?紀錄$#u', '', $t);
            return $t;
        };
        if (strpos($name, '黨團協商') !== false) {
            return null;
        }
        $bigrams = function($t) {
            $chars = preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY);
            $ret = [];
            for ($i = 0; $i + 1 < count($chars); $i ++) {
                $ret[$chars[$i] . $chars[$i + 1]] = true;
            }
            return $ret;
        };
        $a = $bigrams($normalize($name));
        if (!$a) {
            return null;
        }
        // 公報目錄沒有開會日期的（例：國發基金調查委員會第3～6次），不限日期，但名稱要幾乎一樣
        $filter = [['term' => ['meet_type.keyword' => '其他會議']]];
        if ($dates) {
            $filter[] = ['terms' => ['dates' => $dates]];
        } elseif (preg_match('#第(\d+)屆#u', $name, $m)) {
            $filter[] = ['term' => ['term' => intval($m[1])]];
        }
        $ret = Elastic::dbQuery('/{prefix}meet/_search', 'POST', json_encode([
            'size' => 1000,
            'query' => ['bool' => ['filter' => $filter]],
            '_source' => ['meet_id', 'committees', 'dates', 'title', 'term', 'sessionPeriod', 'meet_data.meetingName'],
        ]));
        $best = null;
        $best_score = 0;
        foreach ($ret->hits->hits as $hit) {
            $meet = $hit->_source;
            $texts = [$meet->title ?? ''];
            foreach ($meet->meet_data ?? [] as $md) {
                $texts[] = $md->meetingName ?? '';
            }
            $score = 0;
            foreach ($texts as $t) {
                $b = $bigrams($normalize($t));
                $score = max($score, count(array_intersect_key($a, $b)) / count($a));
            }
            if ($score > $best_score) {
                $best_score = $score;
                $best = $meet;
            }
        }
        if (!$best or $best_score < ($dates ? 0.6 : 0.9)) {
            return null;
        }
        $obj = new StdClass;
        $obj->id = $best->meet_id;
        $obj->type = '其他會議';
        $obj->term = intval($best->term ?? 0) ?: null;
        $obj->sessionPeriod = isset($best->sessionPeriod) ? intval($best->sessionPeriod) : null;
        $obj->title = $best->title;
        $obj->committees = (array)($best->committees ?? []);
        $obj->tmpMeeting = null;
        $obj->score = round($best_score, 2);
        return $obj;
    }

    public static function buildLegislator($source)
    {
        $source->picUrl = str_replace('http://', 'https://', $source->picUrl);
        return $source;
    }

    public static function buildBill($source)
    {
        $source->ppg_url = sprintf("https://ppg.ly.gov.tw/ppg/bills/%s/details", $source->billNo);
        return $source;
    }

    public static function buildInterpellation($source)
    {
        $source->ppg_url = sprintf("https://ppg.ly.gov.tw/ppg/sittings/%s/details?meetingDate=%d/%02d/%02d",
            $source->meetingNo,
            date('Y', strtotime($source->meetingDate)) - 1911,
            date('m', strtotime($source->meetingDate)),
            date('d', strtotime($source->meetingDate))
        );
        return $source;
    }

    public static function buildLaw($source)
    {
        return $source;
    }

    /**
     * 會議屬性（categories）：一場會議可以同時有多個，例如「預算審查＋業務報告質詢」。
     * 規則只用現有欄位：會議種類、會議事由（meet_data[].meetingContent）、議事網關係文書有沒有帶法律編號，
     * 院會另由 link-meet.php 從 bill 的議案流程反查三讀議案帶進 $third_reading_bills。
     * 設計與第 11 屆試跑數字見 PLAN.md「規劃中：會議屬性欄位與公報發言索引」。
     */
    public static function buildMeetCategories($source, $third_reading_bills = [])
    {
        $type = $source->meet_type ?? '';
        $content = '';
        foreach ($source->meet_data ?? [] as $md) {
            $content .= ($md->meetingContent ?? '') . "\n";
        }
        $content = str_replace(["\r", "\t", ' ', '　'], '', $content);
        $title = str_replace(' ', '', ($source->title ?? '') . ($source->name ?? ''));
        $has_law = false;
        foreach ($source->ppg_data ?? [] as $p) {
            foreach ($p->{'關係文書'}->bills ?? [] as $b) {
                if (count((array)($b->laws ?? []))) {
                    $has_law = true;
                }
            }
        }
        $unit = $source->meet_data[0]->meetingUnit ?? '';

        $cats = [];
        if (strpos($source->meet_id ?? '', '臨時會') === 0) {
            $cats[] = '臨時會';
        }
        if ($type == '院會') {
            $cats[] = '院會';
            // 「對行政院院長施政報告繼續質詢」是總質詢日，不是施政報告本身，先去掉再判斷
            if (preg_match('#施政報告#u', preg_replace('#對[^。]{0,40}施政報告[^。]{0,20}質詢#u', '', $content))) {
                $cats[] = '施政報告';
            }
            if (preg_match('#總質詢|施政.{0,30}質詢|備質詢#us', $content)) {
                $cats[] = '總質詢';
            }
            if (preg_match('#同意權|提名#u', $content)) {
                $cats[] = '同意權行使';
            }
            if (preg_match('#覆議#u', $content)) {
                $cats[] = '覆議案';
            }
            if (preg_match('#不信任#u', $content)) {
                $cats[] = '不信任案';
            }
            if (count($third_reading_bills)) {
                $cats[] = '三讀';
            }
        } elseif ($type == '公聽會') {
            $cats[] = '公聽會';
        } elseif ($type == '黨團協商') {
            $cats[] = '黨團協商';
        } elseif ($type == '考察') {
            $cats[] = '考察';
        } elseif ($type == '全院委員會') {
            // 全院委員會只有三種用途，直接標用途、不另留「全院委員會」層
            if (preg_match('#提名|同意權#u', $content . $title)) {
                $cats[] = '人事審查';
            } elseif (preg_match('#覆議#u', $content . $title)) {
                $cats[] = '覆議案';
            } elseif (preg_match('#不信任#u', $content . $title)) {
                $cats[] = '不信任案';
            } else {
                $cats[] = '其他';
            }
        } elseif (in_array($type, ['委員會', '聯席會議'])) {
            if (preg_match('#(審查|處理|繼續審查|審議).{0,60}(預算|決算)|預算.{0,6}(案|解凍|凍結|主決議)|凍結案#us', $content)) {
                $cats[] = '預算審查';
            }
            if (preg_match('#提名|同意權#u', $content)) {
                $cats[] = '人事審查';
            }
            if (preg_match('#審查.*(草案|修正案|條文|條例|組織規程)#us', $content)
                or ($has_law and preg_match('#審查#u', $content))) {
                $cats[] = '法案審查';
            }
            if (preg_match('#並?備質詢|備詢|專題報告|業務(概況|報告)|(邀請|列席).{0,60}報告#us', $content)) {
                $cats[] = '業務報告質詢';
            }
            if (preg_match('#公聽會#u', $content)) {
                $cats[] = '公聽會';
            }
            if (preg_match('#考察|參訪#u', $content)) {
                $cats[] = '考察';
            }
            if (preg_match('#選舉.{0,20}召集委員|推選召集委員#u', $content)) {
                $cats[] = '選舉召集委員';
            }
            // 程序委員會（審定議事日程及人民請願案）獨立一類；其事由固定含「人民請願案」，不再落入「其他」
            if (preg_match('#程序委員會#u', $unit)) {
                $cats[] = '程序委員會';
            } elseif (preg_match('#請願#u', $content) or preg_match('#經費稽核#u', $unit)) {
                // 人民請願、經費稽核這類對外沒意義的內部事務，以及條約審查、調閱小組等邊緣案都歸「其他」
                $cats[] = '其他';
            }
            if (!count(array_diff($cats, ['臨時會']))) {
                $cats[] = '其他';
            }
        }
        $source->categories = array_values(array_unique($cats));
        $source->third_reading_bills = array_values($third_reading_bills);
        $source->agencies = self::findAgencies($content . "\n" . $title);
        return $source;
    }

    /**
     * 中央機關名稱清單（會議事由裡會寫到的）：五院與所屬部會、署局、獨立機關。
     * 比對用，不是組織法的完整清單；名稱以「臺」為準，比對前會把「台」換成「臺」。
     */
    const AGENCIES = [
        '總統府', '國家安全會議', '國家安全局', '行政院', '司法院', '考試院', '監察院', '審計部',
        '內政部', '外交部', '國防部', '財政部', '教育部', '法務部', '經濟部', '交通部', '勞動部', '農業部', '衛生福利部',
        '環境部', '文化部', '數位發展部', '運動部', '國家發展委員會', '國家科學及技術委員會', '大陸委員會',
        '金融監督管理委員會', '海洋委員會', '僑務委員會', '國軍退除役官兵輔導委員會', '原住民族委員會', '客家委員會',
        '公共工程委員會', '行政院主計總處', '行政院人事行政總處', '中央銀行', '國立故宮博物院', '中央選舉委員會',
        '公平交易委員會', '國家通訊傳播委員會', '核能安全委員會', '不當黨產處理委員會', '國家運輸安全調查委員會',
        '個人資料保護委員會', '考選部', '銓敘部', '公務人員保障暨培訓委員會', '中央研究院', '國家人權委員會',
        '警政署', '移民署', '消防署', '國土管理署', '建築研究所', '海巡署', '關務署', '國庫署', '賦稅署', '國有財產署',
        '疾病管制署', '食品藥物管理署', '中央健康保險署', '國民健康署', '社會及家庭署', '長期照顧司',
        '勞動力發展署', '勞工保險局', '職業安全衛生署', '觀光署', '公路局', '鐵道局', '民用航空局', '航港局', '中央氣象署',
        '水利署', '林業及自然保育署', '農糧署', '漁業署', '動植物防疫檢疫署', '農村發展及水土保持署',
        '能源署', '標準檢驗局', '智慧財產局', '國際貿易署', '產業發展署', '中小及新創企業署', '水利署',
        '環境管理署', '氣候變遷署', '資源循環署', '國家公園署', '文化資產局', '國家人權博物館',
        '臺灣電力公司', '臺灣中油公司', '臺灣自來水公司', '臺灣糖業公司', '中華郵政公司', '臺灣鐵路公司', '桃園國際機場公司',
        '臺灣銀行', '中國輸出入銀行', '臺灣金融控股公司', '中央存款保險公司',
    ];

    /** 會議事由（與標題）提到的中央機關，依清單比對，去重後依出現順序 */
    public static function findAgencies($text)
    {
        $text = str_replace('台', '臺', (string)$text);
        $found = [];
        foreach (array_unique(self::AGENCIES) as $name) {
            $pos = mb_strpos($text, str_replace('台', '臺', $name));
            if ($pos !== false) {
                $found[$name] = $pos;
            }
        }
        asort($found);
        return array_keys($found);
    }

    /**
     * 議事錄「時間」欄（公報、議事錄的開頭）解析成每天的開會起訖：[['date' => 'Y-m-d', 'startTime' => ..., 'endTime' => ...], ...]
     * 例：「中華民國102年4月29日（星期一）上午9時2分至下午1時3分、下午2時43分至4時20分\n中華民國102年5月1日（星期三）上午9時1分至12時10分」
     *   - 一天一行；後面幾行常省略年（「4月10日（星期二）…」），沿用前一行的年
     *   - 沒寫上午／下午的時間沿用前一個的；下午、晚上 1～11 時加 12；比前一個時間早又小於 12 時的也加 12（「上午10時至1時」）
     *   - 起是當天第一個時間、訖是最後一個；只有一個時間就沒有訖
     * 解析不了回傳空陣列
     */
    public static function parseProceedingTime($str, $expect_years = null)
    {
        $str = mb_convert_kana((string)$str, 'n', 'UTF-8');   // 全形數字轉半形
        $days = [];   // date => 這天依序出現的時間
        $year = null;
        $date = null;
        $period = null;
        $prev = null;
        foreach (preg_split('#[\n；]+#u', $str) as $line) {   // 一天一行，也有用「；」隔開的
            $rest = $line;
            if (preg_match('#(?:(?:中華民國)?(\d+)年)?(\d+)月(\d+)日#u', $line, $m, PREG_OFFSET_CAPTURE)) {
                if ($m[1][0] !== '' and $m[1][1] >= 0) {
                    $year = intval($m[1][0]);
                }
                // 年份筆誤（第 8 屆第 1 會期議事錄寫「100年3月22日（星期四）」，應是 101 年）：有給這個會期的年份（$expect_years，西元）時，
                // 原文年份不在裡面、後面寫的星期幾也跟日期對不上，就換成會期年份裡星期幾對得上的那年；
                // 原文年份在會期年份裡、只是星期幾對不上的（可能是日或星期寫錯，看不出哪個對）照原文
                if ($year and $expect_years and !in_array($year + 1911, $expect_years)
                    and preg_match('#^\s*[（(]\s*星期([一二三四五六日天])#u', substr($line, $m[0][1] + strlen($m[0][0])), $w)) {
                    $want = mb_strpos('一二三四五六日', $w[1] == '天' ? '日' : $w[1]) + 1;   // date('N')：星期一 = 1
                    foreach ($expect_years as $y) {
                        if (checkdate(intval($m[2][0]), intval($m[3][0]), $y)
                            and intval(date('N', mktime(0, 0, 0, intval($m[2][0]), intval($m[3][0]), $y))) === $want) {
                            $year = $y - 1911;
                            break;
                        }
                    }
                }
                if (!$year or !checkdate(intval($m[2][0]), intval($m[3][0]), $year + 1911)) {
                    $date = null;
                    continue;
                }
                $new_date = sprintf('%04d-%02d-%02d', $year + 1911, $m[2][0], $m[3][0]);
                if ($new_date !== $date) {
                    $period = null;
                    $prev = $days[$new_date] ?? false ? end($days[$new_date])[1] : null;
                }
                $date = $new_date;
                $rest = substr($line, $m[0][1] + strlen($m[0][0]));
            }
            if (!$date) {
                continue;   // 還沒出現日期的行（或日期不對）不算
            }
            // 沒有日期的行（「下午2時31分至12時」）接在前一天後面
            preg_match_all('#(上午|中午|下午|晚上)?(\d{1,2})時(?:(\d{1,2})分)?#u', $rest, $tm, PREG_SET_ORDER);
            foreach ($tm as $t) {
                if ($t[1] !== '') {
                    $period = $t[1];
                }
                $h = intval($t[2]);
                $i = intval($t[3] ?? 0);
                if (in_array($period, ['下午', '晚上']) and $h == 12 and !is_null($prev) and $prev > 720) {
                    [$h, $i] = [23, 59];   // 「下午2時31分至12時」：開到午夜
                } elseif (in_array($period, ['下午', '晚上']) and $h < 12) {
                    $h += 12;
                } elseif ($period === '中午' and $h < 6) {
                    $h += 12;
                }
                if (!is_null($prev) and $h * 60 + $i < $prev and $h < 12) {
                    $h += 12;
                }
                if ($h > 23 or $i > 59) {
                    continue;
                }
                $prev = $h * 60 + $i;
                $days[$date][] = [sprintf('%sT%02d:%02d:00', $date, $h, $i), $prev];
            }
        }
        $ret = [];
        foreach ($days as $date => $times) {
            $start = $times[0];
            $end = count($times) > 1 ? end($times) : null;
            if ($end and $end[1] <= $start[1]) {
                $end = null;   // 訖比起早（原文筆誤，如「上午9時至9時」）就不給訖
            }
            $ret[] = ['date' => $date, 'startTime' => $start[0], 'endTime' => $end ? $end[0] : null];
        }
        return $ret;
    }

    /**
     * 某屆某會期開會的西元年份（parseProceedingTime 校正年份筆誤用）：第 4 屆起每屆 3 年 6 個會期（第 8 屆起 4 年 8 個會期），
     * 單數會期 2～7 月、雙數會期 9 月～隔年 1 月（延會、臨時會可能到隔年 1、2 月，也算進去）
     */
    public static function sessionYears($term, $session)
    {
        $start = [4 => 1999, 5 => 2002, 6 => 2005, 7 => 2008, 8 => 2012, 9 => 2016, 10 => 2020, 11 => 2024][intval($term)] ?? null;
        if (!$start or !intval($session)) {
            return null;
        }
        $y = $start + intdiv(intval($session) - 1, 2);
        return intval($session) % 2 ? [$y] : [$y, $y + 1];
    }

    /**
     * 沒有開放資料會議資料（meet_data）的會議（開放資料缺的第 8 屆早期、從公報還原的第 4～7 屆），
     * 用議事錄的時間、地點補成同樣格式的 meet_data，每天一筆，標「資料來源: 議事錄」；沒有會議編號、議事網連結
     */
    public static function meetDataFromProceeding($proceeding, $name, $expect_years = null)
    {
        $rows = [];
        foreach (self::parseProceedingTime($proceeding->{'時間'} ?? '', $expect_years) as $day) {
            $rows[] = (object)[
                'meetingName' => $name,
                'date' => $day['date'],
                'startTime' => $day['startTime'],
                'endTime' => $day['endTime'],
                'meetingRoom' => trim($proceeding->{'地點'} ?? '') ?: null,
                '資料來源' => '議事錄',
            ];
        }
        return $rows;
    }

    public static function buildMeet($source, $target = 'api')
    {
        $source->dates = [];
        if ($source->{'議事錄'} ?? false) {
            $source->name = str_replace('議事錄', '', $source->{'議事錄'}->title);
            $source->name = str_replace('立法院', '' , $source->name);
        } elseif (property_exists($source, 'meet_data') and is_array($source->meet_data) and count($source->meet_data)) {
            $source->name = $source->meet_data[0]->meetingName;
        } elseif (is_array($source->{'發言紀錄'}) and count($source->{'發言紀錄'})) {
            $source->name = $source->{'發言紀錄'}[0]->meetingName;
        }
        $source->name = str_replace('立法院', '' , $source->name);

        // 公聽會：委員會登記的會議名稱常只寫到「第N屆第M會期XX委員會」（或「…委員會公聽會」），
        // 主題放在事由，名稱對使用者沒有辨識度。這種情況改用事由當名稱（去掉開頭「召開／舉行」
        // 這類動詞），名稱本身已帶主題（有「」《》）或事由不是公聽會事由（如修憲委員會的討論題綱）則不動。
        if (($source->meet_type ?? '') === '公聽會'
            and !preg_match('/[「《]/u', $source->name)
            and preg_match('/委員會(公聽會)?(\(第\d+場\))?$/u', trim($source->name))) {
            $title = trim($source->title ?? '');
            if ($title !== '' and mb_strpos($title, '公聽會') !== false) {
                $title = preg_replace('/^(召開|舉行|辦理|召集)/u', '', $title);
                $title = rtrim($title, "。 \t");
                if ($title !== '') {
                    $source->name = $title;
                }
            }
        }

        // 沒有開放資料的會議資料：用議事錄的時間、地點補（2026-12-29）
        if ($target == 'db' and !(property_exists($source, 'meet_data') and is_array($source->meet_data) and count($source->meet_data))
            and ($source->{'議事錄'} ?? false)) {
            $rows = self::meetDataFromProceeding($source->{'議事錄'}, $source->name, self::sessionYears($source->term ?? null, $source->sessionPeriod ?? null));
            if ($rows) {
                $source->meet_data = $rows;
            }
        }
        if (property_exists($source, 'meet_data') and is_array($source->meet_data) and count($source->meet_data)) {
            foreach ($source->meet_data as $meet) {
                $source->dates[] = $meet->date;
            }
            $source->dates = array_values(array_unique($source->dates));
        } elseif (is_array($source->{'發言紀錄'} ?? null) and count($source->{'發言紀錄'})) {
            foreach ($source->{'發言紀錄'} as $agenda) {
                $source->dates[] = $agenda->smeetingDate;
            }
            $source->dates = array_values(array_unique($source->dates));
        } elseif (is_array($source->{'公報發言紀錄'} ?? null) and count($source->{'公報發言紀錄'})) {
            // 都沒有的話用公報發言紀錄的開會日期（2026-12-29）
            foreach ($source->{'公報發言紀錄'} as $agenda) {
                foreach ((array)($agenda->meetingDate ?? []) as $date) {
                    $source->dates[] = $date;
                }
            }
            $source->dates = array_values(array_unique($source->dates));
            sort($source->dates);
        }
        if ($target == 'api' and is_array($source->meet_data) and count($source->meet_data)) {
            foreach ($source->meet_data as $idx => $meet_data) {
                if (strlen($meet_data->meetingNo ?? '') and strlen($meet_data->meetingNo) < 15) {   // 議事錄補的 meet_data 沒有會議編號
                    $meet_data->ppg_url = sprintf("https://ppg.ly.gov.tw/ppg/sittings/%s/details?meetingDate=%d/%02d/%02d",
                        $meet_data->meetingNo,
                        date('Y', strtotime($meet_data->date)) - 1911,
                        date('m', strtotime($meet_data->date)),
                        date('d', strtotime($meet_data->date))
                    );
                    if ($source->{'議事錄'} ?? false) {
                        $source->{'議事錄'}->ppg_url = $meet_data->ppg_url;
                    }
                }
                $source->meet_data[$idx] = $meet_data;
            }
        }
        if ($target == 'api' and $source->{'議事錄'} ?? false) {
            $source->{'議事錄'}->doc_file = sprintf("https://lydata.ronny-s3.click/meet-proceeding-doc/%s.doc", urlencode($source->meet_id));
            $source->{'議事錄'}->txt_file = sprintf("https://lydata.ronny-s3.click/meet-proceeding-txt/%s.txt", urlencode($source->meet_id));
            $source->{'議事錄'}->html_file = sprintf("https://lydata.ronny-s3.click/meet-proceeding-html/%s.html", urlencode($source->meet_id));
        }

        if ($target == 'api' and $source->{'公報發言紀錄'} ?? false) {
            foreach ($source->{'公報發言紀錄'} as &$agenda) {
                $agenda->transcript_api = sprintf("https://%s/meet/%s/transcript/%s",
                    $_SERVER['HTTP_HOST'],
                    urlencode($source->meet_id),
                    urlencode($agenda->agenda_id)
                );
                $agenda->html_files = [];
                $agenda->txt_files = [];
                foreach ($agenda->agenda_lcidc_ids ?? [] as $id ){
                    $agenda->html_files[] = sprintf("https://%s/gazette_agenda/%s/html", $_SERVER['HTTP_HOST'], urlencode($id));
                    $agenda->txt_files[] = sprintf("https://lydata.ronny-s3.click/agenda-txt/LCIDC01_%s.doc", urlencode($id));
                }
                // https://ppg.ly.gov.tw/ppg/publications/official-gazettes/106/15/01/details
                $comYear = substr($agenda->gazette_id, 0, 3);
                $comVolume = substr($agenda->gazette_id, 3, strlen($agenda->gazette_id) - 5);
                $comBookId = substr($agenda->gazette_id, -2);
                $agenda->ppg_gazette_url = sprintf("https://ppg.ly.gov.tw/ppg/publications/official-gazettes/%d/%02d/%02d/details",
                    $comYear,
                    $comVolume,
                    $comBookId
                );
            }
        }

        return $source;
    }

    public static function buildGazette($source)
    {
        $source->gazette_id = sprintf("%03d%02d%02d",
            $source->comYear,
            $source->comVolume,
            $source->comBookId
        );
        $source->agenda_api = sprintf("https://%s/gazette_agenda/%s",
            $_SERVER['HTTP_HOST'],
            $source->gazette_id
        );
        $source->ppg_pdf_url = sprintf("https://ppg.ly.gov.tw/ppg/PublicationBulletinDetail/download/communique1/final/pdf/%d/%02d/LCIDC01_%03d%02d%02d.pdf",
            $source->comYear,
            $source->comVolume,
            $source->comYear,
            $source->comVolume,
            $source->comBookId
        );
        $source->ppg_gazette_url = sprintf("https://ppg.ly.gov.tw/ppg/publications/official-gazettes/%03d/%02d/%02d/details",
            $source->comYear,
            $source->comVolume,
            $source->comBookId
        );
        return $source;
    }

    public static function buildGazetteAgenda($source)
    {
        $source->ppg_gazette_url = sprintf("https://ppg.ly.gov.tw/ppg/publications/official-gazettes/%03d/%02d/%02d/details",
            $source->comYear,
            $source->comVolume,
            $source->comBookId
        );

        $source->ppg_full_gazette_url = sprintf("https://ppg.ly.gov.tw/ppg/PublicationBulletinDetail/download/communique1/final/pdf/%d/%02d/LCIDC01_%03d%02d%02d.pdf",
            $source->comYear,
            $source->comVolume,
            $source->comYear,
            $source->comVolume,
            $source->comBookId
        );
        $source->htmlUrls = [];
        foreach ($source->docUrls as $doc_url) {
            if (!preg_match('#LCIDC01_([0-9_]+)#', $doc_url, $matches)) {
                continue;
            }
            $source->htmlUrls[] = sprintf("https://%s/gazette_agenda/%s/html", $_SERVER['HTTP_HOST'], urlencode($matches[1]));
        }
        return $source;
    }

    public static function parseTxtFile($basename, $dir)
    {
        $docfile = $dir . "/docfile/{$basename}";
        if (!file_exists($dir . "/txtfile/" . $basename) or filesize($dir . "/txtfile/{$basename}") == 0) {
            system(sprintf("antiword %s > %s", escapeshellarg($docfile), escapeshellarg($dir . "/txtfile/{$basename}")));
        }

        if (file_exists($dir . "/txtfile/" . $basename)) {
            // 檢查是否有圖片，有的話就解出來轉檔
            $cmd = sprintf("grep --quiet %s %s", escapeshellarg('\[pic\]'), escapeshellarg($dir . '/txtfile/' . $basename));
            system($cmd, $ret);
            if ($ret) {
                return;
            }
            $pics = LYLib::parseDoc($docfile, $dir);
            $pic_count = 0;
            $content = file_get_contents($dir . "/txtfile/{$basename}");
            $uploading_pics = [];
            $content = preg_replace_callback('/\[pic\]/', function($matches) use (&$pics, $basename, &$uploading_pics, &$pic_count) {
                if (!$pics) {
                    print_r($pics);
                    throw new Exception("圖片數量不正確: {$basename} (pic_count = {$pic_count})");
                }
                $pic = array_shift($pics);
                $pic_count ++;
                if ($pic[2] < 10) {
                    return '==========';
                }
                $uploading_pics[$pic[0]] = true;
                return "[pic:https://lydata.ronny-s3.click/picfile/{$basename}-{$pic[0]}]";
            }, $content);

            file_put_contents($dir . "/txtfile/{$basename}", $content);
        }
    }

    /**
     * 公報圖片的縮圖：放在平行的 agenda-pic-thumb/{原檔名去副檔名}.jpg（agenda-pic 單層目錄已經二十幾萬個檔，不放在原圖旁邊），
     * 寬 300px（比 300 窄的不放大）。分隔線、小圖示（寬或高不到 100px）不做；已經有的不重做。回傳縮圖路徑，沒做回 null
     */
    public static function picThumbPath($src)
    {
        return realpath(dirname($src)) . '-thumb/' . preg_replace('#\.[^.]*$#', '', basename($src)) . '.jpg';
    }

    /**
     * 公報圖片尺寸：每份公報文件一個 agenda-pic-thumb/{文件檔名}.size.json（例 LCIDC01_1087701_00004.doc.size.json），
     * 內容 {圖檔名: [寬, 高, 有縮圖]}，讀不到的圖記 [0, 0, false]。agenda-pic 在 ZFS 硬碟上，忙的時候讀一張圖要 0.1 秒以上，
     * 公報發言匯入（import-speech.php）每份文件幾百到幾千張圖，改讀這份；圖檔名含內容 md5，尺寸不會變。
     * $pic：agenda-pic 裡的圖檔路徑（{文件檔名}-{md5}.{副檔名}）
     */
    public static function picSizePath($pic)
    {
        return realpath(dirname($pic)) . '-thumb/' . preg_replace('#-[0-9a-f]{32}(\.[^.]*)?$#', '', basename($pic)) . '.size.json';
    }

    public static function loadPicSizes($size_path)
    {
        if (!file_exists($size_path)) {
            return [];
        }
        return json_decode(file_get_contents($size_path), true) ?: [];
    }

    public static function savePicSizes($size_path, array $sizes)
    {
        ksort($sizes);
        file_put_contents("{$size_path}.tmp", json_encode($sizes, JSON_UNESCAPED_SLASHES));
        rename("{$size_path}.tmp", $size_path);
    }

    /** 一張圖的 [寬, 高, 有縮圖]（讀圖檔，不看 size.json） */
    public static function picSizeOf($pic)
    {
        $size = @getimagesize($pic);
        $c = [$size[0] ?? 0, $size[1] ?? 0, false];
        if ($c[0] >= 100 and $c[1] >= 100) {
            $c[2] = file_exists(self::picThumbPath($pic));
        }
        return $c;
    }

    public static function makePicThumb($src)
    {
        $thumb = self::picThumbPath($src);
        if (file_exists($thumb)) {
            return $thumb;
        }
        $size = @getimagesize($src);
        if (!$size or $size[0] < 100 or $size[1] < 100) {
            return null;
        }
        $tmp = $thumb . '.tmp.jpg';
        $cmd = sprintf('convert %s -auto-orient -background white -flatten -thumbnail %s -strip -quality 75 %s 2>&1',
            escapeshellarg($src . '[0]'), escapeshellarg('300x>'), escapeshellarg($tmp));
        exec($cmd, $out, $ret);
        if ($ret or !file_exists($tmp)) {
            @unlink($tmp);
            error_log("縮圖失敗 {$src}: " . implode(' ', $out));
            return null;
        }
        rename($tmp, $thumb);
        return $thumb;
    }

    public static function parseDoc($file, $dir)
    {
        error_log("parse doc $file");
        $basename = basename($file);
        if (file_exists($dir . "/agenda-html/{$basename}.html") and filesize($dir . "/agenda-html/{$basename}.html") > 0){
            return;
        }
        $cmd = sprintf("env https_proxy= curl --output %s --request POST --url 'https://unoserver.api.openfun.dev/request' --compressed -H %s --header 'Content-Type: multipart/form-data' --form %s --form 'convert-to=html'",
            escapeshellarg('tmp.html'),
            escapeshellarg('X-Api-Key: ' . getenv('OPENFUN_API_KEY')),
            escapeshellarg('file=@' . $file)
        );

        system($cmd, $ret);
        if ($ret) {
            throw new Exception("unoserver curl 失敗 (exit $ret): {$file}");
        }
        $content = file_get_contents('tmp.html');
        // unoserver 忙的時候會回 nginx 的 504 頁、或轉出只有一個空段落的 HTML；存下來以後就不會再轉，所以當失敗
        $body_text = preg_match('#<body[^>]*>(.*)</body>#s', $content, $bm) ? trim(html_entity_decode(strip_tags($bm[1]), ENT_QUOTES, 'UTF-8')) : '';
        if (strlen($content) < 100 || strpos($content, 'Failed to convert') !== false
            || strpos($content, 'LibreOffice') === false || ($body_text === '' and strpos($content, '<img') === false)) {
            @unlink('tmp.html');
            throw new Exception("unoserver 轉換失敗: {$file}: " . substr($content, 0, 200));
        }

        ini_set("pcre.backtrack_limit", "10000000");
        $pic_sizes = [];
        $content = preg_replace_callback('#<img ([^>]*?)src="data:([^"]+)"#', function($matches) use ($file, $basename, $dir, &$pic_sizes) {
            $attr = $matches[1];
            $data_uri = $matches[2];

            if (preg_match('#^image/png;base64,(.*)$#', $data_uri, $matches)) {
                $type = 'png';
            } elseif (preg_match('#^image/jpeg;base64,(.*)$#', $data_uri, $matches)) {
                $type = 'jpg';
            } elseif (preg_match('#^image/gif;base64,(.*)$#', $data_uri, $matches)) {
                $type = 'gif';
            } elseif (preg_match('#^;base64,(.*)$#', $data_uri, $matches)) {
                $type = '';
            } elseif (preg_match('#image/([^;]*);base64,(.*)$#', $data_uri, $matches)) {
                if ($matches[1] == 'x-emf') {
                    $type = 'emf';
                } else {
                    $img = base64_decode($matches[2]);
                    file_put_contents('tmpimg', $img);
                    $type = $matches[1];
                    throw new Exception("{$file} no png data image: {$type}");
                }
            } else {
                throw new Exception("{$file} no png data image: " . substr($data_uri, 0, 100));
            }
            $img = base64_decode($matches[1]);
            $hash = md5($img);
            $target = "{$dir}/agenda-pic/{$basename}-{$hash}.{$type}";
            error_log("write $target");
            file_put_contents($target, $img);
            self::makePicThumb($target);
            $pic_sizes[basename($target)] = self::picSizeOf($target);

            $s = "<img {$attr}src=\"pic://{$basename}-{$hash}.{$type}\"";
            error_log($s);
            return $s;
        }, $content);

        if (!$content) {
            var_dump($content);
            $ret = preg_last_error_msg();
            error_log("preg_last_error: $ret");
            throw new Exception("{$file} no content");
        }

        file_put_contents($dir . "/agenda-html/{$basename}.html", $content);
        if ($pic_sizes) {
            $size_path = self::picSizePath("{$dir}/agenda-pic/" . array_key_first($pic_sizes));
            self::savePicSizes($size_path, $pic_sizes + self::loadPicSizes($size_path));
        }
    }

    public static function getAgendaHTML($url)
    {
        $basename = basename($url);
        if (!file_exists(__DIR__ . "/imports/gazette/agenda-doc/")) {
            throw new Exception("no agenda-doc directory");
        }
        $agenda_docfile = __DIR__ . "/imports/gazette/agenda-doc/{$basename}";
        // doc 由呼叫端先下載好（crawl-doc.php 下載到 docfile/，和 agenda-doc/ 是同一個資料夾）
        if (!file_exists($agenda_docfile)) {
            throw new Exception("找不到 doc，請先下載: {$agenda_docfile}");
        }
        $agenda_docxfile = __DIR__ . "/imports/gazette/agenda-docx/{$basename}";
        $agenda_htmlfile = __DIR__ . "/imports/gazette/agenda-html/{$basename}.html";
        if (!file_exists($agenda_docxfile)) {
            error_log("to docx $agenda_docfile");
            // curl -s -v --request POST --url https://unoserver.openfun.dev/request --header 'Content-Type: multipart/form-data'  --form "file=@LCIDC01_1016201_00006.doc" --form 'convert-to=txt' --output test.txt
            system(sprintf("env https_proxy= curl --request POST --url https://unoserver.api.openfun.dev/request --compressed -H %s --header 'Content-Type: multipart/form-data'  --form file=@%s --form 'convert-to=docx' --output %s", escapeshellarg('X-Api-Key: ' . getenv('OPENFUN_API_KEY')), escapeshellarg($agenda_docfile), escapeshellarg(__DIR__ . '/tmp.docx')), $ret);
            clearstatcache();
            if (filesize(__DIR__ . '/tmp.docx') < 1000) {
                $err = file_get_contents(__DIR__ . '/tmp.docx');
                unlink(__DIR__ . '/tmp.docx');
                throw new Exception("unoserver doc→docx 失敗: $agenda_docfile: $err");
            }
            copy(__DIR__ . "/tmp.docx", $agenda_docxfile);
            unlink(__DIR__ . "/tmp.docx");
            error_log("to docx done: " . ($agenda_docxfile));
        }
        if (!file_exists($agenda_htmlfile) or filesize($agenda_htmlfile) == 0 ){
            error_log("to html $agenda_docxfile");
            if (filesize($agenda_docxfile) < 100) {
                self::parseDoc($agenda_docfile, __DIR__ . '/imports/gazette/');
            } else {
                self::parseDoc($agenda_docxfile, __DIR__ . '/imports/gazette/');
            }
        }
        return $agenda_htmlfile;
    }

    // $ivod_key：IVOD 代碼（full-17941／clip-172731，舊的純數字也可以，見 IVodParser::parseKey）
    public static function getIVODTranscript($ivod_key)
    {
        if (!class_exists('IVodParser')) include_once(__DIR__ . '/imports/ivod/IVodParser.php');
        $ivod_key = IVodParser::normalizeKey($ivod_key);
        if (!$ivod_key) return null;
        $url = sprintf("https://lydata.ronny-s3.click/ivod-transcript/%s.json", $ivod_key);
        $obj = json_decode(file_get_contents($url));
        if (is_null($obj)) {
            return null;
        }

        // split transcript
        $whisperx = json_decode($obj->whisperx->result->json);
        $segments = [];
        foreach ($whisperx->segments as $segment) {
            $segments[] = [
                'start' => $segment->start,
                'end' => $segment->end,
                'text' => $segment->text,
            ];
        }
        $obj->whisperx->result->segments = $segments;
        
        return $obj;
    }

    public static function getIVODGazette($ivod, $from_cache = false)
    {
        if ($from_cache) {
            if (!class_exists('IVodParser')) include_once(__DIR__ . '/imports/ivod/IVodParser.php');
            $url = sprintf("https://lydata.ronny-s3.click/ivod-gazette/%s.json", $ivod->key ?? IVodParser::key($ivod->type, $ivod->id));
            $obj = json_decode(file_get_contents($url));
            if (is_null($obj)) {
                return null;
            }
            return $obj;
        }

        $ret = new StdClass;
        $meet_id = $ivod->meet->id ?? false;
        if (!$meet_id) {
            $ret->error = true;
            $ret->message = '無公報發言紀錄';
            error_log(json_encode($ivod->meet, JSON_UNESCAPED_UNICODE));
            return $ret;
        }
        $obj = Elastic::dbQuery("/{prefix}meet/_doc/{$meet_id}");
        $date = $ivod->date;
        $agendas= $obj->_source->{'公報發言紀錄'} ?? [];
        if (!is_array($agendas) or !count($agendas)) {
            $ret->error = true;
            $ret->message = '無公報發言紀錄';
            return $ret;
        }
        $speaker = $ivod->{'委員名稱'};
        $agendas = array_filter($agendas, function($record) use ($date, $speaker) {
            if (!property_exists($record, 'meetingDate')) {
                return false;
                echo json_encode($record, JSON_UNESCAPED_UNICODE) . "\n";
                throw new Exception('no meetingDate');
            }
            if (!in_array($date, $record->meetingDate)) {
                return false;
            }
            if (!in_array($speaker, $record->speakers)) {
                //return false;
            }
            return true;
        });
        $agendas = array_values($agendas);
        if (!is_array($agendas) or !count($agendas)) {
            $ret->error = true;
            $ret->message = '篩選後找不到對應的公報';
            return $ret;
        }
        if ($ivod->id == 153018 && $ivod->type == 'Clip') {
            // https://ivod.ly.gov.tw/Play/Clip/1M/153018 # 前面先講了一堆話才開始質詢
            $ivod->start_time = '2024-05-27 11:02:00';
        }
        $contents = [];
        $urls = [];
        foreach ($agendas as $agenda) {
            foreach ($agenda->agenda_lcidc_ids as $lcidc_id) {
                $target = __DIR__ . sprintf('/imports/gazette/agenda-tikahtml/LCIDC01_%s.doc.html', $lcidc_id);
                $url = sprintf("https://lydata.ronny-s3.click/agenda-tikahtml/LCIDC01_%s.doc.html", urlencode($lcidc_id));
                $urls[] = $url;

                if (file_exists($target)) {
                    $content = file_get_contents($target);
                } else {
                    error_log($url);
                    $curl = curl_init();
                    curl_setopt($curl, CURLOPT_URL, $url);
                    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                    $content = curl_exec($curl);
                    $info = curl_getinfo($curl);
                    if ($info['http_code'] != 200) {
                        continue;
                    }
                }
                $content = GazetteTranscriptParser::parse($content);
                while (count($content->blocks)) {
                    $block = array_shift($content->blocks);
                    $lineno = array_shift($content->block_lines);
                    if (!$block) {
                        continue;
                    }
                    $block[0] = str_replace('委員', '', $block[0]);
                    if (strpos($block[0], "段落：質詢：{$speaker}") === false) {
                        continue;
                    }
                    $time = explode('：', $block[0])[3];
                    $time = strtotime($time, strtotime($ivod->start_time));
                    error_log("checking: " . json_encode([
                        'ivod_start_time' => $ivod->start_time,
                        'block' => $block[0],
                        'speaker_time' => date('c', $time),
                        'url' => $url,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    if (abs($time - strtotime($ivod->start_time)) > 180) {
                        continue;
                    }
                    $ret->lineno = $lineno;
                    $ret->blocks = [];
                    $ret->agenda = $agenda;
                    while (count($content->blocks)) {
                        $block = array_shift($content->blocks);
                        if (strpos($block[0], "段落：") !== false) {
                            return $ret;
                        }
                        $ret->blocks[] = $block;
                        foreach ($block as $line) {
                            if (strpos($block[0], '主席') === 0 and strpos($line, '報告院會') !== false) {
                                return $ret;
                            }
                            if (strpos($block[0], '主席') === 0 and preg_match('#(發言|詢答)完畢[，。]#u', $line)) {
                                return $ret;
                            }
                        }
                    }
                }
            }
        }
        if (property_exists($ret, 'blocks')) {
            $ret->error = true;
            $ret->message = '不確定有沒有抓到正確的結束點';
            return $ret;
            echo json_encode($ret->blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $input = readline('press yes for save');
            if ($input == 'yes') {
                return $ret;
            }
        }
        $ret->error = true;
        $ret->message = '找不到對應的段落: ' . implode("\n", $urls);

        return $ret;
    }

    protected static $_meet_cache = null;

    public static function getMeetsByDate($date, $type)
    {
        // 透過 API 去抓符合日期的會議，為了提升效率一次會抓一個月並 cache 起來
        // 節省存取資料庫的時間

        $year_month = date('Y-m', strtotime($date));
        if (is_null(self::$_meet_cache)) {
            self::$_meet_cache = [];
        }
        // 取得該月資料
        if (!array_key_exists($year_month, self::$_meet_cache)) {
            self::$_meet_cache[$year_month] = [];
            $terms = [];
            $terms[] = sprintf('日期:%s,%s',
                "{$year_month}-01",
                date('Y-m-d', strtotime("{$year_month}-01 +1 month -1 day"))
            );
            $terms[] = 'output_fields=name';
            $terms[] = 'output_fields=會議代碼';
            $terms[] = 'output_fields=委員會代號';
            $terms[] = 'output_fields=議事網資料';
            $terms[] = 'output_fields=日期';
            $terms[] = 'limit=1000';

            $url = "https://v2.ly.govapi.tw/meets?" . implode('&', $terms);
            $data = self::callLYAPI($url);
            foreach ($data->meets as $meet) {
                $billNos = [];
                foreach ($meet->議事網資料 ?? [] as $record) {
                    foreach ($record->關係文書->議案 ?? [] as $bill) {
                        if ($bill->議案編號 ?? false) {
                            $billNos[] = $bill->議案編號;
                        }
                    }
                }
                $meet->議事網資料 = $billNos;
                foreach ($meet->日期 as $d) {
                    if (!array_key_exists($d, self::$_meet_cache[$year_month])) {
                        self::$_meet_cache[$year_month][$d] = [];
                    }
                    self::$_meet_cache[$year_month][$d][] = $meet;
                }
            }
        }

        // 篩選種類
        $meets = self::$_meet_cache[$year_month][$date] ?? [];
        $meets = array_filter($meets, function($meet) use ($type) {
            if ($type == '院會') {
                return (explode('-', $meet->會議代碼)[0] == '院會');
            } elseif ($type == '黨團協商') {
                return (explode('-', $meet->會議代碼)[0] == '黨團協商');
            } else {
                $committees = explode(',', $type);
                foreach ($committees as $committee) {
                    if (!in_array($committee, $meet->{'委員會代號:str'} ?? [])) {
                        return false;
                    }
                }
                return true;
            }
            return true;
        });

        // 排序最吻合的
        usort($meets, function($a, $b) use ($type) {
            if (in_array(explode('-', $a->會議代碼)[0], ['院會', '黨團協商'])) {
                return -1;
            }
            $count_a = count($a->{'委員會代號:str'});
            $count_b = count($b->{'委員會代號:str'});
            $count_ans = count(explode(',', $type));
            return ($count_a - $count_ans) - ($count_b - $count_ans);
        });
        return array_values($meets);
    }
}
