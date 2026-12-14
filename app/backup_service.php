<?php
declare(strict_types=1);

function backup_dump_binary(array $config): string
{
    $configured = trim($config['MYSQL_DUMP_PATH'] ?? '');
    if ($configured !== '') {
        if (is_file($configured) && is_executable($configured)) return $configured;
        throw new RuntimeException('MYSQL_DUMP_PATH ile belirtilen program bulunamadı.');
    }
    $windows = PHP_OS_FAMILY === 'Windows';
    $dirs = explode(PATH_SEPARATOR, (string)getenv('PATH'));
    if ($windows) {
        $base = getenv('ProgramFiles') ?: 'C:/Program Files';
        $dirs = array_merge($dirs, glob($base . '/MariaDB */bin', GLOB_ONLYDIR) ?: [], glob($base . '/MySQL/MySQL Server */bin', GLOB_ONLYDIR) ?: []);
    } else $dirs = array_merge($dirs, ['/usr/bin', '/usr/local/bin']);
    foreach ($dirs as $dir) {
        if (!$dir || ($windows ? !preg_match('~^[A-Za-z]:~', $dir) : $dir[0] !== '/')) continue;
        foreach (['mariadb-dump','mysqldump'] as $name) {
            $path = $dir . '/' . $name . ($windows ? '.exe' : '');
            if (is_file($path) && is_executable($path)) return $path;
        }
    }
    throw new RuntimeException('Sunucuda mariadb-dump veya mysqldump bulunamadı. MYSQL_DUMP_PATH ayarını kontrol edin.');
}

function backup_mysql(array $config, string $database, string $destination): void
{
    if (!function_exists('proc_open')) throw new RuntimeException('Yedekleme için PHP proc_open desteği gerekiyor.');
    if ($database === '' || $database[0] === '-') throw new RuntimeException('Veritabanı adı geçersiz.');
    $binary = backup_dump_binary($config);
    $credentials = $destination . '.cnf';
    $options = "[client]\n";
    foreach (['host'=>$config['DB_HOST'] ?? '127.0.0.1', 'port'=>$config['DB_PORT'] ?? '3306',
        'user'=>$config['DB_USERNAME'] ?? '', 'password'=>$config['DB_PASSWORD'] ?? ''] as $key=>$value) {
        $options .= $key . '="' . addcslashes((string)$value, "\\\"\n\r\t") . "\"\n";
    }
    try {
        if (file_put_contents($credentials, $options, LOCK_EX) !== strlen($options)) throw new RuntimeException('Yedekleme ayarları hazırlanamadı.');
        chmod($credentials, 0600);
        $command = [$binary, '--defaults-file=' . $credentials, '--single-transaction', '--quick', '--hex-blob',
            '--no-tablespaces', '--default-character-set=utf8mb4', $database];
        $process = proc_open($command, [0=>['pipe','r'], 1=>['file',$destination,'wb'], 2=>['pipe','w']], $pipes, null, null, ['bypass_shell'=>true]);
        if (!is_resource($process)) throw new RuntimeException('MySQL yedekleme programı başlatılamadı.');
        fclose($pipes[0]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0 || !is_file($destination) || !filesize($destination)) {
            throw new RuntimeException('MySQL yedeği oluşturulamadı (' . basename($destination) . ', kod ' . $exit . '). Sunucu izinlerini ve disk alanını kontrol edin.');
        }
    } finally {
        if (is_file($credentials)) unlink($credentials);
    }
}

function backup_add(ZipArchive $zip, string $entry, string $path, bool $snapshot = false): void
{
    if (!is_file($path) || is_link($path) || !is_readable($path)) throw new RuntimeException('Yedek dosyası okunamadı: ' . $entry);
    if ($snapshot) {
        $file = fopen($path, 'rb');
        if (!$file) throw new RuntimeException('Ayar dosyası açılamadı.');
        try {
            if (!flock($file, LOCK_SH)) throw new RuntimeException('Ayar dosyası kilitlenemedi.');
            $contents = stream_get_contents($file);
            $added = $contents !== false && $zip->addFromString($entry, $contents);
        } finally { fclose($file); }
    } else $added = $zip->addFile($path, $entry);
    if (!$added) throw new RuntimeException('Dosya ZIP arşivine eklenemedi: ' . $entry);
}

function backup_archive(string $root, string $directory, array $sqlFiles): string
{
    $path = $directory . '/backup.zip';
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('ZIP dosyası oluşturulamadı.');
    }
    foreach ($sqlFiles as $sql) backup_add($zip, 'mysql/' . basename($sql), $sql);
    backup_add($zip, '.env', $root . '/.env', true);
    foreach (['storage/users.json','storage/parasut/state.enc','storage/parasut/key'] as $name) {
        if (is_file($root . '/' . $name)) backup_add($zip, $name, $root . '/' . $name, true);
    }
    if (is_file($root . '/storage/parasut/state.enc') && !is_file($root . '/storage/parasut/key')) {
        throw new RuntimeException('Paraşüt şifreleme anahtarı eksik.');
    }
    $invoices = $root . '/storage/invoice-pdfs';
    if (is_dir($invoices) && !is_link($invoices)) {
        foreach (new DirectoryIterator($invoices) as $file) {
            if (preg_match('/^[0-9]+\.(pdf|json)$/D', $file->getFilename())) {
                backup_add($zip, 'storage/invoice-pdfs/' . $file->getFilename(), $file->getPathname());
            }
        }
    }
    if (!$zip->close() || !filesize($path)) throw new RuntimeException('ZIP tamamlanamadı. Disk alanını kontrol edin.');
    return $path;
}
