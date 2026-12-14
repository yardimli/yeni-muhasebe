<?php
declare(strict_types=1);

function can_view_cari_statement(): bool
{
    foreach (['adresdefteri','faturabaslik','kasa','banka_kasa','cek_senet_kasa','cari_duzeltme_kayitlari'] as $source) {
        if (!can_access('table:' . $source)) return false;
    }
    return true;
}

// Positive amounts debit the customer. A paid flag substitutes for a missing
// payment only when neither cash nor bank has a corresponding transaction.
function cari_movements_sql(?int $id = null): string
{
    $account = fn(string $field) => $id === null ? "$field > 0" : "$field = '$id'";
    $invoice = $account('f.MusteriID');
    $cash = $account('k.MusteriID');
    $bank = $account('b.musteriID');
    $check = $account('firmaID');
    $endorsement = $account('ciro_firmaID');
    $adjustment = $account('musteriID');
    $cashColumns = column_map('kasa');
    if (isset($cashColumns['CaridenGizle'])) $cash .= ' AND k.CaridenGizle=0';
    if (isset($cashColumns['ceksenetID'])) $cash .= ' AND k.ceksenetID=0';
    $signed = 'IF(f.FaturaTuru IN (1,4),f.Toplam,-f.Toplam)';
    $rows = "SELECT CAST(f.MusteriID AS UNSIGNED) account_id, f.FaturaTarih dt, 1 source_id, f.ID,
            CASE f.FaturaTuru WHEN 1 THEN 'Satış' WHEN 2 THEN 'Satış iade' WHEN 3 THEN 'Alış' ELSE 'Alış iade' END kind,
            CONVERT(f.faturaNo USING utf8mb4) note, $signed amount, f.ID invoice_id
        FROM faturabaslik f WHERE $invoice AND f.FaturaTuru IN (1,2,3,4)
        UNION ALL
        SELECT CAST(f.MusteriID AS UNSIGNED), f.FaturaTarih, 2, f.ID, 'Ödendi (fatura durumu)',
            CONVERT(f.faturaNo USING utf8mb4), -($signed), f.ID
        FROM faturabaslik f
        LEFT JOIN (SELECT DISTINCT k.MusteriID, k.FaturaID FROM kasa k WHERE $cash AND k.FaturaID>0) kp
            ON kp.FaturaID=f.ID AND kp.MusteriID=f.MusteriID
        LEFT JOIN (SELECT DISTINCT b.musteriID, b.faturaID FROM banka_kasa b WHERE $bank AND b.faturaID>0) bp
            ON bp.faturaID=f.ID AND bp.musteriID=f.MusteriID
        LEFT JOIN kasa kc ON kc.ID=f.odemeKasaID AND kc.MusteriID=f.MusteriID
        LEFT JOIN banka_kasa bc ON bc.ID=f.odemeBankaID AND bc.musteriID=f.MusteriID
        WHERE $invoice AND f.FaturaTuru IN (1,2,3,4) AND f.odemeYapildi=1
            AND kp.FaturaID IS NULL AND bp.faturaID IS NULL AND kc.ID IS NULL AND bc.ID IS NULL
        UNION ALL
        SELECT k.MusteriID, k.islemTarihi, 3, k.ID, IF(k.Islem=1,'Kasa tahsilat','Kasa ödeme'),
            CONVERT(k.Aciklama USING utf8mb4), IF(k.Islem=1,-k.Miktar,k.Miktar), k.FaturaID
        FROM kasa k WHERE $cash AND k.Islem IN (1,2)
        UNION ALL
        SELECT b.musteriID, b.tarih, 4, b.ID, IF(b.yatirildi=1,'Banka tahsilat','Banka ödeme'),
            CONVERT(b.aciklama USING utf8mb4), IF(b.yatirildi=1,-b.para,b.para), b.faturaID
        FROM banka_kasa b WHERE $bank AND b.yatirildi<>b.cekildi AND b.cekID=0
        UNION ALL
        SELECT firmaID, bas_tarih, 5, ID, IF(alindi=1,'Alınan çek/senet','Verilen çek/senet'),
            CONVERT(cekNo USING utf8mb4), IF(alindi=1,-miktar,miktar), 0
        FROM cek_senet_kasa WHERE $check AND iade=0 AND alindi<>verildi
        UNION ALL
        SELECT ciro_firmaID, ciro_date, 6, ID, 'Ciro', CONVERT(cekNo USING utf8mb4), miktar, 0
        FROM cek_senet_kasa WHERE $endorsement AND iade=0
        UNION ALL
        SELECT musteriID, islemTarihi, 7, ID, IF(CariSifirla=1,'Cari sıfırlama','Cari düzeltme'),
            CONVERT(Aciklama USING utf8mb4), Miktar, 0 FROM cari_duzeltme_kayitlari WHERE $adjustment";

    // A reset starts a new statement with its signed opening adjustment.
    return "SELECT m.account_id, m.dt, m.source_id, m.ID, m.kind, m.note,
            CAST(m.amount AS DECIMAL(20,2)) amount, m.invoice_id
        FROM ($rows) m LEFT JOIN (
            SELECT musteriID, MAX(islemTarihi) cutoff FROM cari_duzeltme_kayitlari
            WHERE $adjustment AND CariSifirla=1 GROUP BY musteriID
        ) resets ON resets.musteriID=m.account_id
        WHERE resets.cutoff IS NULL OR m.dt>=resets.cutoff";
}

