<?php
declare(strict_types=1);

function payment_book(PDO $db, int $id): ?array
{
    $query = $db->prepare('SELECT u.ID, u.kitapadi, a.ID AS author_id, a.FirmaAd, a.Ad, a.Soyad
        FROM asp_urun u LEFT JOIN adresdefteri a ON a.ID=u.CinYazarID WHERE u.ID=?');
    $query->execute([$id]);
    $book = $query->fetch(PDO::FETCH_ASSOC);
    if (!$book || !$book['author_id']) return null;
    return ['id'=>$id, 'title'=>$book['kitapadi'], 'author_id'=>(int)$book['author_id'],
        'author'=>trim((string)$book['FirmaAd']) ?: trim($book['Ad'].' '.$book['Soyad'])];
}

function author_payment_history(PDO $db, string $report, int $id): array
{
    // A historical recipient need not be the book's current author.
    $byBook = $report === 'product_sales';
    $filter = $byBook ? 'k.UrunID' : 'k.MusteriID';
    $query = $db->prepare("SELECT k.ID, k.islemTarihi, k.MusteriID, k.UrunID, k.urunAdi, k.urunAdet,
        k.Miktar, k.Aciklama, a.FirmaAd, a.Ad, a.Soyad, u.kitapadi, u.CinYazarID
        FROM kasa k LEFT JOIN adresdefteri a ON a.ID=k.MusteriID LEFT JOIN asp_urun u ON u.ID=k.UrunID
        WHERE k.Islem=2 AND k.urunAdet>0 AND $filter=?
        ORDER BY k.islemTarihi DESC, k.ID DESC");
    $query->execute([$id]);
    $rows = [];
    $quantity = $kurus = 0;
    foreach ($query as $row) {
        $quantity += (int)$row['urunAdet'];
        $kurus += (int)round((float)$row['Miktar'] * 100);
        $rows[] = [
            'id'=>(int)$row['ID'], 'date'=>substr((string)$row['islemTarihi'], 0, 10),
            'recipient'=>trim((string)$row['FirmaAd']) ?: trim($row['Ad'].' '.$row['Soyad']) ?: '#' . $row['MusteriID'],
            'book_id'=>(int)$row['UrunID'], 'book'=>$row['kitapadi'] ?: $row['urunAdi'] ?: 'Kitap belirtilmemiş',
            'review'=>!$row['CinYazarID'] || (int)$row['CinYazarID'] !== (int)$row['MusteriID'],
            'quantity'=>(int)$row['urunAdet'], 'amount'=>$row['Miktar'], 'note'=>$row['Aciklama']
        ];
    }
    return ['rows'=>$rows, 'quantity'=>$quantity, 'amount'=>$kurus / 100, 'book'=>$byBook ? payment_book($db,$id) : null];
}

function author_payment_record(PDO $db, array $input): array
{
    $book = payment_book($db, (int)($input['book_id'] ?? 0));
    if (!$book || $book['author_id'] !== (int)($input['author_id'] ?? 0)) {
        throw new InvalidArgumentException('Kitap veya yazar değişti. Satış geçmişini yenileyin.');
    }
    $date = (string)($input['date'] ?? '');
    $amount = (string)($input['amount'] ?? '');
    $quantity = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>4294967295]]);
    if (!$quantity || !preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$amount) || (float)$amount <= 0
        || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$parts) || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        throw new InvalidArgumentException('Ödeme tarihini, adedini ve tutarını kontrol edin.');
    }
    return ['MusteriID'=>$book['author_id'], 'UrunID'=>$book['id'], 'urunAdi'=>$book['title'],
        'islemTarihi'=>$date.' 00:00:00', 'Islem'=>2, 'KategoriID'=>1, 'FaturaID'=>0,
        'urunAdet'=>$quantity, 'Miktar'=>$amount, 'Aciklama'=>trim((string)($input['note'] ?? ''))];
}

function product_metric_columns(): array
{
    return ['Satış', 'İade', 'Yazara Verilen'];
}

function product_metric_aliases(): array
{
    return ['Satış'=>'metric_sales', 'İade'=>'metric_returns', 'Yazara Verilen'=>'metric_author_copies'];
}

function product_metrics_aggregate_sql(string $where = ''): string
{
    $authorCopy = 'COALESCE(metric_product.`CinYazarID`, 0) > 0
        AND CAST(metric_invoice.`MusteriID` AS UNSIGNED) = metric_product.`CinYazarID`';
    return "SELECT metric_line.`urunID` AS product_id,
        COALESCE(SUM(CASE WHEN metric_invoice.`FaturaTuru` = 1 AND NOT ($authorCopy) THEN COALESCE(metric_line.`miktar`, 0) ELSE 0 END), 0) AS metric_sales,
        COALESCE(SUM(CASE WHEN metric_invoice.`FaturaTuru` = 2 AND NOT ($authorCopy) THEN COALESCE(metric_line.`miktar`, 0) ELSE 0 END), 0) AS metric_returns,
        COALESCE(SUM(CASE WHEN metric_invoice.`FaturaTuru` = 1 AND ($authorCopy) THEN COALESCE(metric_line.`miktar`, 0) ELSE 0 END), 0) AS metric_author_copies
        FROM `faturadetay` metric_line
        JOIN `faturabaslik` metric_invoice ON metric_invoice.`ID` = metric_line.`faturaID`
        LEFT JOIN `asp_urun` metric_product ON metric_product.`ID` = metric_line.`urunID`
        $where
        GROUP BY metric_line.`urunID`";
}

function product_metrics_sort_join_sql(): string
{
    return 'LEFT JOIN (' . product_metrics_aggregate_sql() . ') product_metrics ON product_metrics.product_id = `base`.`ID`';
}

function product_metrics_for_ids(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));
    if ($ids === []) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $statement = db()->prepare(product_metrics_aggregate_sql("WHERE metric_line.`urunID` IN ($placeholders)"));
    $statement->execute($ids);
    $result = [];
    foreach ($statement->fetchAll() as $row) {
        $result[(int) $row['product_id']] = [
            'Satış'=>(int) $row['metric_sales'],
            'İade'=>(int) $row['metric_returns'],
            'Yazara Verilen'=>(int) $row['metric_author_copies'],
        ];
    }
    return $result;
}
