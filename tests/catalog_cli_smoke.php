<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../app/catalog_cli.php';

function verify_catalog(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$dir = sys_get_temp_dir() . '/catalog-test-' . bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE asp_urun (ID INTEGER PRIMARY KEY, eder REAL)');
    $db->exec('INSERT INTO asp_urun VALUES (1,0),(2,-1),(3,3.99),(4,4),(5,394.4),(6,397.6),(7,899),(8,900),(9,1000)');
    catalog_prices($db,$dir,false);
    verify_catalog($db->query('SELECT eder FROM asp_urun WHERE ID=9')->fetchColumn()==1000,'Preview wrote to DB');
    $db->exec('UPDATE asp_urun SET eder=1001 WHERE ID=9');
    try { catalog_prices($db,$dir,true); throw new LogicException('Expected stale price rejection'); }
    catch (RuntimeException $error) { verify_catalog(str_contains($error->getMessage(),'conflict'),'Unexpected DB failure'); }
    verify_catalog($db->query('SELECT eder FROM asp_urun WHERE ID=8')->fetchColumn()==900,'Failed rollback');
    $db->exec('UPDATE asp_urun SET eder=1000 WHERE ID=9');
    catalog_prices($db,$dir,true);
    catalog_prices($db,$dir,true);
    $prices = $db->query('SELECT eder FROM asp_urun ORDER BY ID')->fetchAll(PDO::FETCH_COLUMN);
    verify_catalog($prices == [0,-1,0,10,490,500,1120,1080,1200],'Rounding or double increase');

    $local = [
        10=>['ID'=>10,'kitapadi'=>'Book','barkod1'=>'00123','eder'=>120],
        11=>['ID'=>11,'kitapadi'=>'No barcode','eder'=>60],
    ];
    $base = ['currency'=>'TRL','vat_rate'=>0,'list_price'=>40,'archived'=>false,'barcode'=>null,'code'=>null,'name'=>'Manual'];
    $items = [
        1=>['code'=>'10','barcode'=>'00123','name'=>'Book','vat_rate'=>20]+$base,
        2=>$base, 3=>['code'=>'11','name'=>'No barcode']+$base,
        4=>['code'=>'10','barcode'=>'9999']+$base, 5=>['archived'=>true]+$base,
        6=>['code'=>'unknown']+$base, 7=>$base,
    ];
    $resource = fn($id)=>['id'=>(string)$id,'type'=>'products','attributes'=>$items[$id]];
    $pages = [];
    $fetch = function ($method,$path,$query) use (&$pages,$resource) {
        $number = $query['page']['number'];
        $pages[] = $number;
        if ($pages === [1,2]) throw new RuntimeException('Interrupted');
        return ['meta'=>['total_pages'=>2,'total_count'=>7,'current_page'=>$number],
            'data'=>array_map($resource,$number===1 ? [1,2,3] : [4,5,6,7])];
    };
    try { catalog_retrieve($dir,$fetch); throw new LogicException('Expected interruption'); }
    catch (RuntimeException $e) { verify_catalog($e->getMessage()==='Interrupted','Unexpected retrieval error'); }
    verify_catalog(!is_file("$dir/products.json"),'Partial snapshot published');
    catalog_retrieve($dir,$fetch);
    verify_catalog($pages === [1,2,2],'Page resume failed');
    $remote = catalog_read("$dir/products.json");
    $plan = catalog_plan($local,$remote,[12=>['id'=>'7']]);
    verify_catalog(array_keys($plan['archive']) === [2] && count($plan['review']) === 3,'Unsafe archive candidates');
    verify_catalog($plan['update'] == [1=>['name'=>'00123 - Book','list_price'=>100],3=>['name'=>'No barcode','list_price'=>60]],'Bad updates');
    $duplicate = catalog_plan($local,$remote+[8=>$remote[1]],[]);
    verify_catalog(!isset($duplicate['update'][1]) && !isset($duplicate['update'][8]),'Duplicate match');

    $calls = [];
    $request = function ($method,$path,$query=[],$body=null) use (&$calls,&$items) {
        $calls[] = $method . $path;
        $id = substr($path,1);
        if ($method==='PUT') {
            $items[$id] = $body['data']['attributes'] + $items[$id];
            if ($calls===['PUT/1']) throw new RuntimeException('Lost response');
        }
        return ['data'=>['id'=>$id,'type'=>'products','attributes'=>$items[$id]]];
    };
    try { catalog_push($dir,'update',$remote,$plan['update'],$request,1); throw new LogicException('Expected timeout'); }
    catch (RuntimeException $e) { verify_catalog($e->getMessage()==='Lost response','Unexpected push failure'); }
    catalog_push($dir,'update',$remote,$plan['update'],$request,1);
    catalog_push($dir,'update',$remote,$plan['update'],$request,10);
    verify_catalog($calls===['PUT/1','GET/1','PUT/3'],'Unexpected retry or duplicate update');
    $items[2]['code']='new';
    try { catalog_push($dir,'archive',$remote,$plan['archive'],$request,1); throw new LogicException('Expected changed product rejection'); }
    catch (RuntimeException $e) { verify_catalog(!$items[2]['archived'],'Changed card archived'); }
    $items[2]['code']=null;
    catalog_push($dir,'archive',$remote,$plan['archive'],$request,1);
    catalog_push($dir,'archive',$remote,$plan['archive'],$request,1);
    verify_catalog($items[2]['archived'] && array_slice($calls,3)===['GET/2','GET/2','PUT/2'],'Archive resume failed');
    echo "Catalogue CLI smoke tests passed.\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname());
    }
    rmdir($dir);
}
