<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require APP_ROOT . '/app/backup_service.php';
require_auth();
require_permission('backup');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error'=>'POST gerekli.'], 405);
verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
$input = request_json();
if (!class_exists(ZipArchive::class)) {
    json_response(['error'=>'Sunucuda PHP zip eklentisi gerekiyor.'], 500);
}
session_write_close();
ignore_user_abort(true);
set_time_limit(0);
ini_set('display_errors', '0');
$dir = storage_path('backup-' . bin2hex(random_bytes(16)));
if (!mkdir($dir, 0700)) json_response(['error'=>'Geçici yedek klasörü oluşturulamadı.'], 500);
register_shutdown_function(static function () use ($dir): void {
    foreach (['backup.zip', 'accounting.sql', 'accounting.sql.cnf', 'webcin.sql', 'webcin.sql.cnf'] as $name) {
        if (is_file($dir . '/' . $name)) unlink($dir . '/' . $name);
    }
    rmdir($dir);
});
try {
    $config = app_env();
    $databases = ['accounting'=>$config['DB_DATABASE'] ?? ''];
    if (($input['webcin'] ?? false) === true) {
        $cup = $config['DB_DATABSE_CUP'] ?? $config['DB_DATABASE_CUP'] ?? 'cup_veri';
        if ($cup !== $databases['accounting']) $databases['webcin'] = $cup;
    }
    $sqlFiles = [];
    foreach ($databases as $name=>$database) {
        $sql = $dir . '/' . $name . '.sql';
        backup_mysql($config, $database, $sql);
        $sqlFiles[] = $sql;
    }
    $archive = backup_archive(APP_ROOT, $dir, $sqlFiles);
    $size = filesize($archive);
    audit_log('backup_download', null, null, ['databases'=>array_keys($databases), 'bytes'=>$size]);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="muhasebe-yedek-' . gmdate('Ymd-His') . '-UTC.zip"');
    header('Content-Length: ' . $size);
    header('X-Content-Type-Options: nosniff');
    readfile($archive);
} catch (Throwable $error) {
    audit_log('backup_failed', null, null, []);
    if (!headers_sent()) json_response(['error'=>get_class($error) === RuntimeException::class
        ? $error->getMessage() : 'Yedek oluşturulamadı. Sunucu yapılandırmasını kontrol edin.'], 500);
}
