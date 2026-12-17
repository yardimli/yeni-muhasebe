<?php
declare(strict_types=1);
require_once __DIR__ . '/database_text.php';

function parasut_import_number(mixed $value, string $label): float
{
    if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) throw new InvalidArgumentException('Geçersiz fatura değeri: ' . $label);
    return (float)$value;
}

function parasut_import_date(mixed $value): string
{
    $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Fatura tarihi geçersiz.');
    return $value . ' 00:00:00';
}

const PARASUT_ARCHIVE_IMPORT_STATUSES = ['sent', 'printed', 'legalized', 'reporting'];

function parasut_document_status(array $attributes): string
{
    return strtolower(trim((string)($attributes['status'] ?? '')));
}

function parasut_resolve_document_status(array &$state, array $document, ?callable $request): array
{
    $invoice = $document['data'];
    if (!parasut_importable_type($invoice)) return $document;
    $ref = $invoice['relationships']['active_e_document']['data'];
    $type = $ref['type'];
    $id = (string)($ref['id'] ?? '');
    if (!preg_match('/^[0-9]+$/D', $id)) throw new InvalidArgumentException('Paraşüt e-belge numarasını döndürmedi.');
    $attrs = [];
    foreach ($document['included'] ?? [] as $item) {
        if ($item['type'] === $type && (string)$item['id'] === $id) $attrs = $item['attributes'] ?? [];
    }
    $known = $type === 'e_archives' ? [...PARASUT_ARCHIVE_IMPORT_STATUSES, 'bounced'] : ['successful','waiting','failed'];
    if (in_array(parasut_document_status($attrs), $known, true)) return $document;
    $request ??= 'parasut_request';
    $company = parasut_company($state);
    $response = $request($state, 'GET', "/$company/$type/$id", []);
    $item = $response['data'] ?? [];
    if (($item['type'] ?? '') !== $type || (string)($item['id'] ?? '') !== $id) {
        throw new InvalidArgumentException('Paraşüt farklı bir e-belge döndürdü. Fatura aktarılmadı.');
    }
    $item['attributes'] = array_replace($attrs, $item['attributes'] ?? []);
    $document['included'][] = $item;
    return $document;
}

