<?php
declare(strict_types=1);
require __DIR__ . '/../app/parasut_service.php';
require __DIR__ . '/../app/parasut_sync.php';
function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function rejects(callable $operation, string $message): void {
    try { $operation(); } catch (InvalidArgumentException $error) { return; }
    throw new RuntimeException($message);
}
$fixtureDirectory = sys_get_temp_dir() . '/parasut-test-' . bin2hex(random_bytes(8));
function storage_path(string $path): string { return $GLOBALS['fixtureDirectory'] . '/' . $path; }
$config = ['client_id'=>'fixture-client', 'client_secret'=>'fixture-secret', 'callback_url'=>'https://example.test/parasut_callback.php', 'company_id'=>'12', 'auth_mode'=>'pkce'];
$state = [];
parasut_save_settings($state, $config);
check(parasut_public_settings($state)['has_secret'], 'Missing configured-secret flag.');
check(!str_contains(json_encode(parasut_public_settings($state)), 'fixture-secret'), 'Settings leak the secret.');
$state['tokens'] = ['refresh_token'=>'fixture-refresh', 'access_token'=>'fixture-access', 'expires_at'=>time()+100];
parasut_save_settings($state, array_replace($config, ['client_secret'=>'']));
check(isset($state['tokens']) && $state['config']['client_secret'] === 'fixture-secret', 'Unchanged settings erased credentials.');
$changed = $state;
parasut_save_settings($changed, array_replace($config, ['company_id'=>'13']));
check(!isset($changed['tokens']), 'Company switch retained authorization.');
foreach (['http://example.test/callback', 'https://user@example.test/callback', 'javascript:alert(1)'] as $url) {
    rejects(function () use (&$state, $config, $url) { parasut_save_settings($state, array_replace($config, ['callback_url'=>$url])); }, 'Unsafe callback accepted.');
}
$session = [];
$authorize = parasut_authorize($state, $session);
parse_str(parse_url($authorize, PHP_URL_QUERY), $query);
check($query['scope'] === 'openid offline_access' && $query['code_challenge_method'] === 'S256', 'Offline PKCE missing.');
check($query['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', $session['parasut_oauth']['verifier'], true)), '+/', '-_'), '='), 'PKCE mismatch.');
$pending = parasut_validate_callback($state, $session, ['state'=>$query['state'], 'code'=>'fixture-code']);
check(!isset($session['parasut_oauth']) && strlen($pending['verifier']) >= 43, 'Callback state not consumed.');
rejects(function () use ($state, &$session, $query) { parasut_validate_callback($state, $session, ['state'=>$query['state'], 'code'=>'replay']); }, 'Callback replay accepted.');
parasut_authorize($state, $session);
rejects(function () use ($state, &$session) { parasut_validate_callback($state, $session, ['state'=>'wrong', 'code'=>'fixture']); }, 'Forged OAuth state accepted.');
parasut_authorize($state, $session); $session['parasut_oauth']['expires'] = time()-1;
rejects(function () use ($state, &$session) { parasut_validate_callback($state, $session, ['state'=>$session['parasut_oauth']['state'], 'code'=>'fixture']); }, 'Expired callback accepted.');
$legacy = $state; $legacy['config']['auth_mode'] = 'legacy';
check(str_starts_with(parasut_authorize($legacy, $session), 'https://api.parasut.com/oauth/authorize?'), 'Legacy OAuth broken.');
$state['tokens']['expires_at'] = time()-1;
$calls = [];
$http = function ($method, $url, $body, $token, $form) use (&$calls): array {
    $calls[] = compact('method','url','body','token','form');
    return $form ? ['access_token'=>'new-access', 'refresh_token'=>'new-refresh', 'expires_in'=>300] : ['data'=>[]];
};
parasut_request($state, 'GET', '/12/products', [], null, $http);
check(count($calls) === 2 && $calls[0]['body']['refresh_token'] === 'fixture-refresh' && $calls[1]['token'] === 'new-access', 'Token refresh flow failed.');
check($state['tokens']['refresh_token'] === 'new-refresh' && $state['tokens']['expires_at'] > time()+290, 'Rotated tokens not saved.');
rejects(function () use (&$state, $http) { parasut_request($state, 'GET', '//evil.test', [], null, $http); }, 'Arbitrary endpoint accepted.');

