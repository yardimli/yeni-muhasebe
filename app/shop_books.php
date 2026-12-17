<?php
declare(strict_types=1);
require_once __DIR__.'/book_covers.php';

function shop_plain_text(string $value): string
{
    $value = preg_replace('~<br\s*/?>|</(?:p|div|li)>~i',"\n",$value);
    return trim(html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8'));
}

function shop_people(PDO $db): array
{
    $authors = $publishers = [];
    foreach ($db->query("SELECT ID,FirmaAd,Ad,Soyad FROM adresdefteri WHERE COALESCE(gizle,0)=0") as $person) {
        $name = trim($person['Ad'].' '.$person['Soyad']);
        foreach ([$person['FirmaAd'],$name] as $label) {
            $key = catalog_title_key((string)$label);
            if ($key!=='') $authors[$key][$person['ID']]=trim((string)$person['FirmaAd']) ?: $name;
        }
    }
    foreach ($db->query('SELECT ID,uretici FROM ureticiler') as $publisher) {
        $key = catalog_title_key((string)$publisher['uretici']);
        if ($key!=='') $publishers[$key][$publisher['ID']]=true;
    }
    return [$authors,$publishers];
}

function shop_book_details(array $item, array $people, bool $latin5): array
{
    [$authors,$publishers]=$people;
    $values = $item['attributes'] ?? [];
    $fields = [
        'writer'=>['pa_writer','pa_yazar','writer','yazar','_yazar'],
        'publisher'=>['pa_publisher','pa_yayinevi','publisher','yayinevi'],
        'altbaslik'=>['pa_subtitle','pa_altbaslik','subtitle','altbaslik'],
        'baskitarihi'=>['pa_printdate','pa_baski-tarihi','baskitarihi'],
        'baskiyeri'=>['pa_printplace','pa_baski-yeri','baskiyeri'],
        'ceviren'=>['pa_translator','pa_cevirmen','ceviren'],
    ];
    $details=[];
    foreach ($fields as $field=>$keys) {
        $details[$field]='';
        foreach ($keys as $key) {
            $names=$values[$key] ?? [$item['meta'][$key] ?? ''];
            sort($names);
            $text = shop_plain_text(implode(', ',array_unique($names)));
            if ($text!=='') { $details[$field]=$text; break; }
        }
    }
    $matches = $authors[catalog_title_key($details['writer'])] ?? [];
    $details['author']=count($matches)===1 ? ['id'=>array_key_first($matches),'label'=>reset($matches)] : null;
    $matches = $publishers[catalog_title_key($details['publisher'])] ?? [];
    $details['producer']=count($matches)===1 ? array_key_first($matches) : null;
    $extra=[];
    foreach (['pa_pagecount'=>'Sayfa','pa_format'=>'Boyut','pa_series'=>'Dizi'] as $key=>$label) {
        if (!empty($values[$key])) $extra[]=$label.': '.implode(', ',$values[$key]);
    }
    $details['aciklama']=trim(implode("\n",array_merge($extra,[$item['description'] ?? ''])));
    foreach (['altbaslik'=>145,'baskitarihi'=>25,'baskiyeri'=>35,'ceviren'=>145,'aciklama'=>0] as $key=>$max) {
        $text=$details[$key];
        if ($latin5) {
            $text=database_plain_punctuation($text);
            if (mb_convert_encoding(mb_convert_encoding($text,'ISO-8859-9','UTF-8'),'UTF-8','ISO-8859-9')!==$text) {
                $text=preg_replace('/[^\x{0000}-\x{00CF}\x{00D1}-\x{00DC}\x{00DF}-\x{00EF}\x{00F1}-\x{00FC}\x{00FF}ĞğİıŞş]/u',' ',$text);
            }
        }
        $details[$key]=$max ? mb_substr($text,0,$max) : $text;
    }
    return $details;
}

function shop_insert_book(PDO $db,array $row,int $author): int
{
    $d=$row['details'];
    if ($author>0) {
        $q=$db->prepare('SELECT ID FROM adresdefteri WHERE ID=? AND COALESCE(gizle,0)=0 FOR UPDATE');
        $q->execute([$author]);
        if (!$q->fetchColumn()) throw new InvalidArgumentException('Seçilen yazar bulunamadı. Önizlemeyi yenileyin.');
    }
    $insert=$db->prepare('INSERT INTO asp_urun (kitapadi,isbn,barkod1,eder,indirim,kdv,fiyatKDVDahil,urunGrupID,
        eklemeTarihi,sonGuncelleme,CinYazarID,altbaslik,baskitarihi,baskiyeri,ceviren,aciklama,ureticiID)
        VALUES (?,?,?,?,0,0,1,2,NOW(),NOW(),?,?,?,?,?,?,COALESCE(?,DEFAULT(ureticiID)))');
    $insert->execute([$row['name'],$row['codes'][0],$row['codes'][1] ?? $row['codes'][0],$row['regular'],
        $author,$d['altbaslik'],$d['baskitarihi'],$d['baskiyeri'],$d['ceviren'],$d['aciklama'],$d['producer']]);
    return (int)$db->lastInsertId();
}
