<?php
declare(strict_types=1);

require_once __DIR__ . '/parasut_service.php';

function catalog_price(int $kurus): int
{
    $percent = $kurus < 90000 ? 125 : 120;
    return intdiv($kurus * $percent + 50000, 100000) * 10;
}

function catalog_write(string $path, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $temp = $path . '.tmp';
    if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $path)) {
        throw new RuntimeException("Cannot save $path");
    }
}

function catalog_read(string $path): array
{
    if (!is_file($path)) throw new RuntimeException("Missing $path");
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function catalog_prices(PDO $db, string $dir, bool $apply): void
{
    $file = "$dir/prices.json";
    if (is_file("$dir/prices.done")) {
        echo "Prices already applied for this run.\n";
        return;
    }
    if (!is_file($file)) {
        $changes = [];
        foreach ($db->query('SELECT ID, eder FROM asp_urun WHERE eder > 0 ORDER BY ID') as $row) {
            $old = (int)round($row['eder'] * 100);
            $new = catalog_price($old);
            if ($old !== $new * 100) $changes[] = [(int)$row['ID'], $old, $new];
        }
        catalog_write($file, $changes);
    }
    $changes = catalog_read($file);
    $zero = count(array_filter($changes, fn($change)=>$change[2] === 0));
    echo count($changes) . " price changes ($zero become zero). Backup [ID, old kuruş, new TL] in $file\n";
    foreach (array_slice($changes, 0, 5) as [$id,$old,$new]) printf("#%d %.2f -> %d\n", $id, $old/100, $new);
    if (!$apply) return;
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' &&
        $db->query("SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='asp_urun'")->fetchColumn() !== 'InnoDB') {
        throw new RuntimeException('Transactional pricing requires InnoDB for asp_urun.');
    }
    $db->beginTransaction();
    try {
        $update = $db->prepare('UPDATE asp_urun SET eder=? WHERE ID=? AND ROUND(eder*100)=?');
        $check = $db->prepare('SELECT ROUND(eder*100) FROM asp_urun WHERE ID=?');
        foreach ($changes as [$id,$old,$new]) {
            $update->bindValue(1,$new,PDO::PARAM_INT);
            $update->bindValue(2,$id,PDO::PARAM_INT);
            $update->bindValue(3,$old,PDO::PARAM_INT);
            $update->execute();
            $check->execute([$id]);
            $actual = $check->fetchColumn();
            if ($actual === false || (int)$actual !== $new * 100) {
                throw new RuntimeException("Price conflict or overflow for #$id. No changes committed.");
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    catalog_write("$dir/prices.done", ['completed'=>gmdate(DATE_ATOM)]);
    echo "Local prices committed.\n";
}

function catalog_request(string $company, string $method, string $suffix, array $query = [], ?array $body = null): array
{
    for ($attempt=0; ; $attempt++) {
        try {
            return parasut_state(function (&$state) use ($company,$method,$suffix,$query,$body) {
                if (parasut_company($state) !== $company) throw new RuntimeException('Connected company changed.');
                return parasut_request($state, $method, "/$company/products$suffix", $query, $body);
            });
        } catch (ParasutHttpException $e) {
            if ($attempt >= 3 || ($e->status !== 429 && !($method === 'GET' && $e->status >= 500))) throw $e;
            $seconds = 12 * (2 ** $attempt);
            fwrite(STDERR, "HTTP {$e->status}, retrying in {$seconds}s.\n");
            sleep($seconds);
        }
    }
}

function catalog_product(array $row): array
{
    $id = (string)($row['id'] ?? '');
    $a = $row['attributes'] ?? [];
    if (($row['type'] ?? '') !== 'products' || !preg_match('/^[1-9][0-9]*$/D',$id)
        || !isset($a['name']) || !array_key_exists('code',$a) || !array_key_exists('barcode',$a)
        || !is_bool($a['archived'] ?? null)) {
        throw new RuntimeException("Incomplete product response for #$id. Stopping.");
    }
    return ['id'=>$id] + array_intersect_key($a,array_flip(['name','code','barcode','archived','currency','vat_rate','list_price','created_at']));
}

function catalog_retrieve(string $dir, callable $request): void
{
    if (is_file("$dir/products.json")) {
        echo "Snapshot complete. Use a new run for a fresh retrieval.\n";
        return;
    }
    $rows = [];
    $pages = $total = null;
    for ($page=1; $pages === null || $page <= $pages; $page++) {
        $file = "$dir/page-$page.json";
        $cached = is_file($file);
        $result = $cached ? catalog_read($file) : $request('GET','',['page'=>['number'=>$page,'size'=>25], 'sort'=>'id']);
        $meta = $result['meta'] ?? [];
        if (!isset($meta['total_pages'], $meta['total_count']) || !is_array($result['data'] ?? null)
            || (int)($meta['current_page'] ?? $page) !== $page) throw new RuntimeException("Invalid page $page");
        $pages ??= (int)$meta['total_pages'];
        $total ??= (int)$meta['total_count'];
        if ($pages !== (int)$meta['total_pages'] || $total !== (int)$meta['total_count'] || $total < 1) {
            throw new RuntimeException('Empty or changed catalogue. Retrieve with a new run.');
        }
        foreach ($result['data'] as $item) {
            $product = catalog_product($item);
            if (isset($rows[$product['id']])) throw new RuntimeException('Duplicate remote ID. Retrieve with a new run.');
            $rows[$product['id']] = $product;
        }
        if (!$cached) {
            catalog_write($file, ['data'=>$result['data'],'meta'=>$meta]);
            echo "Page $page/$pages\n";
        }
    }
    if (count($rows) !== $total) throw new RuntimeException('Snapshot count mismatch. Use a new run.');
    catalog_write("$dir/products.json",$rows);
    echo "$total products retrieved.\n";
}

// An Excel product code is the local primary key. Never guess a link solely
// from a similar title, or treat an unmatched code as proof of a legacy card.
function catalog_plan(array $local, array $remote, array $mappings): array
{
    $index = parasut_code_index($local);
    $linked = [];
    foreach ($mappings as $localId=>$map) {
        if (!empty($map['id'])) $linked[$map['id']][] = $localId;
    }
    $plan = ['archive'=>[], 'update'=>[], 'review'=>[], 'unchanged'=>0, 'archived'=>0];
    $matches = [];
    foreach ($remote as $id=>$row) {
        if ($row['archived']) { $plan['archived']++; continue; }
        $code = trim((string)$row['code']);
        $barcode = parasut_normalize_code((string)$row['barcode']);
        if ($code === '' && trim((string)$row['barcode']) === '' && !isset($linked[$id])) {
            $plan['archive'][$id] = ['name'=>$row['name'],'archived'=>true];
            continue;
        }
        $candidates = $linked[$id] ?? [];
        if (isset($local[$code])) $candidates[] = $code;
        elseif ($code !== '' && isset($index[parasut_normalize_code($code)])) {
            array_push($candidates, ...array_keys($index[parasut_normalize_code($code)]));
        } elseif ($code === '' && $barcode !== '') {
            array_push($candidates, ...array_keys($index[$barcode] ?? []));
        }
        $candidates = array_unique($candidates);
        $key = reset($candidates);
        if (count($candidates) !== 1 || !isset($local[$key])) {
            $plan['review'][$id] = 'Missing or ambiguous local ID';
            continue;
        }
        $book = $local[$key];
        $title = trim((string)$book['kitapadi']);
        $prefix = $barcode ?: parasut_product_code($book);
        $name = $prefix !== '' && !str_starts_with($title, $prefix) ? "$prefix - $title" : $title;
        if (($barcode !== '' && !isset($index[$barcode][$key]))
            || ($barcode === '' && !in_array(trim($row['name']), [$title,$name], true))
            || (!empty($mappings[$key]['id']) && (string)$mappings[$key]['id'] !== (string)$id)) {
            $plan['review'][$id] = 'Conflicting barcode, name or mapping';
            continue;
        }
        $matches[$key][$id] = $name;
    }
    foreach ($matches as $key=>$items) {
        foreach ($items as $id=>$name) {
            $row = $remote[$id];
            $book = $local[$key];
            if (count($items) > 1) { $plan['review'][$id] = 'Multiple active cards for one book'; continue; }
            if (!in_array($row['currency'] ?? '', ['TRL','TRY','TL'],true) || !is_numeric($row['vat_rate'] ?? null)
                || $row['vat_rate'] < 0 || $row['vat_rate'] > 100 || !is_numeric($book['eder']) || $book['eder'] < 0
                || trim((string)$book['kitapadi']) === '' || !is_numeric($row['list_price'] ?? null)) {
                $plan['review'][$id] = 'Check currency, VAT, title or price';
                continue;
            }
            // Local prices include VAT. Retain the card's VAT, code, barcode and unit.
            $price = round($book['eder'] * 100 / (100 + $row['vat_rate']), 2);
            if ($name === $row['name'] && abs($price - $row['list_price']) < 0.005) {
                $plan['unchanged']++;
                continue;
            }
            $plan['update'][$id] = ['name'=>$name, 'list_price'=>$price];
        }
    }
    return $plan;
}

function catalog_matches(array $row, array $changes): bool
{
    foreach ($changes as $field=>$value) {
        if (!isset($row[$field])) return false;
        if ($field === 'list_price') {
            if (!is_numeric($row[$field]) || abs($row[$field]-$value) >= 0.005) return false;
        } elseif ($row[$field] !== $value) return false;
    }
    return true;
}

function catalog_push(string $dir, string $action, array $remote, array $jobs, callable $request, int $limit): void
{
    $done = "$dir/$action-done";
    if (!is_dir($done) && !mkdir($done,0700)) throw new RuntimeException("Cannot create $done");
    $count = $skipped = 0;
    foreach ($jobs as $id=>$changes) {
        $marker = "$done/$id.json";
        if (is_file($marker) && catalog_read($marker) == $changes) { $skipped++; continue; }
        if ($count >= $limit) break;
        echo "$action #$id ";
        // Check every archive candidate immediately before writing. A failed
        // PUT can also be reconciled on resume without repeating the change.
        $pending = "$dir/$action-pending-$id.json";
        $already = false;
        if ($action === 'archive' || is_file($pending)) {
            $live = catalog_product($request('GET',"/$id")['data']);
            if ($live['id'] !== (string)$id) throw new RuntimeException('Wrong response ID.');
            $already = catalog_matches($live, $changes);
            if (!$already && $live != $remote[$id]) throw new RuntimeException("Remote #$id changed. Recheck with a fresh retrieval.");
        }
        if (!$already) {
            catalog_write($pending, $changes);
            $body = ['data'=>['type'=>'products','id'=>(string)$id,'attributes'=>$changes]];
            $response = $request('PUT',"/$id",[],$body);
            $saved = catalog_product($response['data'] ?? []);
            if ($saved['id'] !== (string)$id || !catalog_matches($saved,$changes)) {
                throw new RuntimeException("Paraşüt did not confirm $action for #$id. Inspect the card before continuing.");
            }
        }
        catalog_write($marker, $changes);
        if (is_file($pending)) unlink($pending);
        $count++;
        echo "verified ($count)\n";
    }
    echo "$count verified this invocation, $skipped previously completed.\n";
}