function parasut_import_draft(array $document, string $currency, ?string $tagId = null): array
{
    $invoice = $document['data'] ?? [];
    if (!parasut_importable_type($invoice)) throw new InvalidArgumentException('Yalnızca e-Fatura veya e-Arşiv aktarılabilir.');
    $a = $invoice['attributes'];
    if (($a['currency'] ?? '') !== ($currency === 'TL' ? 'TRL' : $currency)) throw new InvalidArgumentException('Fatura dövizi uygulama dövizinden farklı.');
    $number = trim((string)($a['invoice_no'] ?? ''));
    if ($number === '' || mb_strlen($number) > 45) throw new InvalidArgumentException('Fatura numarası boş veya çok uzun.');
    foreach (['withholding', 'total_excise_duty', 'total_communications_tax', 'total_vat_withholding', 'total_invoice_discount', 'invoice_discount'] as $field) {
        if (parasut_import_number($a[$field] ?? 0, $field) !== 0.0) throw new InvalidArgumentException('Bu fatura ek vergi, tevkifat veya fatura geneli indirim içeriyor; otomatik aktarılamaz: ' . $number);
    }
    $included = [];
    foreach ($document['included'] ?? [] as $item) $included[$item['type'] . ':' . $item['id']] = $item;
    $e = $invoice['relationships']['active_e_document']['data'];
    $electronic = $included[$e['type'] . ':' . $e['id']]['attributes'] ?? [];
    $archive = $e['type'] === 'e_archives';
    $status = parasut_document_status($electronic);
    if ($status === '') throw new InvalidArgumentException('Paraşüt e-belge durumunu döndürmedi. Fatura doğrulanamadı.');
    if ($archive) {
        if (!in_array($status, PARASUT_ARCHIVE_IMPORT_STATUSES, true)) throw new InvalidArgumentException('Paraşüt e-Arşiv durumu aktarıma uygun değil: ' . $status);
        $tags = parasut_invoice_tags($invoice, parasut_tag_names($document));
        if (!$tags) {
            if ($tagId !== null && $tagId !== '') throw new InvalidArgumentException('Etiket değişti. Listeyi yenileyin.');
            $tag = 'Trendyol';
        } else {
            $tagId ??= count($tags) === 1 ? $tags[0]['id'] : null;
            $tag = array_column($tags, 'name', 'id')[$tagId ?? ''] ?? '';
            if ($tag === '') throw new InvalidArgumentException('Geçerli bir cari etiketi seçin veya listeyi yenileyin.');
        }
        $account = 'e-Arşiv ' . $tag;
        if (mb_strlen($account) > 145) throw new InvalidArgumentException('Etiket cari adı için çok uzun.');
    } else {
        if (strtolower(trim($electronic['response_type'] ?? '')) === 'rejected') throw new InvalidArgumentException('e-Fatura alıcı tarafından reddedilmiş.');
        if (strtolower(trim($electronic['direction'] ?? 'outbound')) !== 'outbound') throw new InvalidArgumentException('Giden e-Fatura bekleniyor. Yön: ' . $electronic['direction']);
        if ($status !== 'successful') throw new InvalidArgumentException('Paraşüt e-Fatura durumu aktarıma uygun değil: ' . $status);
    }
    $contactId = $invoice['relationships']['contact']['data']['id'] ?? '';
    $contact = $included['contacts:' . $contactId]['attributes'] ?? [];
    $name = trim((string)($contact['name'] ?? ''));
    if ($name === '') throw new InvalidArgumentException('Faturanın müşteri bilgileri eksik.');
    $tax = preg_replace('/\D/', '', (string)(trim((string)($a['tax_number'] ?? '')) ?: ($contact['tax_number'] ?? '')));
    foreach (['billing_address'=>'address','tax_office'=>'tax_office','district'=>'district','city'=>'city'] as $field=>$fallback) {
        if (trim((string)($a[$field] ?? '')) === '') $a[$field] = $contact[$fallback] ?? '';
    }
    $lines = [];
    foreach ($invoice['relationships']['details']['data'] ?? [] as $reference) {
        $detail = $included['sales_invoice_details:' . $reference['id']] ?? null;
        if (!$detail) throw new InvalidArgumentException('Fatura satırlarının tamamı alınamadı.');
        $d = $detail['attributes'];
        foreach (['vat_withholding', 'vat_withholding_rate', 'excise_duty_value', 'communications_tax_rate'] as $field) {
            if (parasut_import_number($d[$field] ?? 0, $field) !== 0.0) throw new InvalidArgumentException('Fatura satırında desteklenmeyen ek vergi var.');
        }
        $quantity = parasut_import_number($d['quantity'] ?? null, 'Miktar');
        $price = parasut_import_number($d['unit_price'] ?? null, 'Birim fiyat');
        $vat = parasut_import_number($d['vat_rate'] ?? null, 'KDV');
        $discount = parasut_import_number($d['discount_value'] ?? 0, 'İndirim');
        $discountType = $d['discount_type'] ?? 'percentage';
        if ($discountType === 'amount') {
            if ($discount > 0 && $quantity * $price <= 0) throw new InvalidArgumentException('Geçersiz tutar indirimi.');
            $discount = $discount === 0.0 ? 0 : $discount / ($quantity * $price) * 100;
        } elseif ($discountType !== 'percentage') throw new InvalidArgumentException('Desteklenmeyen indirim türü.');
        if ($quantity < 1 || floor($quantity) !== $quantity || $quantity > 4294967295 || $price > 99999999.99 || $vat > 100 || floor($vat) !== $vat
            || $discount > 100 || abs(round($discount) - $discount) > 0.000001 || abs(round($price, 2) - $price) > 0.000001) {
            throw new InvalidArgumentException('Yerel fatura alanları bu miktar, fiyat veya indirim hassasiyetini desteklemiyor.');
        }
        $product = $included['products:' . ($detail['relationships']['product']['data']['id'] ?? '')]['attributes'] ?? [];
        $barcode = parasut_normalize_code((string)($product['barcode'] ?? '')) ?: parasut_normalize_code((string)($product['code'] ?? ''));
        $lineName = trim((string)($product['name'] ?? ''));
        if ($lineName === '') $lineName = trim((string)($d['description'] ?? ''));
        if ($lineName === '' || mb_strlen($lineName) > 255 || mb_strlen($barcode) > 45) throw new InvalidArgumentException('Fatura satırının adı/barkodu eksik veya çok uzun.');
        $lines[] = ['urunID'=>null, 'urunAD'=>$lineName, 'urunBarKod'=>$barcode, 'miktar'=>$quantity,
            'urunEder'=>$price, 'urunIndirim'=>(int)round($discount), 'urunKDV'=>$vat];
    }
    $calculated = invoice_calculate_lines($lines);
    if ($calculated['totals']['UrunSayisi'] > 4294967295) throw new InvalidArgumentException('Toplam ürün miktarı yerel alan sınırını aşıyor.');
    $totals = [];
    foreach (['OnToplam'=>'gross_total', 'Indirim'=>'total_discount', 'KDV'=>'total_vat', 'Toplam'=>'net_total'] as $local=>$remote) {
        $totals[$local] = parasut_import_number($a[$remote] ?? null, $remote);
        if ($totals[$local] > 99999999.99 || abs($totals[$local] - $calculated['totals'][$local]) > 0.02) {
            throw new InvalidArgumentException('Paraşüt toplamları ile yerel satır toplamları uyuşmuyor: ' . $local);
        }
    }
    $header = ['faturaNo'=>$number, 'FaturaTarih'=>parasut_import_date($a['issue_date'] ?? null),
        'FaturaVade'=>parasut_import_date($a['due_date'] ?? $a['issue_date'] ?? null), 'FaturaTuru'=>($a['item_type'] === 'refund' ? 2 : 1),
        'odemeYapildi'=>($a['payment_status'] ?? '') === 'paid' ? 1 : 0,
        'AliciAd'=>mb_substr($name, 0, 245), 'AliciVergiNo'=>$tax,
        'AliciVergiD'=>mb_substr((string)($a['tax_office'] ?? $contact['tax_office'] ?? ''), 0, 145),
        'AliciAdres'=>mb_substr((string)($a['billing_address'] ?? $contact['address'] ?? ''), 0, 245),
        'AliciSehir'=>mb_substr((string)($a['city'] ?? $contact['city'] ?? ''), 0, 145),
        'AliciIlce'=>mb_substr((string)($a['district'] ?? $contact['district'] ?? ''), 0, 145),
        'UrunSayisi'=>$calculated['totals']['UrunSayisi']] + $totals;
    if ($archive) {
        $recipient = ['ad'=>$name, 'adres'=>$a['billing_address'], 'ilce'=>$a['district'], 'il'=>$a['city'],
            'vergi_dairesi'=>$a['tax_office'], 'vkn_tckn'=>$tax];
        return ['header'=>$header, 'lines'=>$calculated['lines'], 'customer'=>['FirmaAd'=>$account],
            'recipient'=>$recipient, 'archive_status'=>$status];
    }
    return ['header'=>$header, 'lines'=>$calculated['lines'], 'customer'=>['FirmaAd'=>mb_substr($name, 0, 145), 'VergiNo'=>$tax,
        'VergiD'=>mb_substr($header['AliciVergiD'], 0, 45), 'Adres'=>$header['AliciAdres'], 'eposta'=>mb_substr((string)($contact['email'] ?? ''), 0, 245)]];
}

