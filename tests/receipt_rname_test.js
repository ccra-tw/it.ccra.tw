// 收據品名自動帶入（site/receipt/index.php 產品明細 table.items 的委派腳本）行為測試，不需瀏覽器：用最小的假 DOM 跑原始碼裡那段 <script>。
// 用法：node tests/receipt_rname_test.js（ITSrv01 沒有 node，在本機跑）
// 大沈 12/08 審 976f4f0 不通過：舊寫法用「收據品名等於上一次品名」判定是否自動帶入，手動指定後兩欄短暫同名、再改品名，手動值會被覆寫。
// 新做法：每列 data-auto；在收據品名打字＝轉手動（清空才回自動）；改品名只在自動狀態才帶入；新增列重設為自動。
const fs = require('fs');
const path = require('path');
const src = fs.readFileSync(path.join(__dirname, '..', 'site', 'receipt', 'index.php'), 'utf8');
const m = src.match(/<script>(\(function\(\)\{var t=document\.querySelector\('table\.items'\)[\s\S]*?)<\/script>/);
let fail = 0, n = 0;
const ok = (c, msg) => { n++; if (c) console.log('  ✅ ' + msg); else { fail++; console.log('  ❌ ' + msg); } };
if (!m) { console.log('❌ 找不到收據品名腳本'); process.exit(1); }

function makeRow(name, rname, auto) {
  const tr = {};
  const nameIn = { name: 'it_name[]', value: name, dataset: {}, closest: () => tr };
  const rnIn = { name: 'it_rname[]', value: rname, dataset: { auto }, closest: () => tr };
  tr.querySelector = (sel) => (sel === '[name="it_rname[]"]' ? rnIn : null);
  return { tr, nameIn, rnIn };
}
let handler = null;
const table = { addEventListener: (ev, fn) => { if (ev === 'input') handler = fn; } };
global.document = { querySelector: (sel) => (sel === 'table.items' ? table : null) };
eval(m[1]);
ok(typeof handler === 'function', '腳本有掛上 input 委派');
const type = (el, v) => { el.value = v; handler({ target: el }); };

console.log('自動狀態（收據品名原本空白）');
let r = makeRow('', '', '1');
type(r.nameIn, '燕麥'); ok(r.rnIn.value === '燕麥', '打品名會帶入收據品名');
type(r.nameIn, '燕麥片'); ok(r.rnIn.value === '燕麥片', '再改品名會跟著變');

console.log('大沈的案例：手動指定後兩欄短暫同名、再改品名');
r = makeRow('巡檢進貨甲', '巡檢進貨甲', '1');
type(r.rnIn, '巡檢自訂乙'); ok(r.rnIn.dataset.auto === '0', '在收據品名打字＝轉手動');
type(r.nameIn, '巡檢進貨丙'); ok(r.rnIn.value === '巡檢自訂乙', '手動後改品名不覆寫');
type(r.nameIn, '巡檢自訂乙'); ok(r.rnIn.value === '巡檢自訂乙', '品名改成與收據品名同名');
type(r.nameIn, '巡檢進貨丁'); ok(r.rnIn.value === '巡檢自訂乙', '再改品名，手動指定的收據品名仍保留（舊寫法會變成「巡檢進貨丁」）');

console.log('已存的收據品名（頁面載入就是手動）');
r = makeRow('進貨米', '收據米', '0');
type(r.nameIn, '進貨米2'); ok(r.rnIn.value === '收據米', '有存收據品名的列，改品名不覆寫');

console.log('清空收據品名回到自動');
type(r.rnIn, ''); ok(r.rnIn.dataset.auto === '1', '清空＝回自動');
type(r.nameIn, '進貨米3'); ok(r.rnIn.value === '進貨米3', '回自動後改品名會帶入');

console.log('頁面標記與加一列');
ok(/data-auto="<\?= \$r\[5\] !== '' \? '0' : '1' \?>"/.test(src), '每列依是否已存收據品名給 data-auto（有存＝手動）');
ok(src.includes("n.dataset.auto='1'"), '「加一列」把複製出來的列重設為自動');
ok(!src.includes('this.dataset.p'), '舊的「等於上一次品名」判定已移除');

console.log(fail ? `❌ 失敗 ${fail}／${n}` : `✅ 全部通過 ${n} 項`);
process.exit(fail ? 1 : 0);
