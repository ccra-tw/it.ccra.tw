// 戰情室分頁（zC7F3Dr- 項目 B、C）瀏覽器驗收：對 tests/ops_tabs_page.php 產生的假資料頁跑 PLAN v0.3.2 的 B 項驗收、大沈 12/31 附註四項與 12/31 審查兩項（21～25）。
// 不在部署閘門（要瀏覽器）。用法：先產生 tabs_mixed.html／tabs_zero.html 放在同一個本機網站根目錄，
// 以 Playwright 的 page 呼叫本檔匯出的函式，第二個參數是網站根網址（例如 http://127.0.0.1:8792/）。回傳逐項 PASS／FAIL。
async (page, BASE = 'http://127.0.0.1:8792/') => {
  const U = BASE + 'tabs_mixed.html';
  const R = [];
  const ok = (name, cond, info) => R.push((cond ? 'PASS ' : 'FAIL ') + name + (info ? ' — ' + info : ''));
  const errs = []; page.on('pageerror', e => errs.push(e.message));
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.clock.install();
  const vis = () => page.evaluate(() => [...document.querySelectorAll('[data-tabs]')].filter(e => getComputedStyle(e).display !== 'none').map(e => e.id).join(','));
  const sel = () => page.evaluate(() => { const a = document.querySelector('#tabbar a[aria-selected=true]'); return a && a.dataset.tab; });
  const inView = id => page.evaluate(id => { const r = document.getElementById(id).getBoundingClientRect(); return r.top >= -2 && r.top < innerHeight; }, id);
  const mark = () => page.evaluate(() => { window.__m = 1; });
  const reloaded = async () => (await page.evaluate(() => window.__m)) !== 1;
  const tick = async (ms) => { await page.clock.fastForward(ms); await page.waitForTimeout(400); await page.waitForLoadState('load'); await page.waitForTimeout(300); };
  const SHOT = 'C:/Users/Black/.claude/work/ops_ux/snap/';

  await page.goto(U + '?t=1');
  ok('01 無 hash＝總覽，只顯示有待處理的區塊', await sel() === 'overview', await vis());
  const dup = await page.evaluate(() => { const c = {}; document.querySelectorAll('[id]').forEach(e => c[e.id] = (c[e.id] || 0) + 1); return Object.entries(c).filter(([k, v]) => v > 1); });
  ok('02 每個 id 只出現一次', dup.length === 0, JSON.stringify(dup));
  for (const t of ['infra', 'apply', 'tasks', 'overview']) {
    await page.click(`#tabbar a[data-tab=${t}]`); await page.waitForTimeout(150);
    ok('03 分頁 ' + t, await sel() === t && page.url().endsWith('#tab=' + t), await vis());
    await page.screenshot({ path: `${SHOT}b_tab_${t}_1280.png` });
  }
  await page.click('#summary a[data-sec=cafe]'); await page.waitForTimeout(150);
  ok('04 摘要咖啡廳→申請分頁、捲到咖啡廳', await sel() === 'apply' && page.url().endsWith('#tab=apply&sec=cafe') && await inView('cafe'), page.url());
  await page.reload();
  ok('05 F5 重新整理仍在申請、咖啡廳在畫面', await sel() === 'apply' && await inView('cafe'));
  await page.goto(U + '?t=6#tab=overview');
  await page.click('#summary a[data-sec=repair]'); await page.waitForTimeout(150);
  await page.click('#tabbar a[data-tab=infra]'); await page.waitForTimeout(150);
  await page.goBack(); await page.waitForTimeout(150); const h1 = new URL(page.url()).hash; const s1 = await sel();
  await page.goBack(); await page.waitForTimeout(150); const h2 = new URL(page.url()).hash; const s2 = await sel();
  ok('06 總覽→報修→設備分頁，上一頁兩次依序回報修、總覽', h1 === '#tab=apply&sec=repair' && s1 === 'apply' && h2 === '#tab=overview' && s2 === 'overview', [h1, s1, h2, s2].join(' '));
  await page.goto(U + '?t=7#tab=xxx');
  ok('07 #tab=xxx 顯示總覽', await sel() === 'overview');
  await page.goto(U + '?t=8#tab=overview');
  await page.evaluate(() => { location.hash = 'tab=infra&sec=repair'; }); await page.waitForTimeout(150);
  ok('08 #tab=infra&sec=repair 修正到申請分頁、網址改寫', await sel() === 'apply' && page.url().endsWith('#tab=apply&sec=repair'), page.url());
  await page.click('#repair button.showall');   // 項目 C：第 6 筆起先藏著，按「顯示全部」才看得到；09 同時驗 showAll 跨自動更新保留
  await page.focus('#repair form[data-row-id="repair-6"] button');
  const y0 = await page.evaluate(() => scrollY); await mark();
  await tick(66000);
  const f = await page.evaluate(() => { const f = document.activeElement.closest && document.activeElement.closest('form'); return f && f.dataset.rowId; });
  const y1 = await page.evaluate(() => scrollY);
  ok('09 自動更新真的重載，仍在申請、焦點報修第 6 筆、捲動不變、hash 不變', await reloaded() && await sel() === 'apply' && f === 'repair-6' && Math.abs(y1 - y0) < 3 && page.url().endsWith('#tab=apply&sec=repair'), `reloaded=${await reloaded()} focus=${f} y ${y0}->${y1}`);
  await page.goBack(); await page.waitForTimeout(150);
  ok('10 上一頁回到輸入前，中間沒有多一筆 infra', new URL(page.url()).hash === '#tab=overview', page.url());
  await page.goto(U + '?t=11#tab=apply&sec=svc');
  await page.evaluate(() => { document.getElementById('svc-who').open = true; }); await mark();
  await tick(66000);
  const b1 = await page.evaluate(() => document.getElementById('autoref').textContent);
  ok('11 手開區塊內小項目（初始關閉）→ 暫停更新', !(await reloaded()) && b1.includes('暫停'), b1);
  await page.goto(U + '?t=12#tab=infra');
  await page.evaluate(() => { document.querySelector('#servers details.zh').open = false; }); await mark();
  await tick(66000);
  ok('12 手動收合伺服器預設展開的異常主機 → 仍自動更新', await reloaded() && await sel() === 'infra');
  await page.goto(U + '?t=13#tab=apply&sec=cafe'); await page.waitForTimeout(150);
  await page.evaluate(() => scrollTo(0, 0));
  await page.click('#summary a[data-sec=cafe]'); await page.waitForTimeout(150);
  ok('13 再點同一個摘要格：重新捲到並閃示', await inView('cafe') && await page.evaluate(() => document.getElementById('cafe').classList.contains('secflash')));
  await page.goto(U + '?t=14#tab=apply&sec=repair');
  await page.click('#repair button.showall');
  await page.focus('#repair form[data-row-id="repair-12"] button');
  await page.evaluate(() => { const old = sessionStorage.setItem.bind(sessionStorage); sessionStorage.setItem = (k, v) => { if (k === 'ops-state') { const o = JSON.parse(v); o.focus.row = o.focus.row.replace('id=12', 'id=99'); v = JSON.stringify(o); } old(k, v); }; window.__m = 1; });
  await tick(66000);
  const fa = await page.evaluate(() => document.activeElement.tagName + ':' + (document.activeElement.closest('form') ? document.activeElement.closest('form').dataset.rowId : ''));
  ok('14 焦點所在列在更新後消失 → 不跳到別列', await reloaded() && fa.startsWith('BODY') && await sel() === 'apply', fa);
  await page.goto(U + '?t=15a');
  await page.evaluate(() => sessionStorage.setItem('ops-state', '{broken'));
  await page.goto(U + '?t=15b#tab=apply&sec=cafe');
  ok('15 損壞的 ops-state 丟棄並清掉，照 navigate', await sel() === 'apply' && await inView('cafe') && await page.evaluate(() => sessionStorage.getItem('ops-state') === null));
  await page.evaluate(() => sessionStorage.setItem('ops-state', JSON.stringify({ mode: 'refresh', path: location.pathname, search: '?t=16', hash: '#tab=infra', t: Date.now() - 300000, y: 0 })));
  await page.goto(U + '?t=16');
  ok('16 過期的 ops-state 丟棄', await sel() === 'overview');
  await page.evaluate(() => sessionStorage.setItem('ops-state', JSON.stringify({ mode: 'refresh', path: location.pathname, search: '?t=other', hash: '#tab=infra', t: Date.now(), y: 0 })));
  await page.goto(U + '?t=17');
  ok('17 查詢不符的 ops-state 丟棄', await sel() === 'overview');
  const ctx = await page.context().browser().newContext({ javaScriptEnabled: false });
  const p2 = await ctx.newPage(); await p2.goto(U + '?t=18#cafe');
  const tb = await p2.locator('#tabbar').isVisible();
  const shown = await p2.locator('[data-tabs]:visible').count();
  const all = await p2.locator('[data-tabs]').count();
  await p2.screenshot({ path: `${SHOT}b_nojs_1280.png` });
  await ctx.close();
  ok('18 沒有 JS：沒有分頁列、全部區塊照順序顯示', !tb && shown === all - 1, `tabbar=${tb} shown=${shown}/${all}（ov-empty 本來就隱藏）`);
  await page.goto(BASE + 'tabs_zero.html?t=19');
  const ov = await page.evaluate(() => !document.getElementById('ov-empty').hidden);
  await page.screenshot({ path: `${SHOT}b_zero_overview_1280.png` });
  await page.click('#summary a[data-sec=cafe]'); await page.waitForTimeout(150);
  ok('19 全零：總覽顯示「目前沒有待處理」；點咖啡廳 0 → 申請分頁捲到', ov && await sel() === 'apply' && await inView('cafe') && page.url().endsWith('#tab=apply&sec=cafe'));
  // 21～24：大沈 12/31 審查——片段編碼損壞不能讓初始化中止；ops-state 的 closed／opened 不是陣列不還原（兩種寬度都走）
  for (const [w, h] of [[1280, 800], [390, 844]]) {
    await page.setViewportSize({ width: w, height: h });
    const n0 = errs.length;
    for (const bad of ['#sec=%', '#tab=apply&sec=%E4', '#%']) {
      await page.goto(U + '?b=' + w + encodeURIComponent(bad) + bad);
      const v = await vis();
      await mark(); await tick(65000);
      ok(`21 ${w} 直接開 ${bad}：顯示總覽、片段已拿掉、計時器有註冊（65 秒後重載）`,
        await sel() === 'overview' && v.length > 0 && new URL(page.url()).hash === '' && await reloaded(), v);
    }
    await page.goto(U + '?shot=' + w + '#sec=%'); await page.waitForTimeout(300); await page.screenshot({ path: `${SHOT}b_badhash_${w}.png` });   // 重新開一次再截（自動更新重載中途截圖會是空白）
    await page.goto(U + '?r=' + w + '#tab=overview');
    await page.evaluate(() => sessionStorage.setItem('ops-state', JSON.stringify({ mode: 'refresh', path: location.pathname, search: location.search.replace(/^\?r/, '?q'), hash: '#sec=%', t: Date.now(), y: 0 })));
    await page.goto(U + '?q=' + w);
    await mark(); await tick(65000);
    ok(`22 ${w} 自動更新回來帶損壞片段：總覽、不中止、計時器有註冊`, await sel() === 'overview' && await reloaded());
    await page.goto(U + '?s=' + w + '#tab=apply');
    await page.evaluate(() => sessionStorage.setItem('ops-state', JSON.stringify({ mode: 'refresh', path: location.pathname, search: location.search.replace(/^\?s/, '?p'), hash: '#tab=apply', t: Date.now(), y: 0, closed: { a: 1 }, opened: 'svc-who' })));
    await page.goto(U + '?p=' + w);
    ok(`23 ${w} closed／opened 不是陣列：照常還原分頁、不還原開合`, await sel() === 'apply' && !(await page.evaluate(() => document.getElementById('svc-who').open)), await vis());
    await page.evaluate(() => sessionStorage.setItem('ops-state', JSON.stringify({ mode: 'refresh', path: location.pathname, search: '?o=' + innerWidth, hash: '#tab=apply', t: Date.now(), y: 0, closed: [], opened: ['svc-who', 7, null] })));
    await page.goto(U + '?o=' + w);
    ok(`24 ${w} opened 混了非字串：只還原字串那幾個`, await sel() === 'apply' && await page.evaluate(() => document.getElementById('svc-who').open));
    ok(`25 ${w} 21～24 沒有 JS 錯誤`, errs.length === n0, errs.slice(n0).join(';'));
  }
  // ── 項目 C：收合與「顯示全部」（PLAN C 驗收）──
  const nC = errs.length;
  await page.goto(U + '?c=1#tab=apply');
  const mism = await page.evaluate(() => [...document.querySelectorAll('details.secbox')].filter(d => d.open !== d.dataset.tabs.split(' ').includes('overview')).map(d => d.id));
  ok('26 有待處理的區塊展開、沒有的收合', mism.length === 0, mism.join(','));
  const nh = await page.evaluate(() => [...document.querySelectorAll('details.secbox')].filter(d => !d.open).every(d => d.querySelector('summary .nohot')) && [...document.querySelectorAll('details.secbox[open] summary .nohot')].length === 0);
  ok('27 收合的區塊標題有「無待處理」，展開的沒有', nh);
  const visRows = id => page.evaluate(id => [...document.querySelectorAll('#' + id + ' > .item')].filter(r => getComputedStyle(r).display !== 'none').length, id);
  await page.evaluate(() => { document.getElementById('repair').open = true; document.getElementById('ai').open = true; document.getElementById('shortlink').open = true; });
  const btn = await page.evaluate(() => { const b = document.querySelector('#repair > button.showall'); return b && b.textContent; });
  ok('28 報修 12 筆：只顯示 5 筆＋「顯示全部（共 12 筆）」', await visRows('repair') === 5 && btn === '顯示全部（共 12 筆）', `vis=${await visRows('repair')} btn=${btn}`);
  ok('29 AI 3 筆、縮址 0 筆：全部顯示、沒有按鈕', await visRows('ai') === 3 && await visRows('shortlink') === 0 && await page.evaluate(() => !document.querySelector('#ai > button.showall, #shortlink > button.showall')));
  await page.click('#repair > button.showall');
  ok('30 按「顯示全部」→ 12 筆都顯示、按鈕消失', await visRows('repair') === 12 && await page.evaluate(() => !document.querySelector('#repair > button.showall')));
  await page.goto(U + '?c=2#tab=apply'); await page.evaluate(() => { document.getElementById('repair').open = true; });
  ok('31 重新開頁（navigate）不沿用「顯示全部」', await visRows('repair') === 5);
  await page.evaluate(() => { const d = document.getElementById('repair'); d.open = false; }); await mark();
  await tick(66000);
  ok('32 手動收合有待處理的區塊 → 仍自動更新、更新後保持收合', await reloaded() && await page.evaluate(() => !document.getElementById('repair').open));
  await page.goto(BASE + 'tabs_zero.html?c=3');
  const z = await page.evaluate(() => ({ open: [...document.querySelectorAll('details.secbox')].filter(d => d.open).map(d => d.id), ov: !document.getElementById('ov-empty').hidden }));
  ok('33 全零組：所有區塊收合、總覽顯示「目前沒有待處理」', z.open.length === 0 && z.ov, JSON.stringify(z));
  await page.screenshot({ path: `${SHOT}c_zero_1280.png` });
  ok('34 26～33 沒有 JS 錯誤', errs.length === nC, errs.slice(nC).join(';'));
  const nj = await page.context().browser().newContext({ javaScriptEnabled: false, viewport: { width: 1280, height: 800 } });
  const q = await nj.newPage(); await q.goto(U + '?c=4');
  const j = await q.evaluate(() => ({ rows: [...document.querySelectorAll('#repair > .item')].filter(r => getComputedStyle(r).display !== 'none').length,
    bar: getComputedStyle(document.getElementById('tabbar')).display, secs: [...document.querySelectorAll('[data-tabs]')].filter(e => getComputedStyle(e).display === 'none' && e.id !== 'ov-empty').length,
    btn6: !!document.querySelector('#repair form[data-row-id="repair-6"] button'), btn12: !!document.querySelector('#repair form[data-row-id="repair-12"] button') }));
  const wasOpen = await q.evaluate(() => document.getElementById('shortlink').open);
  await q.click('#shortlink > summary'); const nowOpen = await q.evaluate(() => document.getElementById('shortlink').open);
  await q.click('#repair > summary'); await q.click('#repair > summary');
  const r6 = await q.locator('#repair form[data-row-id="repair-6"] button').isVisible(), r12 = await q.locator('#repair form[data-row-id="repair-12"] button').isVisible();
  ok('35 關掉 JS：報修 12 筆全部顯示、沒有分頁列、沒有區塊被藏、第 6／12 筆按鈕看得到', j.rows === 12 && j.bar === 'none' && j.secs === 0 && r6 && r12, JSON.stringify(j) + ` r6=${r6} r12=${r12}`);
  ok('36 關掉 JS：details 原生開合可用', wasOpen !== nowOpen, `${wasOpen}->${nowOpen}`);
  await q.screenshot({ path: `${SHOT}c_nojs_1280.png`, fullPage: true }); await nj.close();
  await page.goto(U + '?c=5#tab=apply&sec=repair'); await page.screenshot({ path: `${SHOT}c_apply_1280.png` });

  await page.setViewportSize({ width: 390, height: 844 });
  let over = 0;
  for (const t of ['overview', 'infra', 'apply', 'tasks']) {
    await page.goto(U + '?m=' + t + '#tab=' + t); await page.screenshot({ path: `${SHOT}b_tab_${t}_390.png` });
    over = Math.max(over, await page.evaluate(() => document.documentElement.scrollWidth - innerWidth));
  }
  ok('20 手機 390 四個分頁皆無水平溢出', over <= 0, 'overflow=' + over);
  await page.setViewportSize({ width: 1280, height: 800 });
  ok('00 全程沒有 JS 錯誤', errs.length === 0, errs.join(';'));
  return R.join('\n');
}
