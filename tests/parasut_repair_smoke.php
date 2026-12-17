<?php
declare(strict_types=1);
require __DIR__.'/../app/parasut_repair.php';
require __DIR__.'/../app/catalog_matching.php';
function verify_repair(bool $ok): void {
    if (!$ok) throw new RuntimeException('Repair assertion failed at '.debug_backtrace()[0]['line']);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE asp_urun (ID INTEGER PRIMARY KEY, barkod1 TEXT, isbn TEXT, kitapadi TEXT, eder REAL);
    CREATE TABLE faturabaslik (ID INTEGER PRIMARY KEY, FaturaNotlar TEXT, faturaNo TEXT, FaturaTarih TEXT);
    CREATE TABLE faturadetay (ID INTEGER PRIMARY KEY, faturaID INTEGER, urunID INTEGER, urunAD TEXT, urunBarKod TEXT, miktar INTEGER DEFAULT 1, urunEder REAL DEFAULT 125);
    INSERT INTO asp_urun VALUES
      (206212,'9786057979902','9786057979902','Karıncanın Kardeşi Var',250),
      (205199,'','978-605-296-086-8','İnsan Dünyasında',500),
      (3,'9786258776713','','Duplicate',200),(4,'','9786258776713','Duplicate',230);
    INSERT INTO faturabaslik VALUES (1,'Parasut e-Fatura 631642/1111056733','A','2026-12-15'),
      (2,'Parasut e-Arsiv 631642/123\n{}','B','2026-12-16'),(3,'manual','C','2026-12-15'),
      (4,'Parasut e-Fatura 631642/123 notes','D','2026-12-16');
    INSERT INTO faturadetay (ID,faturaID,urunID,urunAD,urunBarKod) VALUES
      (1,1,NULL,'9786057979902 Karıncanın Kardeşi var',''),
      (2,2,0,'205199 - 9786052960868 - İnsan Dünyasında',NULL),
      (3,1,NULL,'9786258776713 Duplicate',''),
      (4,1,205199,'9786057979902 Already linked',''),
      (5,3,NULL,'9786057979902 Manual',''),
      (6,1,NULL,'9786057979902 Conflict','9786052960868'),
      (7,1,NULL,'9786057979901 Bad checksum',''),
      (8,1,NULL,'9786057979902 / 9786052960868',''),
      (9,1,999,'No ISBN in title','9786057979902'),
      (10,4,NULL,'9786057979902 Manual',''),
      (11,1,NULL,'9786255514899 Unknown','')");
$read=fn()=>$db->query('SELECT * FROM faturadetay ORDER BY ID')->fetchAll();
$before=$read();
$plan=parasut_repair_plan($db);
verify_repair($read()===$before);
verify_repair(array_column($plan['changes'],'new','line')===[1=>206212,2=>205199,9=>206212]);
verify_repair($plan['skipped']===['ambiguous'=>3,'no_code'=>1,'not_found'=>1]);
verify_repair(count(parasut_repair_plan($db,2)['changes'])===1);
verify_repair(catalog_candidates($db,1,'')['candidates'][0]['ID']===206212);
verify_repair(count(catalog_candidates($db,3,'')['candidates'])===2);
$rows=array_column(catalog_unlinked($db,1,'')['rows'],null,'ID');
verify_repair($rows[2]['matches']===1 && $rows[2]['urunBarKod']==='9786052960868');
$db->exec('UPDATE faturadetay SET urunID=4 WHERE ID=2');
try { parasut_repair_apply($db,$plan['changes']); verify_repair(false); } catch (RuntimeException $e) {
    verify_repair(str_contains($e->getMessage(),'Line #2'));
}
verify_repair($read()[0]['urunID']===null);
$db->exec('UPDATE faturadetay SET urunID=0 WHERE ID=2');
parasut_repair_apply($db,$plan['changes']);
foreach ($plan['changes'] as $change) $before[$change['line']-1]['urunID']=$change['new'];
verify_repair($read()===$before && !parasut_repair_plan($db)['changes']);
echo "Paraşüt repair scope, matching, rollback, history and replay passed.\n";
