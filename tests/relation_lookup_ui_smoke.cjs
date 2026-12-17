// Run with node tests/relation_lookup_ui_smoke.cjs. Set CHROME_PATH outside Windows.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const source = fs.readFileSync('public/assets/app.js', 'utf8');
const css = fs.readFileSync('public/assets/app.css', 'utf8');
const functions = source.slice(source.indexOf('  function inputForField('), source.indexOf('  async function initializeCariEditor('))
  + source.slice(source.indexOf('  function refreshPaymentWindows('), source.indexOf('  async function openReport('))
  + source.slice(source.indexOf('  function invoiceProductButton('), source.indexOf('  async function loadInvoice('))
  + source.slice(source.indexOf('  function chooseInvoiceCustomer('), source.indexOf('  async function openParasutInvoices('))
  + source.slice(source.indexOf('  async function initializeRelations('), source.indexOf('  function applyStoredWindowLayout('));

async function test() {
  const check = (ok, message) => { if (!ok) throw Error(message); };
  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
  const form = document.querySelector('form');
  const report = document.createElement('div');
  report.innerHTML = '<section data-author-payments hidden></section>';
  report.style.height = '600px';
  document.body.append(report);
  const payments = {book:{id:7,title:'Book',author_id:8,author:'Writer'},quantity:20,amount:50,
    rows:[{id:9,book_id:7,book:'Book',date:'2026-01-01',quantity:20,amount:50,recipient:'Writer',note:'Payment'}]};
  const win = {body:report,state:{report:'product_sales'}};
  renderAuthorPayments(win,{payments,currency:'TL'});
  check(report.querySelector('[data-payment]').offsetHeight > 0 && report.textContent.includes('2026-01-01'), 'Payment history not visible');
  report.querySelector('[data-pay]').click();
  const payment = document.querySelector('.author-payment-dialog form');
  check(!payment.elements.quantity.value && !payment.elements.amount.value, 'Payment filled automatically');
  payment.elements.quantity.value = '15';
  payment.elements.amount.value = '110.50';
  payment.requestSubmit();
  await wait(30);
  check(entries.length===1 && entries[0].book_id===7 && entries[0].author_id===8 && entries[0].amount==='110.50' && entries[0].quantity==='15', 'Wrong payment');
  win.state.report = 'author_sales';
  renderAuthorPayments(win,{payments:{...payments,book:null},currency:'TL'});
  check(!report.querySelector('[data-pay]') && report.textContent.includes('Book · 20 adet'), 'Author grouping failed');
  report.remove();
  for (const [table, names] of Object.entries({
    banka_kasa:['yatirildi','cekildi','genelFirmaDir','bankaKendini'],
    cek_senet_kasa:['alindi','verildi','cek_senet','tahsil_et','ode','iade','cek_notAvailable'],
    asp_urun:['satistayok','fiyatKDVDahil'],
    birimler:['ondalikVar'],
    cari_duzeltme_kayitlari:['CariSifirla'],
    adresgruplari:['urunIndirimKullan'],
  })) {
    names.forEach((name,i) => {
      const tiny = table === 'banka_kasa' || (table === 'cek_senet_kasa' && name !== 'cek_notAvailable');
      const type = tiny ? (i % 2 ? 'tinyint(3) unsigned' : 'tinyint(4)') : (table === 'adresgruplari' ? 'varchar(5)' : 'int(10) unsigned');
      const meta = {name, type, extra:'', default:'1'};
      form.innerHTML = editorField(meta, i % 2 ? '1' : 0, table);
      const box = form.querySelector('input[type=checkbox]');
      const label = box.closest('label');
      const text = label.querySelector('span');
      const center = el => el.getBoundingClientRect().top + el.getBoundingClientRect().height / 2;
      check(text.textContent === name && Math.abs(center(box)-center(text)) < 2, 'Flag label not inline');
      check(box.checked === Boolean(i % 2) && editorValues(form)[name] === String(i % 2), 'Flag initial state incorrect');
      text.click();
      check(editorValues(form)[name] === String(1 - i % 2), 'Flag toggle did not serialize');
      form.innerHTML = editorField(meta, undefined, table);
      check(editorValues(form)[name] === '1', 'Flag default lost');
      form.innerHTML = editorField(meta, 2, table);
      check(editorValues(form)[name] === '2', 'Non-binary value overwritten');
    });
  }
  for (const [table, name] of [
    ['banka_kasa','taksit'], ['hesaplar','brokeGun'], ['birimler','altBirimCarpan'], ['kasa','urunAdet'],
    ['faturabaslik','gayriResmi'], ['faturabaslik','odemeYapildi'],
  ]) {
    form.innerHTML = editorField({name,type:'int(11)',extra:''}, 1, table);
    check(form.querySelector('input[type=number]'), name + ' must remain numeric');
  }
  const match = {account:'Test',candidates:[{id:42,name:'First',last_sync:'2026-12-13 11:00:00',last_invoice:'2026-12-10'},{id:57,name:'Second'.repeat(25)}]};
  const selection = chooseInvoiceCustomer('ABC',match);
  const dialog = document.querySelector('dialog.invoice-customer-picker[open]');
  check(dialog.open && !dialog.querySelector('input:checked') && dialog.querySelector('[value="import"]').disabled, 'Ambiguous customer preselected');
  check(dialog.offsetHeight < 500 && dialog.scrollWidth <= dialog.clientWidth, 'Oversized picker');
  check(dialog.textContent.includes('13.12.2026') && dialog.textContent.includes('10.12.2026'), 'Customer history missing');
  dialog.querySelector('[value="57"]').click();
  dialog.querySelector('[value="import"]').click();
  check(await selection === 57, 'Wrong invoice customer returned');
  const skipped = chooseInvoiceCustomer('ABC',{account:'Test',candidates:Array.from({length:50},(_,id)=>({id:id+1,name:'Test'}))});
  const panel = document.querySelector('dialog details');
  check(panel.scrollHeight > panel.clientHeight && document.querySelector('dialog footer').getBoundingClientRect().bottom <= innerHeight, 'Long list hides buttons');
  document.querySelector('dialog [value="skip"]').click();
  check(await skipped === null && !document.querySelector('dialog'), 'Skip did not dismiss customer selection');
  const field = {extra:'', name:'ode_kasaID', relation:['kasa','Aciklama'], nullable:false};
  for (const value of [0, 12, 99, null]) {
    form.innerHTML = inputForField({...field, nullable:value === null}, value, 'cek_senet_kasa');
    const control = form.firstElementChild;
    initializeLookup(control);
    const input = form.querySelector('[data-relation-search]');
    const list = form.querySelector('[data-options]');
    const arrow = form.querySelector('[data-lookup-toggle]');
    const stored = () => new FormData(form).get(field.name);
    await wait(20);
    check(arrow.getBoundingClientRect().width > 0 && arrow.querySelector('svg'), 'Arrow missing');
    if (value === 12) check(input.value === '#12 — Test', 'Existing link missing');
    else if (value === 99) check(input.value.includes('Eşleşme yok'), 'Broken link not marked');
    else check(input.value === '' && input.placeholder === 'Seçilmedi', 'Empty ID displayed as a value');
    arrow.click();
    await wait(20);
    check(list.matches(':popover-open') && list.querySelector('button'), 'Arrow did not open list');
    input.value = 'Other';
    input.dispatchEvent(new Event('input'));
    await wait(250);
    check(list.querySelector('button').textContent.includes('Other'), 'Search failed');
    input.blur();
    check(stored() === String(value ?? '') && !list.matches(':popover-open'), 'Blur lost original ID');
    input.focus();
    await wait(20);
    input.dispatchEvent(new KeyboardEvent('keydown', {key:'ArrowDown'}));
    input.dispatchEvent(new KeyboardEvent('keydown', {key:'Enter'}));
    check(stored() === '12' && input.value === '#12 — Test', 'Keyboard selection failed');
    arrow.click();
    await wait(20);
    list.lastElementChild.click();
    check(stored() === (value === null ? '' : '0') && input.value === '', 'Clear failed');
  }
  const originalShow = HTMLElement.prototype.showPopover;
  for (const mode of ['native', 'missing', 'throws']) {
    if (mode === 'missing') HTMLElement.prototype.showPopover = undefined;
    if (mode === 'throws') HTMLElement.prototype.showPopover = () => { throw Error('Unsupported'); };
    const invoice = await openNewInvoice(null);
    invoice.body.style.cssText = 'position:absolute;top:0;left:0;width:100%;height:240px;overflow:hidden';
    const receiver = invoice.body.querySelector('[data-relation-search]');
    check(receiver, invoice.body.textContent);
    const toggle = invoice.body.querySelector('[data-lookup-toggle]');
    const arrowRect = toggle.getBoundingClientRect(), fieldRect = receiver.getBoundingClientRect();
    check(Math.abs(arrowRect.right-fieldRect.right) < 1 && parseFloat(getComputedStyle(receiver).paddingRight) >= arrowRect.width, 'Receiver arrow overlaps text');
    toggle.click();
    receiver.value = 'Other';
    receiver.dispatchEvent(new Event('input', {bubbles:true}));
    await wait(250);
    const option = invoice.body.querySelector('[role=option]');
    check(option && option.textContent.includes('Other'), mode + ' receiver search failed');
    const rect = option.getBoundingClientRect();
    check(document.elementFromPoint(rect.left+5,rect.top+5) === option, mode + ' receiver list obstructed');
    option.click();
    await wait(10);
    check(invoice.body.querySelector('[name=MusteriID]').value === '42' && receiver.value === '#42 — Other', mode + ' receiver selection failed');
    check(invoice.body.querySelector('[data-customer-tax-number]').textContent === '12345', mode + ' tax details missing');
    check(invoice.body.querySelector('[data-options]').hidden, mode + ' list still visible');
    if (mode === 'native') {
      invoice.body.style.width = '1178px';
      invoice.body.style.height = '726px';
      const search = invoice.body.querySelector('[data-product-search]');
      for (let i=0; i<20; i++) {
        search.value = 'Test';
        await search.onkeydown({key:'Enter',preventDefault(){}});
      }
      const grid = invoice.body.querySelector('table').parentElement;
      grid.scrollTop = 0;
      const count = [...grid.querySelectorAll('[data-line]')].filter(row => row.getBoundingClientRect().bottom <= grid.getBoundingClientRect().bottom).length;
      document.querySelector('output').dataset.rows = count;
      check(count >= 11, 'Too few visible invoice lines');
      const notes = invoice.body.querySelector('details');
      check(!notes.open, 'Blank notes expanded');
      notes.querySelector('summary').click();
      notes.querySelector('textarea').value = 'Test note';
      notes.querySelector('summary').click();
      check(new FormData(invoice.body.querySelector('form')).get('FaturaNotlar') === 'Test note', 'Collapsed notes lost');
      for (const width of [1178, 850, 420]) {
        invoice.body.style.width = width+'px';
        const header = invoice.body.querySelector('.invoice-entry-head');
        check(header.scrollWidth <= header.clientWidth, 'Header overflow at '+width);
        check(invoice.body.querySelector('[data-total]').getBoundingClientRect().bottom <= invoice.body.getBoundingClientRect().bottom, 'Total clipped at '+width);
      }
    }
    closeWindow(invoice);
  }
  HTMLElement.prototype.showPopover = originalShow;
  const viewer = await openInvoice(25);
  viewer.el.style.left = '65px';
  viewer.body.querySelector('[data-edit-invoice]').click();
  await wait(20);
  const existing = windows.get('invoice-edit:25');
  check(!viewer.el.isConnected && existing.el.style.left==='65px' && await openInvoice(25)===existing, 'Duplicate invoice windows');
  const editor = existing.body.querySelector('form');
  check(editor && editor.elements.faturaNo.value === 'ABC' && editor.elements.MusteriID.value === '12', 'Missing invoice header');
  check(editor.querySelectorAll('[data-line]').length===2 && !editor.querySelector('[data-import-pdf]'), 'Wrong edit mode');
  editor.querySelector('[data-remove]').click();
  const qty = editor.querySelector('[data-line-field=miktar]');
  qty.value = '4';
  qty.dispatchEvent(new Event('input',{bubbles:true}));
  editor.elements.faturaNo.value = 'XYZ';
  editor.requestSubmit();
  await wait(20);
  check(updates.length===1 && updates[0].header.faturaNo==='XYZ' && updates[0].id===25 && updates[0].version==='v1' &&
    updates[0].removed[0]===10 && updates[0].lines[0].miktar===4 && updates[0].lines[0].ID===11, 'Invoice update payload incorrect');
  const savedView = windows.get('invoice:25');
  check(!existing.el.isConnected && savedView?.el.style.left==='65px', 'Save failed to restore invoice viewer');
  savedView.body.querySelector('[data-edit-invoice]').click();
  await wait(20);
  windows.get('invoice-edit:25').body.querySelector('[data-cancel]').click();
  check(windows.has('invoice:25') && !windows.has('invoice-edit:25'), 'Cancel failed to restore viewer');
  closeWindow(windows.get('invoice:25'));
  const fresh = await openNewInvoice(null);
  fresh.el.style.left='80px';
  fresh.body.querySelector('[name=MusteriID]').value='12';
  const productSearch = fresh.body.querySelector('[data-product-search]');
  productSearch.value='Book';
  await productSearch.onkeydown({key:'Enter',preventDefault(){}});
  fresh.body.querySelector('form').requestSubmit();
  await wait(20);
  check(!fresh.el.isConnected && windows.get('invoice:26')?.el.style.left==='80px', 'New invoice did not switch to viewer');
  closeWindow(windows.get('invoice:26'));
  form.innerHTML = inputForField({name:'Aciklama',extra:'',type:'longtext'},'Test','kasa');
  check(form.querySelector('textarea').rows===2,'Cash note not compact');
  const edit = () => openEditor('asp_urun','Kitaplar',null,null);
  const syncButton = '[data-sync-book]';
  const restricted = await edit();
  check(!restricted.body.querySelector(syncButton), 'Sync visible without access');
  closeWindow(restricted);
  permissions.add('table:asp_urun');
  const local = await edit();
  local.body.querySelector('[type=submit]').click();
  await wait(10);
  check(saves.length === 1 && syncs.length === 0, 'Save triggered sync');
  const book = await edit();
  book.body.querySelector(syncButton).click();
  await wait(10);
  check(syncs[0] === 42 && !book.el.isConnected, 'New product sync failed');
  document.querySelector(syncButton).click();
  await wait(10);
  check(saves[2].ID === 42 && syncs[1] === 42 && !document.querySelector(syncButton), 'Retry lost saved ID');
}

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'cinius-lookup-'));
try {
  const file = path.join(dir, 'test.html');
  fs.writeFileSync(file, `<!doctype html><meta charset="utf-8"><style>${css}</style>
    <form></form><output></output><script>
    const escapeHtml = String, formatMoney = String;
    const windows = new Map(), integerFormatter = new Intl.NumberFormat('tr-TR'), ledgerMoney = String, entries = [];
    const permissions = new Set(), saves = [], syncs = [], updates = [];
    const createWindow = key => {
      const el = document.body.appendChild(document.createElement('div'));
      const win = {el,body:el,key};
      windows.set(key,win);
      return win;
    };
    const closeWindow = win => { windows.delete(win.key); win.el.remove(); }, scheduleSaveOpenWindows = () => {}, toast = () => {}, confirm = () => true;
    const loadInvoice = async () => {}, restoreWindow = () => {}, initializeOutputButtons = () => {};
    const windowGeometry = win => ({left:win.el.style.left}), applyStoredWindowLayout = (win,layout) => Object.assign(win.el.style,layout.geometry);
    const parasutApi = async (action, data) => {
      if (action === 'sync_book') syncs.push(data.id);
      if (syncs.length === 1) throw Error('Simulated failure');
      return {action:'updated',remote_id:71};
    };
    const api = async (url, options) => url.includes('action=metadata&table=faturabaslik') ? {fields:[
      {name:'MusteriID',extra:'',relation:['adresdefteri','FirmaAd']},
      {name:'FaturaTuru',extra:'',value_labels:{1:'Satış'}}
    ]}
      : url.includes('action=invoice_edit&id=25') ? {version:'v1',header:{faturaNo:'ABC',FaturaTarih:'2026-12-16 12:34:56',FaturaVade:'2026-12-16 12:34:56',MusteriID:12,FaturaTuru:1},
          lines:[10,11].map(ID=>({ID,urunAD:'Book',urunID:5,miktar:1,urunEder:10,urunIndirim:0,urunKDV:0}))}
      : url.includes('action=invoice_update') ? (updates.push(JSON.parse(options.body)), {id:25})
      : url.includes('action=invoice_create') ? {id:26}
      : url.includes('action=invoice_products') ? {options:[{ID:5,kitapadi:'Book',eder:10}]}
      : url.includes('action=invoice_customer&id=42') ? {record:{AliciAd:'Other',AliciVergiNo:'12345'}}
      : url.includes('action=metadata') ? {fields:[]}
      : url.includes('action=record') ? {record:{ID:42}}
      : url.includes('action=save&table=kasa') ? (entries.push(JSON.parse(options.body).author_payment), {id:10})
      : url.includes('action=save') ? (saves.push(JSON.parse(options.body).record), {id:42})
      : ({options:url.includes('id=99') ? [] : url.includes('q=Other')
      ? [{ID:42,label:'Other'}] : [{ID:12,label:'Test'}]});
    ${functions}
    (${test})().then(() => document.querySelector('output').textContent = 'passed')
      .catch(error => document.querySelector('output').textContent = error.message);
    </script>`);
  const result = execFileSync(process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    ['--headless','--disable-background-networking','--no-first-run','--user-data-dir=' + path.join(dir,'profile'),
      '--window-size=1280,900','--virtual-time-budget=5000','--dump-dom',file], {encoding:'utf8',timeout:25000,windowsHide:true});
  assert.equal(result.match(/<output[^>]*>(.*?)<\/output>/)?.[1], 'passed');
  console.log('Visible invoice lines:', result.match(/data-rows="(\d+)"/)?.[1]);
  console.log('Lookup and invoice receiver tests passed with native, missing and failing popovers.');
} finally {
  fs.rmSync(dir, {recursive:true, force:true, maxRetries:3});
}
