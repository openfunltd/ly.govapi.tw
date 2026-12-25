<?php

include(__DIR__ . "/../../init.inc.php");

// 議事網下載失敗時回的是轉址到首頁的小 HTML（<script>var url="https://ppg.ly.gov.tw/ppg/"…location=url），
// gzip 後約 277 bytes，原本「100 bytes 以上就算抓過」會把它當成功、之後永遠不重抓（2026-12-24 有 134 件，例：201110131560000）
function isRedirectPage($gz_path)
{
    if (!file_exists($gz_path) or filesize($gz_path) >= 2000) return false;
    $c = @gzdecode(file_get_contents($gz_path));
    return $c !== false and stripos($c, '<html') !== false and strpos($c, 'location') !== false;
}

// 議事網上 doc 檔不存在時回的是 404 JSON 或整頁空白（{"timestamp":…,"status":404,"error":"Not Found",…}），gzip 後 90～170 bytes，
// 不是暫時性錯誤，有 PDF 的話改抓 PDF（2026-12-26 有 8 件，例：1020311071004500）
function isNotFound($gz_path)
{
    if (!file_exists($gz_path) or filesize($gz_path) >= 2000) return false;
    $c = @gzdecode(file_get_contents($gz_path));
    return $c !== false and (strpos($c, '"status":404') !== false or trim($c) === '');   // 有的回整頁空白（例：1020311071004500）
}

