<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const ACCOUNTING_SCHEMA_MAINTENANCE = true;
const UNICODE_TARGET = 'utf8mb4_unicode_ci';
const UNICODE_CONVERT = ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
umask(0077);
require_once __DIR__ . '/../app/bootstrap.php';
session_write_close();
require_once APP_ROOT . '/app/backup_service.php';

function unicode_identifier(string $name): string
{
    return '`' . str_replace('`','``',$name) . '`';
}

function unicode_inventory(PDO $pdo): array
{
    $tables = [];
    $sql = "SELECT t.TABLE_NAME, t.TABLE_COLLATION, t.ENGINE, c.COLUMN_NAME, c.COLLATION_NAME, c.COLUMN_KEY
        FROM information_schema.TABLES t JOIN information_schema.COLUMNS c
          ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
        WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE'
        ORDER BY t.TABLE_NAME,c.ORDINAL_POSITION";
    foreach ($pdo->query($sql) as $row) {
        $name = $row['TABLE_NAME'];
        if (str_starts_with($name,'__unicode_check_')) throw new RuntimeException("Inspect interrupted rehearsal table $name before retrying.");
        $tables[$name] ??= ['default'=>$row['TABLE_COLLATION'],'engine'=>$row['ENGINE'],'text'=>0,'changes'=>0,'order'=>[]];
        if ($row['COLLATION_NAME'] !== null) {
            $tables[$name]['text']++;
            if ($row['COLLATION_NAME'] !== UNICODE_TARGET) $tables[$name]['changes']++;
        }
        if ($row['COLUMN_KEY'] === 'PRI') {
            $column = unicode_identifier($row['COLUMN_NAME']);
            $tables[$name]['order'][] = $row['COLLATION_NAME'] === null ? $column : "BINARY CONVERT($column USING utf8mb4)";
        }
    }
    return $tables;
}

// Compare the same logical values over the UTF-8 connection. Raw storage bytes
// necessarily differ after transcoding. Include NULLs, keys and non-text fields.
function unicode_digest(PDO $pdo, string $table, array $order): array
{
    $hash = hash_init('sha256');
    $count = 0;
    $rows = $pdo->query("SELECT * FROM $table ORDER BY " . implode(',', $order));
    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
        hash_update($hash, serialize($row));
        $count++;
    }
    $rows->closeCursor();
    return [$count,hash_final($hash)];
}

function unicode_execute(PDO $pdo, string $sql): void
{
    $pdo->exec($sql);
    $warnings = $pdo->query('SHOW WARNINGS')->fetchAll();
    foreach ($warnings as $warning) {
        if ($warning['Level'] !== 'Note') throw new RuntimeException("Database warning {$warning['Code']} during $sql");
    }
}

function unicode_verify(PDO $pdo, string $table, array $order, array $expected): void
{
    foreach ($pdo->query("SHOW FULL COLUMNS FROM $table") as $column) {
        if ($column['Collation'] !== null && $column['Collation'] !== UNICODE_TARGET) {
            throw new RuntimeException("Unexpected collation on $table.{$column['Field']}");
        }
    }
    if (unicode_digest($pdo,$table,$order) !== $expected) throw new RuntimeException("Value or row count mismatch on $table");
}

function unicode_rehearse(PDO $pdo, string $source, array $order): array
{
    $expected = unicode_digest($pdo,$source,$order);
    // CREATE TEMPORARY TABLE cannot reproduce InnoDB FULLTEXT indexes.
    $copy = unicode_identifier('__unicode_check_' . bin2hex(random_bytes(10)));
    $pdo->exec("CREATE TABLE $copy LIKE $source");
    try {
        unicode_execute($pdo,"INSERT INTO $copy SELECT * FROM $source");
        unicode_execute($pdo,"ALTER TABLE $copy" . UNICODE_CONVERT);
        unicode_verify($pdo,$copy,$order,$expected);
    } finally {
        $pdo->exec("DROP TABLE $copy");
    }
    return $expected;
}

try {
    $pdo = db();
    $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $apply = array_slice($argv,1) === ['--apply', "--database=$database"];
    if (!$apply && !in_array(array_slice($argv,1), [[],['--check']],true)) {
        throw new InvalidArgumentException("Use --check or --apply --database=$database");
    }
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute(['unicode_'.sha1($database)]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Migration already running.');
    $lock->closeCursor();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("SET SESSION time_zone='+00:00'");
    $tables = unicode_inventory($pdo);
    $default = $pdo->query('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()')->fetchColumn();
    $pending = array_filter($tables,fn($t)=>$t['changes'] || $t['default'] !== UNICODE_TARGET);
    printf("%s (%s): %d tables, %d text columns. Target %s. Changes: %d tables, %d columns.\n",
        $database,$default,count($tables),array_sum(array_column($tables,'text')),UNICODE_TARGET,
        count($pending),array_sum(array_column($pending,'changes')));
    if (!$pending && $default === UNICODE_TARGET) exit;
    if ($pdo->query('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() OR UNIQUE_CONSTRAINT_SCHEMA=DATABASE()')->fetchColumn()) {
        throw new RuntimeException('Foreign keys detected. Review dependencies before conversion.');
    }
    $expected = [];
    foreach ($pending as $name=>$table) {
        if (!$table['order'] || $table['engine'] !== 'InnoDB') throw new RuntimeException("Review engine and primary key for $name.");
        echo "Checking $name ({$table['changes']} text columns)... ";
        $expected[$name] = unicode_rehearse($pdo,unicode_identifier($name),$table['order']);
        echo $expected[$name][0] . " rows verified\n";
    }
    if (!$apply) {
        echo "Rehearsal passed. Original tables unchanged. Pause writes before --apply --database=$database\n";
        exit;
    }
    $folder = storage_path('database-backups');
    if (!is_dir($folder) && !mkdir($folder,0700)) throw new RuntimeException('Cannot create backup folder.');
    $file = $folder . '/before-unicode-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.sql';
    backup_mysql(app_env(),$database,$file);
    echo "Backup: $file\n";
    foreach ($pending as $name=>$table) {
        $quoted = unicode_identifier($name);
        if (unicode_digest($pdo,$quoted,$table['order']) !== $expected[$name]) throw new RuntimeException("$name changed. Pause all writers.");
        echo "Converting $name... ";
        unicode_execute($pdo,"ALTER TABLE $quoted" . UNICODE_CONVERT);
        unicode_verify($pdo,$quoted,$table['order'],$expected[$name]);
        echo "verified\n";
    }
    unicode_execute($pdo,'ALTER DATABASE ' . unicode_identifier($database) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    foreach (unicode_inventory($pdo) as $name=>$table) {
        if ($table['changes'] || $table['default'] !== UNICODE_TARGET) throw new RuntimeException("Incomplete conversion of $name");
    }
    if ($pdo->query('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE()')->fetchColumn() !== UNICODE_TARGET) {
        throw new RuntimeException('Database default verification failed.');
    }
    echo "Verified database, table defaults and all character columns.\n";
} catch (Throwable $error) {
    fwrite(STDERR,"Stopped: " . $error->getMessage() . "\n");
    exit(1);
}
