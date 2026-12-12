<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/parasut_export.php';
require_auth();
require_permission('parasut:export');

$temporary = null;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        json_response(['producers' => parasut_producers(db())]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Unsupported request.'], 405);
    verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    $payload = request_json();
    if (isset($payload['exclude_zero']) && !is_bool($payload['exclude_zero'])) {
        throw new InvalidArgumentException('Geçersiz fiyat filtresi.');
    }
    $products = parasut_products(db(), $payload['producer_ids'] ?? [], $payload['exclude_zero'] ?? false);
    $temporary = tempnam(sys_get_temp_dir(), 'parasut-');
    if ($temporary === false) throw new RuntimeException('Geçici dosya oluşturulamadı.');
    parasut_write_workbook($products, setting_get('default_currency', 'TL'), $temporary, $payload);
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
