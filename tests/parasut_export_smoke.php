<?php
declare(strict_types=1);
require __DIR__ . '/../app/parasut_export.php';
require __DIR__ . '/../app/parasut_service.php';
require __DIR__ . '/../app/parasut_sync.php';
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE asp_urun (ID INTEGER, kitapadi TEXT, isbn TEXT, barkod1 TEXT, kdv INTEGER, fiyatKDVDahil INTEGER, eder REAL, ureticiID INTEGER, birimID INTEGER, urunGrupID INTEGER);
    CREATE TABLE ureticiler (ID INTEGER, uretici TEXT);
    CREATE TABLE birimler (ID INTEGER, birim TEXT);
    CREATE TABLE urungruplari (ID INTEGER, grup TEXT);
    INSERT INTO ureticiler VALUES (1, "Yayınevi A"), (2, "Yayınevi B");
    INSERT INTO birimler VALUES (1, "Adet");
    INSERT INTO urungruplari VALUES (1, "Kitap");');
$insert = $pdo->prepare('INSERT INTO asp_urun VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 1)');
foreach ([[1, '=Kitap & <özel>', '0097812345678', '', 0, 1, 120.50, 1],
          [2, 'Sıfır', '', '00002', 10, 0, 0, 1],
          [3, 'Diğer', '', '00003', 20, 0, 50, 2],
          [4, 'Boş fiyat', '', '', 0, 1, null, 1],
          [5, 'Bağlantısız', '', '', 0, 1, 25, null],
          [6, 'Eksik üretici', '', '', 0, 1, 30, 99]] as $row) $insert->execute($row);
