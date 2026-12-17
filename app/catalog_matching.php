<?php
declare(strict_types=1);
require_once __DIR__.'/database_text.php';
require_once __DIR__.'/parasut_service.php';

function catalog_title_key(string $title): string
{
    $title = strtr(database_plain_punctuation($title), ['I'=>'ı','İ'=>'i']);
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $title)));
}

function catalog_index(PDO $db): array
{
    $books = $codes = $titles = [];
    foreach ($db->query('SELECT ID, kitapadi, isbn, barkod1, eder FROM asp_urun ORDER BY ID') as $book) {
        $id = (int)$book['ID'];
        $books[$id] = $book;
        foreach (['isbn','barkod1'] as $field) {
            $key = parasut_normalize_code((string)$book[$field]);
            if ($key !== '') $codes[$key][$id] = true;
        }
        $title = catalog_title_key((string)$book['kitapadi']);
        if ($title !== '') $titles[$title][$id] = true;
    }
    return compact('books','codes','titles');
}

function catalog_token(array $data): string
{
    $_SESSION['catalog_secret'] ??= bin2hex(random_bytes(32));
    return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), $_SESSION['catalog_secret']);
}

function catalog_unlinked(PDO $db, int $page, string $search): array
{
    $from = ' FROM faturadetay d JOIN faturabaslik f ON f.ID=d.faturaID
        LEFT JOIN asp_urun u ON u.ID=d.urunID WHERE u.ID IS NULL';
    $params = [];
    if ($search !== '') {
        $from .= ' AND ('.implode(' OR ',array_map('database_like',['f.faturaNo','d.urunBarKod','d.urunAD'])).' OR f.ID=?)';
        $params = array_fill(0,3,'%'.database_plain_punctuation($search).'%');
        $params[] = ctype_digit($search) ? $search : null;
    }
    $q = $db->prepare('SELECT COUNT(*)'.$from);
    $q->execute($params);
    $total = (int)$q->fetchColumn();
    $pages = max(1,(int)ceil($total/50));
    $page = min(max(1,$page),$pages);
    $q = $db->prepare('SELECT d.ID,d.faturaID,d.urunID,d.urunAD,d.urunBarKod,d.miktar,f.faturaNo,f.FaturaTarih'
        .$from.' ORDER BY d.ID DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $index = catalog_index($db);
    foreach ($rows as &$row) {
        $match = invoice_product_match($row,$index['codes']);
        $row['matches'] = count($match['ids']);
        if (parasut_normalize_code((string)$row['urunBarKod'])==='') $row['urunBarKod']=$match['code'];
    }
    return compact('rows','page','pages','total');
}

function catalog_line(PDO $db, int $id, bool $lock = false): array
{
    $q = $db->prepare('SELECT d.* FROM faturadetay d JOIN faturabaslik f ON f.ID=d.faturaID
        LEFT JOIN asp_urun u ON u.ID=d.urunID WHERE d.ID=? AND u.ID IS NULL'.($lock?' FOR UPDATE':''));
    $q->execute([$id]);
    $line = $q->fetch(PDO::FETCH_ASSOC);
    if (!$line) throw new InvalidArgumentException('Satır silinmiş veya zaten eşleştirilmiş. Listeyi yenileyin.');
    return $line;
}

function catalog_candidates(PDO $db, int $id, string $search): array
{
    $line = catalog_line($db,$id);
    $index = catalog_index($db);
    $match = invoice_product_match($line,$index['codes']);
    $ids = $match['ids'];
    $source = $match['source'];
    if (!$ids) {
        $ids = $index['titles'][catalog_title_key((string)$line['urunAD'])] ?? [];
        $source = 'Ürün adı';
    }
    if ($search !== '') {
        $source = 'Arama';
        $ids = [];
        $needle = catalog_title_key($search);
        $code = parasut_normalize_code($search);
        if (ctype_digit($search) && isset($index['books'][(int)$search])) $ids[(int)$search] = true;
        $ids += $index['codes'][$code] ?? [];
        foreach ($index['books'] as $bookId=>$book) {
            if (count($ids)>=50) break;
            if (str_contains(catalog_title_key((string)$book['kitapadi']),$needle)
                || ($code !== '' && (str_contains(parasut_normalize_code((string)$book['isbn']),$code)
                    || str_contains(parasut_normalize_code((string)$book['barkod1']),$code)))) $ids[$bookId]=true;
        }
    }
    $candidates = [];
    if ($ids) {
        $marks = implode(',',array_fill(0,count($ids),'?'));
        $q = $db->prepare("SELECT d.urunID,COUNT(DISTINCT f.ID) n,MAX(f.FaturaTarih) latest
            FROM faturadetay d JOIN faturabaslik f ON f.ID=d.faturaID WHERE d.urunID IN ($marks) GROUP BY d.urunID");
        $q->execute(array_keys($ids));
        $stats = $q->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        foreach ($ids as $bookId=>$_) {
            $book = $index['books'][$bookId];
            $candidates[] = $book + ['count'=>(int)($stats[$bookId]['n'] ?? 0),
                'latest'=>substr((string)($stats[$bookId]['latest'] ?? ''),0,10),
                'token'=>catalog_token(['link',$line,$book])];
        }
        usort($candidates,fn($a,$b)=>($b['latest']<=>$a['latest']) ?: ($b['count']<=>$a['count']) ?: ($a['ID']<=>$b['ID']));
    }
    return ['source'=>$source,'candidates'=>$candidates,'title'=>$line['urunAD'],'barcode'=>$match['code']];
}

function catalog_link(PDO $db, int $id, int $product, string $token): void
{
    $db->beginTransaction();
    try {
        $line = catalog_line($db,$id,true);
        $q = $db->prepare('SELECT ID, kitapadi, isbn, barkod1, eder FROM asp_urun WHERE ID=? FOR UPDATE');
        $q->execute([$product]);
        $book = $q->fetch(PDO::FETCH_ASSOC);
        if (!$book || !hash_equals(catalog_token(['link',$line,$book]),$token)) throw new InvalidArgumentException('Ürün veya satır değişti. Yeniden seçin.');
        $q = $db->prepare('UPDATE faturadetay SET urunID=? WHERE ID=? AND urunID <=> ?');
        $q->execute([$product,$id,$line['urunID']]);
        if ($q->rowCount() !== 1) throw new InvalidArgumentException('Satır güncellenemedi.');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    audit_log('link_product','faturadetay',$id,['old'=>$line['urunID'],'new'=>$product,'invoice'=>$line['faturaID']]);
}
