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
