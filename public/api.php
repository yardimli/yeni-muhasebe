<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once APP_ROOT . '/app/database_text.php';
require_once APP_ROOT . '/app/book_covers.php';
$schema = require APP_ROOT . '/app/schema.php';
$relationships = require APP_ROOT . '/app/relationships.php';
require APP_ROOT . '/app/report_service.php';
require APP_ROOT . '/app/delete_service.php';
require APP_ROOT . '/app/product_metrics.php';
require APP_ROOT . '/app/cari_statement.php';
require APP_ROOT . '/app/invoice_service.php';
require APP_ROOT . '/app/invoice_pdf_service.php';
require_auth();

function quoted_identifier(string $identifier): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
        throw new InvalidArgumentException('Invalid database identifier.');
    }
    return '`' . $identifier . '`';
}

function table_config(array $schema, string $table): array
{
    if (!isset($schema[$table])) {
        json_response(['error' => 'Unknown or unavailable section.'], 404);
    }
    if (($_GET['action'] ?? '') !== 'lookup' || !can_lookup($table, (string)($_GET['label'] ?? ''))) require_permission('table:' . $table);
    return $schema[$table];
}

function table_columns(string $table): array
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $statement = db()->query('SHOW FULL COLUMNS FROM ' . quoted_identifier($table));
        $cache[$table] = $statement->fetchAll();
    }
    return $cache[$table];
}

function column_map(string $table): array
{
    $map = [];
    foreach (table_columns($table) as $column) {
        $map[$column['Field']] = $column;
    }
    return $map;
}

function normalized_value(mixed $value, array $column): mixed
{
    if ($value === '' && $column['Null'] === 'YES') {
        return null;
    }
    if (is_string($value) && preg_match('/^(datetime|timestamp)/i', $column['Type'])) {
        return str_replace('T', ' ', $value);
    }
    return $value;
}

