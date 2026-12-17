<?php
declare(strict_types=1);
// The fixture tables shadow accounting tables only on this connection.
require __DIR__.'/../app/shop.php';
$config = parse_ini_file(__DIR__.'/../.env',false,INI_SCANNER_RAW);
function env_value($key,$default=null) {
    global $config;
    return ['SHOP_DB_DATABASE'=>$config['DB_DATABASE'],'SHOP_TABLE_PREFIX'=>'testing_shop_',
        'SHOP_WP_PATH'=>__DIR__.'/fixtures/shop','SHOP_PHP'=>PHP_BINARY][$key] ?? $default;
}
function audit_log(...$args) {}
function check_shop(bool $ok): void {
    if (!$ok) throw new RuntimeException('Failed at line '.debug_backtrace()[0]['line']);
}
$db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',$config['DB_HOST'],$config['DB_PORT'] ?? 3306,$config['DB_DATABASE']),
    $config['DB_USERNAME'],$config['DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach ([
    'asp_urun'=>'ID int primary key auto_increment, kitapadi varchar(145), isbn varchar(15), barkod1 varchar(15), eder double(6,2), indirim int,kdv int,fiyatKDVDahil int,urunGrupID int,eklemeTarihi datetime,sonGuncelleme datetime,CinYazarID int,altbaslik varchar(145),baskitarihi varchar(25),baskiyeri varchar(35),ceviren varchar(145),aciklama text,ureticiID int default 1',
    'shop_book_covers'=>'product_id int primary key,shop_id int,thumbnail text,original text',
    'adresdefteri'=>'ID int primary key,FirmaAd varchar(145),Ad varchar(80),Soyad varchar(80),gizle int default 0',
    'ureticiler'=>'ID int primary key,uretici varchar(145)',
    'faturabaslik'=>'ID int primary key,faturaNo varchar(12),FaturaTarih date',
    'faturadetay'=>'ID int primary key,faturaID int,urunID int,urunAD varchar(100),urunBarKod varchar(15),miktar int',
    'testing_shop_options'=>'option_name varchar(80),option_value varchar(100)',
    'testing_shop_posts'=>'ID int primary key,post_type varchar(20),post_status varchar(20),post_title varchar(120),post_date date,post_content text,post_excerpt text',
    'testing_shop_postmeta'=>'meta_id int primary key auto_increment,post_id int,meta_key varchar(50),meta_value varchar(50)',
    'testing_shop_term_relationships'=>'object_id int,term_taxonomy_id int',
    'testing_shop_term_taxonomy'=>'term_taxonomy_id int,term_id int,taxonomy varchar(20)',
    'testing_shop_terms'=>'term_id int,slug varchar(20),name varchar(100)'
] as $name=>$cols) $db->exec("CREATE TEMPORARY TABLE $name ($cols) ENGINE=InnoDB DEFAULT CHARSET=latin5");
$db->exec("INSERT INTO testing_shop_options VALUES('home','https://cinius.shop'),('woocommerce_currency','TRY')");
$db->exec("INSERT INTO asp_urun (ID,kitapadi,isbn,barkod1,eder) VALUES(1,'One','12-3','123',55),(2,'Two','','123',30),(3,'Three','456','',55)");
for ($i=1;$i<=51;$i++) $db->exec("INSERT INTO testing_shop_posts VALUES($i,'product','publish','Title $i','2026-02-10','<p>Description</p>','')");
$db->exec("INSERT INTO adresdefteri VALUES (7,'','Ayşe','Işık',0),(8,'Other','','',0)");
$db->exec("INSERT INTO testing_shop_terms VALUES (1,'writer','Ayşe Işık'),(2,'date','2024')");
$db->exec("INSERT INTO testing_shop_term_taxonomy VALUES(1,1,'pa_writer'),(2,2,'pa_printdate')");
$db->exec("INSERT INTO testing_shop_term_relationships VALUES(49,1),(49,2)");
$db->exec("INSERT INTO testing_shop_postmeta (post_id,meta_key,meta_value) VALUES
 (50,'_thumbnail_id','99'),(49,'_thumbnail_id','99'),(99,'_wp_attached_file','2026/01/cover book.jpg')");
$db->exec("INSERT INTO testing_shop_postmeta (post_id,meta_key,meta_value) VALUES
 (51,'_sku','123'),(50,'_sku','456'),(50,'_regular_price','55'),(50,'_price','30'),(50,'_sale_price','30'),
 (50,'_sale_price_dates_to','1999999999'),(49,'_sku','789'),(49,'_regular_price','85'),(49,'_sale_price','20'),(48,'_sku','888'),(48,'_regular_price','98')");
$plan = shop_preview($db,'import',50);
$urls=shop_cover_urls('2026/01/cover book.jpg',serialize(['sizes'=>['medium'=>['file'=>'cover book-200x300.jpg']]]));
check_shop(str_ends_with($urls['thumbnail'],'/2026/01/cover%20book-200x300.jpg'));
check_shop(shop_cover_urls('../outside.png','')===null);
check_shop(count($plan)===50 && $plan[49]['id']===2 && !$plan[0]['token'] && $plan[1]['coverOnly'] && $plan[1]['token']);
check_shop($plan[2]['details']['author']['id']===7);
check_shop(shop_apply($db,'import',[50=>$plan[1]['token']],[50=>8])['done']===[50]);
check_shop(book_covers($db,[3])[3]['original']==='https://cinius.shop/wp-content/uploads/2026/01/cover%20book.jpg');
check_shop(!$db->query("SELECT COUNT(*) FROM asp_urun WHERE ID=3 AND (CinYazarID IS NOT NULL OR kitapadi<>'Three' OR eder<>55)")->fetchColumn());
check_shop(!shop_preview($db,'import',50)[1]['token']);
$db->exec("UPDATE testing_shop_postmeta SET meta_value='new.jpg' WHERE post_id=99");
$fresh=shop_preview($db,'import',50);
check_shop(shop_apply($db,'import',[50=>$fresh[1]['token']])['done']===[50]);
check_shop(str_ends_with(book_covers($db,[3])[3]['original'],'/new.jpg'));
check_shop(shop_apply($db,'import',[49=>$plan[2]['token']])['done']===[]);
$plan=$fresh;
$prices = shop_preview($db,'prices',0);
check_shop(!$prices[1]['token'] && $prices[1]['reason']==='Liste fiyatı aynı');
$db->exec('UPDATE asp_urun SET eder=30 WHERE ID=3');
$conflict=shop_preview($db,'prices',0)[1];
check_shop(!$conflict['token'] && str_contains($conflict['reason'],'uyumsuz'));
check_shop(shop_write_prices([$conflict])===[]);
$db->exec('UPDATE asp_urun SET eder=70 WHERE ID=3');
$prices = shop_preview($db,'prices',0);
check_shop(count($prices)===51 && !$prices[0]['token'] && $prices[1]['sale'] && $prices[1]['token'] && !$prices[2]['token']);
check_shop(shop_apply($db,'prices',[50=>$prices[1]['token']])['done']===[50]);
$prices[1]['meta']['_sku']='changed';
check_shop(shop_write_prices([$prices[1]])===[]);
$db->exec("UPDATE testing_shop_postmeta SET meta_value='99' WHERE post_id=48 AND meta_key='_regular_price'");
$batch = [49=>$plan[2]['token'],48=>$plan[3]['token']];
check_shop(shop_apply($db,'import',$batch)['done']===[49]);
check_shop(shop_apply($db,'import',$batch)['done']===[]);
check_shop((int)$db->query("SELECT COUNT(*) FROM asp_urun WHERE barkod1='789' AND eder=85 AND indirim=0")->fetchColumn()===1);
check_shop((int)$db->query("SELECT COUNT(*) FROM asp_urun WHERE CinYazarID=7 AND baskitarihi='2024' AND aciklama='Description'")->fetchColumn()===1);
check_shop(isset(book_covers($db,[4])[4]));
$plan=shop_preview($db,'import',50);
check_shop(shop_apply($db,'import',[48=>$plan[3]['token']],[48=>8])['done']===[48]);
check_shop((int)$db->query("SELECT CinYazarID FROM asp_urun WHERE barkod1='888'")->fetchColumn()===8);
$db->exec("INSERT INTO adresdefteri VALUES (9,'Ayşe Işık','','',0)");
$db->exec("INSERT INTO testing_shop_postmeta (post_id,meta_key,meta_value) VALUES (47,'_sku','555'),(47,'_regular_price','42')");
$db->exec("INSERT INTO testing_shop_term_relationships VALUES(47,1)");
$unknown=shop_preview($db,'import',50)[4];
check_shop($unknown['details']['author']===null);
check_shop(shop_apply($db,'import',[47=>$unknown['token']])['done']===[47]);
check_shop($db->query("SELECT CinYazarID FROM asp_urun WHERE barkod1='555'")->fetchColumn()===0);
$db->exec("INSERT INTO faturabaslik VALUES(1,'F1','2026-03-03'),(2,'F2','2025-02-01')");
$db->exec("INSERT INTO faturadetay VALUES(1,1,1,'One','123',2),(2,1,1,'One','123',2),(3,2,2,'Two','123',3),(4,2,999,'Unknown','123',7)");
check_shop(catalog_unlinked($db,1,'Unknown')['rows'][0]['matches']===2);
$books = catalog_candidates($db,4,'')['candidates'];
check_shop(count($books)===2 && $books[0]['count']===1 && $books[0]['latest']==='2026-03-03');
catalog_link($db,4,2,$books[1]['token']);
check_shop(catalog_unlinked($db,1,'')['total']===0 && (int)$db->query('SELECT miktar FROM faturadetay WHERE ID=4 AND urunID=2')->fetchColumn()===7);
$db->exec("UPDATE testing_shop_options SET option_value='https://wrong.example' WHERE option_name='home'");
try { shop_products($db,50); check_shop(false); } catch (InvalidArgumentException $e) {}
echo "Shop and invoice matching fixtures passed.\n";
