<?php
declare(strict_types=1);

// Separate from editable product columns and never populated from browser input.
function ensure_book_covers(PDO $db): void
{
    try {
        $db->query('SELECT product_id FROM shop_book_covers LIMIT 0');
        return;
    } catch (PDOException $error) {
        if ($error->getCode()!=='42S02') throw $error;
    }
    $db->exec("CREATE TABLE IF NOT EXISTS shop_book_covers (
        product_id INT UNSIGNED PRIMARY KEY, shop_id BIGINT UNSIGNED NOT NULL,
        thumbnail TEXT NOT NULL, original TEXT NOT NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function book_covers(PDO $db, array $ids): array
{
    $ids = array_unique(array_filter(array_map('intval',$ids)));
    if (!$ids) return [];
    try {
        $covers = [];
        foreach (array_chunk($ids,500) as $chunk) {
            $list = implode(',',$chunk);
            foreach ($db->query("SELECT product_id,thumbnail,original FROM shop_book_covers WHERE product_id IN ($list)") as $row) {
                $covers[$row['product_id']] = ['thumbnail'=>$row['thumbnail'],'original'=>$row['original']];
            }
        }
        return $covers;
    } catch (PDOException $error) {
        // Before the first import, normal screens must work without a migration.
        if ($error->getCode()==='42S02') return [];
        throw $error;
    }
}

function shop_cover_urls(string $file, string $metadata): ?array
{
    $file = ltrim(trim($file),'/');
    if (!preg_match('~\.(jpe?g|png|gif|webp|avif)$~iD',$file) || str_contains($file,'..') || str_contains($file,'\\')) return null;
    $path = 'https://cinius.shop/wp-content/uploads/'.implode('/',array_map('rawurlencode',explode('/',$file)));
    $thumb = $path;
    $info = @unserialize($metadata,['allowed_classes'=>false,'max_depth'=>12]);
    foreach (['medium','woocommerce_thumbnail','thumbnail','woocommerce_gallery_thumbnail'] as $size) {
        $name = $info['sizes'][$size]['file'] ?? null;
        if (is_string($name) && preg_match('~^[^/\\\\]+\.(jpe?g|png|gif|webp|avif)$~iD',$name)) {
            $thumb = substr($path,0,strrpos($path,'/')+1).rawurlencode($name);
            break;
        }
    }
    return ['thumbnail'=>$thumb,'original'=>$path];
}

function shop_load_covers(PDO $db, string $t, array &$items): void
{
    $attachments = [];
    foreach ($items as $id=>$item) {
        $image = (int)($item['meta']['_thumbnail_id'] ?? 0);
        if ($image>0) $attachments[$image][]=$id;
    }
    foreach (array_chunk(array_keys($attachments),150) as $chunk) {
        $list=implode(',',$chunk);
        $files=[];
        foreach ($db->query("SELECT post_id,meta_key,meta_value FROM {$t}postmeta
            WHERE post_id IN ($list) AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata')") as $row) {
            $files[$row['post_id']][$row['meta_key']]=$row['meta_value'];
        }
        foreach ($files as $image=>$fields) {
            $cover = shop_cover_urls($fields['_wp_attached_file'] ?? '',$fields['_wp_attachment_metadata'] ?? '');
            foreach ($attachments[$image] as $id) $items[$id]['cover']=$cover;
        }
    }
}

function shop_store_cover(PDO $db, int $product, int $shopId, array $cover): void
{
    $stmt=$db->prepare('INSERT INTO shop_book_covers (product_id,shop_id,thumbnail,original) VALUES (?,?,?,?)
        ON DUPLICATE KEY UPDATE shop_id=VALUES(shop_id),thumbnail=VALUES(thumbnail),original=VALUES(original)');
    $stmt->execute([$product,$shopId,$cover['thumbnail'],$cover['original']]);
}
