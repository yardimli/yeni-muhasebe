<?php
declare(strict_types=1);

function invoice_calculate_lines(array $lines): array
{
    if (!$lines) throw new InvalidArgumentException('En az bir fatura satırı ekleyin.');
    $totals = ['OnToplam'=>0, 'Indirim'=>0, 'KDV'=>0, 'Toplam'=>0, 'UrunSayisi'=>0];
    foreach ($lines as &$line) {
        foreach (['miktar'=>1, 'urunEder'=>0, 'urunIndirim'=>50, 'urunKDV'=>0] as $field=>$default) {
            $value = $line[$field] ?? $default;
            if (!is_numeric($value) || !is_finite((float)$value) || $value < 0) throw new InvalidArgumentException('Geçersiz satır değeri: ' . $field);
            $line[$field] = (float)$value;
        }
        if ($line['miktar'] < 1 || floor($line['miktar']) != $line['miktar'] || $line['urunIndirim'] > 100 || $line['urunKDV'] > 100 || floor($line['urunIndirim']) != $line['urunIndirim'] || floor($line['urunKDV']) != $line['urunKDV']) throw new InvalidArgumentException('Miktar ve yüzdeler geçersiz.');
        if (trim((string)($line['urunAD'] ?? '')) === '') throw new InvalidArgumentException('Ürün adı gereklidir.');
        $line['urunEder'] = round($line['urunEder'], 2);
        $gross = round($line['miktar'] * $line['urunEder'], 2);
        $discount = round($gross * $line['urunIndirim'] / 100, 2);
        $tax = round(($gross - $discount) * $line['urunKDV'] / 100, 2);
        $line['urunKDVsizToplam'] = round($line['urunEder'] * (1 - $line['urunIndirim'] / 100), 2);
        $totals['OnToplam'] += $gross;
        $totals['Indirim'] += $discount;
        $totals['KDV'] += $tax;
        $totals['Toplam'] += $gross - $discount + $tax;
        $totals['UrunSayisi'] += $line['miktar'];
    }
    unset($line);
    return ['lines'=>$lines, 'totals'=>$totals];
}

function invoice_edit_snapshot(int $id, bool $lock = false): array
{
    $suffix = $lock && db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $query = db()->prepare("SELECT * FROM faturabaslik WHERE ID=?$suffix");
    $query->execute([$id]);
    $header = $query->fetch(PDO::FETCH_ASSOC);
    if (!$header) throw new InvalidArgumentException('Fatura bulunamadı.');
    $query = db()->prepare("SELECT * FROM faturadetay WHERE faturaID=? ORDER BY ID$suffix");
    $query->execute([$id]);
    $lines = $query->fetchAll(PDO::FETCH_ASSOC);
    $version = hash('sha256', serialize([$header,$lines]));
    foreach ($lines as &$line) {
        foreach (['urunIndirim','urunKDV','urunEder'] as $field) $line[$field] ??= 0;
    }
    return compact('header','lines','version');
}

function invoice_update_fields(string $table, int $id, array $values): void
{
    $values = array_intersect_key($values, column_map($table));
    if (!$values) return;
    $columns = array_map(fn($name)=>quoted_identifier($name).'=?', array_keys($values));
    db()->prepare('UPDATE '.quoted_identifier($table).' SET '.implode(',', $columns).' WHERE ID=?')
        ->execute([...array_values($values), $id]);
}