function fetch_record(string $table, int $id): ?array
{
    $statement = db()->prepare('SELECT * FROM ' . quoted_identifier($table) . ' WHERE `ID` = ? LIMIT 1');
    $statement->execute([$id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

$action = (string) ($_GET['action'] ?? '');
$table = (string) ($_GET['table'] ?? '');

try {
    if ($action === 'catalog') {
        $catalog = [];
        foreach ($schema as $name => $config) {
            if (!can_access('table:' . $name)) continue;
            $catalog[$name] = ['label' => $config['label'], 'group' => $config['group']];
        }
        json_response(['tables' => $catalog, 'csrf' => csrf_token()]);
    }

    if (in_array($action, ['settings', 'save_settings'], true)) require_permission('settings:currency');

    if ($action === 'settings' && (string) ($_GET['section'] ?? '') === 'currency') {
        json_response([
            'currency' => setting_get('default_currency', 'TL'),
            'options' => currency_options(),
        ]);
    }

    if ($action === 'save_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        $payload = request_json();
        if (($payload['section'] ?? '') !== 'currency') {
            json_response(['error' => 'Bilinmeyen ayar bölümü.'], 422);
        }
        $currency = strtoupper(trim((string) ($payload['currency'] ?? '')));
        $allowed = array_column(currency_options(), 'value');
        if (!in_array($currency, $allowed, true)) {
            json_response(['error' => 'Geçerli bir para birimi seçin.'], 422);
        }
        setting_set('default_currency', $currency);
        audit_log('update_settings', 'app_settings', 'default_currency', ['value' => $currency]);
        json_response(['saved' => true, 'currency' => $currency]);
    }

    if ($action === 'business_report') {
        $reportId = (string) ($_GET['report'] ?? '');
        require_permission('report:' . $reportId);
        $grouping = (string) ($_GET['grouping'] ?? 'monthly');
        $range = business_report_range(
            (string) ($_GET['preset'] ?? 'this_year'),
            isset($_GET['start']) ? (string) $_GET['start'] : null,
            isset($_GET['end']) ? (string) $_GET['end'] : null
        );
        json_response(business_report_run(
            $reportId,
            $grouping,
            $range,
            max(1, (int) ($_GET['page'] ?? 1)),
            (int) ($_GET['per_page'] ?? 250),
            (string) ($_GET['sort'] ?? ''),
            (string) ($_GET['dir'] ?? 'asc')
        ));
    }

    if ($action === 'report') {
        $report = (string) ($_GET['report'] ?? '');
        require_permission('table:' . ($report === 'product_sales' ? 'asp_urun' : 'adresdefteri'));
        if (!in_array($report, ['product_sales', 'author_sales', 'cari_statement'], true)) {
            json_response(['error' => 'Unknown relationship report.'], 404);
        }
        $recordId = max(0, (int) ($_GET['id'] ?? 0));
        if ($recordId < 1) {
            json_response(['error' => 'A valid related record ID is required.'], 422);
        }
        $allowedPageSizes = [50, 100, 250, 500, 1000];
        $requestedPageSize = (int) ($_GET['per_page'] ?? 250);
        $perPage = in_array($requestedPageSize, $allowedPageSizes, true) ? $requestedPageSize : 250;
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $offset = ($page - 1) * $perPage;
        $direction = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $query = trim((string) ($_GET['q'] ?? ''));
        if ($report === 'cari_statement') {
            if (!can_view_cari_statement()) json_response(['error'=>'Cari ekstre için finansal işlem yetkileri gerekli.'],403);
            json_response(cari_statement($recordId,$page,$perPage,(string)($_GET['sort'] ?? 'Tarih'),$direction,$query));
        }
        $columnsForReport = ['ID','faturaNo','FaturaTarih','Musteri','urunAD','FaturaTuru','miktar','urunEder','urunIndirim','urunKDV','urunKDVsizToplam','SatirToplami'];
        $sort = (string) ($_GET['sort'] ?? 'FaturaTarih');
        if (!in_array($sort, $columnsForReport, true)) {
            $sort = 'FaturaTarih';
        }
        $relationCondition = $report === 'product_sales' ? 'fd.`urunID` = ?' : 'u.`CinYazarID` = ?';
        $authorCopy = 'NOT (' . business_report_author_copy_condition() . ')';
        $where = " WHERE $relationCondition AND fb.`FaturaTuru` IN (1, 2)";
        $params = [$recordId];
        if ($query !== '') {
            $fields = ['fb.faturaNo','fb.AliciAd','a.FirmaAd','fd.urunAD','u.kitapadi'];
            $where .= ' AND (' . implode(' OR ', array_map('database_like', $fields)) . ')';
            array_push($params, ...array_fill(0, count($fields), '%' . database_plain_punctuation($query) . '%'));
        }
        $from = ' FROM `faturadetay` fd
            LEFT JOIN `faturabaslik` fb ON fb.`ID` = fd.`faturaID`
            LEFT JOIN `faturaturleri` ft ON ft.`ID` = fb.`FaturaTuru`
            LEFT JOIN `adresdefteri` a ON a.`ID` = CAST(fb.`MusteriID` AS UNSIGNED)
            LEFT JOIN `asp_urun` u ON u.`ID` = fd.`urunID`';
        $lineTotal = business_report_line_total('fd');
        $select = "SELECT
            fd.`ID`, fb.`ID` AS `__faturaID`, fb.`faturaNo`, fb.`FaturaTarih`,
            CASE
                WHEN CAST(fb.`MusteriID` AS UNSIGNED) > 0 AND a.`ID` IS NULL THEN CONVERT(CONCAT('Silinmiş kayıt (#', fb.`MusteriID`, ')') USING utf8mb4)
                ELSE COALESCE(
                    NULLIF(CONVERT(a.`FirmaAd` USING utf8mb4), ''),
                    NULLIF(CONVERT(CONCAT_WS(' ', a.`Ad`, a.`Soyad`) USING utf8mb4), ''),
                    NULLIF(CONVERT(fb.`AliciAd` USING utf8mb4), ''),
                    CONVERT('—' USING utf8mb4)
                )
            END AS `Musteri`,
            COALESCE(
                NULLIF(CONVERT(fd.`urunAD` USING utf8mb4), ''),
                NULLIF(CONVERT(u.`kitapadi` USING utf8mb4), ''),
                CONVERT(CONCAT('Silinmiş ürün (#', fd.`urunID`, ')') USING utf8mb4)
            ) AS `urunAD`,
            CASE WHEN $authorCopy THEN IF(fb.FaturaTuru=1,'Yazara Verilen','Yazardan İade')
                WHEN ft.`ID` IS NULL THEN CONVERT(CONCAT('Silinmiş tür (#', fb.`FaturaTuru`, ')') USING utf8mb4) ELSE CONVERT(ft.`FaturaTuru` USING utf8mb4) END AS `FaturaTuru`,
            fd.`miktar`, fd.`urunEder`, fd.`urunIndirim`, fd.`urunKDV`, fd.`urunKDVsizToplam`,
            ROUND($lineTotal, 2) AS `SatirToplami`";
        $countStatement = db()->prepare('SELECT COUNT(*)' . $from . $where);
        $countStatement->execute($params);
        $total = (int) $countStatement->fetchColumn();
        $sql = $select . $from . $where . ' ORDER BY ' . quoted_identifier($sort) . " $direction, fd.`ID` DESC LIMIT $perPage OFFSET $offset";
        $statement = db()->prepare($sql);
        $statement->execute($params);
        $netQuantity = "CASE WHEN $authorCopy THEN 0 WHEN fb.FaturaTuru=1 THEN fd.miktar ELSE -fd.miktar END";
        $netTotal = "CASE WHEN $authorCopy THEN 0 WHEN fb.FaturaTuru=1 THEN ROUND($lineTotal,2) ELSE -ROUND($lineTotal,2) END";
        $summarySql = "SELECT COALESCE(SUM($netQuantity),0) net_quantity, ROUND(COALESCE(SUM($netTotal),0),2) net_total";
        if ($report === 'product_sales') {
            // Match the linked cari, never free-text invoice recipients or other Cinius accounts.
            $shop = "TRIM(a.FirmaAd) = 'Cinius Shop'";
            $summarySql .= ", COALESCE(SUM(IF($shop, $netQuantity, 0)),0) shop_quantity,
                ROUND(COALESCE(SUM(IF($shop, $netTotal, 0)),0),2) shop_total";
        }
        $summaryStatement = db()->prepare($summarySql . $from . $where);
        $summaryStatement->execute($params);
        $summary = $summaryStatement->fetch();
        $titleTable = $report === 'product_sales' ? 'asp_urun' : 'adresdefteri';
        $titleField = $report === 'product_sales' ? '`kitapadi`' : "COALESCE(NULLIF(`FirmaAd`, ''), NULLIF(TRIM(CONCAT_WS(' ', `Ad`, `Soyad`)), ''))";
        $titleStatement = db()->prepare('SELECT ' . $titleField . ' FROM ' . quoted_identifier($titleTable) . ' WHERE `ID` = ?');
        $titleStatement->execute([$recordId]);
        $recordTitle = $titleStatement->fetchColumn() ?: "#$recordId";
        json_response([
            'title' => ($report === 'product_sales' ? 'Satış Geçmişi — ' : 'Yazar Satışları — ') . $recordTitle,
            'payments' => can_access('table:kasa') ? author_payment_history(db(), $report, $recordId) : null,
            'cover' => $report==='product_sales' ? (book_covers(db(),[$recordId])[$recordId] ?? null) : null,
            'rows' => $statement->fetchAll(),
            'columns' => $report === 'product_sales' ? array_values(array_diff($columnsForReport, ['urunAD'])) : $columnsForReport,
            'money_columns' => ['urunEder','urunKDVsizToplam','SatirToplami'],
            'currency' => setting_get('default_currency', 'TL'),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'sort' => $sort,
            'dir' => strtolower($direction),
            'summary' => $summary,
            'totals' => ['miktar'=>$summary['net_quantity'], 'SatirToplami'=>$summary['net_total']],
            'numeric_columns' => ['miktar','SatirToplami'],
        ]);
    }

    if ($action === 'publisher_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        require_permission('table:ureticiler');
        require_permission('table:asp_urun');
        $payload = request_json();
        $id = (int)($payload['id'] ?? 0);
        $token = $payload['confirm'] ?? null;
        $result = publisher_delete(db(), $id, $token);
        if ($token !== null) audit_log('delete_publisher', 'ureticiler', $id, $result);
        json_response($result);
    }

    if ($action === 'delete_preview') {
        require_permission('table:' . $table);
        $id = max(0, (int) ($_GET['id'] ?? 0));
        json_response(cascade_delete_preview($table, $id));
    }

    if ($action === 'delete_record' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        $payload = request_json();
        $deleteTable = (string) ($payload['table'] ?? $table);
        require_permission('table:' . $deleteTable);
        $id = max(0, (int) ($payload['id'] ?? 0));
        json_response(cascade_execute_delete($deleteTable, $id));
    }

    if ($action === 'invoice_pdf_import') {
        require_permission('table:faturabaslik');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error'=>'POST required.'], 405);
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        try { json_response(invoice_pdf_import($_FILES['pdf'] ?? [])); }
        catch (InvalidArgumentException $error) { json_response(['error'=>$error->getMessage()], 422); }
    }

    if (in_array($action, ['invoice_products', 'invoice_customer', 'invoice_number_check', 'invoice_create', 'invoice_edit', 'invoice_update'], true)) {
        require_permission('table:faturabaslik');
        if ($action === 'invoice_edit') {
            try { json_response(invoice_edit_snapshot((int)($_GET['id'] ?? 0))); }
            catch (InvalidArgumentException $error) { json_response(['error'=>$error->getMessage()], 404); }
        }
        if ($action === 'invoice_number_check') {
            $number = trim((string)($_GET['number'] ?? ''));
            $statement = db()->prepare('SELECT ID FROM faturabaslik WHERE faturaNo=? LIMIT 1');
            $statement->execute([$number]);
            json_response(['duplicate_invoice_id'=>(int)($statement->fetchColumn() ?: 0)]);
        }
        if ($action === 'invoice_products') {
            $query = database_plain_punctuation(trim((string)($_GET['q'] ?? '')));
            $statement = db()->prepare("SELECT ID, isbn, kitapadi, eder FROM asp_urun WHERE kitapadi REGEXP '[^[:space:]]' AND (" .
                database_like('isbn') . ' OR ' . database_like('kitapadi') . ') ORDER BY kitapadi, ID LIMIT 30');
            $statement->execute([$query . '%', '%' . $query . '%']);
            json_response(['options'=>$statement->fetchAll()]);
        }
        if ($action === 'invoice_customer') json_response(['record'=>invoice_customer((int)($_GET['id'] ?? 0))]);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error'=>'POST required.'], 405);
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        $payload = request_json();
        $header = array_intersect_key($payload['header'] ?? [], array_flip(['faturaNo','MusteriID','FaturaTarih','FaturaVade','FaturaTuru','FaturaNotlar','odemeYapildi']));
        $customer = invoice_customer((int)($header['MusteriID'] ?? 0));
        if (!$customer) json_response(['error'=>'Cari seçin.'], 422);
        if (!fetch_record('faturaturleri', (int)($header['FaturaTuru'] ?? 0))) json_response(['error'=>'Fatura türü seçin.'], 422);
        foreach (['FaturaTarih','FaturaVade'] as $field) {
            $date = str_replace('T', ' ', (string)($header[$field] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $date) || strtotime($date) === false) json_response(['error'=>'Geçerli tarih girin.'], 422);
            $header[$field] = $date;
        }
        try { $calculated = invoice_calculate_lines($payload['lines'] ?? []); }
        catch (InvalidArgumentException $error) { json_response(['error'=>$error->getMessage()], 422); }
        if ($action === 'invoice_update') {
            $invoiceId = (int)($payload['id'] ?? 0);
            if (!isset($header['faturaNo'], $header['FaturaNotlar'], $header['odemeYapildi'])
                || !in_array((string)$header['odemeYapildi'], ['0','1'], true) || mb_strlen($header['faturaNo']) > 45) {
                json_response(['error'=>'Fatura bilgilerini kontrol edin.'], 422);
            }
            try { invoice_update($invoiceId, $payload, $header, $customer, $calculated); }
            catch (InvalidArgumentException $error) { json_response(['error'=>$error->getMessage()], 409); }
            audit_log('update','faturabaslik',$invoiceId,['lines'=>count($calculated['lines']), 'removed'=>$payload['removed'] ?? []]);
            json_response(['saved'=>true,'id'=>$invoiceId]);
        }
        foreach ($calculated['lines'] as $line) {
            if (!empty($line['urunID']) && !fetch_record('asp_urun', (int)$line['urunID'])) json_response(['error'=>'Seçilen ürün artık mevcut değil.'], 422);
        }
        $pdfToken = (string)($payload['pdf_token'] ?? '');
        $pdfData = $pdfToken !== '' ? invoice_pdf_draft($pdfToken) : null;
        if ($pdfData) {
            $header['faturaNo'] = trim((string)($header['faturaNo'] ?? ''));
            if ($header['faturaNo'] === '') json_response(['error'=>'Fatura numarası girin.'], 422);
            if (!empty($pdfData['duplicate_invoice_id']) && $header['faturaNo'] === trim($pdfData['header']['faturaNo'])) json_response(['error'=>'Bu PDF için fatura numarasını değiştirmelisiniz. Aynı numarayla zorla içe aktarılamaz.'], 409);
            $duplicate = db()->prepare('SELECT ID FROM faturabaslik WHERE faturaNo=? LIMIT 1');
            $duplicate->execute([$header['faturaNo'] ?? '']);
            if ($duplicate->fetchColumn()) json_response(['error'=>'Bu fatura numarası zaten kayıtlı.'], 409);
            foreach (['AliciAd','AliciAdres','AliciVergiNo','AliciVergiD','AliciIlce','AliciSehir'] as $field) {
                $customer[$field] = $pdfData['header'][$field] ?? '';
            }
            $pdfData['saved_notes'] = (string)($header['FaturaNotlar'] ?? '');
            $header['FaturaNotlar'] = mb_substr($pdfData['saved_notes'], 0, 255, 'UTF-8');
            foreach (['AliciAd'=>245,'AliciAdres'=>245,'AliciVergiNo'=>45] as $field=>$limit) $customer[$field] = mb_substr((string)$customer[$field], 0, $limit, 'UTF-8');
            // Keep the source totals when the imported financial lines were not edited.
            $financial = fn($rows) => array_map(fn($row) => array_map(fn($key) => (float)($row[$key] ?? 0), ['miktar','urunEder','urunIndirim','urunKDV']), $rows);
            if ($financial($payload['lines']) === $financial($pdfData['lines'])) {
                $calculated['totals'] = array_merge($calculated['totals'], $pdfData['totals']);
            }
        }
        $invoiceId = null;
        db()->beginTransaction();
        try {
            $invoiceId = invoice_insert('faturabaslik', array_merge($header, $customer, $calculated['totals']));
            foreach ($calculated['lines'] as $line) {
                $line = array_intersect_key($line, array_flip(['urunID','urunAD','urunBarKod','miktar','urunEder','urunIndirim','urunKDV','urunKDVsizToplam']));
                $line['urunID'] = empty($line['urunID']) ? null : (int)$line['urunID'];
                invoice_insert('faturadetay', $line + ['faturaID'=>$invoiceId, 'musteriID'=>$customer['MusteriID']]);
            }
            if ($pdfData) {
                if (!copy(invoice_pdf_dir() . '/draft-' . $pdfToken . '.pdf', invoice_pdf_dir() . '/' . $invoiceId . '.pdf')) throw new RuntimeException('PDF eklenemedi.');
                if (file_put_contents(invoice_pdf_dir() . '/' . $invoiceId . '.json', json_encode($pdfData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false) throw new RuntimeException('PDF bilgileri saklanamadı.');
            }
            db()->commit();
        } catch (Throwable $error) {
            if (db()->inTransaction()) db()->rollBack();
            // Legacy MyISAM tables do not roll back: remove only this failed new invoice.
            if ($invoiceId) {
                foreach (['pdf','json'] as $extension) { $file = storage_path('invoice-pdfs/' . $invoiceId . '.' . $extension); if (is_file($file)) unlink($file); }
                db()->prepare('DELETE FROM faturadetay WHERE faturaID=?')->execute([$invoiceId]);
                db()->prepare('DELETE FROM faturabaslik WHERE ID=?')->execute([$invoiceId]);
            }
            throw $error;
        }
        if ($pdfData) { unlink(invoice_pdf_dir() . '/draft-' . $pdfToken . '.pdf'); unset($_SESSION['invoice_pdf_drafts'][$pdfToken]); }
        audit_log('insert', 'faturabaslik', $invoiceId, ['lines'=>count($calculated['lines'])]);
        json_response(['saved'=>true, 'id'=>$invoiceId]);
    }

    if ($action === 'invoice') {
        require_permission('table:faturabaslik');
        $invoiceId = max(0, (int) ($_GET['id'] ?? 0));
        if ($invoiceId < 1) {
            json_response(['error' => 'A valid invoice ID is required.'], 422);
        }
        $headerStatement = db()->prepare("SELECT fb.*,
            CASE
                WHEN CAST(fb.`MusteriID` AS UNSIGNED) > 0 AND customer.`ID` IS NULL THEN CONVERT(CONCAT('Silinmiş kayıt (#', fb.`MusteriID`, ')') USING utf8mb4)
                ELSE COALESCE(NULLIF(CONVERT(customer.`FirmaAd` USING utf8mb4), ''), NULLIF(CONVERT(CONCAT_WS(' ', customer.`Ad`, customer.`Soyad`) USING utf8mb4), ''), NULLIF(CONVERT(fb.`AliciAd` USING utf8mb4), ''), CONVERT('—' USING utf8mb4))
            END AS `Musteri`,
            CASE WHEN invoice_type.`ID` IS NULL THEN CONVERT(CONCAT('Silinmiş tür (#', fb.`FaturaTuru`, ')') USING utf8mb4) ELSE CONVERT(invoice_type.`FaturaTuru` USING utf8mb4) END AS `FaturaTuruAdi`
            FROM `faturabaslik` fb
            LEFT JOIN `adresdefteri` customer ON customer.`ID` = CAST(fb.`MusteriID` AS UNSIGNED)
            LEFT JOIN `faturaturleri` invoice_type ON invoice_type.`ID` = fb.`FaturaTuru`
            WHERE fb.`ID` = ?");
        $headerStatement->execute([$invoiceId]);
        $header = $headerStatement->fetch();
        if (!$header) {
            json_response(['error' => 'Invoice not found.'], 404);
        }

        $pdfMetadata = storage_path('invoice-pdfs/' . $invoiceId . '.json');
        if (is_file($pdfMetadata)) {
            $source = json_decode((string)file_get_contents($pdfMetadata), true);
            if (isset($source['saved_notes']) && $header['FaturaNotlar'] === mb_substr($source['saved_notes'], 0, 255, 'UTF-8')) $header['FaturaNotlar'] = $source['saved_notes'];
        }

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $allowedPageSizes = [50, 100, 250, 500, 1000];
        $requestedPageSize = (int) ($_GET['per_page'] ?? 250);
        $perPage = in_array($requestedPageSize, $allowedPageSizes, true) ? $requestedPageSize : 250;
        $offset = ($page - 1) * $perPage;
        $query = trim((string) ($_GET['q'] ?? ''));
        $columns = ['ID', 'ISBN', 'urunAD', 'miktar', 'urunEder', 'urunIndirim', 'urunKDV', 'urunKDVsizToplam', 'SatirToplami'];
        $sort = (string) ($_GET['sort'] ?? 'ID');
        if (!in_array($sort, $columns, true)) $sort = 'ID';
        $direction = strtolower((string) ($_GET['dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        $where = ' WHERE fd.`faturaID` = ?';
        $params = [$invoiceId];
        if ($query !== '') {
            $fields = ['fd.urunAD','fd.urunBarKod','product.kitapadi','product.isbn'];
            $where .= ' AND (' . implode(' OR ', array_map('database_like', $fields)) . ')';
            array_push($params, ...array_fill(0, count($fields), '%' . database_plain_punctuation($query) . '%'));
        }
        $from = ' FROM `faturadetay` fd LEFT JOIN `asp_urun` product ON product.`ID` = fd.`urunID`';
        $countStatement = db()->prepare('SELECT COUNT(*)' . $from . $where);
        $countStatement->execute($params);
        $total = (int) $countStatement->fetchColumn();
        $sortExpression = match ($sort) {
            'ISBN' => '`ISBN`',
            'urunAD' => '`urunAD`',
            'SatirToplami' => '`SatirToplami`',
            default => 'fd.' . quoted_identifier($sort),
        };
        $select = "SELECT fd.`ID`,
            COALESCE(NULLIF(CONVERT(product.`isbn` USING utf8mb4), ''), CONVERT(fd.`urunBarKod` USING utf8mb4), '') AS `ISBN`,
            COALESCE(NULLIF(CONVERT(fd.`urunAD` USING utf8mb4), ''), NULLIF(CONVERT(product.`kitapadi` USING utf8mb4), ''), CONVERT('—' USING utf8mb4)) AS `urunAD`,
            fd.`miktar`, fd.`urunEder`, fd.`urunIndirim`, fd.`urunKDV`, fd.`urunKDVsizToplam`,
            ROUND(COALESCE(fd.`miktar`, 0) * COALESCE(fd.`urunEder`, 0) * (1 - COALESCE(fd.`urunIndirim`, 0) / 100) * (1 + COALESCE(fd.`urunKDV`, 0) / 100), 2) AS `SatirToplami`,
            fd.`urunID` AS `__urunID`";
        $statement = db()->prepare($select . $from . $where . " ORDER BY $sortExpression $direction, fd.`ID` ASC LIMIT $perPage OFFSET $offset");
        $statement->execute($params);
        $invoiceRows=$statement->fetchAll();
        json_response([
            'header' => $header,
            'covers'=>book_covers(db(),array_column($invoiceRows,'__urunID')),
            'pdf_url' => invoice_pdf_url($invoiceId),
            'title' => 'Fatura ' . ($header['faturaNo'] !== '' ? $header['faturaNo'] : '#' . $invoiceId) . ' — ' . $header['Musteri'],
            'rows' => $invoiceRows,
            'columns' => $columns,
            'money_columns' => ['urunEder','urunKDVsizToplam','SatirToplami'],
            'currency' => setting_get('default_currency', 'TL'),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'sort' => $sort,
            'dir' => strtolower($direction),
        ]);
    }

    $config = table_config($schema, $table);
    $columns = column_map($table);

    if ($action === 'metadata') {
        $fields = [];
        $hiddenFields = array_flip($config['editor_hidden'] ?? []);
        foreach ($columns as $name => $column) {
            if (isset($hiddenFields[$name])) continue;
            $fields[] = [
                'name' => $name,
                'type' => $column['Type'],
                'nullable' => $column['Null'] === 'YES',
                'key' => $column['Key'],
                'default' => $column['Default'],
                'extra' => $column['Extra'],
                'comment' => $column['Comment'],
                'relation' => $config['relations'][$name] ?? null,
                'missing_label' => $config['relation_missing'][$name] ?? null,
                'value_labels' => $table === 'faturabaslik' && $name === 'FaturaTuru'
                    ? db()->query('SELECT ID,FaturaTuru FROM faturaturleri ORDER BY ID')->fetchAll(PDO::FETCH_KEY_PAIR)
                    : ($config['value_labels'][$name] ?? null),
            ];
        }
        $editorActions = [];
        foreach ($relationships[$table] ?? [] as $editorAction) {
            if ($table === 'adresdefteri' && in_array($editorAction['target'] ?? '', [
                'cek_senet_kasa', 'cari_duzeltme_kayitlari', 'adresgruplari', 'ilceler', 'sehirler', 'ulkeler',
            ], true)) continue;
            $valueField = $editorAction['value'] ?? 'ID';
            if (!isset($columns[$valueField])) continue;
            if (isset($editorAction['target'])) {
                $target = $editorAction['target'];
                $filter = $editorAction['filter'] ?? 'ID';
                if (!isset($schema[$target]) || !isset(column_map($target)[$filter])) continue;
            } elseif (($editorAction['report'] ?? '') === 'cari_statement') {
                if (!can_view_cari_statement()) continue;
            } elseif (!in_array($editorAction['report'] ?? '', ['product_sales', 'author_sales'], true)) {
                continue;
            }
            if ($valueField === 'ID') {
                $editorAction['title_lookup'] = ['table'=>$table, 'label'=>$config['name'] ?? 'ID'];
            } elseif (isset($config['relations'][$valueField])) {
                [$lookupTable, $lookupLabel] = $config['relations'][$valueField];
                $editorAction['title_lookup'] = ['table'=>$lookupTable, 'label'=>$lookupLabel];
            }
            $editorActions[] = $editorAction;
        }
        json_response([
            'table' => $table,
            'label' => $config['label'],
            'fields' => $fields,
            'currency' => setting_get('default_currency', 'TL'),
            'list_columns' => array_values(array_filter($config['list'], fn ($name) => isset($columns[$name]))),
            'transactional' => (bool) ($config['transactional'] ?? false),
            'row_actions' => $editorActions,
        ]);
    }

    if ($action === 'list') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $allowedPageSizes = [50, 100, 250, 500, 1000];
        $requestedPageSize = (int) ($_GET['per_page'] ?? 250);
        $perPage = in_array($requestedPageSize, $allowedPageSizes, true) ? $requestedPageSize : 250;
        $offset = ($page - 1) * $perPage;
        $virtualColumns = $table === 'asp_urun' ? product_metric_columns() : [];
        if ($table === 'ureticiler') $virtualColumns = ['Ürün Sayısı'];
        $showBalance = $table === 'adresdefteri' && can_view_cari_statement();
        if ($showBalance) $virtualColumns = ['Bakiye'];
        $configuredList = $config['list'];
        if ($virtualColumns !== []) {
            $configuredList = [];
            foreach ($config['list'] as $configuredColumn) {
                $configuredList[] = $configuredColumn;
                if ($configuredColumn === ($showBalance ? 'Soyad' : ($config['virtual_list']['after'] ?? null))) array_push($configuredList, ...$virtualColumns);
            }
        }
        $listColumns = array_values(array_filter($configuredList, fn ($name) => isset($columns[$name]) || in_array($name, $virtualColumns, true)));
        if ($table === 'ureticiler') array_splice($listColumns, 2, 0, $virtualColumns);
        $sort = (string) ($_GET['sort'] ?? 'ID');
        if (!isset($columns[$sort]) && !in_array($sort, $virtualColumns, true)) {
            $sort = isset($columns['ID']) ? 'ID' : $listColumns[0];
        }
        $titleColumn = isset($config['name'], $columns[$config['name']]) ? $config['name'] : null;
        if ($titleColumn === null) {
            foreach ($listColumns as $candidate) {
                if ($candidate !== 'ID' && preg_match('/char|text/i', $columns[$candidate]['Type'])) {
                    $titleColumn = $candidate;
                    break;
                }
            }
        }
        if ($titleColumn === null) {
            $titleColumn = current(array_filter($listColumns, fn ($candidate) => $candidate !== 'ID')) ?: 'ID';
        }
        $rowActions = [];
        $actionValueFields = [];
        foreach ($relationships[$table] ?? [] as $rowAction) {
            $valueField = $rowAction['value'] ?? 'ID';
            if (!isset($columns[$valueField])) {
                continue;
            }
            if (isset($rowAction['target'])) {
                $target = $rowAction['target'];
                $filter = $rowAction['filter'] ?? 'ID';
                if (!isset($schema[$target]) || !isset(column_map($target)[$filter])) {
                    continue;
                }
            } elseif (($rowAction['report'] ?? '') === 'cari_statement') {
                if (!$showBalance) continue;
            } elseif (!in_array($rowAction['report'] ?? '', ['product_sales', 'author_sales'], true)) {
                continue;
            }
            if ($valueField === 'ID') {
                $rowAction['title_lookup'] = ['table' => $table, 'label' => $titleColumn];
            } elseif (isset($config['relations'][$valueField])) {
                [$lookupTable, $lookupLabel] = $config['relations'][$valueField];
                if (isset($schema[$lookupTable]) && isset(column_map($lookupTable)[$lookupLabel])) {
                    $rowAction['title_lookup'] = ['table' => $lookupTable, 'label' => $lookupLabel];
                }
            } else {
                $rowAction['title_lookup'] = ['table' => $table, 'label' => $valueField];
            }
            $rowActions[] = $rowAction;
            $actionValueFields[$valueField] = true;
        }
        $selectExpressions = [];
        $joinClauses = [];
        $joinedColumns = [];
        $relationAliases = [];
        if ($table === 'faturabaslik') {
            $joinClauses[] = 'LEFT JOIN adresdefteri AS invoice_cari ON invoice_cari.ID = CAST(base.MusteriID AS UNSIGNED)';
            $cariName = "COALESCE(NULLIF(TRIM(invoice_cari.FirmaAd), ''), NULLIF(TRIM(CONCAT_WS(' ', invoice_cari.Ad, invoice_cari.Soyad)), ''))";
            $selectExpressions[] = "$cariName AS __cari_name";
        }
        foreach ($listColumns as $index => $name) {
            if (in_array($name, $virtualColumns, true)) continue;
            $baseColumn = '`base`.' . quoted_identifier($name);
            if ($table === 'asp_urun' && $name === 'eklemeTarihi') {
                $selectExpressions[] = "NULLIF(DATE_FORMAT($baseColumn, '%d.%m.%Y'), '00.00.0000') AS " . quoted_identifier($name);
                continue;
            }
            $relation = $config['relations'][$name] ?? null;
            $valueLabels = $config['value_labels'][$name] ?? null;
            if ($relation === null && is_array($valueLabels) && $valueLabels !== []) {
                $cases = [];
                foreach ($valueLabels as $storedValue => $displayLabel) {
                    $cases[] = 'WHEN ' . $baseColumn . ' = ' . db()->quote((string) $storedValue) . ' THEN ' . db()->quote((string) $displayLabel);
                }
                $selectExpressions[] = 'CASE ' . implode(' ', $cases) . " ELSE CONCAT('Bilinmeyen işlem (#', CAST($baseColumn AS CHAR), ')') END AS " . quoted_identifier($name);
                continue;
            }
            if ($relation === null) {
                $selectExpressions[] = $baseColumn . ' AS ' . quoted_identifier($name);
                continue;
            }
            [$targetTable, $targetLabel] = $relation;
            if (!isset($schema[$targetTable]) || !isset(column_map($targetTable)[$targetLabel])) {
                $selectExpressions[] = $baseColumn . ' AS ' . quoted_identifier($name);
                continue;
            }
            $alias = 'relation_' . $index;
            $relationAliases[$name] = [$alias, $targetLabel];
            $joinedColumns[] = $name;
            $joinClauses[] = 'LEFT JOIN ' . quoted_identifier($targetTable) . ' AS ' . quoted_identifier($alias) .
                ' ON ' . $baseColumn . ' = ' . quoted_identifier($alias) . '.`ID`';
            $joinedId = quoted_identifier($alias) . '.`ID`';
            $joinedLabel = quoted_identifier($alias) . '.' . quoted_identifier($targetLabel);
            $missingLabel = $config['relation_missing'][$name] ?? null;
            $emptyRelation = $missingLabel === null ? "'—'" : db()->quote($missingLabel);
            $brokenRelation = db()->quote(($missingLabel ?? 'Silinmiş kayıt') . ' (#');
            $selectExpressions[] = "CASE
                WHEN $baseColumn IS NULL OR TRIM(CAST($baseColumn AS CHAR)) IN ('', '0') THEN $emptyRelation
                WHEN $joinedId IS NULL THEN CONCAT($brokenRelation, CAST($baseColumn AS CHAR), ')')
                WHEN NULLIF(TRIM(CAST($joinedLabel AS CHAR)), '') IS NULL THEN CONCAT('Adsız kayıt (#', CAST($joinedId AS CHAR), ')')
                ELSE CAST($joinedLabel AS CHAR)
            END AS " . quoted_identifier($name);
        }
        foreach (array_keys($actionValueFields) as $actionIndex => $valueField) {
            $selectExpressions[] = '`base`.' . quoted_identifier($valueField) . ' AS ' . quoted_identifier('__raw_' . $valueField);
            $actionTitleExpression = '`base`.' . quoted_identifier($valueField);
            if ($valueField === 'ID') {
                $actionTitleExpression = '`base`.' . quoted_identifier($titleColumn);
            } elseif (isset($config['relations'][$valueField])) {
                [$actionTarget, $actionLabel] = $config['relations'][$valueField];
                if (isset($schema[$actionTarget]) && isset(column_map($actionTarget)[$actionLabel])) {
                    $actionAlias = 'action_relation_' . $actionIndex;
                    $joinClauses[] = 'LEFT JOIN ' . quoted_identifier($actionTarget) . ' AS ' . quoted_identifier($actionAlias) .
                        ' ON `base`.' . quoted_identifier($valueField) . ' = ' . quoted_identifier($actionAlias) . '.`ID`';
                    $joinedActionId = quoted_identifier($actionAlias) . '.`ID`';
                    $joinedActionLabel = quoted_identifier($actionAlias) . '.' . quoted_identifier($actionLabel);
                    $baseActionValue = '`base`.' . quoted_identifier($valueField);
                    $missingActionLabel = $config['relation_missing'][$valueField] ?? 'Silinmiş kayıt';
                    $missingActionPrefix = db()->quote($missingActionLabel . ' (#');
                    $actionTitleExpression = "CASE
                        WHEN $joinedActionId IS NULL THEN CONCAT($missingActionPrefix, CAST($baseActionValue AS CHAR), ')')
                        WHEN NULLIF(TRIM(CAST($joinedActionLabel AS CHAR)), '') IS NULL THEN CONCAT('Adsız kayıt (#', CAST($joinedActionId AS CHAR), ')')
                        ELSE CAST($joinedActionLabel AS CHAR)
                    END";
                }
            }
            $selectExpressions[] = $actionTitleExpression . ' AS ' . quoted_identifier('__title_' . $valueField);
        }
        $countFromSql = ' FROM ' . quoted_identifier($table) . ' AS `base` ' . implode(' ', $joinClauses);
        $balanceFilter = '';
        if ($showBalance) {
            $balanceExpression = 'COALESCE(balances.net,0)';
            $selectExpressions[] = "$balanceExpression AS Bakiye";
            $joinClauses[] = 'LEFT JOIN (SELECT account_id,SUM(amount) net FROM (' . cari_movements_sql() .
                ') movements GROUP BY account_id) balances ON balances.account_id=base.ID';
            $balanceFilter = match ($_GET['balance'] ?? '') {
                'debit'=>' > 0', 'credit'=>' < 0', 'zero'=>' = 0', default=>'',
            };
        } elseif ($table === 'ureticiler') {
            $joinClauses[] = 'LEFT JOIN (SELECT ureticiID, COUNT(*) AS n FROM asp_urun GROUP BY ureticiID) books ON books.ureticiID=base.ID';
            $selectExpressions[] = 'COALESCE(books.n,0) AS `Ürün Sayısı`';
        } elseif (in_array($sort, $virtualColumns, true)) $joinClauses[] = product_metrics_sort_join_sql();
        $fromSql = ' FROM ' . quoted_identifier($table) . ' AS `base` ' . implode(' ', $joinClauses);
        $searchColumns = $config['search'] ?? array_values(array_filter($listColumns, function ($name) use ($columns) {
            return preg_match('/char|text/i', $columns[$name]['Type']);
        }));
        $searchColumns = array_values(array_filter($searchColumns, fn ($name) => isset($columns[$name])));
        $direction = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $query = trim((string) ($_GET['q'] ?? ''));
        $whereParts = [];
        if ($balanceFilter !== '') {
            $countFromSql = $fromSql;
            $whereParts[] = $balanceExpression . $balanceFilter;
        }
        $params = [];
        $filterColumn = (string) ($_GET['filter_column'] ?? '');
        $filterValue = $_GET['filter_value'] ?? null;
        if ($filterColumn !== '') {
            if (!isset($columns[$filterColumn]) || $filterValue === null || is_array($filterValue)) {
                json_response(['error' => 'Invalid relationship filter.'], 422);
            }
            $whereParts[] = '`base`.' . quoted_identifier($filterColumn) . ' = ?';
            $params[] = (string) $filterValue;
        }
        $periodStart = trim((string)($_GET['period_start'] ?? ''));
        $periodEnd = trim((string)($_GET['period_end'] ?? ''));
        if ($periodStart !== '' || $periodEnd !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodEnd) || $periodStart > $periodEnd) {
                json_response(['error'=>'Invalid period filter.'],422);
            }
            $periodCondition = match ($table) {
                'faturabaslik' => '`base`.`FaturaTarih` >= ? AND `base`.`FaturaTarih` < DATE_ADD(?,INTERVAL 1 DAY)',
                'kasa' => '`base`.`islemTarihi` >= ? AND `base`.`islemTarihi` < DATE_ADD(?,INTERVAL 1 DAY)',
                'banka_kasa' => '`base`.`tarih` >= ? AND `base`.`tarih` < DATE_ADD(?,INTERVAL 1 DAY)',
                'cek_senet_kasa' => '`base`.`bas_tarih` >= ? AND `base`.`bas_tarih` < DATE_ADD(?,INTERVAL 1 DAY)',
                'hesaplar' => 'EXISTS (SELECT 1 FROM `banka_kasa` period_bank WHERE period_bank.`hesapID`=`base`.`ID` AND period_bank.`tarih` >= ? AND period_bank.`tarih` < DATE_ADD(?,INTERVAL 1 DAY))',
                'kategoriler' => '(EXISTS (SELECT 1 FROM `kasa` period_cash WHERE period_cash.`KategoriID`=`base`.`ID` AND period_cash.`islemTarihi` >= ? AND period_cash.`islemTarihi` < DATE_ADD(?,INTERVAL 1 DAY)) OR EXISTS (SELECT 1 FROM `banka_kasa` period_bank_category WHERE period_bank_category.`kategoriID`=`base`.`ID` AND period_bank_category.`tarih` >= ? AND period_bank_category.`tarih` < DATE_ADD(?,INTERVAL 1 DAY)))',
                default => null,
            };
            if ($periodCondition === null) json_response(['error'=>'This section does not support period filtering.'],422);
            $whereParts[] = $periodCondition;
            if ($table === 'kategoriler') array_push($params,$periodStart,$periodEnd,$periodStart,$periodEnd);
            else array_push($params,$periodStart,$periodEnd);
        }
        if ($query !== '' && ($searchColumns !== [] || $relationAliases !== [])) {
            foreach (database_search_terms(database_plain_punctuation($query)) as $term) {
                $parts = [];
                foreach ($searchColumns as $name) {
                    $parts[] = database_like('`base`.' . quoted_identifier($name));
                    $params[] = '%' . $term . '%';
                }
                if ($table === 'faturabaslik') {
                    $parts[] = database_like($cariName);
                    $params[] = '%' . $term . '%';
                }
                foreach ($relationAliases as [$alias, $labelColumn]) {
                    $parts[] = database_like(quoted_identifier($alias) . '.' . quoted_identifier($labelColumn));
                    $params[] = '%' . $term . '%';
                }
                $whereParts[] = '(' . implode(' OR ', $parts) . ')';
            }
        }
        $where = $whereParts === [] ? '' : ' WHERE ' . implode(' AND ', $whereParts);
        $countStatement = db()->prepare('SELECT COUNT(*)' . $countFromSql . $where);
        $countStatement->execute($params);
        $total = (int) $countStatement->fetchColumn();
        if ($showBalance && $sort === 'Bakiye') {
            $sortExpression = $balanceExpression;
        } elseif ($table === 'ureticiler' && $sort === 'Ürün Sayısı') {
            $sortExpression = 'COALESCE(books.n,0)';
        } elseif (in_array($sort, $virtualColumns, true)) {
            $metricAlias = product_metric_aliases()[$sort];
            $sortExpression = 'COALESCE(`product_metrics`.' . quoted_identifier($metricAlias) . ', 0)';
        } elseif ($table === 'faturabaslik' && $sort === 'AliciAd') {
            $sortExpression = "COALESCE(CONVERT($cariName USING utf8mb4), CONVERT(base.AliciAd USING utf8mb4))";
        } elseif (isset($relationAliases[$sort])) {
            [$sortAlias, $sortLabel] = $relationAliases[$sort];
            $sortExpression = quoted_identifier($sortAlias) . '.' . quoted_identifier($sortLabel);
        } else {
            $sortExpression = '`base`.' . quoted_identifier($sort);
        }
        $secondarySort = $sort === 'ID' ? '' : ', `base`.`ID` DESC';
        // ORDER BY is deliberately applied before LIMIT/OFFSET so sorting covers the entire filtered table.
        $sql = 'SELECT ' . implode(', ', $selectExpressions) . $fromSql . $where .
            " ORDER BY $sortExpression $direction$secondarySort LIMIT $perPage OFFSET $offset";
        $statement = db()->prepare($sql);
        $statement->execute($params);
        $rows = $statement->fetchAll();
        if ($table === 'faturabaslik') { foreach ($rows as &$row) $row['__pdf_url'] = invoice_pdf_url((int)$row['ID']); unset($row); }
        if ($table === 'asp_urun') {
            $metrics = product_metrics_for_ids(array_map(fn (array $row): int => (int) $row['ID'], $rows));
            $emptyMetrics = array_fill_keys(product_metric_columns(), 0);
            foreach ($rows as &$row) {
                foreach (($metrics[(int) $row['ID']] ?? $emptyMetrics) as $metricName => $metricValue) $row[$metricName] = $metricValue;
            }
            unset($row);
        }
        json_response([
            'rows' => $rows,
            'covers' => $table==='asp_urun' ? book_covers(db(),array_column($rows,'ID')) : [],
            'columns' => $listColumns,
            'joined_columns' => $joinedColumns,
            'money_columns' => $showBalance ? ['Bakiye'] : array_values(array_intersect($listColumns, $config['money'] ?? [])),
            'currency' => setting_get('default_currency', 'TL'),
            'row_actions' => $rowActions,
            'title_column' => $titleColumn,
            'active_filter' => $filterColumn === '' ? null : ['column' => $filterColumn, 'value' => (string) $filterValue],
            'active_period' => $periodStart === '' ? null : ['start'=>$periodStart,'end'=>$periodEnd],
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'sort' => $sort,
            'dir' => strtolower($direction),
        ]);
    }

    if ($action === 'record') {
        $id = max(0, (int) ($_GET['id'] ?? 0));
        if ($id < 1) {
            json_response(['error' => 'A valid record ID is required.'], 422);
        }
        $record = fetch_record($table, $id);
        if ($record === null) {
            json_response(['error' => 'Record not found.'], 404);
        }
        json_response(['record' => $record,'cover'=>$table==='asp_urun' ? (book_covers(db(),[$id])[$id] ?? null) : null]);
    }

    if ($action === 'lookup') {
        $labelColumn = (string) ($_GET['label'] ?? 'ID');
        if (!isset($columns[$labelColumn])) {
            $labelColumn = 'ID';
        }
        $id = max(0, (int) ($_GET['id'] ?? 0));
        $query = trim((string) ($_GET['q'] ?? ''));
        $labelSql = quoted_identifier($labelColumn);
        $recentFirst = false;
        if ($table === 'adresdefteri' && $labelColumn === 'FirmaAd') {
            $labelSql = "COALESCE(NULLIF(TRIM(FirmaAd),''), TRIM(CONCAT_WS(' ',Ad,Soyad)))";
        } elseif (in_array($table, ['kasa','banka_kasa'], true) && strtolower($labelColumn) === 'aciklama' && can_access('table:' . $table)) {
            [$date, $amount] = $table === 'kasa' ? ['islemTarihi','Miktar'] : ['tarih','para'];
            $labelSql = "CONCAT_WS(' · ', DATE($date), CAST($amount AS DECIMAL(18,2)), NULLIF(TRIM($labelSql),''))";
            $recentFirst = true;
        }
        $sql = "SELECT `ID`, $labelSql AS label FROM " . quoted_identifier($table);
        $order = $recentFirst ? '`ID` DESC' : 'label, `ID`';
        $params = [];
        if ($id > 0) {
            $sql .= ' WHERE `ID` = ?';
            $params[] = $id;
        } else {
            // Existing links resolve by id above, even when their display label is blank.
            $sql .= " WHERE $labelSql REGEXP '[^[:space:]]'";
            if ($query !== '') {
                $sql .= ' AND (' . database_like($labelSql) . ' OR `ID` = ?)';
                $params[] = '%' . database_plain_punctuation($query) . '%';
                $params[] = ctype_digit($query) ? $query : null;
                if (ctype_digit($query)) {
                    $order = '(`ID` = ?) DESC, ' . $order;
                    $params[] = $query;
                }
            }
        }
        $page = max(1, min(1000000, (int) ($_GET['page'] ?? 1)));
        $offset = ($page - 1) * 30;
        $sql .= ' ORDER BY ' . $order . ' LIMIT 31 OFFSET ' . $offset;
        $statement = db()->prepare($sql);
        $statement->execute($params);
        $options = $statement->fetchAll();
        json_response(['options' => array_slice($options, 0, 30), 'page'=>$page, 'has_more'=>count($options)>30]);
    }

    if ($action === 'locations' && $table === 'adresdefteri') {
        $countryId = max(0, (int) ($_GET['country_id'] ?? 0));
        $cityId = max(0, (int) ($_GET['city_id'] ?? 0));
        $countries = db()->query('SELECT `ID`, `ulke` AS label FROM `ulkeler` ORDER BY `ulke`')->fetchAll();
        $cities = [];
        $districts = [];
        if ($countryId > 0) {
            $statement = db()->prepare('SELECT `ID`, `sehir` AS label FROM `sehirler` WHERE `ulkeID` = ? ORDER BY `sehir`');
            $statement->execute([$countryId]);
            $cities = $statement->fetchAll();
        }
        if ($cityId > 0) {
            $statement = db()->prepare('SELECT `ID`, `ilce` AS label FROM `ilceler` WHERE `sehirID` = ? ORDER BY `ilce`');
            $statement->execute([$cityId]);
            $districts = $statement->fetchAll();
        }
        json_response(['countries' => $countries, 'cities' => $cities, 'districts' => $districts]);
    }

    if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        $payload = request_json();
        $record = isset($payload['record']) && is_array($payload['record']) ? $payload['record'] : [];
        if ($table === 'kasa' && isset($payload['author_payment'])) {
            require_permission('table:asp_urun');
            try {
                $record = author_payment_record(db(), $payload['author_payment']);
            } catch (InvalidArgumentException $error) {
                json_response(['error'=>$error->getMessage()], 422);
            }
        }
        if ($table === 'adresdefteri') {
            $isPersonal = (int) ($record['Kisisel'] ?? 0) === 1;
            $record['Kisisel'] = $isPersonal ? 1 : 0;
            $record['Kurumsal'] = $isPersonal ? 0 : 1;
            if ($isPersonal) {
                $fullName = trim((string) ($record['Ad'] ?? '') . ' ' . (string) ($record['Soyad'] ?? ''));
                if ($fullName === '') json_response(['error' => 'Kişisel cari için ad veya soyad gereklidir.', 'field' => 'Ad'], 422);
                $record['FirmaAd'] = function_exists('mb_substr') ? mb_substr($fullName, 0, 145, 'UTF-8') : substr($fullName, 0, 145);
            } else {
                if (trim((string) ($record['FirmaAd'] ?? '')) === '') json_response(['error' => 'Kurumsal cari için firma adı gereklidir.', 'field' => 'FirmaAd'], 422);
                $record['Ad'] = '';
                $record['Soyad'] = '';
            }
            $record['gizle'] = (int) ($record['gizle'] ?? 0) === 1 ? 1 : 0;
            if ((int) ($record['ulkeID'] ?? 1) !== 1) {
                $record['Sehir'] = 0;
                $record['Ilce'] = 0;
            } else {
                $record['sehirAD'] = '';
            }
        }
        $id = isset($record['ID']) && (int) $record['ID'] > 0 ? (int) $record['ID'] : null;
        $before = $id ? fetch_record($table, $id) : null;
        if ($id && $before === null) {
            json_response(['error' => 'The record no longer exists.'], 409);
        }

        $values = [];
        foreach ($columns as $name => $column) {
            if ($name === 'ID' || str_contains(strtolower($column['Extra']), 'auto_increment')) {
                continue;
            }
            if (!array_key_exists($name, $record)) {
                continue;
            }
            if (str_contains(strtolower($column['Extra']), 'on update') && $record[$name] === '') {
                continue;
            }
            $value = normalized_value($record[$name], $column);
            if ($value === '' && $column['Null'] === 'NO' && $column['Default'] === null) {
                json_response(['error' => "$name is required.", 'field' => $name], 422);
            }
            $values[$name] = $value;
        }
        if ($values === []) {
            json_response(['error' => 'No editable values were supplied.'], 422);
        }

        if ($id !== null) {
            $assignments = array_map(fn ($name) => quoted_identifier($name) . ' = ?', array_keys($values));
            $statement = db()->prepare('UPDATE ' . quoted_identifier($table) . ' SET ' . implode(', ', $assignments) . ' WHERE `ID` = ? LIMIT 1');
            $statement->execute([...array_values($values), $id]);
            $changed = [];
            foreach ($values as $name => $value) {
                if ((string) ($before[$name] ?? '') !== (string) ($value ?? '')) {
                    $changed[$name] = ['from' => $before[$name] ?? null, 'to' => $value];
                }
            }
            audit_log('update', $table, $id, ['changes' => $changed]);
        } else {
            $names = array_keys($values);
            $statement = db()->prepare('INSERT INTO ' . quoted_identifier($table) .
                ' (' . implode(', ', array_map('quoted_identifier', $names)) . ')' .
                ' VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')');
            $statement->execute(array_values($values));
            $id = (int) db()->lastInsertId();
            audit_log('insert', $table, $id, ['fields' => array_keys($values)]);
        }
        json_response(['saved' => true, 'id' => $id, 'record' => fetch_record($table, $id)]);
    }

    json_response(['error' => 'Unsupported request.'], 404);
} catch (PDOException $exception) {
    $message = env_value('APP_DEBUG', 'false') === 'true' ? $exception->getMessage() : 'The database operation failed.';
    json_response(['error' => $message], 500);
} catch (Throwable $exception) {
    json_response(['error' => $exception->getMessage()], 500);
}
