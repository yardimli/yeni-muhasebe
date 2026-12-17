<?php
declare(strict_types=1);

$catalog = require __DIR__ . '/../app/business_reports.php';
$index = file_get_contents(__DIR__ . '/../public/index.php');
$javascript = file_get_contents(__DIR__ . '/../public/assets/app.js');

$reports = array_merge(...array_values($catalog));
if (count($catalog) !== 6 || count($reports) !== 31) throw new RuntimeException('Grouped report catalog is incomplete.');
foreach (['business_report','data-grouping','data-preset','data-start','data-end','data-chart','data-chart-toggle','chartExpanded:false','data-export','data-print','openBusinessReport','loadBusinessReport'] as $contract) {
    if (!str_contains($javascript, $contract)) throw new RuntimeException("Missing report UI contract: $contract");
}
foreach (['current_month','last_month','last_3_months','this_year','last_year','custom'] as $preset) {
    if (!str_contains($javascript, "value=\"$preset\"")) throw new RuntimeException("Missing range preset: $preset");
}
const APP_ROOT = __DIR__.'/..';
require APP_ROOT.'/app/access.php';
$entries = menu_catalog()['Raporlar'] ?? [];
if (!str_contains($index, 'report-submenu') || !str_contains($index, 'foreach (menu_catalog() as $group => $items)')) {
    throw new RuntimeException('Nested Reports menu is missing.');
}
foreach ($catalog as $group=>$items) foreach ($items as $id=>$label) {
    if (($entries['report:'.$id]['subgroup'] ?? null)!==$group) throw new RuntimeException('Missing report '.$id);
}
if (isset($entries['stock:export']) || (menu_catalog()['Stok']['stock:export']['attribute'] ?? null)!=='data-open-stock-export'
    || !can_access('stock:export',['role'=>'administrator'])
    || !can_access('stock:export',['role'=>'user','permissions'=>['menu:Stok','stock:export']])
    || can_access('stock:export',['role'=>'user','permissions'=>['menu:Stok','table:asp_urun']])
    || can_access('stock:export',['role'=>'user','permissions'=>['stock:export']])) {
    throw new RuntimeException('Stock export permissions or placement incorrect.');
}

echo "Business report UI contract smoke test passed: 6 groups, 31 reports.\n";
