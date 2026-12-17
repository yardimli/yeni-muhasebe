<?php
declare(strict_types=1);
require_once __DIR__ . '/parasut_pricing.php';

// All integration state lives outside the public root. A single lock serializes
// token refreshes and product writes across users/processes.
function parasut_state(callable $operation): mixed
{
    $directory = storage_path('parasut');
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('Paraşüt depolama alanı oluşturulamadı.');
    $lock = fopen($directory . '/state.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Paraşüt bağlantısı kilitlenemedi.');
    try {
        $keyPath = $directory . '/key';
        if (!is_file($keyPath)) {
            if (file_put_contents($keyPath, random_bytes(32), LOCK_EX) !== 32) throw new RuntimeException('Şifreleme anahtarı kaydedilemedi.');
            chmod($keyPath, 0600);
        }
        $key = file_get_contents($keyPath);
        $path = $directory . '/state.enc';
        $state = [];
        if (is_file($path)) {
            $raw = file_get_contents($path);
            if (strlen($raw) < 28) throw new RuntimeException('Paraşüt ayar dosyası bozuk.');
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            if ($plain === false) throw new RuntimeException('Paraşüt ayarları çözülemedi.');
            $state = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        }
        $before = $state;
        try { return $operation($state); }
        finally {
            // Persist refreshed tokens and completed writes even if a later step fails.
            if ($state !== $before) {
                $iv = random_bytes(12); $tag = '';
                $cipher = openssl_encrypt(json_encode($state, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
                if ($cipher === false) throw new RuntimeException('Paraşüt ayarları şifrelenemedi.');
                $temporary = tempnam($directory, 'state-');
                try {
                    $bytes = $iv . $tag . $cipher;
                    if (file_put_contents($temporary, $bytes) !== strlen($bytes)) throw new RuntimeException('Paraşüt ayarları kaydedilemedi.');
                    chmod($temporary, 0600);
                    if (!rename($temporary, $path)) throw new RuntimeException('Paraşüt ayarları kaydedilemedi.');
                } finally { if (is_file($temporary)) unlink($temporary); }
            }
        }
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function parasut_public_settings(array $state): array
{
    $config = $state['config'] ?? [];
    return array_intersect_key($config, array_flip(['client_id', 'callback_url', 'company_id', 'auth_mode'])) + [
        'client_id'=>'', 'callback_url'=>'', 'company_id'=>'', 'auth_mode'=>'pkce',
        'has_secret'=>!empty($config['client_secret']), 'connected'=>!empty($state['tokens']['refresh_token']),
    ];
}

function parasut_save_settings(array &$state, array $input): void
{
    $old = $state['config'] ?? [];
    $config = [];
    foreach (['client_id', 'client_secret', 'callback_url', 'company_id', 'auth_mode'] as $field) {
        if (!is_string($input[$field] ?? '')) throw new InvalidArgumentException('Geçersiz bağlantı ayarı.');
        $config[$field] = trim($input[$field] ?? '');
    }
    $config['client_secret'] = $config['client_secret'] ?: ($old['client_secret'] ?? '');
    if ($config['client_id'] === '' || strlen($config['client_id']) > 255 || strlen($config['client_secret']) > 4096) throw new InvalidArgumentException('Geçerli bir Client ID girin.');
    if (!in_array($config['auth_mode'], ['pkce', 'legacy'], true)) throw new InvalidArgumentException('Geçersiz OAuth yöntemi.');
    if ($config['company_id'] !== '' && !preg_match('/^[1-9][0-9]{0,19}$/D', $config['company_id'])) throw new InvalidArgumentException('Firma ID sayısal olmalıdır.');
    $url = parse_url($config['callback_url']);
    if (!filter_var($config['callback_url'], FILTER_VALIDATE_URL) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
        || !(($url['scheme'] ?? '') === 'https' || (($url['scheme'] ?? '') === 'http' && in_array($url['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true)))) {
        throw new InvalidArgumentException('HTTPS callback URL girin (yerel geliştirmede HTTP kullanılabilir).');
    }
    if ($config !== $old) unset($state['tokens']);
    $state['config'] = $config;
}

function parasut_config_fingerprint(array $state): string
{
    return hash('sha256', json_encode($state['config'] ?? [], JSON_THROW_ON_ERROR));
}

function parasut_oauth_endpoints(string $mode): array
{
    return $mode === 'legacy'
        ? ['https://api.parasut.com/oauth/authorize', 'https://api.parasut.com/oauth/token']
        : ['https://id.parasut.com/realms/parasut/protocol/openid-connect/auth', 'https://id.parasut.com/realms/parasut/protocol/openid-connect/token'];
}

function parasut_authorize(array $state, array &$session): string
{
    $config = $state['config'] ?? [];
    if (empty($config['client_id']) || empty($config['callback_url'])) throw new InvalidArgumentException('Önce bağlantı ayarlarını kaydedin.');
    $pending = ['state'=>bin2hex(random_bytes(32)), 'verifier'=>bin2hex(random_bytes(32)), 'expires'=>time() + 600, 'fingerprint'=>parasut_config_fingerprint($state)];
    $session['parasut_oauth'] = $pending;
    $query = ['client_id'=>$config['client_id'], 'redirect_uri'=>$config['callback_url'], 'response_type'=>'code', 'state'=>$pending['state']];
    if ($config['auth_mode'] === 'pkce') {
        $query += ['scope'=>'openid offline_access', 'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='), 'code_challenge_method'=>'S256', 'kc_idp_hint'=>'parasut'];
    }
    return parasut_oauth_endpoints($config['auth_mode'])[0] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function parasut_validate_callback(array $state, array &$session, array $query): array
{
    $pending = $session['parasut_oauth'] ?? [];
    unset($session['parasut_oauth']);
    if (!is_string($query['state'] ?? null) || empty($pending['state']) || !hash_equals($pending['state'], $query['state'])
        || ($pending['expires'] ?? 0) < time() || !hash_equals($pending['fingerprint'], parasut_config_fingerprint($state))) {
        throw new InvalidArgumentException('Yetkilendirme oturumu geçersiz veya süresi doldu. Ayarlardan yeniden bağlanın.');
    }
    if (isset($query['error']) || !is_string($query['code'] ?? null) || $query['code'] === '') throw new InvalidArgumentException('Paraşüt yetkilendirmesi tamamlanmadı.');
    return $pending;
}

class ParasutHttpException extends RuntimeException
{
    public function __construct(public int $status, string $message) { parent::__construct($message); }
}

function parasut_http(string $method, string $url, ?array $body = null, ?string $token = null, bool $form = false): array
{
    $curl = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    if ($body !== null) $headers[] = 'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>30, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_HTTPHEADER=>$headers]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $form ? http_build_query($body) : json_encode($body, JSON_THROW_ON_ERROR));
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    if ($raw === false) throw new RuntimeException('Paraşüt bağlantısı tamamlanamadı. Sonucu kontrol ederek tekrar deneyin.');
    $data = json_decode($raw, true);
    if ($status < 200 || $status >= 300) {
        // Never echo provider bodies: token endpoints may include credentials or PII.
        $message = match ($status) {
            401 => 'Paraşüt yetkilendirmesi geçersiz. Ayarlardan yeniden bağlanın.',
            403 => 'Paraşüt erişimi reddetti (HTTP 403). Bağlanan kullanıcının Paraşüt → Ayarlar → Kullanıcılar → Düzenle bölümündeki Uygulama Entegrasyonları yetkisi “Yetki Var” olmalıdır. Ayrıca işlem yetkisini, Firma ID ve API istemcisinin bu firmaya erişimini kontrol edin. OAuth bağlantısının kurulması bu yetkileri doğrulamaz.',
            404 => 'Paraşüt kaydı bulunamadı.',
            422 => 'Paraşüt verileri kabul etmedi. Ürün adı, kod, fiyat ve KDV bilgilerini kontrol edin.',
            429 => 'Paraşüt istek sınırına ulaşıldı. Bir süre sonra tekrar deneyin.',
            default => 'Paraşüt isteği başarısız (HTTP ' . $status . ').',
        };
        throw new ParasutHttpException($status, $message);
    }
    if (!is_array($data)) throw new RuntimeException('Paraşüt beklenen JSON yanıtını göndermedi.');
    return $data;
}

function parasut_token_exchange(array &$state, array $parameters, ?callable $http = null): void
{
    $http ??= 'parasut_http';
    $config = $state['config'];
    $parameters['client_id'] = $config['client_id'];
    if ($config['client_secret'] !== '') $parameters['client_secret'] = $config['client_secret'];
    $data = $http('POST', parasut_oauth_endpoints($config['auth_mode'])[1], $parameters, null, true);
    if (empty($data['access_token']) || !is_numeric($data['expires_in'] ?? null)) throw new RuntimeException('Paraşüt token yanıtı eksik.');
    $refresh = $data['refresh_token'] ?? $state['tokens']['refresh_token'] ?? '';
    if ($refresh === '') throw new RuntimeException('Paraşüt yenileme tokenı göndermedi. Yeniden bağlanın.');
    $state['tokens'] = ['access_token'=>$data['access_token'], 'refresh_token'=>$refresh, 'expires_at'=>time() + (int)$data['expires_in']];
}

function parasut_request(array &$state, string $method, string $path, array $query = [], ?array $body = null, ?callable $http = null): array
{
    $http ??= 'parasut_http';
    if (empty($state['tokens']['refresh_token'])) throw new InvalidArgumentException('Önce Paraşüt hesabınızı bağlayın.');
    if (($state['tokens']['expires_at'] ?? 0) <= time() + 30) parasut_token_exchange($state, ['grant_type'=>'refresh_token', 'refresh_token'=>$state['tokens']['refresh_token']], $http);
    $documentRead = $method === 'GET' && preg_match('~^/[0-9]+/(?:e_archives|e_invoices)/[0-9]+$~D', $path);
    if (!$documentRead && !preg_match('~^/(?:me|[0-9]+/(?:products|sales_invoices)(?:/[0-9]+)?)$~D', $path)) throw new InvalidArgumentException('Geçersiz Paraşüt API yolu.');
    $url = 'https://api.parasut.com/v4' . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    // Pace calls globally, including separate browser requests. Do not automatically
    // replay writes after timeouts: a successful create may have lost its response.
    $wait = 1.1 - (microtime(true) - ($state['last_request'] ?? 0));
    if ($wait > 0) usleep((int)($wait * 1000000));
    $state['last_request'] = microtime(true);
    return $http($method, $url, $body, $state['tokens']['access_token'], false);
}

function parasut_company(array $state): string
{
    $id = $state['config']['company_id'] ?? '';
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id)) throw new InvalidArgumentException('Paraşüt ayarlarında Firma ID seçin.');
    return $id;
}

function parasut_product_payload(array $product, array $options, string $currency): array
{
    $options = parasut_sync_options($options);
    $currency = $currency === 'TL' ? 'TRL' : $currency;
    if (!in_array($currency, ['TRL', 'USD', 'EUR', 'GBP'], true)) throw new InvalidArgumentException('Geçersiz döviz.');
    $name = trim((string)($product['kitapadi'] ?? ''));
    $price = $product['eder'] ?? 0;
    if ($name === '' || !is_numeric($price) || !is_finite((float)$price) || $price < 0) throw new InvalidArgumentException('Ürün adı veya fiyatı geçersiz: #' . $product['ID']);
    $code = parasut_product_code($product);
    if ($code === '') throw new InvalidArgumentException('Barkod/ISBN eksik: #' . $product['ID']);
    return ['data'=>['type'=>'products', 'attributes'=>[
        'name'=>$name, 'code'=>$code, 'barcode'=>$code,
        'vat_rate'=>$options['vat'], 'unit'=>$options['unit'],
        // Local eder is VAT-inclusive (same convention as the Excel E column).
        // The API product list_price is the tax-exclusive base price.
        'list_price'=>parasut_sale_price((float)$price, $options['discount'], $options['vat']),
        'currency'=>$currency, 'buying_price'=>0, 'buying_currency'=>$currency,
    ]]];
}

function parasut_normalize_code(string $code): string
{
    $code = mb_strtoupper(preg_replace('/[\s-]+/u', '', trim($code)) ?? '');
    return preg_match('/^0*$/D', $code) ? '' : $code;
}

function parasut_product_code(array $product): string
{
    return parasut_normalize_code((string)($product['barkod1'] ?? '')) ?: parasut_normalize_code((string)($product['isbn'] ?? ''));
}

function parasut_code_index(iterable $products): array
{
    $index = [];
    foreach ($products as $product) foreach (['barkod1', 'isbn'] as $field) {
        $code = parasut_normalize_code((string)($product[$field] ?? ''));
        if ($code !== '') $index[$code][(string)$product['ID']] = true;
    }
    return $index;
}

// Some Paraşüt lines carry the ISBN only in the name, sometimes after a stock ID.
function invoice_product_match(array $line, array $index): array
{
    $code = parasut_normalize_code((string)($line['urunBarKod'] ?? ''));
    $direct = $index[$code] ?? [];
    preg_match_all('/(?<![0-9])97[89](?:[\s-]?[0-9]){10}(?![0-9])/u', (string)($line['urunAD'] ?? ''), $found);
    $isbns = [];
    foreach ($found[0] as $raw) {
        $isbn = parasut_normalize_code($raw);
        $sum = 0;
        for ($i=0; $i<13; $i++) $sum += (int)$isbn[$i] * ($i % 2 ? 3 : 1);
        if ($sum % 10 === 0) $isbns[$isbn] = true;
    }
    $ids = $direct;
    foreach ($isbns as $isbn=>$_) $ids += $index[$isbn] ?? [];
    $embedded = count($isbns) === 1 ? (string)array_key_first($isbns) : '';
    $conflict = count($isbns)>1 || ($embedded!=='' && $code!=='' && $code!==$embedded
        && (preg_match('/^97[89][0-9]{10}$/D',$code) || ($direct && empty($index[$embedded]))));
    $source = !$direct && $embedded!=='' ? 'Ürün adındaki ISBN' : 'Barkod / ISBN';
    $matchCode = !$direct && $embedded!=='' ? $embedded : $code;
    return ['ids'=>$ids,'source'=>$source,'code'=>$matchCode,
        'id'=>!$conflict && count($ids)===1 ? (int)array_key_first($ids) : null,
        'reason'=>$conflict || count($ids)>1 ? 'ambiguous' : (!$ids ? ($matchCode==='' ? 'no_code' : 'not_found') : '')];
}

function parasut_product_skip_reason(array $product, array $index): ?string
{
    if (parasut_product_code($product) === '') return 'Barkod/ISBN eksik';
    foreach (['barkod1', 'isbn'] as $field) {
        $code = parasut_normalize_code((string)($product[$field] ?? ''));
        if ($code !== '' && count($index[$code] ?? []) > 1) return 'Tekrarlanan barkod/ISBN: ' . $code;
    }
    return null;
}

function parasut_find_products_by_code(array &$state, string $company, string $searchCode, callable $request): array
{
    $matches = []; $page = 1;
    do {
        $result = $request($state, 'GET', "/$company/products", ['filter'=>['code'=>$searchCode], 'page'=>['number'=>$page, 'size'=>25]]);
        if (!is_array($result['data'] ?? null)) throw new RuntimeException('Paraşüt ürün araması doğrulanamadı.');
        foreach ($result['data'] as $item) {
            if (parasut_normalize_code((string)($item['attributes']['code'] ?? '')) === $searchCode) $matches[(string)$item['id']] = $item;
        }
        $pages = max(1, (int)($result['meta']['total_pages'] ?? 1));
        if ($pages > 20) throw new RuntimeException('Ürün kodu araması çok fazla sonuç verdi; Paraşüt kodlarını kontrol edin.');
    } while (++$page <= $pages);
    return $matches;
}

function parasut_sync_product(array &$state, array $product, array $options, string $currency, ?callable $request = null): array
{
    $request ??= 'parasut_request';
    $company = parasut_company($state); $localId = (string)$product['ID'];
    $payload = parasut_product_payload($product, $options, $currency);
    $code = $payload['data']['attributes']['code'];
    $remote = null;
    $mapped = $state['products'][$company][$localId]['id'] ?? null;
    $searchCodes = [$code];
    // The Excel template uses the local ID as code. Verify its barcode before updating it.
    if ($mapped === null && $localId !== $code && ($state['excel_added'][$company][$localId] ?? null) === $code) {
        $searchCodes[] = $localId;
    }
    foreach ($searchCodes as $searchCode) {
        $matches = parasut_find_products_by_code($state, $company, $searchCode, $request);
        if (count($matches) > 1) return ['local_id'=>$localId, 'action'=>'skipped', 'reason'=>'Paraşüt’te tekrarlanan barkod/ISBN: ' . $code];
        if (!$matches) continue;
        if ($searchCode !== $code && parasut_normalize_code((string)(reset($matches)['attributes']['barcode'] ?? '')) !== $code) {
            return ['local_id'=>$localId, 'action'=>'skipped', 'reason'=>'Excel ürün kodu eşleşti ancak barkod farklı veya eksik.'];
        }
        $remote = (string)array_key_first($matches);
        break;
    }
    // Migrate previously linked database-ID codes without creating another remote card.
    if ($remote === null && $mapped !== null) {
        if (!preg_match('/^[0-9]+$/D', (string)$mapped)) throw new RuntimeException('Geçersiz ürün eşleştirmesi.');
        $existing = $request($state, 'GET', "/$company/products/$mapped");
        $existingCode = (string)($existing['data']['attributes']['code'] ?? '');
        if ($existingCode !== $localId && parasut_normalize_code($existingCode) !== $code) return ['local_id'=>$localId, 'action'=>'skipped', 'reason'=>'Eşleştirilmiş Paraşüt ürününün kodu değişmiş; kontrol edin.'];
        $remote = (string)$mapped;
    }
    if ($remote !== null && !preg_match('/^[0-9]+$/D', $remote)) throw new RuntimeException('Geçersiz Paraşüt ürün kimliği.');
    if ($remote !== null) $payload['data']['id'] = $remote;
    $result = $request($state, $remote === null ? 'POST' : 'PUT', "/$company/products" . ($remote === null ? '' : '/' . $remote), [], $payload);
    $id = (string)($result['data']['id'] ?? '');
    if (!preg_match('/^[0-9]+$/D', $id)) throw new RuntimeException('Paraşüt ürün kimliği alınamadı. Yenilemeden önce sonucu kontrol edin.');
    $state['products'][$company][$localId] = ['id'=>$id, 'code'=>$code, 'synced_at'=>gmdate(DATE_ATOM)];
    return ['local_id'=>$localId, 'remote_id'=>$id, 'action'=>$remote === null ? 'created' : 'updated'];
}

function parasut_invoice_match(array $remote, array $candidates, string $localCurrency): array
{
    $a = $remote['attributes'] ?? [];
    $number = preg_replace('/\s+/u', '', mb_strtoupper(trim((string)($a['invoice_no'] ?? ''))));
    if ($number === '') return ['status'=>'review', 'reason'=>'Paraşüt fatura numarası boş.', 'local_ids'=>[]];
    $type = ($a['item_type'] ?? '') === 'refund' ? 2 : 1;
    $matches = array_values(array_filter($candidates, fn($row) => (int)$row['FaturaTuru'] === $type
        && preg_replace('/\s+/u', '', mb_strtoupper(trim((string)$row['faturaNo']))) === $number));
    if (!$matches) return ['status'=>'missing', 'reason'=>'Bu numarayla yerel satış faturası bulunamadı.', 'local_ids'=>[]];
    $ids = array_map(fn($row)=>(int)$row['ID'], $matches);
    if (count($matches) !== 1) return ['status'=>'review', 'reason'=>'Aynı numarayla birden fazla yerel fatura var.', 'local_ids'=>$ids];
    $row = $matches[0]; $differences = [];
    if (substr((string)$row['FaturaTarih'], 0, 10) !== ($a['issue_date'] ?? '')) $differences[] = 'tarih';
    if (!is_numeric($a['net_total'] ?? null) || abs((float)$row['Toplam'] - (float)$a['net_total']) > 0.02) $differences[] = 'tutar';
    if (($a['currency'] ?? '') !== ($localCurrency === 'TL' ? 'TRL' : $localCurrency)) $differences[] = 'döviz';
    $tax = preg_replace('/\D/', '', (string)($a['tax_number'] ?? ''));
    if ($tax !== '' && $tax !== preg_replace('/\D/', '', (string)($row['AliciVergiNo'] ?? ''))) $differences[] = 'vergi no';
    return ['status'=>$differences ? 'review' : 'exists', 'reason'=>$differences ? 'Numara eşleşti; farklı alanlar: ' . implode(', ', $differences) : 'Fatura no, tarih, tutar ve döviz eşleşti.', 'local_ids'=>$ids];
}

function parasut_invoice_list(array &$state, PDO $pdo, int $page, string $printStatus, string $currency, ?callable $request = null): array
{
    $request ??= 'parasut_request';
    $company = parasut_company($state);
    $query = ['page'=>['number'=>max(1, $page), 'size'=>25], 'sort'=>'-issue_date', 'include'=>'contact,active_e_document,tags', 'filter'=>['item_type'=>'invoice,refund,export']];
    if ($printStatus !== '') {
        if (!in_array($printStatus, ['e_invoice_sent', 'e_archive_sent'], true)) throw new InvalidArgumentException('Geçersiz fatura filtresi.');
        $query['filter']['print_status'] = $printStatus;
    }
    $result = $request($state, 'GET', "/$company/sales_invoices", $query);
    $contacts = [];
    $scenarios = [];
    $tagNames = parasut_tag_names($result);
    foreach ($result['included'] ?? [] as $included) {
        if ($included['type'] === 'contacts') $contacts[(string)$included['id']] = $included['attributes']['name'] ?? '';
        if ($included['type'] === 'e_invoices') $scenarios[$included['id']] = $included['attributes']['scenario'] ?? '';
    }
    $rows = [];
    $find = $pdo->prepare("SELECT ID, faturaNo, FaturaTuru, FaturaTarih, Toplam, AliciVergiNo FROM faturabaslik
        WHERE UPPER(REPLACE(TRIM(faturaNo), ' ', '')) = ? AND FaturaTuru IN (1, 2)");
    foreach ($result['data'] ?? [] as $invoice) {
        $a = $invoice['attributes'];
        $number = preg_replace('/\s+/u', '', mb_strtoupper(trim((string)($a['invoice_no'] ?? ''))));
        $find->execute([$number]);
        $match = parasut_invoice_match($invoice, $find->fetchAll(PDO::FETCH_ASSOC), $currency);
        $doc = $invoice['relationships']['active_e_document']['data'] ?? [];
        $rows[] = ['id'=>$invoice['id'], 'number'=>$a['invoice_no'] ?? '', 'date'=>$a['issue_date'] ?? '',
            'document_type'=>$doc['type'] ?? '', 'scenario'=>$scenarios[$doc['id'] ?? ''] ?? '',
            'customer'=>$contacts[(string)($invoice['relationships']['contact']['data']['id'] ?? '')] ?? '',
            'total'=>$a['net_total'] ?? 0, 'currency'=>$a['currency'] ?? '', 'item_type'=>$a['item_type'] ?? '',
            'print_status'=>$a['print_status'] ?? '', 'match'=>$match,
            'tags'=>parasut_invoice_tags($invoice, $tagNames),
            'importable'=>$match['status'] === 'missing' && parasut_importable_type($invoice)];
    }
    return ['rows'=>$rows, 'page'=>$page, 'pages'=>max(1, (int)($result['meta']['total_pages'] ?? 1)), 'total'=>(int)($result['meta']['total_count'] ?? count($rows))];
}

function parasut_invoice_document(array &$state, string $id, ?callable $request = null): array
{
    if (!preg_match('/^[0-9]+$/D', $id)) throw new InvalidArgumentException('Geçersiz fatura ID.');
    $request ??= 'parasut_request';
    $company = parasut_company($state);
    $document = $request($state, 'GET', "/$company/sales_invoices/$id", ['include'=>'contact,details,details.product,active_e_document,tags']);
    if ((string)($document['data']['id'] ?? '') !== $id) throw new RuntimeException('Beklenmeyen fatura yanıtı.');
    return $document;
}

function parasut_invoice_view(array $document): array
{
    $invoice = $document['data'];
    $relations = $invoice['relationships'] ?? [];
    $items = [];
    foreach ($document['included'] ?? [] as $item) $items[$item['type']][$item['id']] = $item;
    $contact = $items['contacts'][$relations['contact']['data']['id'] ?? '']['attributes'] ?? [];
    $lines = [];
    if (!is_array($relations['details']['data'] ?? null)) throw new RuntimeException('Paraşüt fatura satırlarını döndürmedi.');
    foreach ($relations['details']['data'] as $ref) {
        $detail = $items['sales_invoice_details'][$ref['id']] ?? null;
        if (!$detail) throw new RuntimeException('Fatura satırlarının tamamı alınamadı.');
        $product = $items['products'][$detail['relationships']['product']['data']['id'] ?? '']['attributes'] ?? [];
        $lines[] = array_intersect_key($detail['attributes'], array_flip(['description','quantity','unit_price','discount_type','discount_value','vat_rate','net_total','vat_withholding_rate','excise_duty_value','communications_tax_rate']))
            + ['product'=>array_intersect_key($product, array_flip(['name','code','barcode','unit']))];
    }
    return ['header'=>array_intersect_key($invoice['attributes'], array_flip(['invoice_no','issue_date','due_date','description','currency','item_type','payment_status','billing_address','district','city','tax_number','tax_office','gross_total','total_discount','before_taxes_total','total_vat','total_excise_duty','total_communications_tax','total_vat_withholding','withholding','net_total','remaining'])),
        'tags'=>parasut_invoice_tags($invoice, parasut_tag_names($document)),
        'document_type'=>$relations['active_e_document']['data']['type'] ?? '',
        'scenario'=>$items['e_invoices'][$relations['active_e_document']['data']['id'] ?? '']['attributes']['scenario'] ?? '',
        'customer'=>array_intersect_key($contact, array_flip(['name','tax_number','tax_office','address','city','district','email'])), 'lines'=>$lines];
}

function parasut_tag_names(array $document): array
{
    $names = [];
    foreach ($document['included'] ?? [] as $item) {
        if ($item['type'] === 'tags') $names[$item['id']] = $item['attributes']['name'] ?? '';
    }
    return $names;
}

function parasut_invoice_tags(array $invoice, array $names): array
{
    $tags = [];
    foreach ($invoice['relationships']['tags']['data'] ?? [] as $ref) {
        $tags[] = ['id'=>(string)$ref['id'], 'name'=>trim($names[$ref['id']] ?? '')];
    }
    return $tags;
}

function parasut_importable_type(array $invoice): bool
{
    return in_array($invoice['relationships']['active_e_document']['data']['type'] ?? '', ['e_invoices','e_archives'], true)
        && in_array($invoice['attributes']['item_type'] ?? '', ['invoice', 'refund', 'export'], true);
}
