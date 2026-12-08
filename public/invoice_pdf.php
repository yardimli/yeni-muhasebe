<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/invoice_pdf_service.php';
require_auth();
require_permission('table:faturabaslik');
$id = max(0, (int)($_GET['id'] ?? 0));
$statement = db()->prepare('SELECT ID FROM faturabaslik WHERE ID=?');
$statement->execute([$id]);
$path = storage_path('invoice-pdfs/' . $id . '.pdf');
if (!$statement->fetchColumn() || !is_file($path)) { http_response_code(404); exit('PDF bulunamadı.'); }
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="invoice-' . $id . '.pdf"');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: sandbox');
header('Content-Length: ' . filesize($path));
readfile($path);
