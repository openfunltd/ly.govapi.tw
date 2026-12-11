<?php

// 從歐噴資料庫「總統令」（tw.gov.president~entity~order）抓種類=法律、預算的令，
// 存到 cache/president-orders.json，給 PostThirdReading 把「總統公布」接到法律版本的歷程和議案的議案流程。
// 一次全抓（約七千筆、十幾個請求），失敗就保留舊的快取。

include(__DIR__ . '/../../init.inc.php');

$cache_file = __DIR__ . '/../../cache/president-orders.json';
$base = 'https://data.openfun.tw/api/v1/datasets/tw.gov.president~entity~order/records';

$records = [];
foreach (['法律', '預算'] as $type) {
    $count = 0;
    $page = 1;
    while (true) {
        $url = $base . '?' . http_build_query([
            '種類' => $type,
            'per_page' => 500,
            'page' => $page,
            'sort' => '令id<', // 用唯一的欄位排序，分頁才不會因為同一天多筆而漏掉或重複
        ]);
        $ret = LYLib::callLYAPI($url);
        if (!$ret or !isset($ret->records)) {
            throw new Exception("總統令回傳格式不對: {$type} page {$page}");
        }
        foreach ($ret->records as $record) {
            if (!isset($records[$record->令id])) {
                $count++;
            }
            $records[$record->令id] = $record;
        }
        if (count($ret->records) < 500) {
            break;
        }
        $page++;
        sleep(1);
    }
    if ($count < $ret->total) {
        throw new Exception(sprintf('總統令（%s）只抓到 %d / %d 筆', $type, $count, $ret->total));
    }
    error_log(sprintf('總統令（%s）：%d 筆', $type, $count));
}

file_put_contents($cache_file . '.tmp', json_encode(array_values($records), JSON_UNESCAPED_UNICODE));
rename($cache_file . '.tmp', $cache_file);
