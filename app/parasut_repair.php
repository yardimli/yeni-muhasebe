<?php
declare(strict_types=1);
require_once __DIR__.'/parasut_service.php';

function parasut_repair_plan(PDO $db, ?int $invoice = null): array
{
    $index = parasut_code_index($db->query('SELECT ID,barkod1,isbn FROM asp_urun'));
    $sql = "SELECT d.ID,d.faturaID,d.urunID,d.urunAD,d.urunBarKod,f.FaturaNotlar
        FROM faturabaslik f JOIN faturadetay d ON d.faturaID=f.ID
        LEFT JOIN asp_urun u ON u.ID=d.urunID
        WHERE u.ID IS NULL AND f.FaturaNotlar LIKE 'Parasut e-%'";
    if ($invoice!==null) $sql .= ' AND f.ID=?';
    $stmt=$db->prepare($sql.' ORDER BY d.ID');
    $stmt->execute($invoice===null ? [] : [$invoice]);
    $changes=[];
    $skipped=['ambiguous'=>0,'no_code'=>0,'not_found'=>0];
    foreach ($stmt as $line) {
        if (!preg_match('~\AParasut e-(?:Fatura|Arsiv) [0-9]+/[0-9]+(?:\r?\n|\z)~D',(string)$line['FaturaNotlar'])) continue;
        $match=invoice_product_match($line,$index);
        if ($match['id']===null) {
            $skipped[$match['reason']]++;
            continue;
        }
        $changes[]=['line'=>(int)$line['ID'],'invoice'=>(int)$line['faturaID'],'old'=>$line['urunID'],
            'new'=>$match['id'],'code'=>$match['code'],'snapshot'=>parasut_repair_snapshot($line)];
    }
    return compact('changes','skipped');
}

function parasut_repair_snapshot(array $line): string
{
    return hash('sha256',serialize([$line['ID'],$line['faturaID'],$line['urunID'],$line['urunAD'],$line['urunBarKod'],$line['FaturaNotlar']]));
}

function parasut_repair_apply(PDO $db, array $changes): void
{
    if (!$changes) return;
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if ($mysql) {
        $ddl=$db->query('SHOW CREATE TABLE faturadetay')->fetch(PDO::FETCH_NUM)[1];
        if (stripos($ddl,'ENGINE=InnoDB')===false) throw new RuntimeException('faturadetay requires InnoDB for rollback.');
    }
    $db->beginTransaction();
    try {
        // Recheck the stock index and lock the selected invoice lines before changing links.
        $index=parasut_code_index($db->query('SELECT ID,barkod1,isbn FROM asp_urun'.($mysql?' LOCK IN SHARE MODE':'')));
        $read=$db->prepare('SELECT d.ID,d.faturaID,d.urunID,d.urunAD,d.urunBarKod,f.FaturaNotlar
            FROM faturadetay d JOIN faturabaslik f ON f.ID=d.faturaID LEFT JOIN asp_urun u ON u.ID=d.urunID
            WHERE d.ID=? AND u.ID IS NULL'.($mysql?' FOR UPDATE':''));
        $write=$db->prepare('UPDATE faturadetay SET urunID=? WHERE ID=?');
        foreach ($changes as $change) {
            $read->execute([$change['line']]);
            $line=$read->fetch(PDO::FETCH_ASSOC);
            if (!$line || parasut_repair_snapshot($line)!==$change['snapshot']
                || invoice_product_match($line,$index)['id']!==$change['new']) {
                throw new RuntimeException('Line #'.$change['line'].' or its match changed. Run preview again.');
            }
            $write->execute([$change['new'],$change['line']]);
            if ($write->rowCount()!==1) throw new RuntimeException('Could not update line #'.$change['line']);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
