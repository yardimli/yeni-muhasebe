<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

const MATCH_HELP = "php scripts/match_parasut_invoices.php [--invoice=LOCAL_ID] [--all] [--apply]\n"
    ."Preview by default. --all prints every proposed link instead of 10 examples.\n"
    ."--apply updates only unresolved product IDs on marked Paraşüt invoices.\n";
$invoice=null;
$apply=$all=false;
foreach (array_slice($argv,1) as $arg) {
    if ($arg==='--help' || $arg==='-h') { echo MATCH_HELP; exit; }
    elseif ($arg==='--apply') $apply=true;
    elseif ($arg==='--all') $all=true;
    elseif ($invoice===null && preg_match('/^--invoice=([1-9][0-9]{0,9})$/D',$arg,$m)) $invoice=(int)$m[1];
    else { fwrite(STDERR,MATCH_HELP); exit(2); }
}

umask(0077);
define('ACCOUNTING_SCHEMA_MAINTENANCE',true);
require __DIR__.'/../app/bootstrap.php';
session_write_close();
require APP_ROOT.'/app/parasut_repair.php';

try {
    $db=db();
    $plan=parasut_repair_plan($db,$invoice);
    $changes=$plan['changes'];
    $skip=$plan['skipped'];
    echo ($apply?'Apply':'Preview').' · '.$db->query('SELECT DATABASE()')->fetchColumn().' · '.($invoice ? "local invoice #$invoice" : 'all marked Paraşüt invoices').PHP_EOL;
    printf("%d unresolved lines, %d unique matches, %d ambiguous/conflicting, %d without code, %d unknown code.\n",
        count($changes)+array_sum($skip),count($changes),$skip['ambiguous'],$skip['no_code'],$skip['not_found']);
    foreach ($changes as $i=>$change) {
        if (!$all && $i>=10) { echo "Use --all to display remaining matches.\n"; break; }
        printf("Invoice #%d · line #%d · %s -> product #%d\n",$change['invoice'],$change['line'],json_encode($change['code']),$change['new']);
    }
    if (!$changes) { echo "Nothing to update.\n"; exit; }
    if (!$apply) { echo "Preview only. Add --apply to save.\n"; exit; }
    $path=storage_path('parasut-links-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json');
    $json=json_encode($changes,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
    if (file_put_contents($path,$json,LOCK_EX)!==strlen($json)) throw new RuntimeException('Could not save backup.');
    echo "Pre-update link backup: $path\n";
    parasut_repair_apply($db,$changes);
    echo count($changes)." invoice lines linked.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Stopped: ".$e->getMessage().PHP_EOL);
    exit(1);
}
