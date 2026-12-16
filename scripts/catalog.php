<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const CATALOG_HELP = <<<'HELP'
php scripts/catalog.php prices   --run=NAME [--apply]
php scripts/catalog.php retrieve --run=NAME
php scripts/catalog.php archive  --run=NAME [--ids=123,456 | --exclude=789] [--apply --confirm=TOKEN] [--limit=1]
php scripts/catalog.php update   --run=NAME [--ids=123,456 | --exclude=789] [--apply] [--limit=1]

Use one unique run name for this campaign. Repeating it resumes progress.
Prices, archive and update preview by default. Retrieve reads live product pages.
IDs are Paraşüt product IDs. Limit counts new jobs in this invocation.
Prices below 900 TL rise 25%, otherwise 20%, then round to nearest 10 TL.
Archive only targets unmapped cards with empty code AND barcode. Review the file first.
HELP;

if ($argc === 1 || in_array($argv[1], ['help','--help','-h'],true)) { echo CATALOG_HELP, "\n"; exit; }
umask(0077);
require_once __DIR__ . '/../app/bootstrap.php';
session_write_close();
require_once APP_ROOT . '/app/catalog_cli.php';

try {
    $action = $argv[1];
    $allowed = match ($action) {
        'prices'=>['apply'], 'retrieve'=>[],
        'archive'=>['apply','ids','exclude','limit','confirm'], 'update'=>['apply','ids','exclude','limit'],
        default=>throw new InvalidArgumentException(CATALOG_HELP),
    };
    $args = [];
    foreach (array_slice($argv,2) as $arg) {
        if (!preg_match('/^--([a-z]+)(?:=(.+))?$/D',$arg,$m) || isset($args[$m[1]])
            || !in_array($m[1], ['run',...$allowed],true) || ($m[1] === 'apply') === isset($m[2])) {
            throw new InvalidArgumentException("Invalid or duplicate option: $arg\n" . CATALOG_HELP);
        }
        $args[$m[1]] = $m[2] ?? true;
    }
    $run = $args['run'] ?? '';
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D',$run)) throw new InvalidArgumentException('Supply --run=NAME (letters, numbers, dash or underscore).');
    if (isset($args['limit']) && !preg_match('/^[1-9][0-9]{0,7}$/D',$args['limit'])) throw new InvalidArgumentException('Invalid --limit');
    if (isset($args['ids'],$args['exclude'])) throw new InvalidArgumentException('Choose either --ids or --exclude.');
    $selection = $args['ids'] ?? $args['exclude'] ?? null;
    if ($selection !== null && !preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D',$selection)) throw new InvalidArgumentException('Invalid ID list');
    $apply = isset($args['apply']);
    $root = storage_path('parasut/catalog');
    $dir = "$root/$run";
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Cannot create run directory.');
    $lock = fopen("$root/catalog.lock",'c+');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Another catalogue command is running.');
    $source = hash('sha256', json_encode([env_value('DB_HOST'),env_value('DB_PORT'),env_value('DB_DATABASE')]));
    if (!is_file("$dir/source.json")) catalog_write("$dir/source.json",[$source]);
    if (catalog_read("$dir/source.json") !== [$source]) throw new RuntimeException('Database changed since run started.');
    if ($action === 'prices') {
        catalog_prices(db(),$dir,$apply);
        exit;
    }
    if (!is_file(storage_path('parasut/state.enc')) || !is_file(storage_path('parasut/key'))) {
        throw new RuntimeException('Missing stored Paraşüt connection or key.');
    }
    [$company,$mappings] = parasut_state(function (&$state) {
        $company = parasut_company($state);
        return [$company,$state['products'][$company] ?? []];
    });
    if (!is_file("$dir/company.json")) catalog_write("$dir/company.json",[$company]);
    if (catalog_read("$dir/company.json") !== [$company]) throw new RuntimeException('Company changed since run started.');
    echo "Company $company, run $run\n";
    $request = fn(...$params)=>catalog_request($company,...$params);
    if ($action === 'retrieve') {
        catalog_retrieve($dir,$request);
        exit;
    }
    $remote = catalog_read("$dir/products.json");
    $books = [];
    foreach (db()->query('SELECT ID,kitapadi,barkod1,isbn,eder FROM asp_urun') as $book) $books[$book['ID']] = $book;
    if (!$books) throw new RuntimeException('Local catalogue is empty.');
    $plan = catalog_plan($books,$remote,$mappings);
    printf("Archive candidates %d, updates %d, review %d, unchanged %d, already archived %d\n",
        count($plan['archive']),count($plan['update']),count($plan['review']),$plan['unchanged'],$plan['archived']);
    $jobs = $plan[$action];
    if ($selection !== null) {
        $ids = explode(',',$selection);
        if (array_diff($ids,array_keys($jobs))) throw new RuntimeException('Requested ID outside eligible jobs.');
        $jobs = isset($args['ids']) ? array_intersect_key($jobs,array_flip($ids)) : array_diff_key($jobs,array_flip($ids));
    }
    $token = substr(hash('sha256',json_encode([$run,$company,$action,$jobs],JSON_THROW_ON_ERROR)),0,16);
    $file = "$dir/$action-$token.jsonl";
    if (!$apply) {
        foreach ([$file=>$jobs, "$dir/review.jsonl"=>$plan['review']] as $path=>$items) {
            $handle = fopen("$path.tmp",'wb');
            if (!$handle) throw new RuntimeException('Cannot open preview.');
            foreach ($items as $id=>$change) {
                $line = json_encode(['before'=>$remote[$id], 'proposal'=>$change],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
                if (fwrite($handle,$line) !== strlen($line)) throw new RuntimeException('Cannot write preview.');
            }
            if (!fclose($handle) || !rename("$path.tmp",$path)) throw new RuntimeException('Cannot finalize preview.');
        }
        echo count($jobs) . " proposed changes in $file\nUnresolved cards in $dir/review.jsonl\n";
        if ($action === 'archive' && $jobs) echo "After review add --apply --confirm=$token\n";
        exit;
    }
    if ($action === 'archive' && (!is_file($file) || !hash_equals($token,$args['confirm'] ?? ''))) {
        throw new RuntimeException('Preview and review the same selection first, then supply its --confirm token.');
    }
    catalog_push($dir,$action,$remote,$jobs,$request,(int)($args['limit'] ?? PHP_INT_MAX));
} catch (Throwable $e) {
    fwrite(STDERR,"Stopped: " . $e->getMessage() . "\n");
    exit(1);
}
