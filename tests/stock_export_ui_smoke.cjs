const fs=require('node:fs'), os=require('node:os'), path=require('node:path');
const {execFileSync}=require('node:child_process');
const assert=require('node:assert/strict');
const source=fs.readFileSync('public/assets/app.js','utf8');
const functions=source.slice(source.indexOf('  async function stockExportRequest('),source.indexOf("  document.querySelectorAll('[data-open-catalog]"));
const dir=fs.mkdtempSync(path.join(os.tmpdir(),'stock-export-'));
async function run(){
  const wait=()=>new Promise(resolve=>setTimeout(resolve,240));
  const check=(ok,msg)=>{if(!ok)throw Error(msg)};
  const q=s=>document.querySelector(s);
  q('[data-open-stock-export]').click();
  await wait();
  check(document.querySelectorAll('tbody tr').length===50 && q('[role=status]').textContent.includes('109'),'preview');
  check(requests.at(-1).includeZero && requests.at(-1).cleanTitles,'export defaults');
  q('[data-include-zero]').click();
  await wait();
  check(requests.at(-1).includeZero===false && requests.at(-1).cleanTitles,'zero filter');
  q('[data-clean-titles]').click();
  await wait();
  check(requests.at(-1).cleanTitles===false,'title filter');
  q('summary').click();
  q('[data-publishers-all]').click();
  check(q('[data-download]').disabled,'empty publisher selection');
  q('[data-publisher][value="2"]').click();
  q('[data-publisher][value="3"]').click();
  q('summary').click();
  q('[data-fields=none]').click();
  check(q('[data-download]').disabled,'empty columns');
  q('[data-field][value=isbn]').click();
  await wait();
  check(q('th').textContent==='ISBN' && q('td').textContent==='000123' && q('td').offsetWidth>70,'column layout');
  check(requests.at(-1).publishers.join(',')==='2,3','publisher selection');
  q('[data-download]').click();
  await wait();
  check(requests.at(-1).download && requests.at(-1).columns.join(',')==='isbn' && requests.at(-1).publishers.join(',')==='2,3','download');
  check(requests.at(-1).includeZero===false && requests.at(-1).cleanTitles===false,'download options');
}
try{
  const file=path.join(dir,'index.html');
  fs.writeFileSync(file,`<!doctype html><meta charset="utf-8"><style>${fs.readFileSync('public/assets/app.css','utf8')}</style>
    <output></output><button data-open-stock-export></button><main style="height:600px"></main><script>
    const body=document.querySelector('main'),createWindow=()=>({el:body,body}),csrf='test',escapeHtml=String,requests=[],toast=()=>{};
    HTMLAnchorElement.prototype.click=()=>{};
    const fetch=async(url,opts)=>{
      const request=opts.body && JSON.parse(opts.body);
      if(request)requests.push(request);
      const data=request ? {rows:Array.from({length:50},()=>request.columns.map(()=> '000123')),total:109}
        : {fields:['isbn','title'].map(key=>({key,label:key.toUpperCase(),type:'text',width:20,checked:true})),
          publishers:['1','2','3'].map(id=>({id,name:'Publisher '+id,total:42}))};
      return request?.download?new Response(new Blob(['abc'],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'})):new Response(JSON.stringify(data));
    };
    ${functions}
    (${run})().then(()=>document.querySelector('output').textContent='passed').catch(e=>document.querySelector('output').textContent=e.message);
    </script>`);
  const html=execFileSync(process.env.CHROME_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe',
    ['--headless','--disable-background-networking','--no-first-run','--user-data-dir='+path.join(dir,'profile'),'--virtual-time-budget=3500','--dump-dom',file],
    {encoding:'utf8',timeout:25000,windowsHide:true});
  assert.equal(html.match(/<output>(.*?)<\/output>/)?.[1],'passed');
  console.log('Live preview, column picker, publisher selection and download passed.');
}finally{fs.rmSync(dir,{recursive:true,force:true,maxRetries:3});}