$product = ['ID'=>7, 'kitapadi'=>'Kitap', 'barkod1'=>'000123', 'isbn'=>'9781', 'eder'=>120];
$payload = parasut_product_payload($product, ['vat'=>20, 'unit'=>'Adet'], 'TL')['data']['attributes'];
check($payload['list_price'] === 100.0 && $payload['buying_price'] === 0 && $payload['barcode'] === '000123', 'Price/VAT/barcode mapping failed.');
check(!isset($payload['stock_count'], $payload['initial_stock_count']) && !array_key_exists('inventory_tracking', $payload), 'Stock fields must not be written.');
foreach ([[199, 50, 0, 100], [199, 12.5, 0, 174], [121, 10, 20, 91], [99.49, 0, 0, 99]] as [$price,$discount,$vat,$expected]) {
    $attrs = parasut_product_payload(array_replace($product, ['eder'=>$price]), compact('discount','vat'), 'TL')['data']['attributes'];
    check($attrs['list_price'] === (float)$expected && !isset($attrs['discount']), 'Discount or whole-price rounding failed.');
}
foreach ([-1, 101, 1.234] as $invalid) rejects(fn()=>parasut_sync_options(['discount'=>$invalid]), 'Invalid discount accepted.');
$remoteCalls = [];
$request = function (&$state, $method, $path, $query = [], $body = null) use (&$remoteCalls): array {
    $remoteCalls[] = compact('method','path','query','body');
    if ($method === 'GET' && $path === '/12/products' && isset($state['products']['12']['7'])) return ['data'=>[['id'=>'81','attributes'=>['code'=>'000123']]]];
    return $method === 'GET' ? ['data'=>[], 'meta'=>['total_pages'=>1]] : ['data'=>['id'=>'81']];
};
$first = parasut_sync_product($state, $product, [], 'TL', $request);
$second = parasut_sync_product($state, $product, [], 'TL', $request);
check($first['action'] === 'created' && $second['action'] === 'updated', 'Repeated sync created duplicates.');
check(array_column($remoteCalls, 'method') === ['GET','POST','GET','PUT'] && $remoteCalls[3]['path'] === '/12/products/81', 'Code not rechecked.');
unset($state['products']);
$findExisting = function (&$state, $method, $path, $query = [], $body = null): array {
    if ($method === 'GET') return ['data'=>[['id'=>'81','attributes'=>['code'=>'000123']]], 'meta'=>['total_pages'=>1]];
    check($method === 'PUT' && $path === '/12/products/81', 'Existing code was not updated.');
    return ['data'=>['id'=>'81']];
};
check(parasut_sync_product($state, $product, [], 'TL', $findExisting)['action'] === 'updated', 'Existing Excel-imported code not matched.');
unset($state['products']);
$duplicate = function (&$state, $method): array {
    check($method === 'GET', 'Ambiguous product caused a write.');
    return ['data'=>[['id'=>'81','attributes'=>['code'=>'000123']], ['id'=>'82','attributes'=>['code'=>'000123']]]];
};
check(parasut_sync_product($state, $product, [], 'TL', $duplicate)['action'] === 'skipped', 'Duplicate codes not skipped.');
check($payload['code'] === '000123', 'Barcode must be the API code.');
check(parasut_product_code(['barkod1'=>'','isbn'=>'978-1']) === '9781', 'ISBN fallback failed.');
check(parasut_product_skip_reason($product, parasut_code_index([$product])) === null, 'Unique product skipped.');
check(parasut_product_skip_reason($product, parasut_code_index([$product, ['ID'=>8,'isbn'=>'000-123']])) !== null, 'Cross-field duplicate not skipped.');
check(parasut_product_skip_reason(['ID'=>9,'barkod1'=>'000'], []) !== null, 'Missing barcode not skipped.');
$state['config']['company_id'] = '13';
check(parasut_sync_product($state, $product, [], 'TL', $request)['action'] === 'created', 'Cross-company mapping leaked.');

$invoice = ['id'=>'91', 'attributes'=>['invoice_no'=>'ABC20260001', 'item_type'=>'invoice', 'issue_date'=>'2026-12-11', 'net_total'=>'120.00', 'currency'=>'TRL', 'tax_number'=>'1234567890']];
$local = ['ID'=>10, 'faturaNo'=>' ABC20260001 ', 'FaturaTuru'=>1, 'FaturaTarih'=>'2026-12-11 12:00:00', 'Toplam'=>120, 'AliciVergiNo'=>'1234567890'];
check(parasut_invoice_match($invoice, [$local], 'TL')['status'] === 'exists', 'Valid invoice match failed.');
check(parasut_invoice_match($invoice, [], 'TL')['status'] === 'missing', 'Missing invoice not identified.');
check(parasut_invoice_match($invoice, [$local, $local], 'TL')['status'] === 'review', 'Duplicate invoice falsely confirmed.');
foreach (['FaturaTarih'=>'2026-12-10', 'Toplam'=>121, 'AliciVergiNo'=>'9999999999'] as $field=>$value) check(parasut_invoice_match($invoice, [array_replace($local, [$field=>$value])], 'TL')['status'] === 'review', 'Invoice mismatch not flagged: ' . $field);
check(parasut_invoice_match($invoice, [array_replace($local, ['FaturaTuru'=>3])], 'TL')['status'] === 'missing', 'Purchase invoice matched a sale.');
check(parasut_invoice_match($invoice, [$local], 'USD')['status'] === 'review', 'Currency mismatch ignored.');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE asp_urun (ID INTEGER, barkod1 TEXT, isbn TEXT, kitapadi TEXT, eder REAL);
    INSERT INTO asp_urun VALUES (42, '', '978-123', 'Öykü', 250.25)");
