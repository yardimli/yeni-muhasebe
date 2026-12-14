<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/parasut_export.php';
require APP_ROOT . '/app/parasut_service.php';
require APP_ROOT . '/app/parasut_sync.php';
require_auth();
require_permission('parasut:export');

$temporary = null;
try {
    $user = (string)current_user()['id'];
    $canMark = can_access('parasut:products');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $downloads = $canMark ? parasut_state(fn(&$state)=>parasut_pending_downloads($state, $user)) : [];
        json_response(['producers' => parasut_producers(db()), 'downloads'=>$downloads]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Unsupported request.'], 405);
    verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    $payload = request_json();
    if (($_GET['action'] ?? '') === 'mark_added') {
        require_permission('parasut:products');
        if (!is_array($payload['tokens'] ?? null)) throw new InvalidArgumentException('Excel dosyası seçin.');
        $count = parasut_state(fn(&$state)=>parasut_mark_downloads($state, $user, $payload['tokens']));
        audit_log('parasut_excel_added', 'asp_urun', null, ['count'=>$count]);
        json_response(['count'=>$count]);
    }
    if (isset($payload['exclude_zero']) && !is_bool($payload['exclude_zero'])) {
        throw new InvalidArgumentException('Geçersiz fiyat filtresi.');
    }
    $company = $canMark ? parasut_state(fn(&$state)=>(string)($state['config']['company_id'] ?? '')) : '';
    $products = parasut_products(db(), $payload['producer_ids'] ?? [], $payload['exclude_zero'] ?? false);
    $codes = [];
    if ($company !== '') $products = parasut_excel_snapshot($products, $codes);
    $temporary = tempnam(sys_get_temp_dir(), 'parasut-');
    if ($temporary === false) throw new RuntimeException('Geçici dosya oluşturulamadı.');
    parasut_write_workbook($products, setting_get('default_currency', 'TL'), $temporary, $payload);
    if ($codes) {
        $info = parasut_state(fn(&$state)=>parasut_save_download($state, $company, $user, $codes));
        header('X-Parasut-Download: ' . json_encode($info, JSON_THROW_ON_ERROR));
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="parasut_hizmet_ve_urunler.xlsx"');
    header('Content-Length: ' . filesize($temporary));
    readfile($temporary);
} catch (Throwable $error) {
    if (is_string($temporary) && is_file($temporary)) unlink($temporary);
    json_response(['error' => $error instanceof PDOException ? 'Ürünler okunamadı.' : $error->getMessage()], $error instanceof InvalidArgumentException ? 422 : 500);
} finally {
    if (is_string($temporary) && is_file($temporary)) unlink($temporary);
}
