<?php
declare(strict_types=1);
require __DIR__.'/../app/bootstrap.php';
require_permission('stock:export');
require APP_ROOT.'/app/stock_export.php';
try {
    if ($_SERVER['REQUEST_METHOD']==='GET') json_response(stock_options(db()));
    if ($_SERVER['REQUEST_METHOD']!=='POST') json_response(['error'=>'POST gerekli.'],405);
    verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    session_write_close();
    $input=request_json();
    $selection=stock_selection($input);
    if (empty($input['download'])) json_response(stock_preview(db(),$selection));
    require APP_ROOT.'/app/stock_workbook.php';
    $file=tempnam(sys_get_temp_dir(),'stock-');
    if (!$file) throw new RuntimeException('Geçici dosya açılamadı.');
    register_shutdown_function(static function() use ($file){ if (is_file($file)) unlink($file); });
    stock_workbook($file,$selection['fields'],stock_rows(db(),$selection,false));
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="stok-kartlari-'.date('Y-m-d').'.xlsx"');
    header('Content-Length: '.filesize($file));
    readfile($file);
} catch (InvalidArgumentException $e) {
    json_response(['error'=>$e->getMessage()],422);
} catch (Throwable $e) {
    error_log($e->__toString());
    json_response(['error'=>'Stok listesi hazırlanamadı.'],500);
}
