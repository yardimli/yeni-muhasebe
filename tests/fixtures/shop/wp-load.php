<?php
if (PHP_SAPI!=='cli') exit(1);
define('DB_NAME',$shopSchema);
$wpdb=(object)['prefix'=>'testing_shop_'];
function home_url() { return 'https://cinius.shop'; }
function get_option($key) { return 'TRY'; }
function clean_post_cache($id) {}
function get_post_meta($id,$key,$single) { return $GLOBALS['savedMeta'][$key] ?? ''; }
$savedMeta = ['_sku'=>'456','_regular_price'=>'55','_sale_price'=>'30','_price'=>'30','_sale_price_dates_to'=>'1999999999'];
function wc_get_product($id) {
    return new class {
        private array $changes=[];
        function is_type($type) { return $type==='simple'; }
        function get_status($context) { return 'publish'; }
        function set_regular_price($v) { $this->changes['_regular_price']=$v; }
        function save() {
            if (array_keys($this->changes)!==['_regular_price']) throw new RuntimeException();
            $GLOBALS['savedMeta']=$this->changes+$GLOBALS['savedMeta'];
        }
    };
}
