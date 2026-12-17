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
    if ($path === '/12/e_archives/1') return ['data'=>['type'=>'e_archives','id'=>'1','attributes'=>['status'=>'bounced']]];
    check($method === 'GET' && $path === '/12/sales_invoices/' . $document['data']['id'] && str_contains($query['include'], 'details.product'), 'Wrong detail request.');
    return $document;
};
$import = fn($allow=true)=>parasut_import_invoice($GLOBALS['state'], $GLOBALS['pdo'], $GLOBALS['document']['data']['id'], 'TL', $allow, $GLOBALS['request']);
$viewDocument = parasut_invoice_document($state, '91', $request);
$viewDocument['data']['relationships']['details']['data'][] = ['id'=>'5'];
array_unshift($viewDocument['included'], ['type'=>'sales_invoice_details','id'=>'5','attributes'=>['description'=>'Service','quantity'=>'1.25','unit_price'=>'12.345']]);
$view = parasut_invoice_view($viewDocument);
check($view['header']['invoice_no'] === 'ABC20260001' && $view['customer']['name'] === 'Customer', 'Invoice header missing.');
check($view['lines'][0]['product']['name'] === 'Book' && $view['lines'][1]['quantity'] === '1.25' && $view['lines'][1]['description'] === 'Service', 'Details must preserve source order and precision.');
check((int)$pdo->query('SELECT COUNT(*) FROM faturabaslik')->fetchColumn() === 0, 'Viewing imported a record.');
rejected(fn()=>$import(false));
$result = $import();
check($result['status'] === 'imported' && $result['created_customer'] && !$result['unlinked_products'], 'Invoice/customer/product import failed.');
check((int)$pdo->query('SELECT urunID FROM faturadetay')->fetchColumn() === 7, 'Barcode did not link product.');
check((float)$pdo->query('SELECT Toplam FROM faturabaslik')->fetchColumn() === 120.0, 'Total changed.');
check($import()['status'] === 'exists', 'Repeat import duplicated invoice.');
$savedMappings = $state['invoices'];
unset($state['invoices']);
check($import()['status'] === 'exists', 'Database replay protection failed.');
$state['invoices'] = $savedMappings;
$original = $document;
foreach (['e_invoices'=>'successful','e_archives'=>'sent'] as $type=>$status) {
    $partial = $original;
    $partial['data']['relationships']['active_e_document']['data']['type'] = $type;
    unset($partial['included'][0]);
    $lookup = function (&$state, $method, $path) use ($type, $status) {
        check($method === 'GET' && $path === "/12/$type/1", 'Expected active electronic document ID, not invoice ID.');
        return ['data'=>['type'=>$type,'id'=>'1','attributes'=>['status'=>strtoupper($status)]]];
    };
    $resolved = parasut_resolve_document_status($state, $partial, $lookup);
    check(parasut_import_draft($resolved, 'TL')['header']['Toplam'] === 120.0, 'Missing electronic status was not recovered.');
    rejected(fn()=>parasut_resolve_document_status($GLOBALS['state'], $partial, fn()=>['data'=>['type'=>$type,'id'=>'999']]));
    $empty = parasut_resolve_document_status($state, $partial, fn()=>['data'=>['type'=>$type,'id'=>'1','attributes'=>[]]]);
    rejected(fn()=>parasut_import_draft($empty, 'TL'));
}
$document = $original;
$document['included'][0]['attributes']['response_type'] = 'rejected';
rejected($import);
$document['included'][0]['attributes'] = ['status'=>'waiting'];
rejected($import);
foreach (['net_total'=>121, 'currency'=>'USD', 'total_vat_withholding'=>2] as $field=>$value) {
    $document = $original; $document['data']['attributes'][$field] = $value; rejected($import);
}
$document = $original; $document['data']['relationships']['active_e_document']['data']['type'] = 'e_archives'; rejected($import);
$document['included'][0]['type'] = 'e_archives';
$archive = parasut_invoice_view(parasut_invoice_document($state, '91', $request));
check($archive['document_type'] === 'e_archives' && $archive['header']['invoice_no'] === 'ABC20260001'
    && $archive['lines'][0]['product']['name'] === 'Book', 'Archive header or lines unavailable.');
