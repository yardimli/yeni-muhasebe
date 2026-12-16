<?php
declare(strict_types=1);

function parasut_exported(array $state, string $company, array $product): bool
{
    $mapping = $state['products'][$company][$product['ID']] ?? null;
    $code = parasut_product_code($product);
    return (!empty($mapping['id']) && (!isset($mapping['code']) || $mapping['code'] === $code))
        || ($state['excel_added'][$company][$product['ID']] ?? null) === $code;
}

function parasut_excel_snapshot(iterable $products, array &$codes): Generator
{
    foreach ($products as $product) {
        $codes[$product['ID']] = parasut_product_code($product);
        yield $product;
    }
}

function parasut_save_download(array &$state, string $company, string $user, array $codes): array
{
    if ($company !== parasut_company($state)) throw new InvalidArgumentException('Firma değişti. Yeniden indirin.');
    $token = bin2hex(random_bytes(16));
    $info = ['token'=>$token, 'count'=>count($codes), 'time'=>time(), 'company'=>$company];
    $downloads = $state['excel_downloads'][$company][$user] ?? [];
    $downloads[$token] = $info + ['codes'=>$codes];
    $state['excel_downloads'][$company][$user] = array_slice($downloads, -10, null, true);
    return $info;
}

function parasut_pending_downloads(array $state, string $user): array
{
    $company = $state['config']['company_id'] ?? '';
    $downloads = $state['excel_downloads'][$company][$user] ?? [];
    return array_map(fn($item)=>array_diff_key($item, ['codes'=>true]), array_reverse(array_values($downloads)));
}

function parasut_mark_downloads(array &$state, string $user, array $tokens): int
{
    $company = parasut_company($state);
    if (!$tokens || count($tokens) > 10) throw new InvalidArgumentException('Excel dosyası seçin.');
    $downloads = $state['excel_downloads'][$company][$user] ?? [];
    foreach ($tokens as $token) {
        if (!is_string($token) || !isset($downloads[$token])) throw new InvalidArgumentException('İndirme bulunamadı. Ekranı yeniden açın.');
    }
    $codes = [];
    foreach ($downloads as $token=>$download) {
        if (!in_array($token, $tokens, true)) continue;
        $codes = array_replace($codes, $download['codes']);
        unset($state['excel_downloads'][$company][$user][$token]);
    }
    $state['excel_added'][$company] = array_replace($state['excel_added'][$company] ?? [], $codes);
    return count($codes);
}

function parasut_plan_summary(array $plan): array
{
    return ['plan_id'=>$plan['id'], 'total'=>count($plan['rows']), 'done'=>count($plan['results']),
        'skipped'=>count(array_filter($plan['results'], fn($r)=>$r['action'] === 'skipped')),
        'updated'=>$plan['updated'], 'settings'=>$plan['settings']];
}

function parasut_plan_preview(array $plan, array $state): array
{
    $company = parasut_company($state);
    $preview = [];
    foreach ($plan['rows'] as $product) {
        $payload = parasut_product_payload($product, $plan['settings'], $plan['currency']);
        $preview[] = ['id'=>$product['ID'], 'code'=>parasut_product_code($product), 'name'=>$product['kitapadi'],
            'price'=>$product['eder'], 'api_price'=>$payload['data']['attributes']['list_price'],
            'remote_id'=>$state['products'][$company][$product['ID']]['id'] ?? null];
    }
    return ['plan_id'=>$plan['id'], 'discount'=>$plan['settings']['discount'], 'full'=>$plan['settings']['full'],
        'rows'=>$preview, 'results'=>$plan['results'], 'total'=>count($preview), 'currency'=>$plan['currency'],
        'already'=>$plan['already'], 'skipped'=>[]];
}

