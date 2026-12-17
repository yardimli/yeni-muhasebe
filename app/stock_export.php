<?php
declare(strict_types=1);
require_once __DIR__.'/product_metrics.php';
require_once __DIR__.'/book_covers.php';

// Key => Excel heading, width, type, select expression (null for calculated columns).
const STOCK_FIELDS = [
    'id'=>['Stok ID',12,'number','u.ID'],
    'isbn'=>['ISBN',19,'text','u.isbn'],
    'barcode'=>['Barkod',19,'text','u.barkod1'],
    'title'=>['Ürün / Kitap',44,'text','u.kitapadi'],
    'subtitle'=>['Alt başlık',32,'text','u.altbaslik'],
    'author'=>['Yazar',26,'text',"COALESCE(NULLIF(TRIM(a.FirmaAd),''), TRIM(CONCAT_WS(' ',a.Ad,a.Soyad)))"],
    'publisher'=>['Yayınevi',26,'text','p.uretici'],
    'price'=>['Fiyat (TL)',15,'money','u.eder'],
    'discount'=>['İndirim (%)',15,'number','u.indirim'],
    'vat'=>['KDV (%)',13,'number','u.kdv'],
    'included'=>['KDV dahil',15,'text',"CASE u.fiyatKDVDahil WHEN 1 THEN 'Evet' WHEN 0 THEN 'Hayır' END"],
    'unavailable'=>['Satışta yok',15,'text',"CASE u.satistayok WHEN 1 THEN 'Evet' WHEN 0 THEN 'Hayır' END"],
    'unit'=>['Birim',14,'text','b.birim'],
    'group'=>['Ürün grubu',20,'text','g.grup'],
    'sales'=>['Satış',12,'number',null],
    'returns'=>['İade',12,'number',null],
    'copies'=>['Yazara verilen',19,'number',null],
    'translator'=>['Çeviren',25,'text','u.ceviren'],
    'printDate'=>['Baskı tarihi',17,'text','u.baskitarihi'],
    'printPlace'=>['Baskı yeri',20,'text','u.baskiyeri'],
    'created'=>['Eklenme tarihi',19,'date','DATE(u.eklemeTarihi)'],
    'updated'=>['Güncelleme tarihi',22,'date','DATE(u.sonGuncelleme)'],
    'authorId'=>['Yazar ID',14,'number','u.CinYazarID'],
    'publisherId'=>['Yayınevi ID',15,'number','u.ureticiID'],
    'cover'=>['Kapak URL',50,'text',null],
    'notes'=>['Açıklama',60,'text','u.aciklama'],
];
const STOCK_DEFAULTS=['isbn','barcode','title','author','publisher','price','created'];
const STOCK_METRICS=['sales'=>'Satış','returns'=>'İade','copies'=>'Yazara Verilen'];

function stock_options(PDO $db): array
{
    $fields=[];
    foreach (STOCK_FIELDS as $key=>[$label,$width,$type]) {
        $fields[]=compact('key','label','width','type')+['checked'=>in_array($key,STOCK_DEFAULTS,true)];
    }
    $publishers=$db->query("SELECT p.ID AS id, p.uretici AS name, COUNT(*) AS total
        FROM asp_urun u LEFT JOIN ureticiler p ON p.ID=u.ureticiID
        GROUP BY p.ID,p.uretici ORDER BY p.uretici,p.ID")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($publishers as &$p) {
        $p['name']=$p['id']===null ? 'Yayınevi belirtilmemiş' : (trim((string)$p['name']) ?: 'Adsız yayınevi').' (#'.$p['id'].')';
        $p['id']=$p['id']===null ? 'none' : (string)$p['id'];
    }
    return compact('fields','publishers');
}

