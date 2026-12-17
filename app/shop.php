<?php
declare(strict_types=1);
require_once __DIR__.'/catalog_matching.php';
require_once __DIR__.'/shop_books.php';

function shop_config(): array
{
    $schema = env_value('SHOP_DB_DATABASE','bitnami_wordpress');
    $prefix = env_value('SHOP_TABLE_PREFIX','wp_');
    foreach ([$schema,$prefix] as $name) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$name)) throw new InvalidArgumentException('Mağaza veritabanı ayarları geçersiz.');
    }
    return [$schema,$prefix];
}

function shop_products(PDO $db, int $limit, array $ids = [], ?array $index = null): array
{
    [$schema,$prefix] = shop_config();
    $t = "`$schema`.$prefix";
    $settings = $db->query("SELECT option_name,option_value FROM {$t}options WHERE option_name IN ('home','woocommerce_currency')")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!in_array(strtolower((string)parse_url($settings['home'] ?? '',PHP_URL_HOST)),['cinius.shop','www.cinius.shop'],true)
        || ($settings['woocommerce_currency'] ?? '') !== 'TRY') {
        throw new InvalidArgumentException('Mağaza adresi cinius.shop veya para birimi TRY değil. Ayarları kontrol edin.');
    }
    if (!in_array($limit,[0,50,100,250,500,1000],true)) throw new InvalidArgumentException('Geçersiz ürün aralığı.');
    $where = $ids ? ' AND ID IN ('.implode(',',array_map('intval',$ids)).')' : '';
    $sql = "SELECT ID,post_title,post_date FROM {$t}posts WHERE post_type='product' AND post_status='publish'
            $where ORDER BY post_date DESC,ID DESC".($limit ? " LIMIT $limit" : '');
    $items = [];
    foreach ($db->query($sql) as $row) {
        $items[$row['ID']] = ['id'=>(int)$row['ID'],'name'=>trim(html_entity_decode($row['post_title'],ENT_QUOTES|ENT_HTML5,'UTF-8')),
            'date'=>substr($row['post_date'],0,10),'type'=>'simple','meta'=>[]];
    }
    $import=$index!==null;
    $extra=$import ? ",'_thumbnail_id','writer','yazar','_yazar','publisher','yayinevi','subtitle','altbaslik','baskitarihi','baskiyeri','ceviren'" : '';
    $terms=$import ? ",t.name,x.taxonomy" : '';
    $types=$import ? "x.taxonomy IN ('product_type','pa_writer','pa_yazar','pa_publisher','pa_yayinevi','pa_printdate','pa_baski-tarihi',
        'pa_printplace','pa_baski-yeri','pa_translator','pa_cevirmen','pa_subtitle','pa_altbaslik','pa_pagecount','pa_format','pa_series')" : "x.taxonomy='product_type'";
    foreach (array_chunk(array_keys($items),400) as $chunk) {
        $list = implode(',',array_map('intval',$chunk));
        foreach ($db->query("SELECT r.object_id,t.slug $terms FROM {$t}term_relationships r JOIN {$t}term_taxonomy x ON x.term_taxonomy_id=r.term_taxonomy_id
            JOIN {$t}terms t ON t.term_id=x.term_id WHERE r.object_id IN ($list) AND $types ORDER BY r.object_id,t.term_id") as $row) {
            if (($row['taxonomy'] ?? 'product_type')==='product_type') $items[$row['object_id']]['type']=$row['slug'];
            else $items[$row['object_id']]['attributes'][$row['taxonomy']][]=$row['name'];
        }
        foreach ($db->query("SELECT post_id,meta_key,meta_value FROM {$t}postmeta WHERE post_id IN ($list)
            AND meta_key IN ('_sku','_global_unique_id','isbn','_isbn','_regular_price','_sale_price','_price','_sale_price_dates_from','_sale_price_dates_to' $extra) ORDER BY meta_id") as $row) {
            $item = &$items[$row['post_id']];
            if (isset($item['meta'][$row['meta_key']])) $item['duplicate']=true;
            $item['meta'][$row['meta_key']] = $row['meta_value'];
            unset($item);
        }
        if (!$import) continue;
        $new=[];
        foreach ($chunk as $id) {
            $codes=shop_codes($items[$id]['meta']);
            if (!$codes || isset($index['titles'][catalog_title_key($items[$id]['name'])])) continue;
            foreach ($codes as $code) if (isset($index['codes'][$code])) continue 2;
            $new[]=(int)$id;
        }
        if ($new) {
            $list=implode(',',$new);
            foreach ($db->query("SELECT ID,post_content,post_excerpt FROM {$t}posts WHERE ID IN ($list)") as $row) {
                $items[$row['ID']]['description']=shop_plain_text($row['post_content'] ?: (string)$row['post_excerpt']);
            }
        }
    }
    if ($import) shop_load_covers($db,$t,$items);
    return $items;
}

function shop_codes(array $meta): array
{
    $codes = [];
    foreach (['_global_unique_id','isbn','_isbn','_sku'] as $field) {
        $code = parasut_normalize_code((string)($meta[$field] ?? ''));
        if ($code !== '') $codes[] = $code;
    }
    return array_values(array_unique($codes));
}

function shop_preview(PDO $db, string $mode, int $limit, array $ids = []): array
{
    $index = catalog_index($db);
    $import=$mode==='import';
    $items = shop_products($db,$limit,$ids,$import ? $index : null);
    $people=null;
    $frequency = $coverIds = [];
    foreach ($items as $item) {
        foreach (shop_codes($item['meta']) as $code) {
            $frequency[$code] = ($frequency[$code] ?? 0)+1;
            if (!empty($item['cover'])) $coverIds += $index['codes'][$code] ?? [];
        }
    }
    $existing=book_covers($db,array_keys($coverIds));
    $charset = $db->query("SHOW FULL COLUMNS FROM asp_urun LIKE 'kitapadi'")->fetch()['Collation'];
    $rows = [];
    foreach ($items as $item) {
        $meta = $item['meta'];
        $codes = shop_codes($meta);
        $matches = [];
        $duplicate = false;
        foreach ($codes as $code) {
            $matches += $index['codes'][$code] ?? [];
            if ($frequency[$code]>1) $duplicate=true;
        }
        $book = count($matches)===1 ? $index['books'][array_key_first($matches)] : null;
        $cover=$item['cover'] ?? null;
        $prior=$book ? ($existing[$book['ID']] ?? null) : null;
        $details=null;
        if ($import && !$book && isset($item['description'])) {
            $people ??= shop_people($db);
            $details=shop_book_details($item,$people,str_starts_with($charset,'latin5'));
        }
        $title = $item['name'];
        if (str_starts_with($charset,'latin5')) $title = database_plain_punctuation($title);
        $regular = $meta['_regular_price'] ?? '';
        $sale = ($meta['_sale_price'] ?? '') !== '' || !empty($meta['_sale_price_dates_from']) || !empty($meta['_sale_price_dates_to']);
        $reason = match(true) {
            $item['type']!=='simple'=>'Basit ürün değil',
            isset($item['duplicate'])=>'Tekrarlanan mağaza alanı',
            count($matches)>1=>'Birden fazla stok kartı',
            $duplicate=>'Mağazada tekrarlanan kod',
            $import && $book && !$cover=>'Stokta var · kapak yok',
            $import && $book && $cover===$prior=>'Kapak güncel',
            $import && $book=>'',
            $mode==='import' && isset($index['titles'][catalog_title_key($title)])=>'Aynı ad stokta var',
            !$codes=>'Kod yok',
            $mode==='prices' && !$book=>'Stokta bulunamadı',
            $mode==='prices' && (float)$book['eder']<=0=>'Stok fiyatı geçersiz',
            $mode==='prices' && is_numeric($regular) && (float)$regular===(float)$book['eder']=>'Liste fiyatı aynı',
            $mode==='prices' && ($meta['_sale_price'] ?? '')!==''
                && (!is_numeric($meta['_sale_price']) || (float)$meta['_sale_price']>=(float)$book['eder'])=>'İndirimli fiyat yeni liste fiyatıyla uyumsuz',
            $mode==='import' && (!is_numeric($regular) || (float)$regular<=0 || (float)$regular>9999.99 || round((float)$regular,2)!==(float)$regular)=>'Liste fiyatı geçersiz',
            $mode==='import' && ($title==='' || mb_strlen($title)>145 || count($codes)>2 || preg_grep('/^[A-Z0-9._\/]{1,15}$/D',$codes,PREG_GREP_INVERT))=>'Ad veya kod stok alanına uygun değil',
            $mode==='import' && str_starts_with($charset,'latin5') && mb_convert_encoding(mb_convert_encoding($title,'ISO-8859-9','UTF-8'),'UTF-8','ISO-8859-9')!==$title=>'Ad karakter setine uygun değil',
            default=>'',
        };
        $rows[] = ['id'=>$item['id'],'name'=>$title,'date'=>$item['date'],'codes'=>$codes,'regular'=>$regular,
            'sale'=>$sale,'book'=>$book,'reason'=>$reason,'meta'=>$meta,
            'cover'=>$cover,'details'=>$details,'coverOnly'=>$import && $book!==null,
            'token'=>$reason==='' ? catalog_token([$mode,$item,$book,$prior,$details]) : null];
    }
    return $rows;
}

function shop_write_prices(array $rows): array
{
    $root = env_value('SHOP_WP_PATH','/var/www/cinius.shop');
    $php = env_value('SHOP_PHP',is_executable('/opt/bitnami/php/bin/php')?'/opt/bitnami/php/bin/php':'/usr/bin/php');
    if (!function_exists('proc_open') || !is_executable($php) || !is_readable($root.'/wp-load.php')) {
        throw new InvalidArgumentException('SHOP_WP_PATH, SHOP_PHP ve proc_open erişimini kontrol edin.');
    }
    $input = json_encode([shop_config(),$rows],JSON_THROW_ON_ERROR);
    $null = PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open([$php,__DIR__.'/shop_worker.php'],[['pipe','r'],['pipe','w'],['file',$null,'a']],$pipes,$root);
    if (!$proc) throw new InvalidArgumentException('WordPress başlatılamadı.');
    fwrite($pipes[0],$input);
    fclose($pipes[0]);
    $result = json_decode(stream_get_contents($pipes[1]),true);
    fclose($pipes[1]);
    if (proc_close($proc)!==0 || !isset($result['done'])) {
        throw new InvalidArgumentException('WordPress doğrulanamadı. Mağaza ayarlarını kontrol edip önizlemeyi yenileyin.');
    }
    return $result['done'];
}

function shop_apply(PDO $db, string $mode, array $selected, array $authors=[]): array
{
    if (!$selected || count($selected)>25) throw new InvalidArgumentException('1–25 ürün seçin.');
    foreach ($selected as $id=>$token) {
        if (!is_int($id) || $id<=0 || !is_string($token)) throw new InvalidArgumentException('Geçersiz seçim.');
    }
    if ((int)$db->query("SELECT GET_LOCK('cinius.shop.catalog',3)")->fetchColumn()!==1) {
        throw new InvalidArgumentException('Başka bir aktarım sürüyor. Tekrar deneyin.');
    }
    try {
        if ($mode==='import') {
            ensure_book_covers($db);
            $db->beginTransaction();
        }
        $rows = shop_preview($db,$mode,0,array_keys($selected));
        $done = $pending = $titles = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if (!$row['token'] || !hash_equals($row['token'],$selected[$id])) continue;
            if ($mode==='prices') {
                $pending[] = $row;
                continue;
            }
            if ($row['coverOnly']) {
                $done[$id]=(int)$row['book']['ID'];
            } else {
                $key = catalog_title_key($row['name']);
                if (isset($titles[$key])) continue;
                $titles[$key]=true;
                $author=$authors[$id] ?? $row['details']['author']['id'] ?? 0;
                if (!is_int($author) || $author<0) throw new InvalidArgumentException('Geçersiz yazar.');
                $done[$id]=shop_insert_book($db,$row,$author);
            }
            if ($row['cover']) shop_store_cover($db,$done[$id],$id,$row['cover']);
        }
        if ($mode==='import') $db->commit();
        elseif ($pending) $done = shop_write_prices($pending);
        foreach ($rows as $row) {
            $id = $row['id'];
            if (isset($done[$id]) && $row['coverOnly']) audit_log('shop_cover','asp_urun',$done[$id],['shop'=>$id]);
            elseif (isset($done[$id])) audit_log('shop_'.$mode,'asp_urun',$done[$id],['shop'=>$id,'regular'=>$row['regular'],
                'sale'=>$row['meta']['_sale_price'] ?? null,'new'=>$row['book']['eder'] ?? $row['regular']]);
        }
        return ['done'=>array_keys($done)];
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->query("SELECT RELEASE_LOCK('cinius.shop.catalog')");
    }
}
