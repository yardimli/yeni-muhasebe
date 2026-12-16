<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/parasut_service.php';
require APP_ROOT . '/app/parasut_export.php';
require APP_ROOT . '/app/parasut_sync.php';
require APP_ROOT . '/app/invoice_service.php';
require APP_ROOT . '/app/parasut_invoice_import.php';
require_auth();
$action = (string)($_GET['action'] ?? '');
$permission = match ($action) {
    'sync_book' => 'table:asp_urun',
    'resume', 'producers', 'preview', 'sync' => 'parasut:products',
    'settings', 'save_settings', 'authorize', 'disconnect', 'companies' => 'parasut:settings',
    'invoices', 'invoice_detail', 'import_invoice' => 'parasut:invoices',
    default => null,
};
if ($permission === null) json_response(['error'=>'Bilinmeyen Paraşüt işlemi.'], 404);
require_permission($permission);
$post = in_array($action, ['save_settings', 'authorize', 'disconnect', 'preview', 'sync', 'sync_book', 'import_invoice'], true);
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
        if ($action === 'producers') {
            $company = $state['config']['company_id'] ?? '';
            $last = $state['exports'][$company] ?? null;
            return ['producers'=>parasut_producers(db(), 10), 'connected'=>!empty($state['tokens']['refresh_token']),
                'company_id'=>$company, 'last'=>$last ? parasut_plan_summary($last) : null];
        }
        if ($action === 'resume') {
            $plan = $state['exports'][parasut_company($state)] ?? null;
            if (!$plan || $plan['id'] !== ($_GET['plan_id'] ?? null) || !hash_equals($plan['fingerprint'], parasut_config_fingerprint($state))) {
                throw new InvalidArgumentException('Aktarım değişti. Ekranı yeniden açın.');
            }
            return parasut_plan_preview($plan, $state);
        }
        if ($action === 'preview') {
            if (empty($state['tokens']['refresh_token'])) throw new InvalidArgumentException('Önce Paraşüt hesabını bağlayın.');
            [$plan, $preview] = parasut_build_plan(db(), $state, $input, setting_get('default_currency', 'TL'));
            $_SESSION['parasut_sync'] = $plan;
            return $preview;
        }
        if ($action === 'sync_book') {
            if (!is_int($input['id'] ?? null) || $input['id'] < 1) throw new InvalidArgumentException('Geçersiz ürün.');
            $result = parasut_sync_book(db(), $state, $input['id'], setting_get('default_currency', 'TL'));
            audit_log('parasut_product_' . $result['action'], 'asp_urun', $input['id'], ['remote_id'=>$result['remote_id']]);
            return $result;
        }
        if ($action === 'sync') {
            if (!is_string($input['plan_id'] ?? null) || !is_int($input['index'] ?? null)) throw new InvalidArgumentException('Geçersiz aktarım.');
            $result = parasut_sync_step(db(), $state, $_SESSION['parasut_sync'] ?? null, $input['plan_id'], $input['index']);
            if (($_SESSION['parasut_sync']['id'] ?? null) === $input['plan_id']) unset($_SESSION['parasut_sync']);
            audit_log('parasut_product_' . $result['action'], 'asp_urun', $result['local_id'], ['remote_id'=>$result['remote_id'] ?? null]);
            return $result;
        }
        if ($action === 'invoice_detail') {
            $id = $_GET['id'] ?? '';
            if (!is_string($id)) throw new InvalidArgumentException('Geçersiz fatura ID.');
            return parasut_invoice_view(parasut_invoice_document($state, $id));
        }
        if ($action === 'import_invoice') {
            $id = $input['id'] ?? '';
            if (!is_string($id) || !preg_match('/^[0-9]+$/D', $id)) throw new InvalidArgumentException('Geçersiz fatura ID.');
            $tagId = $input['tag_id'] ?? null;
            if ($tagId !== null && !is_string($tagId)) throw new InvalidArgumentException('Geçersiz etiket.');
            $customerId = $input['customer_id'] ?? null;
            if ($customerId !== null && (!is_int($customerId) || $customerId < 1)) throw new InvalidArgumentException('Geçersiz cari seçimi.');
            $result = parasut_import_invoice($state, db(), $id, setting_get('default_currency', 'TL'), can_access('table:adresdefteri'), tagId: $tagId, selectedCustomer: $customerId);
            if ($result['status'] === 'choose_customer') return $result;
            audit_log('parasut_invoice_import', 'faturabaslik', $result['local_id'], ['remote_id'=>$id, 'status'=>$result['status'], 'customer_id'=>$result['customer_id'] ?? null]);
            return $result;
        }
        return parasut_invoice_list($state, db(), max(1, (int)($_GET['page'] ?? 1)), (string)($_GET['print_status'] ?? ''), setting_get('default_currency', 'TL'));
    });
    json_response($result);
} catch (Throwable $error) {
    $status = $error instanceof InvalidArgumentException ? 422 : ($error instanceof ParasutHttpException && $error->status === 429 ? 429 : 502);
    $message = $error->getMessage();
    if ($error instanceof PDOException) {
        $code = (int)($error->errorInfo[1] ?? 0);
        $message = match ($code) {
            1267,1366 => 'Yerel veritabanında karakter uyumsuzluğu oluştu.',
            1406 => 'Faturadaki metinlerden biri yerel alan sınırını aşıyor.',
            1062 => 'Aynı kayıt yerel veritabanında zaten var.',
            default => 'Yerel veritabanı işlemi tamamlanamadı.',
        };
        $message .= " (SQL $code)";
    }
    json_response(['error'=>$message], $status);
}
