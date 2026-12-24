// /news/ 全部近況頁（site/news/index.html 的 <script>）行為測試，不需瀏覽器：用最小的假 DOM＋假 fetch 跑原始碼那段腳本。
// 用法：node tests/news_page_test.js（ITSrv01 沒有 node，在本機跑）
// 大沈 12/24 審 phFeHPjZ：news.json 回 503 時頁面顯示「目前沒有近況」，把讀取失敗當成沒有資料。
// 要求：讀取失敗（非 2xx、JSON 壞掉）→ 顯示重新整理提示；真的是空陣列 → 「目前沒有近況。」
const fs = require('fs');
const path = require('path');
const src = fs.readFileSync(path.join(__dirname, '..', 'site', 'news', 'index.html'), 'utf8');
const m = src.match(/<script>\s*(\(function \(\) \{[\s\S]*?\}\)\(\);)\s*<\/script>/);
if (!m) { console.log('❌ 找不到 /news/ 頁腳本'); process.exit(1); }
const EMPTY = '目前沒有近況。';
const FAILED = '暫時讀不到近況，請稍後重新整理。';

function node(tag) {
  return { tag, className: '', textContent: '', children: [], hidden: false,
    appendChild(c) { this.children.push(c); return c; } };
}

async function run(resp) {
  const box = node('div');
  const empty = node('p'); empty.textContent = EMPTY; empty.hidden = true;
  global.document = {
    getElementById: (id) => (id === 'news-all' ? box : id === 'news-empty' ? empty : null),
    createElement: (tag) => node(tag),
  };
  global.fetch = () => Promise.resolve(resp);
  new Function(m[1])();
  for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r));
  return { box, empty };
}
const json = (status, body) => ({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) });
const badJson = { ok: true, status: 200, json: () => Promise.reject(new SyntaxError('Unexpected token')) };

let fail = 0, n = 0;
function ok(cond, msg) { n++; console.log((cond ? '  ✅ ' : '  ❌ ') + msg); if (!cond) fail++; }

(async () => {
  let r = await run(json(503, null));
  ok(!r.empty.hidden && r.empty.textContent === FAILED && r.box.children.length === 0, '回 503：顯示重新整理提示，不說「沒有近況」');

  r = await run(json(404, { items: [{ date: '2026-12-24', title: 't', body: 'b' }] }));
  ok(!r.empty.hidden && r.empty.textContent === FAILED && r.box.children.length === 0, '回 404：就算有內文也不顯示，改顯示重新整理提示');

  r = await run(badJson);
  ok(!r.empty.hidden && r.empty.textContent === FAILED, 'JSON 壞掉：顯示重新整理提示');

  r = await run(json(200, { items: [] }));
  ok(!r.empty.hidden && r.empty.textContent === EMPTY && r.box.children.length === 0, '空陣列：顯示「目前沒有近況。」');

  r = await run(json(200, { items: [{ date: 'bad', title: 'x', body: 'y' }] }));
  ok(!r.empty.hidden && r.empty.textContent === EMPTY, '只有格式錯的項目：當成沒有近況');

  r = await run(json(200, { items: [
    { date: '2026-11-30', title: '舊', body: 'b1' },
    { date: '2026-12-24', title: '新一', body: 'b2' },
    { date: '2026-12-24', title: '新二', body: 'b3' },
  ] }));
  const titles = [];
  r.box.children.filter((c) => c.tag === 'ol').forEach((ol) => ol.children.forEach((li) => titles.push(li.children[1].textContent)));
  ok(r.empty.hidden && titles.join(',') === '新一,新二,舊', '正常資料：依日期新到舊、同日照檔案順序，提示保持隱藏');
  ok(r.box.children.filter((c) => c.tag === 'h2').length === 2, '正常資料：依月份分兩組');

  console.log(fail ? `❌ news_page_test：${fail} / ${n} 項失敗` : `✅ news_page_test：${n} 項全部通過`);
  process.exit(fail ? 1 : 0);
})();
