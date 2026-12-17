const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const source = fs.readFileSync('public/assets/app.js','utf8');
const functions = source.slice(source.indexOf('  function bookCover('),source.indexOf("  document.querySelectorAll('[data-open-backup]"));
assert.doesNotMatch(source.slice(source.indexOf('  async function openNewInvoice('),source.indexOf('  async function openInvoice(')),/bookCover|data-cover-full/);
const dir = fs.mkdtempSync(path.join(os.tmpdir(),'shop-ui-'));
async function run() {
  const wait = () => new Promise(resolve => setTimeout(resolve,10));
  const click = selector => document.querySelector(selector).click();
  const check = (condition,msg) => { if (!condition) throw Error(msg); };
  const url='https://cinius.shop/wp-content/uploads/';
  const cover={thumbnail:url+'small.jpg',original:url+'full.jpg'};
  const sample=document.createElement('table');
  document.body.append(sample);
  sample.innerHTML='<tr><td class="py-2 text-xs">Book</td></tr>';
  const height=sample.offsetHeight;
  sample.querySelector('td').insertAdjacentHTML('afterbegin',bookCover(cover));
  const img=sample.querySelector('img');
  check(img.loading==='lazy' && img.src===cover.thumbnail && height===sample.offsetHeight,'thumbnail sizing');
  img.dispatchEvent(new PointerEvent('pointerover',{bubbles:true}));
  check(document.querySelector('.cover-preview')?.src===cover.original,'preview');
  img.dispatchEvent(new PointerEvent('pointerout',{bubbles:true}));
  check(!document.querySelector('.cover-preview'),'hover cleanup');
  sample.remove();
  const toolbar=document.createElement('div');
  toolbar.className='book-editor-toolbar flex items-center gap-2 p-2';
  toolbar.innerHTML='<button class="toolbar-button">Kaydet</button>';
  document.body.append(toolbar);
  const originalHeight=toolbar.offsetHeight;
  toolbar.insertAdjacentHTML('beforeend',bookCover(cover,'card'));
  check(toolbar.offsetHeight===originalHeight,'cover stretched toolbar');
  toolbar.remove();
  // Keep the test image in the layout without requesting a remote file.
  const report=await openReport('product_sales',7,'Satış Geçmişi');
  await loadReport(report);
  const history=document.querySelector('.book-cover-history').getBoundingClientRect();
  const pay=document.querySelector('[data-pay]').closest('header').getBoundingClientRect();
  check(history.top===document.querySelector('.sales-heading').getBoundingClientRect().top &&
    history.bottom===pay.bottom && history.height>100 && document.querySelectorAll('[data-pay]').length===1,'sales header span');
  report.body.replaceChildren();
  for (const mode of ['import','prices','links']) {
    click('[data-open-catalog='+mode+']');
    await wait();
    if (mode==='links') {
      click('[data-source-invoice]');
      check(openedInvoices[0]===22 && document.querySelector('[data-pick]'),'source invoice navigation');
      permissions.delete('table:faturabaslik');
      check(!unmatchedInvoiceCell({faturaID:22}).includes('button'),'invoice access');
      click('[data-pick]');
      await wait();
      check(document.querySelectorAll('dialog label').length===2 && document.querySelector('dialog').textContent.includes('2026-02-03'),'history');
      click('dialog input[type=radio]');
      click('dialog [value=import]');
      await wait();
      check(posts.at(-1).product===5,'wrong link '+JSON.stringify(posts.at(-1)));
      check(!document.querySelector('dialog[open]'),'dialog still open');
    } else {
      if(mode==='import') {
        check(urls.at(-1).includes('limit=50'),'default');
        click('[data-covers]');
        check(document.querySelector('[data-row="6"]').checked && !document.querySelector('[data-row="3"]').checked,'covers only');
        click('[data-apply]');
        await wait();
        check(posts.at(-1).selected[6]==='cover' && !posts.at(-1).selected[3],'cover batch');
        const author=document.querySelector('[data-author-choice] input');
        author.value='12';
        author.dispatchEvent(new Event('input'));
      }
      check(document.querySelectorAll('[data-row]').length===1,'skip');
      click('[data-all]');
      click('[data-apply]');
      await wait();
      if(mode==='import') check(posts.at(-1).authors[3]===12,'manual author');
      check(posts.at(-1).selected[3]==='token' && document.querySelector('[role=status]').textContent.includes('1 tamamlandı'),'submit');
    }
  }
}
try {
  const file = path.join(dir,'test.html');
  fs.writeFileSync(file,`<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="img-src 'none'"><style>${fs.readFileSync('public/assets/app.css','utf8')}</style><output></output>
    <button data-open-catalog="import"></button><button data-open-catalog="prices"></button><button data-open-catalog="links"></button>
    <main></main><script>
    const csrf='csrf', urls=[], posts=[], windows=new Map(), confirm=()=>true, toast=()=>{}, ledgerMoney=String, escapeHtml=String;
    const permissions=new Set(['table:faturabaslik']), openedInvoices=[], openInvoice=id=>openedInvoices.push(id);
    const createWindow=()=>({el:document.body,body:document.querySelector('main')});
    const scheduleSaveOpenWindows=()=>{},initializeOutputButtons=()=>{},updateWindowTitle=()=>{},integerFormatter=new Intl.NumberFormat(),
      moneyColumnSet=()=>new Set(),reportTotalsFooter=()=>'';
    const api=async()=>({cover:{original:'https://cinius.shop/wp-content/uploads/test.jpg'},columns:[],rows:[],page:1,per_page:250,pages:1,total:0,
      summary:{shop_quantity:0,shop_total:0},payments:{book:{id:7},rows:[],quantity:0,amount:0}});
    ${source.slice(source.indexOf('  function renderAuthorPayments('),source.indexOf('  const reportNumber ='))}
    const fetch=async (url,opts)=>{
      urls.push(url);
      if(opts.body) posts.push(JSON.parse(opts.body));
      const data=opts.body ? {done:posts.at(-1).selected?.[6]?[6]:[3]} : url.includes('line=') ?
        {source:'ISBN',candidates:[5,6].map(ID=>({ID,latest:'2026-02-03',count:3,token:'x'}))} :
        url.includes('mode=links') ? {rows:[{ID:1,faturaID:22}],page:1,pages:1,total:1} :
        {rows:[{id:3,token:'token',codes:['123'],details:{writer:'Author'},book:{ID:7,eder:33}},{id:4,reason:'skip',codes:[]}]};
      if(url.includes('mode=import') && !opts.body) data.rows.push({id:6,token:'cover',coverOnly:true,book:{ID:6},codes:['456']});
      return {ok:true,json:async()=>data};
    };
    ${functions}
    (${run})().then(()=>document.querySelector('output').textContent='passed').catch(e=>document.querySelector('output').textContent=e.message);
    </script>`);
  const result=execFileSync(process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    ['--headless','--disable-background-networking','--no-first-run','--user-data-dir='+path.join(dir,'profile'),'--virtual-time-budget=5000','--dump-dom',file],
    {encoding:'utf8',timeout:25000,windowsHide:true});
  assert.equal(result.match(/<output>(.*?)<\/output>/)?.[1],'passed');
  console.log('Shop previews, selection, confirmation and invoice linking passed.');
} finally {
  fs.rmSync(dir,{recursive:true,force:true,maxRetries:3});
}
