<?php
// Run in the shop directory so WordPress plugins and globals stay out of accounting.
if (PHP_SAPI !== 'cli') exit(1);
ob_start(static fn()=> '');
[[$shopSchema,$shopPrefix],$shopBatch] = json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'cinius.shop';
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_URI']='/';
$_SERVER['REQUEST_METHOD']='GET';
define('DISABLE_WP_CRON',true);
define('WP_USE_THEMES',false);
require getcwd().'/wp-load.php';
if (!function_exists('wc_get_product') || DB_NAME!==$shopSchema || $wpdb->prefix!==$shopPrefix
    || !in_array(strtolower((string)parse_url(home_url(),PHP_URL_HOST)),['cinius.shop','www.cinius.shop'],true)
    || get_option('woocommerce_currency')!=='TRY') exit(1);

function accounting_save_price(array $row): bool
{
    $id = $row['id'];
    clean_post_cache($id);
    $product = wc_get_product($id);
    if (!$product || !$product->is_type('simple') || $product->get_status('edit')!=='publish') return false;
    foreach (['_sku','isbn','_isbn','_global_unique_id','_regular_price','_sale_price','_price','_sale_price_dates_from','_sale_price_dates_to'] as $key) {
        if (get_post_meta($id,$key,true)!==($row['meta'][$key] ?? '')) return false;
    }
    $price = (string)$row['book']['eder'];
    // WooCommerce clears a sale if the new regular price is at or below it.
    $sale = $row['meta']['_sale_price'] ?? '';
    if ($sale!=='' && (!is_numeric($sale) || (float)$sale >= (float)$price)) return false;
    $product->set_regular_price($price);
    $product->save();
    clean_post_cache($id);
    foreach (['_sale_price','_sale_price_dates_from','_sale_price_dates_to'] as $key) {
        if (get_post_meta($id,$key,true)!==($row['meta'][$key] ?? '')) return false;
    }
    return (float)get_post_meta($id,'_regular_price',true)===(float)$price;
}

$shopDone = [];
foreach ($shopBatch as $shopRow) {
    try {
        if (accounting_save_price($shopRow)) $shopDone[$shopRow['id']]=$shopRow['book']['ID'];
    } catch (Throwable $e) {
        error_log('cinius.shop price save failed for #'.$shopRow['id'].' ('.get_class($e).')');
    }
}
fwrite(STDOUT,json_encode(['done'=>$shopDone]));
