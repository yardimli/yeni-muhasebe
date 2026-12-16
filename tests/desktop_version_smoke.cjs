// Run with node tests/desktop_version_smoke.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {execFileSync} = require('node:child_process');
const build = () => execFileSync('php', ['public/version.php'], {encoding:'utf8'});
const current = build();
assert.match(current, /^[a-f0-9]{16}$/);
assert.equal(build(), current);
const source = fs.readFileSync('public/assets/app.js','utf8');
const watch = source.slice(source.indexOf('  function watchDesktopVersion()'), source.indexOf('  watchDesktopVersion();'));
const finish = {style:{}}, reload = {}, message = {};
const dialog = {
  querySelector: key => ({'[data-finish-work]':finish,'[data-reload]':reload,'[data-update-message]':message})[key],
  showModal() { this.open = true; }, close() { this.open = false; }, open:false
};
const events = {};
const document = {
  hidden:false, querySelector:()=>null, addEventListener:(name, fn)=>events[name]=fn,
  getElementById:id=>id==='desktop-version' ? {dataset:{build:current}} : dialog
};
const editor = {dirty:true,body:{querySelector:()=>null}};
let now = 0, requests = 0, saved = 0, refreshed = 0, tick, poll, delay;
const responses = [current, null, '<html>offline</html>', 'deadbeef12345678'];
vm.runInNewContext(watch + 'watchDesktopVersion();', {
  document, window:document, windows:new Map([[1,editor]]), Date:{now:()=>now}, AbortController,
  clearTimeout(){}, setTimeout(fn, ms) { if (fn.name === 'check') { poll=fn; delay=ms; } },
  setInterval(fn, ms) { assert.equal(ms,1000); tick=fn; },
  async fetch(url, options) {
    assert.equal(url,'version.php');
    assert.equal(options.cache,'no-store');
    assert.equal(options.credentials,'omit');
    const value = responses[requests++];
    if (!value) throw Error('offline');
    return {ok:true,text:async()=>value};
  },
  confirm:()=>false, saveOpenWindows(){saved++;}, location:{reload(){refreshed++;}}
});
(async () => {
  assert.equal(delay,60000);
  assert.equal(requests,0);
  now += delay; await poll();
  assert.equal(requests,1);
  document.hidden=true; now += 90000; await events.visibilitychange();
  assert.equal(requests,1);
  document.hidden=false; await events.visibilitychange(); await events.pageshow();
  assert.equal(requests,2);
  now += delay; await poll();
  assert.equal(dialog.open,false);
  now += delay; await poll();
  assert.equal(dialog.open,true);
  reload.onclick();
  assert.equal(refreshed,0);
  finish.onclick(); tick();
  assert.equal(dialog.open,false);
  editor.dirty=false; tick();
  assert.equal(dialog.open,true);
  assert.equal(finish.style.display,'none');
  let prevented=false;
  dialog.oncancel({preventDefault(){prevented=true;}});
  assert.ok(prevented);
  reload.onclick();
  assert.equal(saved,1);
  assert.equal(refreshed,1);
  console.log('Desktop version polling, visibility, offline handling and mandatory refresh passed.');
})();
