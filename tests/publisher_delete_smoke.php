<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../app/bootstrap.php';
require APP_ROOT.'/app/delete_service.php';
function publisher_check(bool $ok): void {
    if (!$ok) throw new RuntimeException('Failed at line '.debug_backtrace()[0]['line']);
}
$db=db();
// All writes target session-local tables, including both optional tables.
foreach ([
    'ureticiler'=>'ID INT PRIMARY KEY,uretici VARCHAR(30)',
    'asp_urun'=>'ID INT PRIMARY KEY,ureticiID INT,kitapadi VARCHAR(50),isbn VARCHAR(15),barkod1 VARCHAR(15)',
    'faturadetay'=>'faturaID INT,urunID INT,urunAD VARCHAR(50),urunBarKod VARCHAR(15),miktar INT',
    'kasa'=>'UrunID INT NOT NULL,urunAdi VARCHAR(50),Miktar INT',
    'depodetay'=>'urunID DOUBLE,urunAD VARCHAR(50),urunBarKod VARCHAR(15)',
    'shop_book_covers'=>'product_id INT PRIMARY KEY',
] as $table=>$fields) $db->exec("CREATE TEMPORARY TABLE $table ($fields) ENGINE=InnoDB");
$db->exec("INSERT INTO ureticiler VALUES (1,'Alpha'),(2,'Beta'),(3,'Empty')");
$db->exec("INSERT INTO asp_urun VALUES (11,1,'Book','123',''),(12,1,'New','456','789'),(13,2,'Other','999','')");
$db->exec("INSERT INTO faturadetay VALUES (5,11,NULL,NULL,3),(5,12,'Old','111',5),(6,13,'Other','999',1)");
$db->exec("INSERT INTO kasa VALUES (11,NULL,250)");
$db->exec("INSERT INTO depodetay VALUES (12,'','')");
$db->exec("INSERT INTO shop_book_covers VALUES (11),(13)");
$remove=fn($token=null)=>publisher_delete_transaction($db,1,$token,true,true);
$plan=$remove();
publisher_check($plan['products']===2 && $plan['invoices']===1 && $plan['lines']===2 && $plan['cash']===1);
$db->exec("INSERT INTO faturadetay VALUES (7,11,'Another','123',1)");
try { $remove($plan['token']); throw new LogicException('Accepted stale confirmation'); }
catch (RuntimeException $e) { publisher_check(str_contains($e->getMessage(),'değişti')); }
$scalar=fn($sql)=>$db->query($sql)->fetchColumn();
publisher_check($scalar('SELECT COUNT(*) FROM asp_urun')==3);
// Force a failure after the invoice update and verify it rolls back.
$db->exec('ALTER TABLE kasa ADD CONSTRAINT keep_link CHECK (UrunID > 0)');
try { $remove($remove()['token']); throw new LogicException('Expected constraint failure'); }
catch (PDOException $e) { publisher_check(str_contains($e->getMessage(),'keep_link')); }
publisher_check($scalar('SELECT COUNT(*) FROM faturadetay WHERE urunID IS NULL')==0);
$db->exec('ALTER TABLE kasa DROP CONSTRAINT keep_link');
$result=$remove($remove()['token']);
publisher_check($result['deleted'] && $result['invoices']===2 && $result['lines']===3);
publisher_check($scalar('SELECT COUNT(*) FROM faturadetay WHERE urunID IS NULL')==3);
publisher_check($scalar("SELECT miktar FROM faturadetay WHERE urunAD='Old' AND urunBarKod='111'")==5);
publisher_check($scalar("SELECT miktar FROM faturadetay WHERE urunAD='Book' AND urunBarKod='123'")==3);
publisher_check($scalar('SELECT urunID FROM faturadetay WHERE faturaID=6')==13);
publisher_check($scalar("SELECT Miktar FROM kasa WHERE UrunID=0 AND urunAdi='Book'")==250);
publisher_check($scalar("SELECT urunBarKod FROM depodetay WHERE urunID IS NULL AND urunAD='New'")==='789');
publisher_check($scalar('SELECT GROUP_CONCAT(product_id) FROM shop_book_covers')==='13');
publisher_check($scalar('SELECT GROUP_CONCAT(ID) FROM asp_urun')==='13');
$empty=publisher_delete_transaction($db,3,null,true,true);
publisher_delete_transaction($db,3,$empty['token'],true,true);
publisher_check($scalar('SELECT GROUP_CONCAT(ID) FROM ureticiler')==='2');
echo "Publisher deletion, stale confirmation and preserved history passed.\n";