// A single editor action must never replace a resumable bulk export.
function parasut_sync_book(PDO $pdo, array &$state, int $id, string $currency, ?callable $request = null): array
{
    $request ??= 'parasut_request';
    $company = parasut_company($state);
    $stmt = $pdo->prepare('SELECT ID, barkod1, isbn, kitapadi, eder FROM asp_urun WHERE ID=?');
    $stmt->execute([$id]);
    $book = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$book || !is_numeric($book['eder'])) throw new InvalidArgumentException('Ürün veya fiyat bulunamadı.');
    $index = parasut_code_index($pdo->query('SELECT ID, barkod1, isbn FROM asp_urun'));
    $reason = parasut_product_skip_reason($book, $index);
    if ($reason !== null) throw new InvalidArgumentException($reason);
    $code = parasut_product_code($book);
    $payload = parasut_product_payload($book, [], $currency);
    $attrs = &$payload['data']['attributes'];
    if (!str_starts_with($attrs['name'], $code)) $attrs['name'] = $code . ' - ' . $attrs['name'];
    $attrs['list_price'] = round((float)$book['eder'], 2);

    $matches = [];
    foreach (array_unique([$code, (string)$id, parasut_normalize_code((string)$book['isbn'])]) as $key) {
        if ($key !== '') $matches += parasut_find_products_by_code($state, $company, $key, $request);
    }
    $mapping = $state['products'][$company][$id] ?? null;
    $mapped = (string)($mapping['id'] ?? '');
    if (count($matches) > 1 || ($mapped !== '' && !isset($matches[$mapped]))) {
        throw new InvalidArgumentException('Paraşüt ürün eşleşmesi belirsiz. Ürün kodunu ve barkodu kontrol edin.');
    }
    $remote = $matches ? (string)array_key_first($matches) : null;
    if ($remote === null && isset($state['excel_added'][$company][$id])) {
        throw new InvalidArgumentException('Excel ile aktarılan kart bulunamadı. Paraşüt ürün kodunu kontrol edin.');
    }
    if ($remote !== null) {
        $card = $matches[$remote]['attributes'];
        $barcode = parasut_normalize_code((string)($card['barcode'] ?? ''));
        if (!preg_match('/^[1-9][0-9]*$/D', $remote) || ($card['archived'] ?? true)
            || ($barcode !== $code && ($barcode !== '' || parasut_normalize_code($card['code']) !== $code))) {
            throw new InvalidArgumentException('Paraşüt kartı arşivde veya barkod uyuşmuyor. Kartı kontrol edin.');
        }
        $vat = $card['vat_rate'] ?? null;
        $unitCurrency = $card['currency'] ?? '';
        if (in_array($unitCurrency, ['TL','TRY'], true)) $unitCurrency = 'TRL';
        if ($unitCurrency !== $attrs['currency'] || !is_numeric($vat) || $vat < 0 || $vat > 100) {
            throw new InvalidArgumentException('Paraşüt kartının para birimini ve KDV oranını kontrol edin.');
        }
        // Preserve the Excel code, unit, buying price and tax settings.
        $payload['data']['id'] = $remote;
        $attrs = ['name'=>$attrs['name'], 'list_price'=>round($book['eder'] * 100 / (100 + $vat), 2)];
    }
    $path = "/$company/products" . ($remote === null ? '' : "/$remote");
    $result = $request($state, $remote === null ? 'POST' : 'PUT', $path, [], $payload);
    $saved = (string)($result['data']['id'] ?? '');
    if (!preg_match('/^[1-9][0-9]*$/D', $saved) || ($remote !== null && $remote !== $saved)) {
        throw new RuntimeException('Paraşüt yanıtı doğrulanamadı. Tekrar denemeden önce kartı kontrol edin.');
    }
    $state['products'][$company][$id] = ['id'=>$saved, 'code'=>$code, 'synced_at'=>gmdate(DATE_ATOM)];
    return ['local_id'=>$id, 'remote_id'=>$saved, 'action'=>$remote === null ? 'created' : 'updated'];
}

