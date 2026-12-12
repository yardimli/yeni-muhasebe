<?php
declare(strict_types=1);
require __DIR__ . '/../app/parasut_export.php';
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
check(array_column(parasut_products($pdo, [1], false)->fetchAll(), 'ID') === [1, 2, 4], 'Producer selection failed.');
check(array_column(parasut_products($pdo, ['1', '2', '1'], true)->fetchAll(), 'ID') === [1, 3], 'Zero filter or multiple producer selection failed.');
check(array_column(parasut_products($pdo, [0, 99], true)->fetchAll(), 'ID') === [5, 6], 'Missing producer selection failed.');
foreach ([[], ['1 OR 1=1'], [-1], '1'] as $invalid) {
    try { parasut_products($pdo, $invalid, false); throw new RuntimeException('Invalid selection accepted.'); }
    catch (InvalidArgumentException $expected) {}
}
$file = tempnam(sys_get_temp_dir(), 'parasut-test-');
try {
    check(parasut_write_workbook(parasut_products($pdo, [1, 2], true), 'TL', $file) === 2, 'Wrong exported count.');
    $zip = new ZipArchive(); check($zip->open($file) === true, 'Invalid XLSX archive.');
    $xml = new DOMDocument(); check($xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml')), 'Invalid worksheet XML.');
    $xpath = new DOMXPath($xml); $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $value = fn(string $cell): string => $xpath->evaluate('string(//s:c[@r="' . $cell . '"])');
    check($xpath->query('//s:sheetData/s:row')->length === 5, 'Template example rows remain.');
    check($value('A4') === '=Kitap & <özel>' && $xpath->query('//s:f')->length === 0, 'Text escaped incorrectly or became a formula.');
    check($value('B4') === '1' && $value('C4') === '0097812345678' && $value('C5') === '00003', 'Codes/barcode zeros changed.');
    check($value('H4') === '120.5' && $xpath->evaluate('string(//s:c[@r="H4"]/@t)') === '', 'Price is not numeric.');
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
    parasut_write_workbook(parasut_products($pdo, [1, 2], true), 'TL', $file, ['vat' => 10, 'unit' => ' Paket ']);
    $zip->open($file);
    $xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
    $xpath = new DOMXPath($xml); $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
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
