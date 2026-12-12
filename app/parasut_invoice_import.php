<?php
declare(strict_types=1);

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

function parasut_import_draft(array $document, string $currency): array
{
    $invoice = $document['data'] ?? [];
    if (!parasut_is_einvoice($invoice)) throw new InvalidArgumentException('Yalnızca kesilmiş e-Fatura içe aktarılabilir. e-Arşiv aktarılmaz.');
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
    $electronic = $included['e_invoices:' . $e['id']]['attributes'] ?? [];
    if (($electronic['status'] ?? '') !== 'successful' || ($electronic['direction'] ?? 'outbound') !== 'outbound'
        || ($electronic['response_type'] ?? '') === 'rejected') throw new InvalidArgumentException('e-Fatura başarıyla kesilmemiş veya reddedilmiş: ' . $number);
    $contactId = $invoice['relationships']['contact']['data']['id'] ?? '';
    $contact = $included['contacts:' . $contactId]['attributes'] ?? [];
    $name = trim((string)($contact['name'] ?? ''));
    if ($name === '') throw new InvalidArgumentException('Faturanın müşteri bilgileri eksik.');
    $tax = preg_replace('/\D/', '', (string)($a['tax_number'] ?? $contact['tax_number'] ?? ''));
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
        $lineName = trim((string)($product['name'] ?? $d['description'] ?? ''));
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
    return ['header'=>$header, 'lines'=>$calculated['lines'], 'customer'=>['FirmaAd'=>mb_substr($name, 0, 145), 'VergiNo'=>$tax,
        'VergiD'=>mb_substr($header['AliciVergiD'], 0, 45), 'Adres'=>$header['AliciAdres'], 'eposta'=>mb_substr((string)($contact['email'] ?? ''), 0, 245)]];
}

function parasut_import_insert(PDO $pdo, string $table, array $row): int
{
    if (!in_array($table, ['adresdefteri', 'faturabaslik', 'faturadetay'], true)) throw new LogicException('Unknown import table.');
    $columns = implode(',', array_map(fn($name)=>'`' . $name . '`', array_keys($row)));
    $query = $pdo->prepare("INSERT INTO `$table` ($columns) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')');
    $query->execute(array_values($row));
    return (int)$pdo->lastInsertId();
}

function parasut_import_invoice(array &$state, PDO $pdo, string $id, string $currency, bool $allowCreateCustomer, ?callable $request = null): array
{
    $request ??= 'parasut_request';
    if (!preg_match('/^[0-9]+$/D', $id)) throw new InvalidArgumentException('Geçersiz fatura ID.');
    $company = parasut_company($state);
    $document = $request($state, 'GET', "/$company/sales_invoices/$id", ['include'=>'contact,details,details.product,active_e_document']);
    if ((string)($document['data']['id'] ?? '') !== $id) throw new RuntimeException('Beklenmeyen fatura yanıtı.');
    $draft = parasut_import_draft($document, $currency);
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $engines = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('adresdefteri','faturabaslik','faturadetay')")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['adresdefteri','faturabaslik','faturadetay'] as $table) if (strtoupper($engines[$table] ?? '') !== 'INNODB') throw new InvalidArgumentException('Güvenli fatura aktarımı için ' . $table . ' tablosu InnoDB olmalıdır. Veri Temizleme ekranındaki tablo motoru adımını kullanın.');
    } elseif ($driver !== 'sqlite') throw new RuntimeException('Desteklenmeyen veritabanı.');
    $marker = 'Parasut e-Fatura ' . $company . '/' . $id;
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare("SELECT ID FROM faturabaslik WHERE UPPER(REPLACE(TRIM(faturaNo),' ',''))=? OR FaturaNotlar=?" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $find->execute([preg_replace('/\s+/u', '', mb_strtoupper($draft['header']['faturaNo'])), $marker]);
        $existing = $find->fetchAll(PDO::FETCH_COLUMN);
        if ($existing) { $pdo->rollBack(); return ['status'=>'exists', 'local_id'=>(int)$existing[0], 'remote_id'=>$id]; }
        $mapped = $state['invoices'][$company][$id] ?? null;
        if ($mapped) {
            $findMapped = $pdo->prepare('SELECT ID FROM faturabaslik WHERE ID=?'); $findMapped->execute([$mapped]);
            if ($findMapped->fetchColumn()) { $pdo->rollBack(); return ['status'=>'exists', 'local_id'=>(int)$mapped, 'remote_id'=>$id]; }
        }
        $matches = [];
        foreach ($pdo->query('SELECT ID, FirmaAd, VergiNo FROM adresdefteri') as $customer) {
            $same = $draft['customer']['VergiNo'] !== ''
                ? preg_replace('/\D/', '', (string)$customer['VergiNo']) === $draft['customer']['VergiNo']
                : mb_strtoupper(trim((string)$customer['FirmaAd'])) === mb_strtoupper($draft['customer']['FirmaAd']);
            if ($same) $matches[] = (int)$customer['ID'];
        }
        if (count($matches) > 1) throw new InvalidArgumentException('Birden fazla cari eşleşti; vergi numarasını kontrol edin.');
        $createdCustomer = false;
        if (!$matches) {
            if (!$allowCreateCustomer) throw new InvalidArgumentException('Cari bulunamadı. Yeni cari için Cari Kartlar yetkisi gereklidir.');
            if (!preg_match('/^\d{10,11}$/D', $draft['customer']['VergiNo'])) throw new InvalidArgumentException('Yeni cari için 10/11 haneli vergi no gerekli. Önce cari kartını oluşturun.');
            $customerId = parasut_import_insert($pdo, 'adresdefteri', $draft['customer']); $createdCustomer = true;
        } else $customerId = $matches[0];
        $productIndex = parasut_code_index($pdo->query('SELECT ID, barkod1, isbn FROM asp_urun'));
        $unlinked = 0;
        foreach ($draft['lines'] as &$line) {
            $ids = array_keys($productIndex[$line['urunBarKod']] ?? []);
            if (count($ids) === 1) $line['urunID'] = (int)$ids[0]; else $unlinked++;
        }
        unset($line);
        $invoiceId = parasut_import_insert($pdo, 'faturabaslik', $draft['header'] + ['MusteriID'=>$customerId, 'FaturaNotlar'=>$marker]);
        foreach ($draft['lines'] as $line) parasut_import_insert($pdo, 'faturadetay', $line + ['faturaID'=>$invoiceId, 'musteriID'=>$customerId]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $state['invoices'][$company][$id] = $invoiceId;
    return ['status'=>'imported', 'local_id'=>$invoiceId, 'remote_id'=>$id, 'created_customer'=>$createdCustomer, 'unlinked_products'=>$unlinked];
}
