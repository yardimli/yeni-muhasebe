<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/cari_statement.php';

function column_map(string $table): array
{
    return array_flip(db()->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN));
}

// Connection-local fixtures shadow the operational tables only in this CLI session.
$fixtures = [
    'adresdefteri'=>"SELECT 71 ID, 'Test' FirmaAd, '' Ad, '' Soyad",
    'faturabaslik'=>"SELECT 1 ID, 71 MusteriID, '2026-01-01' FaturaTarih, 'S' faturaNo,
            1 FaturaTuru, 101.25 Toplam, 0 odemeYapildi, 0 odemeKasaID, 0 odemeBankaID
        UNION ALL SELECT 2,71,'2026-01-02','R',2,10,0,0,0
        UNION ALL SELECT 3,71,'2026-01-03','P',3,20,0,0,0
        UNION ALL SELECT 4,71,'2026-01-04','PR',4,5,0,0,0
        UNION ALL SELECT 5,71,'2026-01-05','Paid',1,70,1,0,0
        UNION ALL SELECT 6,71,'2026-01-06','Linked',1,40,1,0,0
        UNION ALL SELECT 7,71,'2026-01-07','Offer',5,400,0,0,0
        UNION ALL SELECT 8,72,'2025-01-01','Old',1,500,0,0,0",
    'kasa'=>"SELECT 20 ID,71 MusteriID,'2026-01-06' islemTarihi,1 Islem,'Cash' Aciklama,40 Miktar,6 FaturaID",
    'banka_kasa'=>"SELECT 30 ID,71 musteriID,'2026-01-07' tarih,0 yatirildi,1 cekildi,
        'Bank' aciklama,9 para,0 faturaID,0 cekID",
    'cek_senet_kasa'=>"SELECT 40 ID,71 firmaID,'2026-01-08' bas_tarih,1 alindi,0 verildi,
        'Cheque' cekNo,15 miktar,0 iade,72 ciro_firmaID,'2026-01-09' ciro_date",
    'cari_duzeltme_kayitlari'=>"SELECT 50 ID,71 musteriID,'2026-01-10' islemTarihi,0 CariSifirla,
        'Adjustment' Aciklama,-0.50 Miktar UNION ALL SELECT 51,72,'2026-01-01',1,'Reset',0",
];
foreach ($fixtures as $table=>$select) db()->exec("CREATE TEMPORARY TABLE `$table` AS $select");
$balances = db()->query('SELECT account_id,SUM(amount) FROM (' . cari_movements_sql() . ') m GROUP BY account_id')->fetchAll(PDO::FETCH_KEY_PAIR);
if ((float)$balances[71] !== 69.75 || (float)$balances[72] !== 15.0) throw new RuntimeException('Incorrect account balances.');
$result = cari_statement(71,1,50,'Tarih','DESC','');
if ($result['total'] !== 11 || (float)$result['summary']['debit'] !== 225.25 ||
    (float)$result['summary']['credit'] !== 155.50 || (float)$result['rows'][0]['Bakiye'] !== 69.75) {
    throw new RuntimeException('Invoice, payment or adjustment counted incorrectly.');
}
$filtered = cari_statement(71,1,50,'Tarih','ASC','Bank');
if ($filtered['total'] !== 1 || (float)$filtered['rows'][0]['Bakiye'] !== 85.25 ||
    $filtered['summary'] !== $result['summary']) throw new RuntimeException('Search changed statement balances.');
echo "Cari statement, account balances, payment matching and search passed.\n";