function cari_statement(int $id, int $page, int $perPage, string $sort, string $direction, string $query): array
{
    $columns = ['Tarih','İşlem','ID','Açıklama','Borç','Alacak','Bakiye'];
    if (!in_array($sort, $columns, true)) $sort = 'Tarih';
    $direction = $direction === 'ASC' ? 'ASC' : 'DESC';
    $movements = cari_movements_sql($id);
    $order = 'dt, ID, source_id';
    $sql = "SELECT dt AS Tarih, kind AS İşlem, ID, source_id, note AS Açıklama, invoice_id AS __faturaID,
            GREATEST(amount,0) AS Borç, GREATEST(-amount,0) AS Alacak,
            SUM(amount) OVER (ORDER BY $order ROWS UNBOUNDED PRECEDING) AS Bakiye
        FROM ($movements) ledger";
    $summary = db()->query("SELECT COALESCE(SUM(GREATEST(amount,0)),0) debit,
        COALESCE(SUM(GREATEST(-amount,0)),0) credit, COALESCE(SUM(amount),0) balance
        FROM ($movements) ledger")->fetch();
    $where = $query === '' ? '' : " WHERE CONCAT_WS(' ', Tarih, İşlem, ID, Açıklama) LIKE ?";
    $params = $query === '' ? [] : ["%$query%"];
    $count = db()->prepare("SELECT COUNT(*) FROM ($sql) statement_rows$where");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $offset = ($page-1)*$perPage;
    $rows = db()->prepare("SELECT * FROM ($sql) statement_rows$where
        ORDER BY `$sort` $direction, Tarih $direction, ID $direction, source_id $direction LIMIT $perPage OFFSET $offset");
    $rows->execute($params);
    $name = db()->prepare("SELECT COALESCE(NULLIF(TRIM(FirmaAd),''),CONCAT_WS(' ',Ad,Soyad)) FROM adresdefteri WHERE ID=?");
    $name->execute([$id]);
    return [
        'title'=>'Cari Hesap Ekstresi — ' . $name->fetchColumn(), 'columns'=>$columns, 'rows'=>$rows->fetchAll(),
        'money_columns'=>['Borç','Alacak','Bakiye'], 'currency'=>setting_get('default_currency','TL'),
        'summary'=>$summary, 'total'=>$total, 'pages'=>max(1,(int)ceil($total/$perPage)),
        'page'=>$page, 'per_page'=>$perPage, 'sort'=>$sort, 'dir'=>strtolower($direction),
    ];
}
