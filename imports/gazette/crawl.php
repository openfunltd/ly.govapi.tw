<?php

include(__DIR__ . '/../../init.inc.php');

$handle_gazette = function($hits) {
    $gazette = null;
    foreach ($hits as $hit) {
        $source = $hit->_source;
        $source = LYLib::buildGazetteAgenda($source);
        $source->isParentAgenda = false;
        $source->parentAgenda = null;

        if (!is_null($gazette) and $gazette->gazette_id != $source->gazette_id) {
            yield $gazette;
            $gazette = null;
        }
        if (is_null($gazette)) {
            $gazette = new StdClass;
            $gazette->gazette_id = $source->gazette_id;
            $gazette->agendas = [];
        }
        $gazette->ppg_full_gazette_url = $source->ppg_full_gazette_url;
        // 如果 pageStart 和 pageEnd 有被包含在之前的 agendas 內的話，就把之前的 agenda 標示為 parentAgenda
        // 並且把現在這個 agenda 的 parentAgenda 設定為之前的 agenda
        foreach ($gazette->agendas as &$agenda) {
            if ($agenda->pageStart <= $source->pageStart and $agenda->pageEnd >= $source->pageEnd) {
                $source->parentAgenda = $agenda->subject;
                $agenda->isParentAgenda = true;
                break;
            }
        }
        $gazette->agendas[] = $source;
    }
    yield $gazette;
};

$cmd = [
    'size' => 10000,
    'query' => [
        'bool' => [
            'must' => [
                [
                    'range' => [
                        'comYear' => [
                            'lte' => 120,
                        ],
                    ],
                ],
            ],
        ],
    ],
    'sort' => [
        'comYear' => 'desc',
        'comVolume' => 'desc',
        'comBookId' => 'asc',
        'agendaNo' => 'asc',
    ],
];
file_put_contents(__DIR__ . '/error.log', '');
$obj = Elastic::dbQuery("/{prefix}gazette_agenda/_search", 'GET', json_encode($cmd));
foreach ($handle_gazette($obj->hits->hits) as $gazette) {
    error_log($gazette->gazette_id);
    $gazette_pdffile = __DIR__ . "/gazette-pdf/{$gazette->gazette_id}.pdf";
    $new_pdf = false;
    if (!file_exists($gazette_pdffile) or filesize($gazette_pdffile) < 1000) {
        $new_pdf = true;
        system(sprintf("curl --user-agent %s -4 -o %s %s",
            escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
            escapeshellarg(__DIR__ . "/tmp.pdf"),
            escapeshellarg($gazette->ppg_full_gazette_url)), $ret);
        if ($ret) {
            print_r($gazette);
            throw new Exception('curl failed');
        }
        // 公報網忙碌時會回 HTTP 429，內容是純文字「Too Many Requests」（2026-12-29 15:08 1159502 存成 17 bytes 的 .pdf，
        // pdftotext 失敗丟例外，整輪 gazette 排程停在這裡，後面的 crawl-doc 沒跑，1159501 的 doc 都沒轉 html）。
        // 不是 PDF 就不存檔、跳過這一冊，下一輪再下載
        if (file_get_contents(__DIR__ . "/tmp.pdf", false, null, 0, 5) !== '%PDF-') {
            error_log("公報 PDF 下載內容不是 PDF，跳過，下一輪再試: {$gazette->gazette_id} " . $gazette->ppg_full_gazette_url
                . ' 內容開頭: ' . mb_substr(preg_replace('#\s+#u', ' ', (string)file_get_contents(__DIR__ . "/tmp.pdf", false, null, 0, 200)), 0, 100));
            unlink(__DIR__ . "/tmp.pdf");
            continue;
        }
        copy(__DIR__ . "/tmp.pdf", $gazette_pdffile);
        unlink(__DIR__ . "/tmp.pdf");
    }

    $gazette_txtfile = __DIR__ . "/gazette-txt/{$gazette->gazette_id}.txt";
    if (filesize($gazette_txtfile) < 1000 and strpos(file_get_contents($gazette_txtfile), '503 Service Unavailable')) {
        unlink($gazette_txtfile);
    }
    if (!file_exists($gazette_txtfile)) {
        system(sprintf("pdftotext -layout %s %s", escapeshellarg($gazette_pdffile), escapeshellarg(__DIR__ . "/tmp.txt")), $ret);
        if ($ret) {
            print_r($gazette);
            echo $gazette_pdffile . "\n";
            throw new Exception('pdftotext failed: ' . $gazette_pdffile);
        }
        copy(__DIR__ . "/tmp.txt", $gazette_txtfile);
        unlink(__DIR__ . "/tmp.txt");
    }
    // 公報閱讀器：新下載的公報轉成一頁一個靜態 HTML（gazette-reader/，舊公報另外手動補轉）
    if ($new_pdf) {
        system(sprintf('php %s %s', escapeshellarg(__DIR__ . '/build-gazette-reader.php'), escapeshellarg($gazette->gazette_id)), $ret);
        if ($ret) {
            error_log("公報閱讀器轉檔失敗: {$gazette->gazette_id}");
        }
    }
    /*try {
        $gazette_pages = GazetteParser::splitPages(file_get_contents($gazette_txtfile), $gazette->gazette_id);
    } catch (Exception $e) {
        echo "gazette_txtfile = " . $gazette_txtfile . "\n";
        echo "gazette_pdffile = " . $gazette_pdffile . "\n";
        echo "pdfurl = " . $gazette->ppg_full_gazette_url . "\n";
        echo "gaette_id = " . $gazette->gazette_id . "\n";
        throw $e;
    }*/

    foreach ($gazette->agendas as $agenda) {
        if ($agenda->isParentAgenda) {
            continue;
        }
        if (strpos($agenda->parentAgenda, '質詢事項') !== false) {
            continue;
        }
        try {
            GazetteParser::getAgendaDocHTMLs($agenda);
        } catch (Exception $e) {
            echo $e->getMessage() . "\n";
            file_put_contents(__DIR__ . '/error.log', $agenda->agenda_id . ':' . $e->getMessage() . "\n", FILE_APPEND);
            //readline('continue');
        }
    }
}

