<?php
declare(strict_types=1);

function invoice_pdf_dir(): string
{
    $dir = storage_path('invoice-pdfs');
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) throw new RuntimeException('PDF klasörü oluşturulamadı.');
    return $dir;
}

function invoice_pdf_url(int $id): ?string
{
    return is_file(storage_path('invoice-pdfs/' . $id . '.pdf')) ? 'invoice_pdf.php?id=' . $id : null;
}

function invoice_match_name(string $name): string
{
    $name = strtr($name, ['İ'=>'i','I'=>'i','ı'=>'i','Ş'=>'s','ş'=>'s','Ğ'=>'g','ğ'=>'g','Ü'=>'u','ü'=>'u','Ö'=>'o','ö'=>'o','Ç'=>'c','ç'=>'c']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($name)) ?? '');
}

function invoice_receiver_match(array $receiver, array $customers): ?array
{
    $tax = preg_replace('/\D/', '', (string)($receiver['AliciVergiNo'] ?? ''));
    $name = invoice_match_name((string)($receiver['AliciAd'] ?? ''));
    $best = null; $score = -1;
    foreach ($customers as $customer) {
        if ($tax !== '' && preg_replace('/\D/', '', (string)($customer['VergiNo'] ?? '')) === $tax) return ['id'=>(int)$customer['ID'], 'name'=>$customer['name'], 'method'=>'vergi_no', 'score'=>100];
        $candidate = invoice_match_name($customer['name']);
        similar_text($name, $candidate, $similarity);
        $a = array_unique(explode(' ', $name)); $b = array_unique(explode(' ', $candidate));
        $overlap = count(array_intersect($a, $b)) / max(count($a), count($b), 1) * 100;
        $rank = $candidate === $name && $name !== '' ? 100 : .6 * $similarity + .4 * $overlap;
        if ($name !== '' && $candidate !== '' && $rank > $score) {
            $score = $rank;
            $best = ['id'=>(int)$customer['ID'], 'name'=>$customer['name'], 'method'=>$rank === 100 ? 'name_exact' : 'name_fuzzy', 'score'=>round($rank, 2)];
        }
    }
    return $best;
}

function invoice_pdf_parse(string $path): array
{
    $python = (string)env_value('INVOICE_PDF_PYTHON', PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
    $process = proc_open([$python, '-X', 'utf8', APP_ROOT . '/scripts/import_invoice_pdf.py', $path], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('PDF okuyucu başlatılamadı.');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $output = ''; $errors = ''; $started = microtime(true);
    do {
        $output .= stream_get_contents($pipes[1]); $errors .= stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (microtime(true) - $started > 30 || strlen($output) + strlen($errors) > 4000000) {
            proc_terminate($process); fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
            throw new RuntimeException('PDF okuma süresi veya boyutu aşıldı.');
        }
        if ($status['running']) usleep(10000);
    } while ($status['running']);
    $output .= stream_get_contents($pipes[1]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    $data = json_decode($output, true);
    if (!is_array($data)) throw new RuntimeException('PDF okuyucu çalışmadı. Sunucuda Python ve pdfplumber kurulumunu kontrol edin.');
    if (isset($data['error'])) throw new InvalidArgumentException($data['error']);
    return $data;
}

function invoice_pdf_import(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 15 * 1024 * 1024) throw new InvalidArgumentException('En fazla 15 MB PDF seçin.');
    $temp = (string)$file['tmp_name'];
    if (!is_uploaded_file($temp) || file_get_contents($temp, false, null, 0, 5) !== '%PDF-') throw new InvalidArgumentException('Geçerli PDF seçin.');
    $data = invoice_pdf_parse($temp);
    $data['warnings'] = [];
    $customers = db()->query("SELECT ID, VergiNo, COALESCE(NULLIF(FirmaAd,''), CONCAT_WS(' ',Ad,Soyad)) AS name FROM adresdefteri ORDER BY ID")->fetchAll();
    $data['receiver_match'] = invoice_receiver_match($data['header'], $customers);
    $data['header']['MusteriID'] = $data['receiver_match']['id'] ?? '';
    $productColumns = column_map('asp_urun');
    $codes = array_intersect(['isbn','barkod1','barkod2'], array_keys($productColumns));
    $conditions = array_map(fn($code)=>"REPLACE(REPLACE(`$code`, '-', ''), ' ', '') = ?", $codes);
    $lookup = db()->prepare('SELECT ID FROM asp_urun WHERE ' . implode(' OR ', $conditions) . ' ORDER BY ID LIMIT 2');
    foreach ($data['lines'] as &$line) {
        if ($line['urunBarKod'] === '') continue;
        $lookup->execute(array_fill(0, count($codes), $line['urunBarKod']));
        $matches = $lookup->fetchAll();
        if (count($matches) === 1) $line['urunID'] = (int)$matches[0]['ID'];
        elseif (count($matches) > 1) $data['warnings'][] = $line['urunBarKod'] . ': birden fazla ürün eşleşti; satır bağımsız bırakıldı.';
    }
    unset($line);
    $calculated = invoice_calculate_lines($data['lines']);
    foreach ($data['totals'] as $field=>$value) {
        if (abs($calculated['totals'][$field] - $value) > .02) throw new InvalidArgumentException('PDF satırları ile toplamlar uyuşmuyor: ' . $field . '. Bu düzen otomatik aktarılamadı.');
    }
    $currency = $data['currency'] === 'TRY' ? 'TL' : $data['currency'];
    if ($currency !== setting_get('default_currency', 'TL')) throw new InvalidArgumentException('PDF para birimi uygulama para biriminden farklı.');
    $duplicate = db()->prepare('SELECT ID FROM faturabaslik WHERE faturaNo=? LIMIT 1');
    $duplicate->execute([$data['header']['faturaNo']]);
    if ($duplicate->fetchColumn()) throw new InvalidArgumentException('Bu fatura numarası zaten kayıtlı.');
    $token = bin2hex(random_bytes(24));
    $path = invoice_pdf_dir() . '/draft-' . $token . '.pdf';
    if (!move_uploaded_file($temp, $path)) throw new RuntimeException('PDF saklanamadı.');
    $_SESSION['invoice_pdf_drafts'][$token] = ['data'=>$data,'created'=>time()];
    $data['pdf_token'] = $token;
    return $data;
}

function invoice_pdf_draft(string $token): array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $token) || !isset($_SESSION['invoice_pdf_drafts'][$token])) throw new InvalidArgumentException('PDF oturumu bulunamadı; dosyayı yeniden içe aktarın.');
    if (!is_file(invoice_pdf_dir() . '/draft-' . $token . '.pdf')) throw new InvalidArgumentException('PDF dosyası bulunamadı.');
    return $_SESSION['invoice_pdf_drafts'][$token]['data'];
}