// Update only the fields owned by the invoice editor. Keep payment links, source
// metadata, and surviving detail IDs intact, even for older imported invoices.
function invoice_update(int $id, array $payload, array $header, array $customer, array $calculated): void
{
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $engines = db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('faturabaslik','faturadetay') AND ENGINE='InnoDB'")->fetchColumn();
        if ((int)$engines !== 2) throw new InvalidArgumentException('Fatura düzenlemek için fatura tabloları InnoDB olmalıdır.');
    }
    db()->beginTransaction();
    try {
        $snapshot = invoice_edit_snapshot($id, true);
        if (($payload['version'] ?? '') !== $snapshot['version']) {
            throw new InvalidArgumentException('Fatura değişti. Düzenleme penceresini kapatıp yeniden açın.');
        }
        $before = $snapshot['header'];
        $old = array_column($snapshot['lines'], null, 'ID');
        $changedCustomer = (int)$before['MusteriID'] !== (int)$customer['MusteriID'];
        if ($changedCustomer) $header = array_merge($header, $customer);
        else unset($header['MusteriID']);
        if ($header['faturaNo'] !== $before['faturaNo'] && trim($header['faturaNo']) !== '') {
            $duplicate = db()->prepare('SELECT ID FROM faturabaslik WHERE faturaNo=? AND ID<>? LIMIT 1');
            $duplicate->execute([$header['faturaNo'], $id]);
            if ($duplicate->fetchColumn()) throw new InvalidArgumentException('Bu fatura numarası zaten kayıtlı.');
        }
        if (str_starts_with((string)$before['FaturaNotlar'], 'Parasut e-')) unset($header['FaturaNotlar']);
        elseif (mb_strlen($header['FaturaNotlar']) > 255) throw new InvalidArgumentException('Notlar en fazla 255 karakter olabilir.');
        $financial = false;
        foreach ($calculated['lines'] as $line) {
            $lineId = (int)($line['ID'] ?? 0);
            $fields = array_intersect_key($line, array_flip(['urunAD','miktar','urunEder','urunIndirim','urunKDV','urunKDVsizToplam']));
            if (!$lineId) {
                $fields['urunID'] = empty($line['urunID']) ? null : (int)$line['urunID'];
                if ($fields['urunID'] && !fetch_record('asp_urun', $fields['urunID'])) throw new InvalidArgumentException('Ürün bulunamadı.');
                $fields['urunBarKod'] = $line['urunBarKod'] ?? '';
                invoice_insert('faturadetay', $fields + ['faturaID'=>$id,'musteriID'=>$customer['MusteriID']]);
                $financial = true;
                continue;
            }
            $prev = $old[$lineId] ?? null;
            if (!$prev || (int)$prev['urunID'] !== (int)($line['urunID'] ?? 0)) throw new InvalidArgumentException('Geçersiz fatura satırı.');
            unset($old[$lineId]);
            $changes = [];
            foreach (['miktar','urunEder','urunIndirim','urunKDV'] as $key) {
                if ((float)$fields[$key] !== (float)$prev[$key]) $changes[$key] = $fields[$key];
            }
            if ($changes) {
                $financial = true;
                $changes['urunKDVsizToplam'] = $fields['urunKDVsizToplam'];
            }
            if ($prev['urunAD'] !== $fields['urunAD']) $changes['urunAD'] = $fields['urunAD'];
            if ($changedCustomer) $changes['musteriID'] = $customer['MusteriID'];
            invoice_update_fields('faturadetay', $lineId, $changes);
        }
        foreach ($payload['removed'] ?? [] as $removed) {
            if (!isset($old[$removed])) throw new InvalidArgumentException('Geçersiz silme isteği.');
            db()->prepare('DELETE FROM faturadetay WHERE ID=? AND faturaID=?')->execute([$removed,$id]);
            unset($old[$removed]);
            $financial = true;
        }
        if ($old) throw new InvalidArgumentException('Eksik fatura satırları var. Faturayı yeniden açın.');
        if ($financial) $header += $calculated['totals'];
        invoice_update_fields('faturabaslik', $id, $header);
        db()->commit();
    } catch (Throwable $error) {
        if (db()->inTransaction()) db()->rollBack();
        throw $error;
    }
}

function invoice_insert(string $table, array $record): int
{
    $values = array_intersect_key($record, column_map($table));
    $names = array_map('quoted_identifier', array_keys($values));
    $statement = db()->prepare('INSERT INTO ' . quoted_identifier($table) . ' (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')');
    $statement->execute(array_values($values));
    return (int)db()->lastInsertId();
}

function invoice_customer(int $id): ?array
{
    $statement = db()->prepare('SELECT a.ID AS MusteriID, COALESCE(NULLIF(a.FirmaAd, \'\'), CONCAT_WS(\' \', a.Ad, a.Soyad)) AS AliciAd, a.Adres AS AliciAdres, a.VergiD AS AliciVergiD, a.VergiNo AS AliciVergiNo, COALESCE(i.ilce, \'\') AS AliciIlce, COALESCE(s.sehir, a.sehirAD, \'\') AS AliciSehir FROM adresdefteri a LEFT JOIN ilceler i ON i.ID=a.Ilce LEFT JOIN sehirler s ON s.ID=a.Sehir WHERE a.ID=?');
    $statement->execute([$id]);
    return $statement->fetch() ?: null;
}
