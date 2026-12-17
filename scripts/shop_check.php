<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
define('ACCOUNTING_SCHEMA_MAINTENANCE',true);
require __DIR__.'/../app/bootstrap.php';
require APP_ROOT.'/app/shop.php';

try {
    [$schema,$prefix] = shop_config();
    echo "Checking $schema / $prefix on the accounting MySQL server.\n";
    $rows = shop_preview(db(),'import',50);
    $coded = count(array_filter(array_column($rows,'codes')));
    $new = count(array_filter($rows,fn($r)=>$r['token'] && !$r['coverOnly']));
    $covers = count(array_filter(array_column($rows,'cover')));
    $updates = count(array_filter($rows,fn($r)=>$r['token'] && $r['coverOnly']));
    echo count($rows)." published products sampled, $coded with codes, $new new books eligible for import.\n";
    echo "$covers covers found, $updates existing stock cards eligible for cover updates.\n";
    echo "Checking cinius.shop with an empty batch.\n";
    shop_write_prices([]);
    echo "Shop ready. No products requested for update or import.\n";
} catch (Throwable $error) {
    fwrite(STDERR,($error instanceof InvalidArgumentException ? $error->getMessage() :
        'Check SHOP_DB_DATABASE, SHOP_TABLE_PREFIX and SELECT grants. Error '.$error->getCode()).PHP_EOL);
    exit(1);
}