function parasut_build_plan(PDO $pdo, array $state, array $input, string $currency): array
{
    $company = parasut_company($state);
    $settings = parasut_sync_options($input) + ['producer_ids'=>$input['producer_ids'] ?? [],
        'exclude_zero'=>$input['exclude_zero'] ?? false, 'full'=>$input['full'] ?? false];
    if (!is_bool($settings['exclude_zero']) || !is_bool($settings['full'])) throw new InvalidArgumentException('Geçersiz aktarım seçeneği.');
    $index = parasut_code_index($pdo->query('SELECT ID, barkod1, isbn FROM asp_urun'));
    $rows = []; $skipped = []; $already = 0;
    foreach (parasut_products($pdo, $settings['producer_ids'], $settings['exclude_zero'], newestFirst:true) as $product) {
        if (!$settings['full'] && parasut_exported($state, $company, $product)) { $already++; continue; }
        if (count($rows) + count($skipped) >= 10000) throw new InvalidArgumentException('Tek aktarımda en fazla 10.000 ürün seçin; üreticileri bölerek aktarın.');
        $reason = parasut_product_skip_reason($product, $index);
        if ($reason !== null) { $skipped[] = ['id'=>$product['ID'], 'name'=>$product['kitapadi'], 'reason'=>$reason]; continue; }
        $rows[] = array_intersect_key($product, array_flip(['ID','barkod1','isbn','kitapadi','eder']));
    }
    if (!$rows && !$skipped && !$already) throw new InvalidArgumentException('Seçiminize uygun ürün bulunamadı.');
    $plan = ['id'=>bin2hex(random_bytes(16)), 'settings'=>$settings, 'currency'=>$currency, 'rows'=>$rows,
        'fingerprint'=>parasut_config_fingerprint($state), 'already'=>$already, 'results'=>[], 'updated'=>time(),
        'previous'=>$state['exports'][$company]['id'] ?? null];
    $preview = parasut_plan_preview($plan, $state);
    $preview['skipped'] = $skipped;
    return [$plan, $preview];
}

function parasut_sync_step(PDO $pdo, array &$state, ?array $pending, string $id, int $index, ?callable $request = null): array
{
    $company = parasut_company($state);
    $active = $state['exports'][$company] ?? null;
    if (($active['id'] ?? null) !== $id) {
        if ($index !== 0 || ($pending['id'] ?? null) !== $id || !isset($pending['settings'], $pending['rows'][0])
            || $pending['previous'] !== ($active['id'] ?? null) || $pending['updated'] < time() - 86400
            || !hash_equals($pending['fingerprint'], parasut_config_fingerprint($state))) {
            throw new InvalidArgumentException('Önizleme değişti. Aktarım ekranını yeniden açın.');
        }
        $state['exports'][$company] = $pending;
    }
    $plan = &$state['exports'][$company];
    if (!hash_equals($plan['fingerprint'], parasut_config_fingerprint($state))) throw new InvalidArgumentException('Bağlantı değişti. Yeniden önizleyin.');
    if (isset($plan['results'][$index])) return $plan['results'][$index];
    if ($index !== count($plan['results']) || !isset($plan['rows'][$index])) throw new InvalidArgumentException('Geçersiz ürün sırası.');
    $product = $plan['rows'][$index];
    $lookup = $pdo->prepare('SELECT ID, barkod1, isbn FROM asp_urun WHERE ID=?');
    $lookup->execute([$product['ID']]);
    $current = $lookup->fetch(PDO::FETCH_ASSOC);
    $reason = null;
    if (!$current) $reason = 'Ürün silinmiş';
    elseif (parasut_product_code($current) !== parasut_product_code($product)) $reason = 'Barkod/ISBN önizlemeden sonra değişmiş';
    elseif (!$plan['settings']['full'] && parasut_exported($state, $company, $current)) $reason = 'Daha önce aktarıldı';
    else $reason = parasut_product_skip_reason($current, parasut_code_index($pdo->query('SELECT ID, barkod1, isbn FROM asp_urun')));
    $result = $reason !== null ? ['local_id'=>$product['ID'], 'action'=>'skipped', 'reason'=>$reason]
        : parasut_sync_product($state, $product, $plan['settings'], $plan['currency'], $request);
    $plan['results'][] = $result;
    $plan['updated'] = time();
    return $result;
}
