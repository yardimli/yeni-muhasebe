<?php
declare(strict_types=1);

function parasut_producers(PDO $pdo): array
{
    return $pdo->query("SELECT COALESCE(p.ureticiID, 0) AS ID, MAX(u.uretici) AS name, COUNT(*) AS product_count
        FROM asp_urun p LEFT JOIN ureticiler u ON u.ID = p.ureticiID
        GROUP BY COALESCE(p.ureticiID, 0) ORDER BY name, ID")->fetchAll(PDO::FETCH_ASSOC);
}

function parasut_products(PDO $pdo, mixed $ids, bool $excludeZero): PDOStatement
{
    if (!is_array($ids) || !$ids || count($ids) > 10000) {
        throw new InvalidArgumentException('En az bir üretici seçin.');
    }
    foreach ($ids as $id) {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^\d{1,10}$/D', (string)$id)) {
            throw new InvalidArgumentException('Geçersiz üretici ID.');
        }
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $statement = $pdo->prepare("SELECT p.ID, p.kitapadi, p.isbn, p.barkod1, p.eder,
            g.grup AS category_name
        FROM asp_urun p
        LEFT JOIN urungruplari g ON g.ID = p.urunGrupID
        WHERE COALESCE(p.ureticiID, 0) IN ($placeholders)"
        . ($excludeZero ? ' AND COALESCE(p.eder, 0) <> 0' : '') . ' ORDER BY p.ID');
    foreach ($ids as $index => $id) $statement->bindValue($index + 1, $id, PDO::PARAM_INT);
    $statement->execute();
    return $statement;
}

function parasut_product_values(array $product, string $currency, int $vat, string $unit): array
{
    if (trim((string)$product['kitapadi']) === '') {
        throw new InvalidArgumentException('Ürün adı boş: #' . $product['ID']);
    }
    return [
        (string)$product['kitapadi'], (string)$product['ID'],
        trim((string)$product['barkod1']) !== '' ? (string)$product['barkod1'] : (string)$product['isbn'],
        $vat, 'E',
        0, null, (float)($product['eder'] ?? 0), $currency,
        (string)($product['category_name'] ?? ''), $unit,
        null, null, null, null,
    ];
}

// Reuse the supplied workbook so headers, help text, styles and column order stay exact.
function parasut_write_workbook(iterable $products, string $currency, string $destination, array $options = []): int
{
    $vat = $options['vat'] ?? 0;
    $unit = $options['unit'] ?? 'Adet';
    if (!is_int($vat) || !in_array($vat, [0, 1, 10, 20], true)) {
        throw new InvalidArgumentException('KDV oranı 0, 1, 10 veya 20 olmalıdır.');
    }
    if (!is_string($unit) || trim($unit) === '' || mb_strlen($unit) > 100 || preg_match('/[\x00-\x1F]/', $unit)) {
        throw new InvalidArgumentException('Geçerli bir birim girin (en fazla 100 karakter).');
    }
    $unit = trim($unit);
    $currency = $currency === 'TL' ? 'TRL' : $currency;
    if (!in_array($currency, ['TRL', 'USD', 'EUR', 'GBP'], true)) {
        throw new InvalidArgumentException('Paraşüt için desteklenmeyen para birimi.');
    }
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('Excel dışa aktarımı için PHP zip eklentisi gereklidir.');
    if (!copy(__DIR__ . '/../resources/templates/parasut_hizmet_ve_urunler.xlsx', $destination)) {
        throw new RuntimeException('Excel şablonu kopyalanamadı.');
    }
    $zip = new ZipArchive();
    if ($zip->open($destination) !== true) throw new RuntimeException('Excel dosyası açılamadı.');
    try {
        $document = new DOMDocument();
        $document->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'), LIBXML_NONET);
        $namespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $data = $document->getElementsByTagName('sheetData')->item(0);
        foreach (iterator_to_array($data->childNodes) as $row) {
            if ($row instanceof DOMElement && (int)$row->getAttribute('r') > 3) $data->removeChild($row);
        }
        $count = 0;
        foreach ($products as $product) {
            $values = parasut_product_values($product, $currency, $vat, $unit);
            $number = ++$count + 3;
            $row = $document->createElementNS($namespace, 'row');
            $row->setAttribute('r', (string)$number);
            foreach ($values as $index => $value) {
                $cell = $document->createElementNS($namespace, 'c');
                $cell->setAttribute('r', chr(65 + $index) . $number);
                $cell->setAttribute('s', in_array($index, [5, 7, 11, 13, 14], true) ? '16' : '13');
                if (is_int($value) || is_float($value)) {
                    $cell->appendChild($document->createElementNS($namespace, 'v', (string)$value));
                } elseif ($value !== null) {
                    // Explicit strings preserve barcode zeros and never become Excel formulas.
                    $cell->setAttribute('t', 'inlineStr');
                    $inline = $document->createElementNS($namespace, 'is');
                    $text = $document->createElementNS($namespace, 't');
                    $text->setAttribute('xml:space', 'preserve');
                    $text->appendChild($document->createTextNode(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value)));
                    $inline->appendChild($text);
                    $cell->appendChild($inline);
                }
                $row->appendChild($cell);
            }
            $data->appendChild($row);
        }
        if (!$count) throw new InvalidArgumentException('Seçiminize uygun ürün bulunamadı.');
        $document->getElementsByTagName('dimension')->item(0)->setAttribute('ref', 'A1:O' . ($count + 3));
        if (!$zip->addFromString('xl/worksheets/sheet1.xml', $document->saveXML())) {
            throw new RuntimeException('Excel verileri yazılamadı.');
        }
    } finally {
        $closed = $zip->close();
    }
    if (!$closed) throw new RuntimeException('Excel dosyası kaydedilemedi.');
    return $count;
}
