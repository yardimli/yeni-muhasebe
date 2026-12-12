<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/parasut_service.php';
require APP_ROOT . '/app/parasut_export.php';
require APP_ROOT . '/app/invoice_service.php';
require APP_ROOT . '/app/parasut_invoice_import.php';
require_auth();
$action = (string)($_GET['action'] ?? '');
$permissions = ['settings'=>'settings', 'save_settings'=>'settings', 'authorize'=>'settings', 'disconnect'=>'settings', 'companies'=>'settings',
    'producers'=>'products', 'preview'=>'products', 'sync'=>'products', 'invoices'=>'invoices', 'import_invoice'=>'invoices'];
if (!isset($permissions[$action])) json_response(['error'=>'Bilinmeyen Paraşüt işlemi.'], 404);
require_permission('parasut:' . $permissions[$action]);
$post = in_array($action, ['save_settings', 'authorize', 'disconnect', 'preview', 'sync', 'import_invoice'], true);
if ($action === 'import_invoice') require_permission('table:faturabaslik');
if ($_SERVER['REQUEST_METHOD'] !== ($post ? 'POST' : 'GET')) json_response(['error'=>'Geçersiz istek yöntemi.'], 405);
if ($post) verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
$input = $post ? request_json() : [];
try {
    $result = parasut_state(function (array &$state) use ($action, $input): array {
        if ($action === 'settings') return parasut_public_settings($state);
        if ($action === 'save_settings') {
            parasut_save_settings($state, $input);
            audit_log('parasut_settings', null, null, []);
            return parasut_public_settings($state);
        }
        if ($action === 'authorize') return ['url'=>parasut_authorize($state, $_SESSION)];
        if ($action === 'disconnect') {
            unset($state['tokens'], $_SESSION['parasut_oauth'], $_SESSION['parasut_sync']);
            audit_log('parasut_disconnect', null, null, []);
            return ['disconnected'=>true];
        }
        if ($action === 'companies') {
            $response = parasut_request($state, 'GET', '/me', ['include'=>'companies']);
            $companies = [];
            foreach ($response['included'] ?? [] as $item) if ($item['type'] === 'companies') $companies[] = ['id'=>$item['id'], 'name'=>$item['attributes']['name'] ?? $item['attributes']['title'] ?? $item['id']];
            return ['companies'=>$companies];
        }
        if ($action === 'producers') return ['producers'=>parasut_producers(db()), 'connected'=>!empty($state['tokens']['refresh_token']), 'company_id'=>$state['config']['company_id'] ?? ''];
        if ($action === 'preview') {
            parasut_company($state);
            if (empty($state['tokens']['refresh_token'])) throw new InvalidArgumentException('Önce Paraşüt hesabını bağlayın.');
            $options = parasut_sync_options($input);
            if (!is_bool($input['exclude_zero'] ?? false)) throw new InvalidArgumentException('Geçersiz fiyat filtresi.');
            $statement = parasut_products(db(), $input['producer_ids'] ?? [], $input['exclude_zero'] ?? false);
            $rows = []; $preview = []; $skipped = []; $currency = setting_get('default_currency', 'TL');
            $codeIndex = parasut_code_index(db()->query('SELECT ID, barkod1, isbn FROM asp_urun'));
            foreach ($statement as $product) {
                if (count($rows) + count($skipped) >= 10000) throw new InvalidArgumentException('Tek aktarımda en fazla 10.000 ürün seçin; üreticileri bölerek aktarın.');
                $reason = parasut_product_skip_reason($product, $codeIndex);
                if ($reason !== null) { $skipped[] = ['id'=>$product['ID'], 'name'=>$product['kitapadi'], 'reason'=>$reason]; continue; }
                $payload = parasut_product_payload($product, $options, $currency);
                $rows[] = $product;
                $preview[] = ['id'=>$product['ID'], 'code'=>parasut_product_code($product), 'name'=>$product['kitapadi'], 'price'=>$product['eder'], 'api_price'=>$payload['data']['attributes']['list_price'],
                    'remote_id'=>$state['products'][parasut_company($state)][(string)$product['ID']]['id'] ?? null];
            }
            if (!$rows && !$skipped) throw new InvalidArgumentException('Seçiminize uygun ürün bulunamadı.');
            $id = bin2hex(random_bytes(16));
            $_SESSION['parasut_sync'] = ['version'=>2, 'id'=>$id, 'rows'=>$rows, 'options'=>$options, 'currency'=>$currency, 'fingerprint'=>parasut_config_fingerprint($state), 'expires'=>time() + 86400, 'results'=>[]];
            return ['plan_id'=>$id, 'rows'=>$preview, 'skipped'=>$skipped, 'total'=>count($rows), 'currency'=>$currency];
        }
        if ($action === 'sync') {
            $plan = &$_SESSION['parasut_sync'];
            if (!is_array($plan) || ($plan['version'] ?? 0) !== 2 || !is_string($input['plan_id'] ?? null) || !hash_equals($plan['id'], $input['plan_id']) || $plan['expires'] < time()
                || !hash_equals($plan['fingerprint'], parasut_config_fingerprint($state))) throw new InvalidArgumentException('Aktarım önizlemesi geçersiz. Yeniden önizleyin.');
            $index = $input['index'] ?? null;
            if (!is_int($index) || !isset($plan['rows'][$index])) throw new InvalidArgumentException('Geçersiz ürün sırası.');
            if (isset($plan['results'][$index])) return $plan['results'][$index];
            $lookup = db()->prepare('SELECT ID, barkod1, isbn FROM asp_urun WHERE ID=?');
            $lookup->execute([$plan['rows'][$index]['ID']]);
            $current = $lookup->fetch();
            $reason = !$current ? 'Ürün silinmiş' : parasut_product_skip_reason($current, parasut_code_index(db()->query('SELECT ID, barkod1, isbn FROM asp_urun')));
            if ($current && parasut_product_code($current) !== parasut_product_code($plan['rows'][$index])) $reason = 'Barkod/ISBN önizlemeden sonra değişmiş';
            if ($reason !== null) return $plan['results'][$index] = ['local_id'=>$plan['rows'][$index]['ID'], 'action'=>'skipped', 'reason'=>$reason];
            $result = parasut_sync_product($state, $plan['rows'][$index], $plan['options'], $plan['currency']);
            $plan['results'][$index] = $result;
            audit_log('parasut_product_' . $result['action'], 'asp_urun', $result['local_id'], ['remote_id'=>$result['remote_id'] ?? null]);
            return $result;
        }
        if ($action === 'import_invoice') {
            $id = $input['id'] ?? '';
            if (!is_string($id) || !preg_match('/^[0-9]+$/D', $id)) throw new InvalidArgumentException('Geçersiz fatura ID.');
            $result = parasut_import_invoice($state, db(), $id, setting_get('default_currency', 'TL'), can_access('table:adresdefteri'));
            audit_log('parasut_invoice_import', 'faturabaslik', $result['local_id'], ['remote_id'=>$id, 'status'=>$result['status']]);
            return $result;
        }
        return parasut_invoice_list($state, db(), max(1, (int)($_GET['page'] ?? 1)), (string)($_GET['print_status'] ?? ''), setting_get('default_currency', 'TL'));
    });
    json_response($result);
} catch (Throwable $error) {
    $status = $error instanceof InvalidArgumentException ? 422 : ($error instanceof ParasutHttpException && $error->status === 429 ? 429 : 502);
    json_response(['error'=>$error instanceof PDOException ? 'Yerel kayıtlar okunamadı.' : $error->getMessage()], $status);
}