function stock_selection(array $input): array
{
    $columns=$input['columns'] ?? null;
    $publishers=$input['publishers'] ?? null;
    if (!is_array($columns) || !$columns || count($columns)>count(STOCK_FIELDS)) throw new InvalidArgumentException('En az bir sütun seçin.');
    foreach ($columns as $key) {
        if (!is_string($key) || !isset(STOCK_FIELDS[$key])) throw new InvalidArgumentException('Geçersiz sütun.');
    }
    $fields=array_intersect_key(STOCK_FIELDS,array_flip($columns));
    if (!is_array($publishers) || !$publishers) throw new InvalidArgumentException('En az bir yayınevi seçin.');
    $params=[];
    $where=[];
    $all=$publishers===['all'];
    if (!$all) {
        foreach ($publishers as $id) {
            if ($id==='none') $where[]='p.ID IS NULL';
            elseif (is_string($id) && preg_match('/^[0-9]{1,10}$/D',$id)) $params[]=$id;
            else throw new InvalidArgumentException('Geçersiz yayınevi.');
        }
        if ($params) $where[]='u.ureticiID IN ('.implode(',',array_fill(0,count($params),'?')).')';
    }
    $from=' FROM asp_urun u LEFT JOIN ureticiler p ON p.ID=u.ureticiID';
    $filter=$where ? ' WHERE ('.implode(' OR ',$where).')' : '';
    $includeZero=$input['includeZero'] ?? true;
    $cleanTitles=$input['cleanTitles'] ?? false;
    if (!is_bool($includeZero) || !is_bool($cleanTitles)) throw new InvalidArgumentException('Geçersiz aktarım seçeneği.');
    if (!$includeZero) $filter.=($filter===''?' WHERE ':' AND ').'(u.eder IS NULL OR u.eder<>0)';
    return compact('fields','from','filter','params','cleanTitles');
}

function stock_export_title(string $title): string
{
    $clean=preg_replace('/\s*\(\s*(?:Shop|CDY|Prem[iİı]us|Maks[iİı]mus)\s*\)\s*/iu',' ',$title,-1,$matches);
    return $matches ? trim(preg_replace('/ {2,}/',' ',$clean)) : $title;
}

function stock_rows(PDO $db,array $selection,bool $preview): Generator
{
    ['fields'=>$fields,'from'=>$from,'filter'=>$filter,'params'=>$params]=$selection;
    $select=['u.ID AS stock_id'];
    foreach ($fields as $key=>[,,,$expr]) if ($expr!==null) $select[]="$expr AS `$key`";
    if (isset($fields['author'])) $from.=' LEFT JOIN adresdefteri a ON a.ID=u.CinYazarID';
    if (isset($fields['unit'])) $from.=' LEFT JOIN birimler b ON b.ID=u.birimID';
    if (isset($fields['group'])) $from.=' LEFT JOIN urungruplari g ON g.ID=u.urunGrupID';
    $statement=$db->prepare('SELECT '.implode(',',$select).$from.$filter.' ORDER BY u.eklemeTarihi DESC,u.ID DESC'.($preview?' LIMIT 50':''));
    $statement->execute($params);
    $metrics=array_intersect_key(STOCK_METRICS,$fields);
    do {
        $batch=[];
        while (count($batch)<500 && ($row=$statement->fetch(PDO::FETCH_ASSOC))) $batch[]=$row;
        $ids=array_column($batch,'stock_id');
        $counts=$metrics ? product_metrics_for_ids($ids) : [];
        $covers=isset($fields['cover']) ? book_covers($db,$ids) : [];
        foreach ($batch as $row) {
            $id=$row['stock_id'];
            foreach ($metrics as $key=>$label) $row[$key]=$counts[$id][$label] ?? 0;
            if (isset($fields['cover'])) $row['cover']=$covers[$id]['original'] ?? null;
            $values=[];
            foreach ($fields as $key=>[,,$type]) {
                $v=$row[$key];
                if ($key==='title' && $selection['cleanTitles'] && $v!==null) $v=stock_export_title((string)$v);
                if ($v!==null && $type==='text') $v=mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',(string)$v),0,32767);
                if ($type==='date' && (!$v || $v<'1900-01-01')) $v=null;
                $values[]=$v;
            }
            yield $values;
        }
    } while (count($batch)===500);
}

function stock_preview(PDO $db,array $selection): array
{
    $count=$db->prepare('SELECT COUNT(*)'.$selection['from'].$selection['filter']);
    $count->execute($selection['params']);
    return ['total'=>(int)$count->fetchColumn(),'rows'=>iterator_to_array(stock_rows($db,$selection,true))];
}
