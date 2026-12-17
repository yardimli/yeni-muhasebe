<?php
declare(strict_types=1);

function stock_cell(string $ref, mixed $value, string $type, bool $stripe): string
{
    if ($value===null || $value==='') return '';
    $style=match($type){'header'=>1,'money'=>4,'date'=>6,default=>2};
    if ($stripe) $style++;
    $cell='<c r="'.$ref.'" s="'.$style.'"';
    if ($type==='text' || $type==='header') {
        $text=htmlspecialchars((string)$value,ENT_XML1|ENT_SUBSTITUTE|ENT_DISALLOWED,'UTF-8');
        return $cell.' t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
    }
    if ($type==='date') {
        $value=(int)(strtotime($value.' UTC')/86400)+25569;
        if ($value<=60) $value--;
    }
    if (!is_numeric($value)) throw new RuntimeException('Geçersiz sayısal değer.');
    return $cell.'><v>'.$value.'</v></c>';
}

// Build the sheet one row at a time to keep the full catalog out of the XML DOM.
function stock_workbook(string $path,array $fields,iterable $rows): void
{
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Excel dosyası oluşturulamadı.');
    $sheet=tmpfile();
    if (!$sheet) throw new RuntimeException('Geçici dosya açılamadı.');
    $write=static function(string $xml) use ($sheet): void {
        if (fwrite($sheet,$xml)!==strlen($xml)) throw new RuntimeException('Excel yazılamadı.');
    };
    $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $rels='http://schemas.openxmlformats.org/package/2006/relationships';
    $zip->addFromString('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
        <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
        <Default Extension="xml" ContentType="application/xml"/>
        <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
        <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
        <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels','<Relationships xmlns="'.$rels.'"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml','<workbook xmlns="'.$ns.'" xmlns:r="'.$rel.'"><sheets><sheet name="Stok Kartları" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="'.$rels.'">
        <Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/>
        <Relationship Id="rId2" Type="'.$rel.'/styles" Target="styles.xml"/></Relationships>');
    $formats='';
    foreach ([0,4,164] as $format) foreach ([0,3] as $fill) {
        $formats.='<xf numFmtId="'.$format.'" fontId="0" fillId="'.$fill.'" borderId="0" xfId="0" applyFill="1" applyNumberFormat="1"/>';
    }
    $zip->addFromString('xl/styles.xml','<styleSheet xmlns="'.$ns.'">
        <numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/></numFmts>
        <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>
        <fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FF0F766E"/></patternFill></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill></fills>
        <borders count="1"><border/></borders>
        <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
        <cellXfs count="8"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
        <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'.$formats.'</cellXfs>
        <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $write('<worksheet xmlns="'.$ns.'"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>');
    $fields=array_values($fields);
    $header='';
    foreach ($fields as $i=>[$label,$width]) {
        $col=$i+1;
        $write('<col min="'.$col.'" max="'.$col.'" width="'.$width.'" customWidth="1"/>');
        $header.=stock_cell(chr(65+$i).'1',$label,'header',false);
    }
    $write('</cols><sheetData><row r="1" ht="22" customHeight="1">'.$header.'</row>');
    $n=1;
    foreach ($rows as $values) {
        $n++;
        $line='<row r="'.$n.'">';
        foreach ($values as $i=>$value) $line.=stock_cell(chr(65+$i).$n,$value,$fields[$i][2],$n%2===1);
        $write($line.'</row>');
    }
    if ($n===1) throw new InvalidArgumentException('Seçiminize uygun stok kartı bulunamadı.');
    $write('</sheetData><autoFilter ref="A1:'.chr(64+count($fields)).$n.'"/></worksheet>');
    fflush($sheet);
    if (!$zip->addFile(stream_get_meta_data($sheet)['uri'],'xl/worksheets/sheet1.xml') || !$zip->close()) throw new RuntimeException('Excel kaydedilemedi.');
    fclose($sheet);
}
