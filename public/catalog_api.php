<?php
declare(strict_types=1);
require_once __DIR__.'/../app/bootstrap.php';
require_auth();
$mode = (string)($_GET['mode'] ?? '');
$rights = ['links'=>'invoice:products','prices'=>'shop:prices','import'=>'shop:import'];
if (!isset($rights[$mode])) json_response(['error'=>'Geçersiz işlem.'],400);
require_permission($rights[$mode]);
require_once APP_ROOT.'/app/shop.php';

try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        $body = json_decode(file_get_contents('php://input'),true);
        if ($mode==='links') {
            catalog_link(db(),(int)($body['id'] ?? 0),(int)($body['product'] ?? 0),(string)($body['token'] ?? ''));
            json_response(['ok'=>true]);
        }
        json_response(shop_apply(db(),$mode,(array)($body['selected'] ?? []),(array)($body['authors'] ?? [])));
    }
    if ($_SERVER['REQUEST_METHOD']!=='GET') json_response(['error'=>'Geçersiz istek.'],405);
    if ($mode==='links') {
        $search = trim((string)($_GET['q'] ?? ''));
        json_response(isset($_GET['line']) ? catalog_candidates(db(),(int)$_GET['line'],$search)
            : catalog_unlinked(db(),(int)($_GET['page'] ?? 1),$search));
    }
    $limit = $mode==='prices' ? 0 : filter_var($_GET['limit'] ?? 50,FILTER_VALIDATE_INT);
    if ($limit===false) throw new InvalidArgumentException('Geçersiz ürün aralığı.');
    $rows = shop_preview(db(),$mode,$limit);
    foreach ($rows as &$row) {
        unset($row['meta']);
        if ($row['details']) unset($row['details']['aciklama']);
    }
    json_response(['rows'=>$rows]);
} catch (InvalidArgumentException $e) {
    json_response(['error'=>$e->getMessage()],422);
} catch (Throwable $e) {
    error_log('Catalog '.$mode.' '.get_class($e).' '.$e->getCode().' at '.$e->getFile().':'.$e->getLine());
    json_response(['error'=>$mode==='links'?'Fatura satırı işlemi başarısız.':'İşlem tamamlanamadı. Mağaza veritabanını, tablo önekini ve erişim izinlerini kontrol edin.'],500);
}
