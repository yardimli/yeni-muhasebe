<?php
declare(strict_types=1);
require __DIR__.'/../app/stock_export.php';
require __DIR__.'/../app/stock_workbook.php';
function stock_test(bool $ok): void {
    if (!$ok) throw new RuntimeException('Stock export assertion at '.debug_backtrace()[0]['line']);
}
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE asp_urun (ID INTEGER PRIMARY KEY, ureticiID INTEGER, kitapadi TEXT, isbn TEXT, eder REAL, eklemeTarihi TEXT);
CREATE TABLE ureticiler (ID INTEGER PRIMARY KEY, uretici TEXT);
INSERT INTO ureticiler VALUES (1,'Alpha'),(2,'Beta'),(3,'Gamma')");
$insert=$db->prepare('INSERT INTO asp_urun VALUES (?,?,?,?,?,?)');
for ($n=1;$n<=90;$n++) $insert->execute([$n,1+$n%3,'=1+2','000123',100.5,'2026-12-15']);
$insert->execute([91,null,'No publisher','7',100,'2026-12-16']);
$insert->execute([92,1,'Older','8',100,'2020-12-16']);
$input=['columns'=>['id','isbn','title','publisher','price','created'],'publishers'=>['1','2']];
$selection=stock_selection($input);
$preview=stock_preview($db,$selection);
stock_test($preview['total']===61 && count($preview['rows'])===50 && $preview['rows'][0][0]===90);
$rows=iterator_to_array(stock_rows($db,$selection,false));
stock_test($preview['rows']===array_slice($rows,0,50) && end($rows)[0]===92);
stock_test(array_values(array_unique(array_column($rows,3)))===['Alpha','Beta']);
stock_test(stock_preview($db,stock_selection(['publishers'=>['none']]+$input))['total']===1);
foreach ([['columns'=>[]],['publishers'=>[]],['publishers'=>['1 OR 1']],['columns'=>['unknown']]] as $bad) {
    try { stock_selection($bad+$input); stock_test(false); } catch (InvalidArgumentException $e) {}
}
$file=tempnam(sys_get_temp_dir(),'test-stock-');
try {
    stock_workbook($file,$selection['fields'],$rows);
    $zip=new ZipArchive();
    stock_test($zip->open($file)===true);
    $xml=new DOMDocument();
    stock_test($xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'),LIBXML_NONET));
    $zip->close();
    stock_test($xml->getElementsByTagName('row')->length===62);
    $cells=$xml->getElementsByTagName('row')->item(1)->getElementsByTagName('c');
    stock_test($cells->item(1)->textContent==='000123' && $cells->item(1)->getAttribute('t')==='inlineStr');
    stock_test($cells->item(2)->textContent==='=1+2' && !$xml->getElementsByTagName('f')->length);
    stock_test($cells->item(4)->textContent==='100.5' && $cells->item(5)->getAttribute('s')==='6');
    echo "Stock preview, publisher filtering, workbook rows and types passed.\n";
} finally { unlink($file); }

$title=' ( Shop ) Kitap(CDY)  Adı (2. Baskı) (PREMİUS) (Maksimus ) ';
$db->prepare('UPDATE asp_urun SET kitapadi=? WHERE ID=90')->execute([$title]);
$db->exec('UPDATE asp_urun SET eder=0 WHERE ID IN (87,91)');
$options=['columns'=>['title'],'publishers'=>['none','1'],'cleanTitles'=>true];
stock_test(stock_preview($db,stock_selection($options))['total']===32);
$filtered=stock_selection(['includeZero'=>false]+$options);
$preview=stock_preview($db,$filtered);
stock_test($preview['total']===30 && $preview['rows'][0][0]==='Kitap Adı (2. Baskı)');
stock_test($preview['rows']===iterator_to_array(stock_rows($db,$filtered,false)));
stock_test(stock_preview($db,stock_selection(['includeZero'=>false,'publishers'=>['all']]+$input))['total']===90);
stock_test(stock_preview($db,$selection)['rows'][0][2]===$title);
stock_test(stock_export_title('Shop (Shopper) (CDY 2)')==='Shop (Shopper) (CDY 2)');
echo "Zero price filtering and title cleanup passed.\n";
