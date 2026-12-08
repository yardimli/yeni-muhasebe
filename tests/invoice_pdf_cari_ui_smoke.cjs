const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/assets/app.js', 'utf8');
const start = source.indexOf('  function shouldOfferInvoiceCariCreation(');
const end = source.indexOf('  async function openNewInvoice(', start);
const context = {}; vm.createContext(context); vm.runInContext(source.slice(start, end), context);
for (const [match, expected] of [
  [null, true],
  [{method:'vergi_no',score:30}, false],
  [{method:'name_fuzzy',score:89.99}, true],
  [{method:'name_fuzzy',score:90}, false],
  [{method:'name_exact',score:100}, false],
]) assert.equal(context.shouldOfferInvoiceCariCreation(match), expected);
console.log('PDF new-Cari offer threshold checks passed.');