$single = ['config'=>['company_id'=>'13'], 'exports'=>['13'=>['id'=>'pending']]];
$cards = $writes = [];
$bookRequest = function (&$state, $method, $path, $query, $body = null) use (&$cards, &$writes): array {
    if ($method === 'GET') return ['data'=>$cards[$query['filter']['code']] ?? []];
    $writes[] = [$method, $path, $body['data']['attributes']];
    return ['data'=>['id'=>'71']];
};
parasut_sync_book($pdo, $single, 42, 'TL', $bookRequest);
check($writes[0][0] === 'POST' && $writes[0][2]['name'] === '978123 - Öykü' && $writes[0][2]['list_price'] === 250.25, 'Single product create failed.');
check(parasut_exported($single, '13', ['ID'=>42,'isbn'=>'978123']) && $single['exports'][13]['id'] === 'pending', 'Single product mapping or bulk plan lost.');
$cards[42][] = ['id'=>'71','attributes'=>['code'=>'42','barcode'=>'978123','archived'=>false,'currency'=>'TRL','vat_rate'=>10]];
parasut_sync_book($pdo, $single, 42, 'TL', $bookRequest);
check($writes[1] === ['PUT','/13/products/71',['name'=>'978123 - Öykü','list_price'=>227.5]], 'Excel card update failed.');
$cards[978123][] = ['id'=>'72','attributes'=>['code'=>'978123']];
rejects(fn()=>parasut_sync_book($pdo, $single, 42, 'TL', $bookRequest), 'Ambiguous remote matches accepted.');
unset($cards[978123]);
$cards[42][0]['attributes']['archived'] = true;
rejects(fn()=>parasut_sync_book($pdo, $single, 42, 'TL', $bookRequest), 'Archived card accepted.');
$pdo->exec("INSERT INTO asp_urun VALUES (43, '978123', '', 'Duplicate', 0)");
rejects(fn()=>parasut_sync_book($pdo, $single, 42, 'TL', $bookRequest), 'Repeated local ISBN accepted.');
check(count($writes) === 2, 'Unsafe product write.');
$pdo->exec("CREATE TABLE faturabaslik (ID INTEGER, faturaNo TEXT, FaturaTuru INTEGER, FaturaTarih TEXT, Toplam REAL, AliciVergiNo TEXT);
    INSERT INTO faturabaslik VALUES (10, 'ABC20260001', 1, '2026-12-11', 120, '1234567890')");
$listRequest = function (&$state, $method, $path, $query) use ($invoice): array {
    check($method === 'GET' && $path === '/13/sales_invoices' && $query['page']['number'] === 2 && $query['filter']['print_status'] === 'e_invoice_sent', 'Invoice endpoint/paging/filter not forwarded.');
    return ['data'=>[$invoice + ['relationships'=>['contact'=>['data'=>['id'=>'2']]]]], 'included'=>[['type'=>'contacts','id'=>'2','attributes'=>['name'=>'Müşteri']]], 'meta'=>['total_pages'=>3,'total_count'=>51]];
};
$listed = parasut_invoice_list($state, $pdo, 2, 'e_invoice_sent', 'TL', $listRequest);
check($listed['rows'][0]['match']['status'] === 'exists' && $listed['rows'][0]['customer'] === 'Müşteri' && $listed['pages'] === 3, 'Invoice list comparison failed.');
check((int)$pdo->query('SELECT COUNT(*) FROM faturabaslik')->fetchColumn() === 1, 'Invoice list wrote local records.');

try {
    parasut_state(function (&$stored) use ($state) { $stored = $state; });
    $encrypted = file_get_contents($fixtureDirectory . '/parasut/state.enc');
    check(!str_contains($encrypted, 'fixture-secret') && !str_contains($encrypted, 'new-refresh'), 'Credentials stored in plaintext.');
    check(parasut_state(fn(&$stored)=>$stored['tokens']['refresh_token']) === 'new-refresh', 'Encrypted state roundtrip failed.');
    try { parasut_state(function (&$stored) { $stored['completed'] = true; throw new RuntimeException('Later operation failed'); }); } catch (RuntimeException $expected) {}
    check(parasut_state(fn(&$stored)=>$stored['completed']) === true, 'Completed state lost after failure.');
} finally {
    foreach (glob($fixtureDirectory . '/parasut/*') ?: [] as $file) unlink($file);
    if (is_dir($fixtureDirectory . '/parasut')) rmdir($fixtureDirectory . '/parasut');
    if (is_dir($fixtureDirectory)) rmdir($fixtureDirectory);
}
echo "Paraşüt settings, OAuth, token refresh, product sync, invoice comparison and encrypted storage checks passed.\n";
