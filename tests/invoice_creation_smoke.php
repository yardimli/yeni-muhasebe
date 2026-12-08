<?php
declare(strict_types=1);
require __DIR__ . '/../app/invoice_service.php';

$lines = [
    ['urunAD'=>'Book', 'urunID'=>12, 'miktar'=>7, 'urunEder'=>330],
    ['urunAD'=>'Unlinked title', 'urunID'=>null, 'miktar'=>2, 'urunEder'=>100, 'urunIndirim'=>10, 'urunKDV'=>20],
];
$result = invoice_calculate_lines($lines);
foreach (['OnToplam'=>2510, 'Indirim'=>1175, 'KDV'=>36, 'Toplam'=>1371, 'UrunSayisi'=>9] as $key=>$expected) {
    if (abs($result['totals'][$key] - $expected) > 0.001) throw new RuntimeException('Incorrect ' . $key);
}
if ($result['lines'][0]['urunKDVsizToplam'] !== 165.0) throw new RuntimeException('Legacy net unit price changed.');
if ($result['lines'][1]['urunID'] !== null) throw new RuntimeException('Unlinked line gained a product.');
foreach ([[], [['urunAD'=>'']], [['urunAD'=>'Book','miktar'=>0]], [['urunAD'=>'Book','miktar'=>1.5]], [['urunAD'=>'Book','urunEder'=>-1]], [['urunAD'=>'Book','urunIndirim'=>101]], [['urunAD'=>'Book','urunKDV'=>1.5]]] as $invalid) {
    try { invoice_calculate_lines($invalid); }
    catch (InvalidArgumentException $error) { continue; }
    throw new RuntimeException('Invalid invoice accepted.');
}
$rounded = invoice_calculate_lines([['urunAD'=>'Rounding', 'miktar'=>3, 'urunEder'=>19.99, 'urunIndirim'=>50, 'urunKDV'=>20]]);
if (abs($rounded['totals']['Toplam'] - 35.98) > 0.001) throw new RuntimeException('Incorrect cent rounding.');
echo "Invoice calculations and validation passed.\n";