rejected($import);
$document = $original; $document['included'][0]['attributes']['status'] = 'failed'; rejected($import);
$document = $original; $document['included'][2]['attributes']['quantity'] = 1.5; rejected($import);
$document = $original; $document['data']['attributes']['invoice_no'] = 'ABC20260002';
$document['data']['id'] = '92';
$pdo->exec("INSERT INTO adresdefteri (FirmaAd,VergiNo) VALUES ('Duplicate','1234567890')");
$notesDir = sys_get_temp_dir() . '/parasut-audit-' . bin2hex(random_bytes(8));
mkdir($notesDir);
check(isset($state['invoice_import_times'][12][1]), 'Successful import missing timestamp.');
unset($state['invoice_import_times']);
$event = ['action'=>'parasut_invoice_import','record_id'=>1,'time'=>'2026-12-12T22:00:00+00:00','details'=>['remote_id'=>'91','status'=>'imported']];
$retry = $event;
$retry['details']['status'] = 'exists';
$retry['time'] = '2026-12-15T10:00:00+03:00';
file_put_contents(storage_path('audit.log'), json_encode($event)."\n".json_encode($retry)."\n");
try {
    $choice = $import();
} finally {
    unlink(storage_path('audit.log'));
    rmdir($notesDir);
}
check($choice['status'] === 'choose_customer' && count($choice['candidates']) === 2 && !$pdo->inTransaction(), 'Missing customer picker or open transaction.');
check($choice['candidates'][0]['last_sync'] === '2026-12-13 01:00:00' && $choice['candidates'][0]['last_invoice'] === '2026-12-11', 'Wrong sync or invoice date.');
check($choice['candidates'][1]['last_sync'] === null && $choice['candidates'][1]['last_invoice'] === null, 'Invented history.');
rejected(fn()=>parasut_import_invoice($GLOBALS['state'], $pdo, '92', 'TL', true, $request, selectedCustomer:999));
$pdo->exec("CREATE TRIGGER reject_selection BEFORE INSERT ON faturadetay BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
rejected(fn()=>parasut_import_invoice($GLOBALS['state'], $pdo, '92', 'TL', true, $request, selectedCustomer:2));
check(empty($state['invoice_customers']), 'Failed invoice saved the selection.');
check(count($state['invoice_import_times'][12]) === 1, 'Failed invoice recorded a sync.');
$pdo->exec('DROP TRIGGER reject_selection');
$pdo->exec('DELETE FROM adresdefteri WHERE ID=2');
$document['data']['attributes']['tax_number'] = '9876543210';
$pdo->exec("CREATE TRIGGER fail_detail BEFORE INSERT ON faturadetay BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
rejected($import);
check((int)$pdo->query('SELECT COUNT(*) FROM faturabaslik')->fetchColumn() === 1, 'Failed detail left a header.');
check((int)$pdo->query('SELECT COUNT(*) FROM adresdefteri')->fetchColumn() === 1, 'Failed import left a customer.');
check((int)$pdo->query('SELECT COUNT(*) FROM faturadetay')->fetchColumn() === 1, 'Invalid import changed lines.');
function storage_path(string $path): string { return $GLOBALS['notesDir'] . '/' . $path; }
$notesDir = sys_get_temp_dir() . '/parasut-notes-' . bin2hex(random_bytes(8));
$pdo->exec("DROP TRIGGER fail_detail; INSERT INTO adresdefteri (FirmaAd) VALUES ('Trendyol'),('Shop')");
$document = $original;
$document['data']['id'] = '93';
$document['data']['attributes']['invoice_no'] = 'ARS20260001';
$document['data']['attributes']['district'] = 'Karaköprü';
$document['data']['attributes']['city'] = 'Şanlıurfa';
$document['data']['relationships']['active_e_document']['data']['type'] = 'e_archives';
$document['included'][0]['type'] = 'e_archives';
$document['included'][0]['attributes'] = ['status'=>'reporting'];
$document['included'][1]['attributes']['name'] = 'Ahmet Memik';
$document['data']['relationships']['tags']['data'] = [];
$page = parasut_invoice_list($state, $pdo, 1, 'e_archive_sent', 'TL', fn()=>['data'=>[$document['data']], 'included'=>$document['included']]);
check($page['rows'][0]['importable'], 'Unmatched archive unavailable.');
rejected(fn()=>$import(false));
$first = $import();
check($first['archive_status'] === 'reporting', 'Reporting archive lost its pending status.');
check($first['created_customer'] && $first['archive_account'] === 'e-Arşiv Trendyol', 'Untagged fallback failed.');
$saved = $pdo->query('SELECT * FROM faturabaslik WHERE ID=' . $first['local_id'])->fetch();
$recipient = json_decode(explode("\n", $saved['FaturaNotlar'], 2)[1], true, 512, JSON_THROW_ON_ERROR);
check($recipient['ad'] === 'Ahmet Memik' && $recipient['ilce'] === 'Karaköprü' && $recipient['vkn_tckn'] === '1234567890', 'Recipient not preserved.');
check($import()['status'] === 'exists', 'Duplicate archive imported.');
$document['data']['id'] = '94';
$document['data']['attributes']['invoice_no'] = 'ARS20260002';
$document['data']['relationships']['tags']['data'] = [['type'=>'tags','id'=>'6'], ['type'=>'tags','id'=>'7']];
$document['included'][] = ['type'=>'tags','id'=>'6','attributes'=>['name'=>'Other']];
$document['included'][] = ['type'=>'tags','id'=>'7','attributes'=>['name'=>'Shop']];
rejected($import);
rejected(fn()=>parasut_import_invoice($GLOBALS['state'], $pdo, '94', 'TL', true, $request, '8'));
$second = parasut_import_invoice($state, $pdo, '94', 'TL', true, $request, '7');
check($second['created_customer'] && $second['archive_account'] === 'e-Arşiv Shop', 'Selected archive tag was not used.');
$document['data']['id'] = '95';
$document['data']['attributes']['invoice_no'] = 'ARS20260003';
$document['data']['attributes']['tax_number'] = '11111111111';
$document['included'][1]['attributes']['name'] = 'Another buyer';
$document['data']['relationships']['tags']['data'] = [['type'=>'tags','id'=>'7']];
$document['data']['attributes']['billing_address'] = str_repeat("Uzun adres\n", 30);
$document['included'][0]['attributes']['status'] = 'bounced';
rejected($import);
$document['included'][0]['attributes']['status'] = 'legalized';
$third = $import(false);
$file = storage_path('invoice-pdfs/' . $third['local_id'] . '.json');
try {
    $notes = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['saved_notes'];
    check(json_decode(explode("\n", $notes, 2)[1], true)['adres'] === $document['data']['attributes']['billing_address'], 'Long note lost.');
    check(!$third['created_customer'] && (int)$pdo->query("SELECT COUNT(DISTINCT MusteriID) FROM faturabaslik WHERE faturaNo IN ('ARS20260002','ARS20260003')")->fetchColumn() === 1, 'Different buyers did not share tag account.');
    check(!$pdo->query("SELECT VergiNo FROM adresdefteri WHERE FirmaAd='e-Arşiv Shop'")->fetchColumn(), 'Recipient tax number leaked to tag account.');
} finally {
    if (is_file($file)) unlink($file);
    rmdir(dirname($file)); rmdir($notesDir);
}
$document = $original;
$document['data']['id'] = '100';
$document['data']['attributes']['invoice_no'] = 'CHOICE1';
$pdo->exec("INSERT INTO asp_urun VALUES (206212,'9786057979902','9786057979902')");
$document['included'][3]['attributes']=['name'=>'9786057979902 Karıncanın Kardeşi var'];
$pdo->exec("INSERT INTO adresdefteri (FirmaAd,VergiNo) VALUES ('Second account','1234567890')");
$selected = (int)$pdo->lastInsertId();
$chosen = parasut_import_invoice($state,$pdo,'100','TL',false,$request,selectedCustomer:$selected);
check($chosen['customer_id'] === $selected, 'Explicit selection ignored.');
check((int)$pdo->query("SELECT COUNT(*) FROM faturadetay WHERE urunID=206212 AND urunBarKod='9786057979902'")->fetchColumn()===1,'Embedded ISBN was not imported.');
$document['data']['id'] = '101';
$document['data']['attributes']['invoice_no'] = 'CHOICE2';
$next = $import(false);
check($next['customer_id'] === $selected && (int)$pdo->query("SELECT MusteriID FROM faturabaslik WHERE faturaNo='CHOICE2'")->fetchColumn() === $selected, 'Choice was not remembered.');
$document['data']['id'] = '102';
$document['data']['attributes']['invoice_no'] = 'CHOICE3';
$pdo->exec("UPDATE adresdefteri SET VergiNo='123' WHERE ID=$selected");
check($import()['status']==='choose_customer','Invalidated customer reused.');
check(parasut_import_legacy_text('Türkiye’de Fuhuş','urunAD') === "Türkiye'de Fuhuş", 'Smart apostrophe conversion failed.');
rejected(fn()=>parasut_import_legacy_text('📖','urunAD'));
echo "Paraşüt invoice import, customer choice, replay protection, validation and rollback checks passed.\n";
