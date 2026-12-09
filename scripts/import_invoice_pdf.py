"""Extract the supplied Cinius e-Fatura layout. PDF content is data only."""
import json
import re
import sys
import unicodedata
from decimal import Decimal
from datetime import datetime
import pdfplumber


def amount(text):
    match = re.search(r'-?[\d.]+(?:,\d+)?', text.replace(' ', ''))
    if not match:
        raise ValueError('Sayısal alan okunamadı: ' + text)
    return float(Decimal(match.group().replace('.', '').replace(',', '.')))


def split_product_code(description):
    description = description.strip()
    code = re.match(r'([\d-]{8,20})\s+', description)
    if code:
        return code[1].replace('-', ''), description[code.end():].strip()
    code = re.search(r'\s+([\d-]{8,20})$', description)
    if code:
        return code[1].replace('-', ''), description[:code.start()].strip()
    return '', description


def parse(path):
    with pdfplumber.open(path) as pdf:
        if len(pdf.pages) > 50:
            raise ValueError('En fazla 50 sayfa içe aktarılabilir.')
        texts = [unicodedata.normalize('NFC', page.extract_text() or '') for page in pdf.pages]
        text = '\n'.join(texts)
        if not text.strip():
            raise ValueError('PDF metin içermiyor. Metin içeren e-Fatura PDF dosyasını seçin.')
        page = pdf.pages[0]
        right = unicodedata.normalize('NFC', page.crop((page.width * .63, 0, page.width, page.height)).extract_text() or '')
        receiver = re.search(r'Sayın\s*\n(.+?)\nVergi No\s*\n(\d{10,11})', right, re.S)
        if not receiver:
            raise ValueError('Alıcı ve vergi numarası okunamadı.')
        tax_office = re.search(r'Vergi No\s*\n\d{10,11}\s*\(([^)\n]+)\)', right) or re.search(r'Vergi Dairesi[: ]*\n?([^\n]+)', right)
        receiver_lines = receiver[1].splitlines()
        # In this layout the recipient's company is bold; address is regular.
        words = page.extract_words(extra_attrs=['fontname'])
        sayin = next(w for w in words if w['text'] == 'Sayın')
        tax_y = next(w['top'] for w in words if w['text'] == 'Vergi' and w['x0'] >= sayin['x0'] - 2 and w['top'] > sayin['top'])
        name_words = [w['text'] for w in words if w['x0'] >= sayin['x0'] - 2 and sayin['bottom'] <= w['top'] < tax_y and 'bold' in w['fontname'].lower()]
        name = ' '.join(name_words) or receiver_lines[0]
        address = ' '.join(receiver_lines).removeprefix(name).strip()
        number = re.search(r'Fatura Numarası\s*\n(\S+)', right)
        dates = re.search(r'Fatura Tarihi[^\n]*\n(\d{2}\.\d{2}\.\d{4})(?:\s*[–-]\s*(\d{2}:\d{2}:\d{2}))?\s*(\d{2}\.\d{2}\.\d{4})?', right)
        if not number or not dates:
            raise ValueError('Fatura numarası veya tarihi okunamadı.')
        date = datetime.strptime(dates[1], '%d.%m.%Y').strftime('%Y-%m-%d')
        due = datetime.strptime(dates[3] or dates[1], '%d.%m.%Y').strftime('%Y-%m-%d')
        notes = text.split('Fatura Notu', 1)[1].strip() if 'Fatura Notu' in text else ''
        totals = {}
        for key, label in [('OnToplam','Mal Hizmet Toplam Tutarı'), ('Indirim','Toplam İndirim'), ('Toplam','Ödenecek Tutar')]:
            match = re.search(re.escape(label) + r'\s+([\d.,]+)\s*(TL|TRY|EUR|USD)', text)
            if not match:
                raise ValueError('PDF toplamı okunamadı: ' + label)
            totals[key] = amount(match[1])
        taxes = re.findall(r'Hesaplanan KDV[^\n]*?\s([\d.,]+)\s*(?:TL|TRY|EUR|USD)', text)
        if not taxes:
            raise ValueError('KDV toplamı okunamadı.')
        totals['KDV'] = sum(amount(x) for x in taxes)
        lines = []
        for page in pdf.pages:
            words = page.extract_words()
            headers = [w for w in words if w['text'] == 'Miktar']
            if not headers:
                continue
            y = headers[0]['top']
            header_words = [w for w in words if abs(w['top'] - y) < 3]
            def x(label):
                return next(w['x0'] for w in header_words if w['text'] == label)
            product_x, qty_x, price_x, tax_x, total_x = x('Hizmet'), x('Miktar'), x('Birim'), x('KDV'), x('Toplam')
            bottom = min([w['top'] for w in words if w['top'] > y + 15 and w['text'] in ['Senaryo','ETTN','Ödenecek','Hesaplanan']] or [page.height - 20])
            body = [w for w in words if y + 12 < w['top'] < bottom]
            markers = [w for w in body if w['x0'] < product_x - 5 and re.fullmatch(r'\d+', w['text'])]
            for i, marker in enumerate(markers):
                top = (markers[i-1]['top'] + marker['top']) / 2 if i else y + 12
                end = (marker['top'] + markers[i+1]['top']) / 2 if i+1 < len(markers) else bottom
                row = [w for w in body if top <= w['top'] < end]
                description = ' '.join(w['text'] for w in row if product_x - 2 <= w['x0'] < qty_x - 8)
                barcode, product_name = split_product_code(description)
                def cell(left, right):
                    return ' '.join(w['text'] for w in row if left <= w['x0'] < right)
                qty = amount(cell(qty_x - 8, price_x - 25))
                price = amount(cell(price_x - 25, tax_x - 25))
                tax = amount(cell(tax_x - 25, total_x - 50))
                total = amount(cell(total_x - 50, page.width))
                gross = qty * price
                discount = 0  # Resolve net/gross line totals against the invoice summary below.
                if discount < -.01 or discount > 100:
                    raise ValueError('Satır tutarı çözümlenemedi.')
                lines.append({'urunID':None, 'urunBarKod':barcode, 'urunAD':product_name, 'miktar':qty,'urunEder':price,'urunKDV':tax,'urunIndirim':max(0,discount), 'pdf_total':total})
        if not lines:
            raise ValueError('Fatura satırları okunamadı.')
        gross = sum(row['miktar'] * row['urunEder'] for row in lines)
        line_sum = sum(row['pdf_total'] for row in lines)
        net = totals['OnToplam'] - totals['Indirim']
        inclusive = abs(line_sum - totals['Toplam']) < .02 and abs(line_sum - net) >= .02
        invoice_discount_only = abs(line_sum - gross) < .02 and totals['Indirim'] > 0
        for row in lines:
            row_gross = row['miktar'] * row['urunEder']
            row_net = row['pdf_total'] / (1 + row['urunKDV'] / 100) if inclusive else row['pdf_total']
            row['urunIndirim'] = round(totals['Indirim'] / gross * 100 if invoice_discount_only else (1 - row_net / row_gross) * 100, 6) if row_gross else 0
            if not -.001 <= row['urunIndirim'] <= 100:
                raise ValueError('Satır indirimi çözümlenemedi.')
            row['urunIndirim'] = max(0, row['urunIndirim'])
        return {'header':{'faturaNo':number[1], 'FaturaTarih':date+'T'+(dates[2] or '00:00:00'), 'FaturaVade':due+'T00:00:00', 'FaturaTuru':2 if re.search(r'Fatura Tipi\s*\nIADE', text) else 1, 'AliciAd':name, 'AliciVergiNo':receiver[2], 'AliciVergiD':tax_office[1].strip() if tax_office else '', 'AliciAdres':address, 'FaturaNotlar':notes}, 'lines':lines, 'totals':totals, 'currency':match[2]}


if __name__ == '__main__':
    try:
        print(json.dumps(parse(sys.argv[1]), ensure_ascii=True))
    except Exception as error:
        print(json.dumps({'error':str(error)}, ensure_ascii=True))
        sys.exit(1)
