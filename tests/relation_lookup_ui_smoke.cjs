// Run with node tests/relation_lookup_ui_smoke.cjs. Set CHROME_PATH outside Windows.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const assert = require('node:assert/strict');
const source = fs.readFileSync('public/assets/app.js', 'utf8');
const css = fs.readFileSync('public/assets/app.css', 'utf8');
const functions = source.slice(source.indexOf('  function inputForField('), source.indexOf('  async function initializeCariEditor('))
  + source.slice(source.indexOf('  let lookupSequence'), source.indexOf('  async function openEditor('));

async function test() {
  const check = (ok, message) => { if (!ok) throw Error(message); };
  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
  const form = document.querySelector('form');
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
}

const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'cinius-lookup-'));
try {
  const file = path.join(dir, 'test.html');
  fs.writeFileSync(file, `<!doctype html><meta charset="utf-8"><style>${css}</style>
    <form></form><output></output><script>
    const escapeHtml = String;
    const api = async url => ({options:url.includes('id=99') ? [] : url.includes('q=Other')
      ? [{ID:42,label:'Other'}] : [{ID:12,label:'Test'}]});
    ${functions}
    (${test})().then(() => document.querySelector('output').textContent = 'passed')
      .catch(error => document.querySelector('output').textContent = error.message);
    </script>`);
  const result = execFileSync(process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    ['--headless','--disable-background-networking','--no-first-run','--user-data-dir=' + path.join(dir,'profile'),
      '--virtual-time-budget=5000','--dump-dom',file], {encoding:'utf8',timeout:25000,windowsHide:true});
  assert.equal(result.match(/<output>(.*?)<\/output>/)?.[1], 'passed');
  console.log('Lookup rendering, search, selection, clearing and unchanged IDs passed.');
} finally {
  fs.rmSync(dir, {recursive:true, force:true, maxRetries:3});
}