function parasut_import_legacy_text(string $text, string $field): string
{
    $plain = database_plain_punctuation($text);
    $encoded = mb_convert_encoding($plain, 'ISO-8859-9', 'UTF-8');
    if (mb_convert_encoding($encoded, 'UTF-8', 'ISO-8859-9') !== $plain) {
        throw new InvalidArgumentException("Yerel $field alanı bazı karakterleri desteklemiyor. Fatura aktarılmadı.");
    }
    return $plain;
}

function parasut_import_insert(PDO $pdo, string $table, array $row, array $legacy = []): int
{
    if (!in_array($table, ['adresdefteri', 'faturabaslik', 'faturadetay'], true)) throw new LogicException('Unknown import table.');
    foreach ($row as $name=>$value) {
        if (is_string($value) && isset($legacy[$table][$name])) {
            $row[$name] = parasut_import_legacy_text($value, "$table.$name");
        }
    }
    $columns = implode(',', array_map(fn($name)=>'`' . $name . '`', array_keys($row)));
    $query = $pdo->prepare("INSERT INTO `$table` ($columns) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')');
    $query->execute(array_values($row));
    return (int)$pdo->lastInsertId();
}

// Older imports only recorded their completion time in the audit log.
function parasut_import_history(array &$state, string $company): void
{
    if (!empty($state['import_history_loaded'][$company]) || empty($state['invoices'][$company])) return;
    $path = storage_path('audit.log');
    if (!is_readable($path) || !($file = fopen($path, 'rb'))) return;
    try {
        while (($line = fgets($file)) !== false) {
            if (!str_contains($line, 'parasut_invoice_import')) continue;
            $event = json_decode($line, true);
            $remote = $event['details']['remote_id'] ?? '';
            $local = (int)($event['record_id'] ?? 0);
            if (($event['action'] ?? '') !== 'parasut_invoice_import' || ($event['details']['status'] ?? '') !== 'imported'
                || !$local || (int)($state['invoices'][$company][$remote] ?? 0) !== $local) continue;
            $time = strtotime((string)($event['time'] ?? ''));
            if ($time) $state['invoice_import_times'][$company][$local] = max($time, $state['invoice_import_times'][$company][$local] ?? 0);
        }
        if (feof($file)) $state['import_history_loaded'][$company] = true;
    } finally { fclose($file); }
}

function parasut_customer_choices(PDO $pdo, array &$state, string $company, array $matches): array
{
    parasut_import_history($state, $company);
    $params = implode(',', array_fill(0, count($matches), '?'));
    $query = $pdo->prepare("SELECT ID, MusteriID, FaturaTarih FROM faturabaslik WHERE MusteriID IN ($params) AND FaturaTuru IN (1,2)");
    $query->execute(array_keys($matches));
    $lastSync = $lastInvoice = [];
    foreach ($query as $row) {
        $customer = $row['MusteriID'];
        $time = $state['invoice_import_times'][$company][$row['ID']] ?? 0;
        if ($time) $lastSync[$customer] = max($time, $lastSync[$customer] ?? 0);
        $date = substr((string)$row['FaturaTarih'], 0, 10);
        if ($date > '0000-00-00') $lastInvoice[$customer] = max($date, $lastInvoice[$customer] ?? '');
    }
    $zone = new DateTimeZone('Europe/Istanbul');
    foreach ($matches as $id => $item) {
        $matches[$id]['last_sync'] = isset($lastSync[$id])
            ? (new DateTimeImmutable('@' . $lastSync[$id]))->setTimezone($zone)->format('Y-m-d H:i:s') : null;
        $matches[$id]['last_invoice'] = $lastInvoice[$id] ?? null;
    }
    usort($matches, fn($a,$b) => ($b['last_sync'] <=> $a['last_sync'])
        ?: ($b['last_invoice'] <=> $a['last_invoice']) ?: ($a['id'] <=> $b['id']));
    return $matches;
}

function parasut_import_invoice(array &$state, PDO $pdo, string $id, string $currency, bool $allowCreateCustomer, ?callable $request = null, ?string $tagId = null, ?int $selectedCustomer = null): array
{
    $document = parasut_invoice_document($state, $id, $request);
    $document = parasut_resolve_document_status($state, $document, $request);
    $company = parasut_company($state);
    $draft = parasut_import_draft($document, $currency, $tagId);
    $archive = isset($draft['recipient']);
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $legacy = [];
    if ($driver === 'mysql') {
        foreach ($pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('adresdefteri','faturabaslik','faturadetay') AND CHARACTER_SET_NAME='latin5'") as $column) {
            $legacy[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
        }
        if (isset($legacy['faturabaslik']['faturaNo'])) {
            $draft['header']['faturaNo'] = parasut_import_legacy_text($draft['header']['faturaNo'], 'faturaNo');
        }
        $engines = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('adresdefteri','faturabaslik','faturadetay')")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['adresdefteri','faturabaslik','faturadetay'] as $table) if (strtoupper($engines[$table] ?? '') !== 'INNODB') throw new InvalidArgumentException('Güvenli fatura aktarımı için ' . $table . ' tablosu InnoDB olmalıdır. Veri Temizleme ekranındaki tablo motoru adımını kullanın.');
    } elseif ($driver !== 'sqlite') throw new RuntimeException('Desteklenmeyen veritabanı.');
    $marker = ($archive ? 'Parasut e-Arsiv ' : 'Parasut e-Fatura ') . $company . '/' . $id;
    $notes = $archive ? $marker . "\n" . json_encode($draft['recipient'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $marker;
    $metadata = null;
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare("SELECT ID FROM faturabaslik WHERE UPPER(REPLACE(TRIM(faturaNo),' ',''))=? OR FaturaNotlar LIKE ?" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $find->execute([preg_replace('/\s+/u', '', mb_strtoupper($draft['header']['faturaNo'])), $archive ? $marker . "\n%" : $marker]);
        $existing = $find->fetchAll(PDO::FETCH_COLUMN);
        if ($existing) { $pdo->rollBack(); return ['status'=>'exists', 'local_id'=>(int)$existing[0], 'remote_id'=>$id]; }
        $mapped = $state['invoices'][$company][$id] ?? null;
        if ($mapped) {
            $findMapped = $pdo->prepare('SELECT ID FROM faturabaslik WHERE ID=?'); $findMapped->execute([$mapped]);
            if ($findMapped->fetchColumn()) { $pdo->rollBack(); return ['status'=>'exists', 'local_id'=>(int)$mapped, 'remote_id'=>$id]; }
        }
        $matches = [];
        $tax = $draft['customer']['VergiNo'] ?? '';
        $normalize = fn($name)=>mb_strtoupper(database_plain_punctuation(trim((string)$name)));
        $account = $normalize($draft['customer']['FirmaAd']);
        $contact = (string)($document['data']['relationships']['contact']['data']['id'] ?? '');
        $identity = $archive ? ['archive',$account] : ['invoice',$contact ?: $account,$tax];
        $key = hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
        $remembered = $state['invoice_customers'][$company][$key] ?? null;
        $personal = $driver === 'mysql' ? ', Ad, Soyad' : '';
        foreach ($pdo->query("SELECT ID, FirmaAd, VergiNo, VergiD $personal FROM adresdefteri") as $customer) {
            $same = $tax !== ''
                ? preg_replace('/\D/', '', (string)$customer['VergiNo']) === $tax
                : $normalize($customer['FirmaAd']) === $account;
            if (!$same) continue;
            $candidate = (int)$customer['ID'];
            $name = trim((string)$customer['FirmaAd']) ?: trim(($customer['Ad'] ?? '') . ' ' . ($customer['Soyad'] ?? ''));
            $matches[$candidate] = ['id'=>$candidate, 'name'=>$name ?: 'Adsız cari', 'office'=>$allowCreateCustomer ? $customer['VergiD'] : null];
        }
        if ($selectedCustomer !== null && !isset($matches[$selectedCustomer])) {
            throw new InvalidArgumentException('Seçilen cari artık bu faturayla eşleşmiyor. Yeniden deneyin.');
        }
        $customerId = $selectedCustomer ?? (isset($matches[$remembered]) ? $remembered : null);
        if ($customerId === null && (count($matches) > 1 || ($remembered !== null && $matches))) {
            $pdo->rollBack();
            return ['status'=>'choose_customer','remote_id'=>$id,'account'=>$draft['customer']['FirmaAd'],
                'candidates'=>parasut_customer_choices($pdo, $state, $company, $matches)];
        }
        $createdCustomer = false;
        if (!$matches) {
            if (!$allowCreateCustomer) throw new InvalidArgumentException('Cari bulunamadı. Yeni cari için Cari Kartlar yetkisi gereklidir.');
            if (!$archive && !preg_match('/^\d{10,11}$/D', $draft['customer']['VergiNo'])) throw new InvalidArgumentException('Yeni cari için 10/11 haneli vergi no gerekli. Önce cari kartını oluşturun.');
            $customerId = parasut_import_insert($pdo, 'adresdefteri', $draft['customer'], $legacy); $createdCustomer = true;
        } else $customerId ??= array_key_first($matches);
        $productIndex = parasut_code_index($pdo->query('SELECT ID, barkod1, isbn FROM asp_urun'));
        $unlinked = 0;
        foreach ($draft['lines'] as &$line) {
            $match = invoice_product_match($line,$productIndex);
            if ($line['urunBarKod']==='' && $match['code']!=='') $line['urunBarKod']=$match['code'];
            if ($match['id']!==null) $line['urunID']=$match['id']; else $unlinked++;
        }
        unset($line);
        $storedNotes = isset($legacy['faturabaslik']['FaturaNotlar']) ? database_plain_punctuation($notes) : $notes;
        $invoiceId = parasut_import_insert($pdo, 'faturabaslik', $draft['header'] + ['MusteriID'=>$customerId, 'FaturaNotlar'=>mb_substr($storedNotes, 0, 255)], $legacy);
        foreach ($draft['lines'] as $line) parasut_import_insert($pdo, 'faturadetay', $line + ['faturaID'=>$invoiceId, 'musteriID'=>$customerId], $legacy);
        if (mb_strlen($storedNotes) > 255 || $storedNotes !== $notes) {
            require_once __DIR__ . '/invoice_pdf_service.php';
            $path = invoice_pdf_dir() . '/' . $invoiceId . '.json';
            $file = fopen($path, 'xb');
            if (!$file) throw new RuntimeException('Fatura açıklaması kaydedilemedi.');
            $metadata = $path;
            try {
                $json = json_encode(['saved_notes'=>$notes], JSON_THROW_ON_ERROR);
                if (fwrite($file, $json) !== strlen($json) || !fflush($file)) throw new RuntimeException('Fatura açıklaması kaydedilemedi.');
            } finally { fclose($file); }
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
            if ($metadata !== null) unlink($metadata);
        }
        throw $error;
    }
    $state['invoices'][$company][$id] = $invoiceId;
    $state['invoice_import_times'][$company][$invoiceId] = time();
    if ($selectedCustomer !== null) $state['invoice_customers'][$company][$key] = $customerId;
    return ['status'=>'imported', 'local_id'=>$invoiceId, 'remote_id'=>$id, 'created_customer'=>$createdCustomer, 'customer_id'=>$customerId,
        'archive_status'=>$draft['archive_status'] ?? null,
        'archive_account'=>$archive ? $draft['customer']['FirmaAd'] : null, 'unlinked_products'=>$unlinked];
}
