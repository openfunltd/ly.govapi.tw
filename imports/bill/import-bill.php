<?php

include(__DIR__ . '/../../init.inc.php');
include(__DIR__ . '/../../imports/Importer.php');

// 用法：php import-bill.php [--all] {bill-list.jsonl}
// 預設只重匯有變動的議案（判斷規則見下面 needReimport()）；BillParser 改版後要全部重匯就加 --all
$args = array_slice($_SERVER['argv'], 1);
$all = in_array('--all', $args);
$args = array_values(array_diff($args, ['--all']));
$target_jsonl = $args[0] ?? null;
if (is_null($target_jsonl) or !file_exists($target_jsonl)) {
    throw new Exception("{$target_jsonl} not found");
}

/**
 * 要不要重新產生這件議案的 bill-data。
 *
 * bill-data 寫入後會把修改時間設成來源（議案頁 HTML、關係文書解析結果）裡最新的修改時間，
 * 所以 bill-data 修改時間 < 來源修改時間 = 來源有更新。用修改時間而不是存取時間，是因為讀檔會改到存取時間
 * （check-updated-bill.php 等步驟每輪都會讀 bill-data）。
 *
 * 其他輸入來源的處理：
 * - 國會圖書館 LIS 三讀、黨團協商新會議：check-updated-bill.php 刪掉 bill-html 逼它重抓，重抓後修改時間就會比較新
 * - 咨請公布、覆議、總統公布：map-post-third-reading.php 把有變動的議案 bill-data 修改時間歸零
 * - 議案流程的會議代碼（依日期查 v2 /meets）：會議資料可能晚到，最近 60 天內有流程還沒對到會議代碼的就每輪重匯
 * - 法律名稱、法律條文對應、關聯議案的附件、委員資料：變動少，不追蹤；需要時用 --all
 */
function needReimport($bill_data_path, $mtime)
{
    if (!file_exists($bill_data_path)) {
        return true;
    }
    clearstatcache(true, $bill_data_path);
    if (filemtime($bill_data_path) < $mtime) {
        return true;
    }
    $data = json_decode(gzdecode(file_get_contents($bill_data_path)));
    $since = date('Y-m-d', strtotime('-60 days'));
    foreach ($data->議案流程 ?? [] as $flow) {
        // 院會/委員會 是「院會」或委員會全名；議事處（咨請公布）、總統府（總統公布）本來就沒有會議代碼
        $place = $flow->{'院會/委員會'} ?? '';
        if (!($flow->會議代碼 ?? false) and $place and !in_array($place, ['議事處', '總統府'])
            and ($flow->日期[0] ?? '') >= $since) {
            return true;
        }
    }
    return false;
}

/**
 * 議案的 [billType, proposalType]：清單有就用清單的；沒有就查 bill-list.jsonl.00.*（最新一份，第一次用到才讀）；
 * 再沒有就從原本 bill-data 的議案類別、提案來源反查代碼
 */
function billTypeOf($billNo, $obj, $bill_data_path)
{
    static $full = null;
    if (isset($obj->billType) and isset($obj->proposalType)) {
        return [$obj->billType, $obj->proposalType];
    }
    if (is_null($full)) {
        $full = [];
        $files = glob(__DIR__ . '/../../cache/bill-list.jsonl.00.*[0-9]');
        sort($files);
        foreach ($files ? [end($files)] : [] as $f) {
            $fp = fopen($f, 'r');
            while ($line = fgets($fp)) {
                $o = json_decode($line);
                if (isset($o->id) and isset($o->billType)) {
                    $full[$o->id] = [$o->billType, $o->proposalType ?? null];
                }
            }
            fclose($fp);
        }
    }
    if (isset($full[$billNo])) {
        return $full[$billNo];
    }
    if (file_exists($bill_data_path)) {
        $old = json_decode(gzdecode(file_get_contents($bill_data_path)));
        return [
            array_search($old->{'議案類別'} ?? null, BillParser::getBillTypes()) ?: null,
            array_search($old->{'提案來源'} ?? null, BillParser::getBillSources()) ?: null,
        ];
    }
    return [null, null];
}

