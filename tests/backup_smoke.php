<?php
declare(strict_types=1);
require __DIR__ . '/../app/backup_service.php';
$root = sys_get_temp_dir() . '/backup-test-' . bin2hex(random_bytes(10));
$files = ['.env'=>'APP_LOGIN_PASSWORD=example', 'storage/users.json'=>'{"users":[]}',
    'storage/parasut/state.enc'=>random_bytes(64), 'storage/parasut/key'=>random_bytes(32),
    'storage/invoice-pdfs/31.pdf'=>'fixture pdf', 'storage/invoice-pdfs/31.json'=>'{"saved_notes":"test"}'];
mkdir($root, 0700);
try {
    mkdir($root . '/storage/parasut', 0700, true);
    mkdir($root . '/storage/invoice-pdfs', 0700);
    foreach ($files as $name=>$content) file_put_contents($root . '/' . $name, $content);
    file_put_contents($root . '/storage/invoice-pdfs/draft-123.pdf', 'draft');
    $sql = $root . '/accounting.sql';
    if (in_array('--local-mysql', $argv, true)) {
        $config = parse_ini_file(__DIR__ . '/../.env', false, INI_SCANNER_RAW);
        backup_mysql($config, $config['DB_DATABASE'], $sql);
        $stream = fopen($sql, 'rb');
        $hasSchema = $hasRows = false;
        while (($line = fgets($stream, 16384)) !== false) {
            if (str_starts_with($line, 'CREATE TABLE')) $hasSchema = true;
            if (str_starts_with($line, 'INSERT INTO')) $hasRows = true;
        }
        fclose($stream);
        if (!$hasSchema || !$hasRows || file_exists($sql . '.cnf')) throw new RuntimeException('Database dump incomplete.');
    } else file_put_contents($sql, 'CREATE TABLE sample (id INT);');
    $path = backup_archive($root, $root, [$sql]);
    $zip = new ZipArchive();
    if ($zip->open($path) !== true || $zip->numFiles !== count($files)+1) throw new RuntimeException('Unexpected ZIP contents.');
    foreach (array_merge(array_keys($files), ['mysql/accounting.sql']) as $entry) {
        $stream = $zip->getStream($entry);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        fclose($stream);
        if (hash_final($hash) !== hash_file('sha256', $entry === 'mysql/accounting.sql' ? $sql : $root . '/' . $entry)) throw new RuntimeException('Restored content differs.');
    }
    $zip->close();
    echo "ZIP file selection and password-free extraction checks passed.\n";
} finally {
    foreach (array_merge(array_keys($files), ['storage/invoice-pdfs/draft-123.pdf','accounting.sql','backup.zip']) as $name) {
        if (is_file($root . '/' . $name)) unlink($root . '/' . $name);
    }
    foreach (['/storage/invoice-pdfs','/storage/parasut','/storage',''] as $dir) rmdir($root . $dir);
}
