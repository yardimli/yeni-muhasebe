<?php
declare(strict_types=1);
require __DIR__ . '/../app/invoice_pdf_service.php';
$customers = [
    ['ID'=>1,'name'=>'NG LOJİSTİK PAZARLAMA YATIRIM VE GAYRİMENKUL ANONİM ŞİRKET','VergiNo'=>'1111111111'],
    ['ID'=>2,'name'=>'Different name','VergiNo'=>'627 031 8278'],
    ['ID'=>3,'name'=>'ABC Kitap','VergiNo'=>''],
];
$match = invoice_receiver_match(['AliciAd'=>$customers[0]['name'],'AliciVergiNo'=>'6270318278'], $customers);
if ($match['id'] !== 2 || $match['method'] !== 'vergi_no') throw new RuntimeException('Tax match must precede name.');
$match = invoice_receiver_match(['AliciAd'=>'abc KİTAP','AliciVergiNo'=>'9999999999'], $customers);
if ($match['id'] !== 3 || $match['method'] !== 'name_exact') throw new RuntimeException('Normalized name matching failed.');
$match = invoice_receiver_match(['AliciAd'=>'NG LOJISTIK PAZARLAMA YATIRIM GAYRIMENKUL ANONIM SIRKETI'], $customers);
if ($match['id'] !== 1 || $match['method'] !== 'name_fuzzy') throw new RuntimeException('Closest-name matching failed.');
if (invoice_receiver_match(['AliciAd'=>''], $customers) !== null) throw new RuntimeException('Empty names should not match.');
echo "PDF receiver matching passed.\n";
