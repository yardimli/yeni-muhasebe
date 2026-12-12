<?php
declare(strict_types=1);
require __DIR__ . '/../app/parasut_service.php';
require __DIR__ . '/../app/invoice_service.php';
require __DIR__ . '/../app/parasut_invoice_import.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function rejected(callable $operation): void {
    try { $operation(); } catch (InvalidArgumentException|PDOException $expected) { return; }
    throw new RuntimeException('Unsafe import accepted.');
}
$document = ['data'=>['id'=>'91','type'=>'sales_invoices','attributes'=>[
    'invoice_no'=>'ABC20260001','item_type'=>'invoice','issue_date'=>'2026-12-11','currency'=>'TRL',
    'gross_total'=>100,'total_discount'=>0,'total_vat'=>20,'net_total'=>120,'tax_number'=>'1234567890'],
    'relationships'=>['active_e_document'=>['data'=>['type'=>'e_invoices','id'=>'1']],
        'contact'=>['data'=>['id'=>'2']], 'details'=>['data'=>[['id'=>'3']]]]],
    'included'=>[
        ['type'=>'e_invoices','id'=>'1','attributes'=>['status'=>'successful','direction'=>'outbound']],
        ['type'=>'contacts','id'=>'2','attributes'=>['name'=>'Customer','tax_number'=>'1234567890']],
        ['type'=>'sales_invoice_details','id'=>'3','attributes'=>['quantity'=>2,'unit_price'=>50,'vat_rate'=>20], 'relationships'=>['product'=>['data'=>['id'=>'4']]]],
        ['type'=>'products','id'=>'4','attributes'=>['name'=>'Book','barcode'=>'978-123']]]];
$draft = parasut_import_draft($document, 'TL');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach (['faturabaslik'=>$draft['header'] + ['MusteriID'=>0,'FaturaNotlar'=>''], 'faturadetay'=>$draft['lines'][0] + ['faturaID'=>0,'musteriID'=>0], 'adresdefteri'=>$draft['customer']] as $table=>$fields) {
    $columns = array_map(fn($key)=>'`' . $key . '` ' . (is_numeric($fields[$key]) ? 'NUMERIC' : 'TEXT'), array_keys($fields));
    $pdo->exec("CREATE TABLE $table (ID INTEGER PRIMARY KEY AUTOINCREMENT," . implode(',', $columns) . ')');
}
$pdo->exec("CREATE TABLE asp_urun (ID INTEGER, barkod1 TEXT, isbn TEXT); INSERT INTO asp_urun VALUES (7,'978123','')");
$state = ['config'=>['company_id'=>'12']];
$request = function (&$state, $method, $path, $query) use (&$document) {
    check($method === 'GET' && $path === '/12/sales_invoices/' . $document['data']['id'] && str_contains($query['include'], 'details.product'), 'Wrong detail request.');
    return $document;
};
$import = fn($allow=true)=>parasut_import_invoice($GLOBALS['state'], $GLOBALS['pdo'], $GLOBALS['document']['data']['id'], 'TL', $allow, $GLOBALS['request']);
rejected(fn()=>$import(false));
$result = $import();
check($result['status'] === 'imported' && $result['created_customer'] && !$result['unlinked_products'], 'Invoice/customer/product import failed.');
check((int)$pdo->query('SELECT urunID FROM faturadetay')->fetchColumn() === 7, 'Barcode did not link product.');
check((float)$pdo->query('SELECT Toplam FROM faturabaslik')->fetchColumn() === 120.0, 'Total changed.');
check($import()['status'] === 'exists', 'Repeat import duplicated invoice.');
unset($state['invoices']);
check($import()['status'] === 'exists', 'Database replay protection failed.');
$original = $document;
foreach (['net_total'=>121, 'currency'=>'USD', 'total_vat_withholding'=>2] as $field=>$value) {
    $document = $original; $document['data']['attributes'][$field] = $value; rejected($import);
}
$document = $original; $document['data']['relationships']['active_e_document']['data']['type'] = 'e_archives'; rejected($import);
$document = $original; $document['included'][0]['attributes']['status'] = 'failed'; rejected($import);
$document = $original; $document['included'][2]['attributes']['quantity'] = 1.5; rejected($import);
$document = $original; $document['data']['attributes']['invoice_no'] = 'ABC20260002';
$document['data']['id'] = '92';
$pdo->exec("INSERT INTO adresdefteri (FirmaAd,VergiNo) VALUES ('Duplicate','1234567890')");
rejected($import);
$pdo->exec('DELETE FROM adresdefteri WHERE ID=2');
$document['data']['attributes']['tax_number'] = '9876543210';
$pdo->exec("CREATE TRIGGER fail_detail BEFORE INSERT ON faturadetay BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
rejected($import);
check((int)$pdo->query('SELECT COUNT(*) FROM faturabaslik')->fetchColumn() === 1, 'Failed detail left a header.');
check((int)$pdo->query('SELECT COUNT(*) FROM adresdefteri')->fetchColumn() === 1, 'Failed import left a customer.');
check((int)$pdo->query('SELECT COUNT(*) FROM faturadetay')->fetchColumn() === 1, 'Invalid import changed lines.');
echo "Paraşüt invoice import, replay protection, validation and rollback checks passed.\n";
