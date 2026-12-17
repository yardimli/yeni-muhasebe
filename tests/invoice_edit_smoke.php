<?php
declare(strict_types=1);
require __DIR__.'/../app/invoice_service.php';
function db(): PDO { static $db; return $db ??= new PDO('sqlite::memory:'); }
function quoted_identifier(string $key): string { return "`$key`"; }
function column_map(string $table): array {
    return array_column(db()->query("PRAGMA table_info($table)")->fetchAll(), null, 'name');
}
function verify_edit(bool $ok): void {
    if (!$ok) throw new RuntimeException('Invoice edit assertion at '.debug_backtrace()[0]['line']);
}
db()->exec("CREATE TABLE faturabaslik(ID INTEGER PRIMARY KEY, faturaNo TEXT, MusteriID INTEGER, AliciAd TEXT,
 FaturaNotlar TEXT, Toplam REAL, netkitapSepetID INTEGER, odemeKasaID INTEGER);
 CREATE TABLE faturadetay(ID INTEGER PRIMARY KEY AUTOINCREMENT, faturaID INTEGER, musteriID INTEGER, urunAD TEXT, urunID INTEGER,
 urunEder REAL, miktar INTEGER, urunKDV INTEGER, urunIndirim INTEGER, urunKDVsizToplam REAL, urunBarKod TEXT);
 INSERT INTO faturabaslik VALUES (1,'A',7,'Historic','Test',41.25,98,35),(2,'B',8,'Other','',20,0,0);
 INSERT INTO faturadetay VALUES (10,1,7,'Book',99,20,1,0,0,20,'123'),(11,1,7,'Book2',NULL,20,1,0,0,20,''),
 (12,2,8,'Other',NULL,20,1,0,0,20,'');");
$initial = invoice_edit_snapshot(1);
$header = ['faturaNo'=>'A','FaturaNotlar'=>'Changed'];
$customer = ['MusteriID'=>7,'AliciAd'=>'Current'];
invoice_update(1,$initial,$header,$customer,invoice_calculate_lines($initial['lines']));
$edit = invoice_edit_snapshot(1);
verify_edit($edit['header']['Toplam'] === 41.25 && $edit['header']['AliciAd'] === 'Historic');
$lines = [$edit['lines'][0], ['urunAD'=>'New','miktar'=>1,'urunEder'=>10,'urunIndirim'=>0]];
$lines[0]['miktar'] = 3;
$calc = invoice_calculate_lines($lines);
foreach ([$initial + ['removed'=>[11]], $edit, $edit + ['removed'=>[12]]] as $invalid) {
    try { invoice_update(1,$invalid,$header,$customer,$calc); throw new RuntimeException('Unsafe edit accepted'); }
    catch (InvalidArgumentException $error) { verify_edit(invoice_edit_snapshot(1) === $edit); }
}
invoice_update(1,$edit + ['removed'=>[11]],$header,['MusteriID'=>8,'AliciAd'=>'New'],$calc);
$after = invoice_edit_snapshot(1);
verify_edit($after['header']['Toplam'] === 70.0 && $after['header']['netkitapSepetID'] === 98 && $after['header']['odemeKasaID'] === 35);
verify_edit(count($after['lines']) === 2 && $after['lines'][0]['ID'] === 10 && $after['lines'][1]['urunAD'] === 'New');
verify_edit(array_column($after['lines'],'musteriID') === [8,8] && invoice_edit_snapshot(2)['lines'][0]['ID'] === 12);
echo "Invoice updates, rollback, concurrency and link preservation passed.\n";