check(count(parasut_producers($pdo)) === 4, 'Missing producer groups.');
$pdo->beginTransaction();
foreach ([1=>7, 2=>8] as $producer=>$count) {
    for ($i=0; $i<$count; $i++) $insert->execute([100*$producer+$i, 'Test', '', '', 0, 1, 10, $producer]);
}
check(array_column(parasut_producers($pdo, 10), 'ID') === [1], 'Expected 10 products to qualify and 9 to be hidden.');
$pdo->rollBack();
check(array_column(parasut_products($pdo, [1], false)->fetchAll(), 'ID') === [1, 2, 4], 'Producer selection failed.');
check(array_column(parasut_products($pdo, ['1', '2', '1'], true)->fetchAll(), 'ID') === [1, 3], 'Zero filter or multiple producer selection failed.');
check(array_column(parasut_products($pdo, [0, 99], true)->fetchAll(), 'ID') === [5, 6], 'Missing producer selection failed.');
foreach ([[], ['1 OR 1=1'], [-1], '1'] as $invalid) {
    try { parasut_products($pdo, $invalid, false); throw new RuntimeException('Invalid selection accepted.'); }
    catch (InvalidArgumentException $expected) {}
}
$state = ['config'=>['company_id'=>'12']];
$input = ['producer_ids'=>[1,2], 'exclude_zero'=>true, 'discount'=>25];
[$plan,$preview] = parasut_build_plan($pdo, $state, $input, 'TL');
check(array_column($preview['rows'], 'id') === [3,1] && $preview['rows'][0]['api_price'] === 38.0, 'Unexpected order or discount.');
$calls = [];
$mock = function (&$state, $method, $path, $query, $body=null) use (&$calls) {
    $calls[] = $method;
    return $method === 'GET' ? ['data'=>[]] : ['data'=>['id'=>'8' . count($calls)]];
};
$first = parasut_sync_step($pdo, $state, $plan, $plan['id'], 0, $mock);
$state = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
check(parasut_sync_step($pdo, $state, null, $plan['id'], 0, $mock) === $first && count($calls) === 2, 'Replay sent a product twice.');
[, $restart] = parasut_build_plan($pdo, $state, $input, 'TL');
check($restart['already'] === 1 && $restart['total'] === 1, 'Restart did not skip successful exports.');
try {
    parasut_sync_step($pdo, $state, null, $plan['id'], 1, function () { throw new RuntimeException('offline'); });
} catch (RuntimeException $error) { check($error->getMessage() === 'offline', 'Unexpected failure.'); }
check(parasut_plan_summary($state['exports']['12'])['done'] === 1, 'Failure advanced saved progress.');
parasut_sync_step($pdo, $state, null, $plan['id'], 1, $mock);
[, $done] = parasut_build_plan($pdo, $state, $input, 'TL');
check($done['total'] === 0 && $done['already'] === 2, 'Completed exports should be excluded.');
[$full,$all] = parasut_build_plan($pdo, $state, $input + ['full'=>true], 'TL');
check($all['total'] === 2 && $all['full'], 'Full export excluded previous successes.');
$update = function (&$state, $method, $path, $query, $body=null) {
    if ($method === 'GET') return ['data'=>[['id'=>'82', 'attributes'=>['code'=>'00003']]]];
    check($method === 'PUT' && $body['data']['attributes']['list_price'] === 38.0, 'Full sync must update existing products.');
    return ['data'=>['id'=>'82']];
};
parasut_sync_step($pdo, $state, $full, $full['id'], 0, $update);
check(count(parasut_plan_preview($state['exports']['12'], $state)['results']) === 1, 'Full resume lost its cursor.');
$state['config']['company_id'] = '13';
[, $other] = parasut_build_plan($pdo, $state, $input, 'TL');
check($other['total'] === 2, 'History leaked between companies.');
$file = tempnam(sys_get_temp_dir(), 'parasut-test-');
try {
    $codes = [];
    $source = parasut_excel_snapshot(parasut_products($pdo, [1, 2], true), $codes);
    check(parasut_write_workbook($source, 'TL', $file) === 2, 'Wrong exported count.');
    check($codes === [1=>'0097812345678',3=>'00003'], 'Excel history differed from workbook rows.');
    $download = parasut_save_download($state, '13', 'user1', $codes);
    $tokens = [$download['token']];
    check(parasut_pending_downloads($state, 'user1') === [$download], 'Unexpected download summary.');
    check(parasut_pending_downloads($state, 'user2') === [], 'Another user can see pending downloads.');
    try {
        parasut_mark_downloads($state, 'user2', $tokens);
        throw new RuntimeException('Another user marked this download.');
    } catch (InvalidArgumentException $expected) {}
    [$beforeMark, $unmarked] = parasut_build_plan($pdo, $state, $input, 'TL');
    check($unmarked['total'] === 2, 'Downloading alone must not mark products.');
    check(parasut_mark_downloads($state, 'user1', $tokens) === 2, 'Incorrect marked count.');
    check(parasut_pending_downloads($state, 'user1') === [], 'Marked file still pending.');
    $offline = function () { throw new RuntimeException('Already marked item made an API request.'); };
    check(parasut_sync_step($pdo, $state, $beforeMark, $beforeMark['id'], 0, $offline)['action'] === 'skipped', 'Older preview ignored Excel markers.');
    $pdo->beginTransaction();
    $insert->execute([7, 'New book', '', '00007', 0, 1, 40, 1]);
    [, $incremental] = parasut_build_plan($pdo, $state, ['producer_ids'=>[1,2]], 'TL');
    check(array_column($incremental['rows'], 'id') === [7,2], 'New and zero-price books should remain eligible.');
    $pdo->rollBack();
    [$forced, $forcePreview] = parasut_build_plan($pdo, $state, $input + ['full'=>true], 'TL');
    check($forcePreview['total'] === 2, 'Full export did not include marked Excel products.');
    $legacy = function (&$state, $method, $path, $query, $body=null) {
        if ($method === 'GET') return ['data'=>$query['filter']['code'] === '3' ? [['id'=>'99','attributes'=>['code'=>'3','barcode'=>'00003']]] : []];
        check($method === 'PUT' && $path === '/13/products/99' && $body['data']['attributes']['code'] === '00003', 'Excel card duplicated or wrong code used.');
        return ['data'=>['id'=>'99']];
    };
    check(parasut_sync_step($pdo, $state, $forced, $forced['id'], 0, $legacy)['action'] === 'updated', 'Excel card did not update.');
    check(!parasut_exported($state, '14', ['ID'=>1,'barkod1'=>'0097812345678']), 'Excel markers crossed companies.');
    $zip = new ZipArchive(); check($zip->open($file) === true, 'Invalid XLSX archive.');
    $xml = new DOMDocument(); check($xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')), 'Invalid worksheet XML.');
    $xpath = new DOMXPath($xml); $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $value = fn(string $cell): string => $xpath->evaluate('string(//s:c[@r="' . $cell . '"])');
    check($xpath->query('//s:sheetData/s:row')->length === 5, 'Template example rows remain.');
    check($value('A4') === '=Kitap & <özel>' && $xpath->query('//s:f')->length === 0, 'Text escaped incorrectly or became a formula.');
    check($value('B4') === '1' && $value('C4') === '0097812345678' && $value('C5') === '00003', 'Codes/barcode zeros changed.');
    check($value('H4') === '121' && $xpath->evaluate('string(//s:c[@r="H4"]/@t)') === '', 'Price is not rounded and numeric.');
    check($value('I4') === 'TRL' && $value('E4') === 'E' && $value('E5') === 'E', 'Currency or VAT mapping failed.');
    check($value('J4') === 'Kitap' && $value('K4') === 'Adet' && $value('O4') === '', 'Category/unit/stock mapping failed.');
    foreach ([4, 5] as $row) {
        check($value('D' . $row) === '0' && $value('K' . $row) === 'Adet', 'Export defaults were not applied universally.');
        check($value('F' . $row) === '0' && $xpath->evaluate('string(//s:c[@r="F' . $row . '"]/@t)') === '', 'Purchase price must be numeric zero.');
        foreach (['L', 'M', 'N', 'O'] as $column) check($value($column . $row) === '', 'Stock/warehouse values must not be exported.');
    }
    $template = new ZipArchive(); $template->open(__DIR__ . '/../resources/templates/parasut_hizmet_ve_urunler.xlsx');
    $source = new DOMDocument(); $source->loadXML($template->getFromName('xl/worksheets/sheet1.xml'));
    $sourcePath = new DOMXPath($source); $sourcePath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    foreach ([1, 2, 3] as $row) check($xpath->query('//s:row[@r="' . $row . '"]')->item(0)->C14N() === $sourcePath->query('//s:row[@r="' . $row . '"]')->item(0)->C14N(), 'Template headers/help changed.');
    check($zip->getFromName('xl/styles.xml') === $template->getFromName('xl/styles.xml'), 'Template styles changed.');
    $zip->close(); $template->close();
    parasut_write_workbook(parasut_products($pdo, [1, 2], true), 'TL', $file, ['vat' => 10, 'unit' => ' Paket ', 'discount'=>25]);
    $zip->open($file);
    $xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
    $xpath = new DOMXPath($xml); $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    check($xpath->evaluate('string(//s:c[@r="H4"])') === '90' && $xpath->evaluate('string(//s:c[@r="H5"])') === '38', 'Excel discount must retain VAT and round prices.');
    foreach ([4, 5] as $row) {
        check($xpath->evaluate('string(//s:c[@r="D' . $row . '"])') === '10', 'Global VAT override failed.');
        check($xpath->evaluate('string(//s:c[@r="K' . $row . '"])') === 'Paket', 'Global unit override failed.');
        check($xpath->evaluate('string(//s:c[@r="E' . $row . '"])') === 'E', 'VAT included must always be E.');
        check($xpath->evaluate('string(//s:c[@r="F' . $row . '"])') === '0', 'Purchase price must always be zero.');
    }
    $zip->close();
    foreach ([['vat' => 8], ['vat' => '10'], ['unit' => '  '], ['unit' => []]] as $invalid) {
        try { parasut_write_workbook([], 'TL', $file, $invalid); throw new RuntimeException('Invalid export options accepted.'); }
        catch (InvalidArgumentException $expected) {}
    }
    try { parasut_write_workbook([], 'TL', $file); throw new RuntimeException('Empty export accepted.'); }
    catch (InvalidArgumentException $expected) {}
} finally { unlink($file); }
echo "Paraşüt export smoke test passed.\n";