foreach ([
    //'crawl-lis-progress.php',
    //'check-lis-progress.php',
    //'check-updated-bill.php',
    //'crawl-entry.php',
    //'crawl-doc.php',
    //'parse-doc.php',
] as $script) {
    $cmd = sprintf("php %s %s",
        escapeshellarg(__DIR__ . '/../../imports/bill/' . $script),
        escapeshellarg($target_jsonl)
    );
    system($cmd);
}

$data_dir = __DIR__ . '/../../imports/bill';
$types = BillParser::getBillTypes();
$sources = BillParser::getBillSources();
$list = BillParser::getListFromFileAndDir($target_jsonl, "{$data_dir}/bill-html");

foreach ($list as $idx => $v) {
    list($filename, $time, $obj) = $v;
    list($billNo) = explode('.', $filename);

    $bill_html_path = "{$data_dir}/bill-html/{$billNo}.gz";
    $bill_data_path = "{$data_dir}/bill-data/{$billNo}.json.gz";
    $bill_doc_path = "{$data_dir}/bill-docgz/{$billNo}.doc.gz";
    $mtime = $html_mtime = filemtime($bill_html_path);
    $parsed_doc_file = [];
    if (file_exists($bill_doc_path) and filesize($bill_doc_path) == 5 and file_get_contents($bill_doc_path) == 'array') {
        $parsed_doc_file = glob("{$data_dir}/bill-doc-parsed/tikahtml/{$billNo}-*.doc.gz");
        // 如果想要重新 parse 審查報告，可以把下面這行註解取消
        //$mtime = time();
    } else if (file_exists("{$data_dir}/bill-doc-parsed/tikahtml/{$billNo}.doc.gz")) {
        $parsed_doc_file[] = "{$data_dir}/bill-doc-parsed/tikahtml/{$billNo}.doc.gz";
    } else if (file_exists("{$data_dir}/bill-doc-parsed/html/{$billNo}.doc.gz")) {
        $parsed_doc_file[] = "{$data_dir}/bill-doc-parsed/html/{$billNo}.doc.gz";
    }

    if ($parsed_doc_file) {
        foreach ($parsed_doc_file as $f) {
            $mtime = max($mtime, filemtime($f));
        }
    }
    if (!$all and !needReimport($bill_data_path, $mtime)) {
        continue;
    }

    error_log($idx . ' ' . $billNo);
    $content = gzdecode(file_get_contents($bill_html_path));
    try {
        $values = BillParser::parseBillDetail($billNo, $content);
    } catch (Exception $e) {
        error_log("{$billNo} error: " . $e->getMessage());
        continue;
    }
    // 議案類別、提案來源只在議事網清單（bill-list.jsonl）的 billType、proposalType 裡，議案頁 HTML 沒有。
    // 清單只有 id（自己組的重匯清單，例 {"id":"..."}）時從 bill-list.jsonl.00.*（全部屆期的清單）查，
    // 查不到就沿用原本 bill-data 的值，不要寫成空值。2026-12-26 用只有 id 的清單全量重匯，
    // 舊編號（16 碼，第 5～10 屆）107,230 件的議案類別、提案來源變成空值，法律案的 laws 也跟著沒算
    [$bill_type, $proposal_type] = billTypeOf($billNo, $obj, $bill_data_path);
    $values->{'議案類別'} = $types[$bill_type] ?? null;
    $values->{'提案來源'} = $sources[$proposal_type] ?? null;
    if ($billNo == '1020304070200400') {
        $values->{'提案人'} = ['親民黨立法院黨團', '李桐豪'];
    }
    $values = BillParser::addBillInfo($values);
    $values->mtime = date('c', $html_mtime);
    if (!count($parsed_doc_file)) {
        $content = null;
    } elseif (count($parsed_doc_file) > 1) {
        $content = '';
        foreach ($parsed_doc_file as $f) {
            $content .= gzdecode(file_get_contents($f));
        }
    } elseif (strpos($parsed_doc_file[0], 'tikahtml')) {
        $content = gzdecode(file_get_contents($parsed_doc_file[0]));
    } else if (strpos($parsed_doc_file[0], '/html/')) {
        $obj = json_decode(gzdecode(file_get_contents($parsed_doc_file[0])));
        $content = (base64_decode($obj->content));
    } else {
    }

    while (!is_null($content) and strlen($content) > 10) {
        if (in_array($billNo, [
            '1060519070202300', // 看起來對錯文件
            '1021223070201700', // 看起來對錯文件
            '1030102070200300', // 看起來對錯文件
            '1020415070202900', // 看起來對錯文件
        ])) {
            break;
        }
        if (property_exists($values, '屆期') and $values->{'屆期'}) {
            $obj->term = $values->{'屆期'};
        }
        $docdata = BillParser::parseBillDoc($billNo, $content, $obj);
        if (property_exists($docdata, '字號') and $docdata->{'字號'}) {
            $values->{'字號'} = $docdata->{'字號'};
            // 移掉全形空白
            $values->{'字號'} = str_replace('　', '', $values->{'字號'});
            if ($billNo == '1070810071002400') {
                $values->{'字號'} = '院總第887號政府提案第16100號';
            }
            if (preg_match('#^院總第(\d+)號(.*)提案第(\d+)號(之(\d*))?$#u', $values->{'字號'}, $matches)) {
            } else if (preg_match('#^院總第(\d+)號(.*)提案第(\d+)號((\d+))$#u', $values->{'字號'}, $matches)) {
            } else {
                break;
                throw new Exception('字號格式不正確: ' . $values->{'字號'});
            }
            if ($matches[2] == '委員') {
                $type = '委';
            } elseif ($matches[2] == '政府') {
                $type = '政';
            } else {
                // 上游字號本身錯（例：1080415070300100「院總第850號政府委員提案第16643230982272220966號之1」）：
                // 跟上面格式不符一樣，跳過關係文書、照常匯入，不要讓整批停住
                error_log("{$billNo} 字號格式不正確，跳過關係文書: " . $values->{'字號'});
                break;
            }
            $values->{'提案編號'} = sprintf("%d%s%d",
                intval($matches[1]),
                $type,
                intval($matches[3])
            );
            if (count($matches) > 4 and $matches[4] and intval($matches[5])) {
                $values->{'提案編號'} .= '之' . intval($matches[5]);
            }
        }

        foreach (['案由', '說明', '提案人', '連署人', '對照表'] as $k) {
            if (property_exists($docdata, $k) and $docdata->{$k} and (!property_exists($values, $k) or !$values->{$k})) {
                $values->{$k} = $docdata->{$k};
            }
        }
        $values = BillParser::fillTableLawFromBillName($values);
        $values = BillParser::linkProposalBills($values);
        $values = BillParser::linkToLawContent($values);
        break;
    }

    if (file_exists($bill_data_path)) {
        $origin_values = json_decode(gzdecode(file_get_contents($bill_data_path)));
        $changes = [];
        if ($origin_values->{'議案狀態'} != $values->{'議案狀態'}) {
            $changes[] = '議案狀態';
        }
        if (json_encode($origin_values->{'議案流程'}) != json_encode($values->{'議案流程'})) {
            $changes[] = '議案流程';
        }
        if ($changes) {
            Importer::addImportLog([
                'event' => 'bill-change',
                'group' => 'bill',
                'message' => sprintf("議案 %s 有變動: %s", $billNo, implode(',', $changes)),
                'data' => json_encode([
                    'billNo' => $billNo,
                    'changes' => $changes,
                ], JSON_UNESCAPED_UNICODE),
            ], $commit = false);
        }
    } else {
        Importer::addImportLog([
            'event' => 'bill-new',
            'group' => 'bill',
            'message' => sprintf("新增議案 %s", $billNo),
            'data' => json_encode([
                'billNo' => $billNo,
            ], JSON_UNESCAPED_UNICODE),
        ], $commit = false);
    }

    file_put_contents($bill_data_path, gzencode(json_encode($values, JSON_UNESCAPED_UNICODE)));
    touch($bill_data_path, $mtime);
    Elastic::dbBulkInsert('bill', $billNo, $values);
}

Importer::addImportLog(null, $commit = true);
Elastic::dbBulkCommit();