$fp = fopen($_SERVER['argv'][1], 'r');
$seq = 0;
$total = 0;
while ($obj = json_decode(fgets($fp))) {
    $billNo = $obj->id;
    $total ++;
    if (!file_exists(__DIR__ . "/bill-html/{$billNo}.gz")) {
        continue;
    }
	$target = __DIR__ . '/bill-docgz/' . $billNo . '.doc.gz';
    if (file_exists($target) and filesize($target) >= 100 and !isRedirectPage($target) and !isNotFound($target)) {
        continue;
    }
    $content = gzdecode(file_get_contents(__DIR__ . "/bill-html/{$billNo}.gz"));
    try {
        $values = BillParser::parseBillDetail($billNo, $content);
    } catch (Exception $e) {
        continue;
    }

    $docUrls = array();
    $pdfUrls = array();

	$pdfUrl = $docUrl = false;
    if (!count($values->{'相關附件'})) {
        $values = BillParser::addBillInfo($values);
	}
    if (!$values->{'相關附件'}) {
		continue;
	}
    foreach ($values->{'相關附件'} as $record) {
        if (!property_exists($record, '名稱')) {
            var_dump($record);
            error_log("$billNo no 名稱: " . json_encode($record, JSON_UNESCAPED_UNICODE));
            continue;
        }
        $record->{'名稱'} = str_replace('(更正版)', '', $record->{'名稱'});
        if (stripos($record->{'名稱'}, 'PDF') !== false and preg_match('#\.pdf$#i', $record->{'網址'})) {
            $pdfUrls[$record->{'網址'}] = $record->{'網址'};
        }
		if ($record->{'名稱'} == '關係文書(PDF)下載') {
			$pdfUrl = $record->{'網址'};
		} else if ($record->{'名稱'} == '關係文書(DOC)下載') {
			$docUrl = $record->{'網址'};
		} elseif ($record->{'名稱'} == '關係文書DOC') {
            $docUrl = $record->{'網址'};
        } elseif (stripos($record->{'名稱'}, '關係文書(含審查報告)DOC') === 0) {
            $docUrls[] = $record->{'網址'};
		} else if (strpos($docUrl, 'http://lci.ly.gov.tw/LyLCEW/LCEWA01') === 0 and strpos($record->{'名稱'}, '檔案上傳時間') === 0) {
			if (strpos($record->{'網址'}, 'http://lci.ly.gov.tw/LyLCEW//LCEWA01') === 0) {              } else {
				$docUrls[$record->{'網址'}] = $record->{'網址'};
			}
		}
	}

	if (count($docUrls)) {
        $docUrls = array_values($docUrls);
        file_put_contents(__DIR__ . "/bill-docgz/{$billNo}.doc.gz", 'array');
		foreach ($docUrls as $idx => $docUrl) {
			$target = __DIR__ . '/bill-docgz/' . $billNo . '-' . $idx . '.doc.gz';
			if (!file_exists($target) or filesize($target) < 1000 or isRedirectPage($target)) {
				error_log("{$docUrl} to {$values->billNo}-{$idx}.doc.gz");
				$docUrl = str_replace('http://', 'https://', $docUrl);
                $docUrl = str_replace('https://lci.ly.gov.tw/LyLCEW/', 'https://ppg.ly.gov.tw/ppg/download/', $docUrl);
                system(sprintf("curl -L --user-agent %s --ipv4 --connect-timeout 10 -o %s %s",
                    escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
                    escapeshellarg("{$values->billNo}-{$idx}.doc"),
                    escapeshellarg($docUrl)));
				system("gzip " . escapeshellarg("{$values->billNo}-{$idx}.doc"));
				if (isRedirectPage("{$values->billNo}-{$idx}.doc.gz")) {
					error_log("{$values->billNo}-{$idx}: 議事網回轉址頁，下次再抓");
					unlink("{$values->billNo}-{$idx}.doc.gz");
					continue;
				}
				rename("{$values->billNo}-{$idx}.doc.gz", $target);
			}
		}
		continue;
	} else {
		if (preg_match('#http://lci.ly.gov.tw/LyLCEW/agenda1/(\d+)/pdf(/\d+/\d+/\d+(/\d+)?/LCEWA\d+_\d+_\d+)\.pdf#', $pdfUrl, $matches)) {
			if ($docUrl != 'http://lci.ly.gov.tw/LyLCEW/agenda1/' . $matches[1] . '/word' . $matches[2] . '.doc') {
				error_log($values->billNo);
				$docUrl = 'http://lci.ly.gov.tw/LyLCEW/agenda1/' . $matches[1] . '/word' . $matches[2] . '.doc';
			}
		}
    }

	$target = __DIR__ . '/bill-docgz/' . $billNo . '.doc.gz';
    if ($pdfUrls and (!$docUrl or isNotFound($target))) {
        // 只有 PDF、沒有 doc 的議案（2026-12-26 有 61 件，例：1060503070300200 審查報告）：
        // 抓 PDF 存 bill-docgz/{billNo}-{n}.pdf，parse-doc.php 再用 pdf-to-html.py 轉成跟 tika 一樣的 HTML
        foreach (array_values($pdfUrls) as $idx => $url) {
            $pdf_target = __DIR__ . "/bill-docgz/{$billNo}-{$idx}.pdf";
            if (file_exists($pdf_target) and filesize($pdf_target) > 1000) {
                continue;
            }
            error_log("{$url} to {$billNo}-{$idx}.pdf");
            $url = str_replace('http://', 'https://', $url);
            $url = str_replace('https://lci.ly.gov.tw/LyLCEW/', 'https://ppg.ly.gov.tw/ppg/download/', $url);
            $tmp = __DIR__ . "/{$billNo}-{$idx}.pdf";
            system(sprintf("curl -L --user-agent %s --ipv4 --connect-timeout 10 -o %s %s",
                escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
                escapeshellarg($tmp),
                escapeshellarg($url)));
            if (!file_exists($tmp) or file_get_contents($tmp, false, null, 0, 5) !== '%PDF-') {
                // 議事網失敗時回轉址頁，下次再抓
                error_log("{$billNo}-{$idx}: 下載的不是 PDF，下次再抓");
                @unlink($tmp);
                continue;
            }
            rename($tmp, $pdf_target);
        }
        continue;
    }
    if (!file_exists($target) or filesize($target) < 100 or isRedirectPage($target)) {
		if (!$docUrl) {
			continue;
		}
        error_log("{$docUrl} to {$values->billNo}.doc.gz");
        $docUrl = str_replace('http://', 'https://', $docUrl);
        $docUrl = str_replace('https://lci.ly.gov.tw/LyLCEW/', 'https://ppg.ly.gov.tw/ppg/download/', $docUrl);
        system(sprintf("curl -L --user-agent %s --ipv4 --connect-timeout 10 -o %s %s",
            escapeshellarg('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3'),
            escapeshellarg("{$values->billNo}.doc"),
            escapeshellarg($docUrl)));
        system("gzip " . escapeshellarg("{$values->billNo}.doc"));
        if (isRedirectPage("{$values->billNo}.doc.gz")) {
            error_log("{$values->billNo}: 議事網回轉址頁，下次再抓");
            unlink("{$values->billNo}.doc.gz");
            if (file_exists($target) and isRedirectPage($target)) unlink($target);
            continue;
        }
        copy("{$values->billNo}.doc.gz", $target);
		unlink("{$values->billNo}.doc.gz");
    }
}
