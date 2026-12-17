<?php
declare(strict_types=1);
require __DIR__.'/../app/product_metrics.php';
function check(bool $ok): void { if (!$ok) throw new RuntimeException('Payment test failed at line '.debug_backtrace()[0]['line']); }
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE asp_urun(ID INTEGER, kitapadi TEXT, CinYazarID INTEGER);
    CREATE TABLE adresdefteri(ID INTEGER, FirmaAd TEXT, Ad TEXT, Soyad TEXT);
    CREATE TABLE kasa(ID INTEGER PRIMARY KEY, Islem INTEGER, MusteriID INTEGER, UrunID INTEGER, urunAdi TEXT,
        urunAdet INTEGER, Miktar REAL, islemTarihi TEXT, Aciklama TEXT, FaturaID INTEGER, KategoriID INTEGER);
    INSERT INTO adresdefteri VALUES (1,'Current','',''),(2,'','Previous','Author');
    INSERT INTO asp_urun VALUES (5,'Book',1),(6,'Unassigned',0);
    INSERT INTO kasa (ID, Islem, MusteriID, UrunID, urunAdet, Miktar, islemTarihi) VALUES
        (1,2,2,5,7,50.55,'2023-01-01'),(2,1,1,5,4,21,'2024-01-01'),(3,2,1,5,0,17,'2024-01-01')");
$input = ['book_id'=>5, 'author_id'=>1, 'amount'=>'10.50', 'quantity'=>'6', 'date'=>'2026-12-16','note'=>'Test'];
foreach (['amount'=>'0','quantity'=>'1.5','date'=>'2026-02-30','author_id'=>2,'book_id'=>6] as $key=>$value) {
    try { author_payment_record($db, [$key=>$value]+$input); throw new RuntimeException("Invalid $key accepted"); }
    catch (InvalidArgumentException $e) {}
}
$record = author_payment_record($db,$input);
$db->prepare('INSERT INTO kasa ('.implode(',',array_keys($record)).') VALUES ('.implode(',',array_fill(0,count($record),'?')).')')->execute(array_values($record));
$book = author_payment_history($db,'product_sales',5);
check($book['quantity'] === 13 && $book['amount'] === 61.05 && count($book['rows']) === 2);
check($book['rows'][1]['review'] && $book['rows'][1]['recipient'] === 'Previous Author');
check(!$book['rows'][0]['review'] && $book['rows'][0]['date'] === $input['date']);
check(author_payment_history($db,'author_sales',1)['quantity'] === 6);
check(author_payment_history($db,'author_sales',2)['quantity'] === 7);
check(author_payment_history($db,'product_sales',6)['book'] === null);
echo "Book and recipient payment history and payment validation passed.\n";
