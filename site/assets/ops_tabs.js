// 分頁與 hash（zC7F3Dr- 項目 B，PLAN v0.3.2 規則一）＋每 60 秒自動更新（熊哥 2026-10-04）。
// hash 只有一種格式 #tab=<分頁>&sec=<區塊 id>；舊式 #repair（伺服器處理完表單的轉址、外部連結）當成只有 sec。
// applyHash('navigate')：顯示分頁、展開並捲到 sec、標題閃一下；applyHash('refresh')：自動更新後只還原原本的分頁、開合、捲動與焦點。
(function () {
  var TABS = ['overview', 'infra', 'apply', 'tasks'], EVERY = 60000, last = Date.now(), SKEY = 'ops-state';
  var bar = document.getElementById('tabbar');
  document.body.classList.add('tabbed'); bar.hidden = false;
  [].forEach.call(document.querySelectorAll('details'), function (d) { d.dataset.init = d.open ? '1' : '0'; });
  // 項目 C：區塊超過 5 筆時，第 6 筆起先藏起來、加「顯示全部（共 N 筆）」。伺服器一律輸出全部列，所以沒有 JS 時全看得到
  var MAX = 5;
  function rowsOf(box) { return [].slice.call(box.querySelectorAll(':scope > .item')); }
  function showAll(box) {
    rowsOf(box).forEach(function (r) { r.classList.remove('morerow'); });
    var b = box.querySelector(':scope > button.showall'); if (b) b.remove();
    box.dataset.showall = '1';
  }
  [].forEach.call(document.querySelectorAll('details.secbox[id]'), function (box) {
    var rows = rowsOf(box); if (rows.length <= MAX) return;
    rows.slice(MAX).forEach(function (r) { r.classList.add('morerow'); });
    var b = document.createElement('button'); b.type = 'button'; b.className = 'showall';
    b.textContent = '顯示全部（共 ' + rows.length + ' 筆）';
    b.addEventListener('click', function () { showAll(box); });
    rows[MAX - 1].after(b);
  });
  function secs() { return [].slice.call(document.querySelectorAll('[data-tabs]')); }
  function tabsOf(el) { return (el.getAttribute('data-tabs') || '').split(/\s+/); }
  // 片段編碼損壞（例如只剩半截的 %）時 decodeURIComponent 會丟例外：整段丟棄、回總覽，不能讓初始化中止（大沈 12/31 審查）
  function parse(h) {
    h = (h || '').replace(/^#/, ''); var o = { tab: '', sec: '', bad: false };
    try {
      if (h.indexOf('=') < 0) { o.sec = decodeURIComponent(h); return o; }
      h.split('&').forEach(function (kv) { var p = kv.split('='); if (p[0] === 'tab' || p[0] === 'sec') o[p[0]] = decodeURIComponent(p[1] || ''); });
    } catch (e) { return { tab: '', sec: '', bad: true }; }
    return o;
  }
  function fmt(tab, sec) { return '#tab=' + tab + (sec ? '&sec=' + encodeURIComponent(sec) : ''); }
  function show(tab) {
    secs().forEach(function (el) { el.classList.toggle('tab-on', tabsOf(el).indexOf(tab) >= 0); });
    var ov = document.getElementById('ov-empty');
    if (ov) ov.hidden = tab !== 'overview' || secs().some(function (el) { return el !== ov && tabsOf(el).indexOf('overview') >= 0; });
    [].forEach.call(bar.querySelectorAll('a'), function (a) {
      var on = a.dataset.tab === tab; a.setAttribute('aria-selected', on ? 'true' : 'false');
      if (on && (a.offsetLeft < bar.scrollLeft || a.offsetLeft + a.offsetWidth > bar.scrollLeft + bar.clientWidth)) bar.scrollLeft = a.offsetLeft - 8;   // 手機分頁列可滑：選中的那顆要看得到（只動分頁列，不捲整頁）
    });
  }
  function applyHash(mode) {
    var o = parse(location.hash), tab = TABS.indexOf(o.tab) >= 0 ? o.tab : 'overview';
    if (o.bad) history.replaceState(null, '', location.pathname + location.search);   // 損壞的片段從網址拿掉，之後的自動更新也不會帶回來
    var el = o.sec ? document.getElementById(o.sec) : null;
    if (mode === 'navigate' && el && el.hasAttribute('data-tabs') && tabsOf(el).indexOf(tab) < 0) {
      tab = tabsOf(el).filter(function (t) { return t !== 'overview'; })[0] || 'overview';   // 第 4 步：sec 不屬於該分頁，改到它所屬的分頁
      history.replaceState(null, '', location.pathname + location.search + fmt(tab, o.sec));
    }
    show(tab);
    if (mode !== 'navigate' || !el) return;
    var box = el.matches('details') ? el : el.querySelector('details.secbox');
    if (box) box.open = true;
    el.scrollIntoView({ block: 'start' });
    el.classList.remove('secflash'); void el.offsetWidth; el.classList.add('secflash');
  }
  // 點分頁或摘要格：寫入 hash（產生一筆瀏覽紀錄）；hash 與現在相同時 hashchange 不會觸發，直接重新定位
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-tab]');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button) return;
    e.preventDefault();
    var h = fmt(a.dataset.tab, a.dataset.sec || '');
    if (location.hash === h) applyHash('navigate'); else location.hash = h;
  });
  window.addEventListener('hashchange', function () { applyHash('navigate'); });

  // 焦點位置：所在區塊 id＋表單的隱藏欄位（不含 csrf）＋按鈕文字；有 id 的元素直接用 id
  function focusKey(a) {
    if (!a || a === document.body) return null;
    if (a.id) return { id: a.id };
    var f = a.closest('form'), s = a.closest('[data-tabs]');
    if (!f || !s) return null;
    return { sec: s.id, row: rowKey(f), name: (a.textContent || a.value || '').trim() };
  }
  function rowKey(f) {
    return [].map.call(f.querySelectorAll('input[type=hidden]'), function (i) { return i.name === 'csrf' ? '' : i.name + '=' + i.value; }).join('&');
  }
  function restoreFocus(k) {
    if (!k) return;
    var t = null;
    if (k.id) t = document.getElementById(k.id);
    else {
      var s = document.getElementById(k.sec);
      if (s) [].some.call(s.querySelectorAll('form'), function (f) {
        if (rowKey(f) !== k.row) return false;
        t = [].filter.call(f.querySelectorAll('button,a,input:not([type=hidden]),select'), function (b) { return (b.textContent || b.value || '').trim() === k.name; })[0] || null;
        return true;
      });
    }
    if (t) t.focus({ preventScroll: true });   // 那一列已不在（例如已處理）就不移焦點，不跳到別列
  }
  // 忙碌：表單填到一半、焦點在輸入框、彈幕打到一半，或區塊內的小 details「目前開啟且初始關閉」（伺服器預設展開的異常主機不算）
  function busy() {
    var a = document.activeElement;
    var dirty = [].some.call(document.querySelectorAll('form.act input[type=text], form.act select'), function (f) {
      return f.tagName === 'SELECT' ? !f.options[f.selectedIndex].defaultSelected && f.selectedIndex !== 0 : f.value !== f.defaultValue;
    });
    var dm = document.querySelector('#live input');
    var opened = [].some.call(document.querySelectorAll('details:not(.secbox)'), function (d) { return d.open && d.dataset.init === '0'; });
    return dirty || (dm && dm.value) || (a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName)) || opened;
  }
  function go() {
    if (document.hidden || busy()) return;
    var st = { mode: 'refresh', path: location.pathname, search: location.search, hash: location.hash, t: Date.now(), y: window.scrollY,
      closed: [], opened: [], showAll: [], focus: focusKey(document.activeElement) };
    [].forEach.call(document.querySelectorAll('details.secbox[id]'), function (d) {
      if (d.open !== (d.dataset.init === '1')) st[d.open ? 'opened' : 'closed'].push(d.id);
      if (d.dataset.showall === '1') st.showAll.push(d.id);
    });
    try { sessionStorage.setItem(SKEY, JSON.stringify(st)); } catch (e) {}
    // 用 GET 重載、不新增瀏覽紀錄、不重送表單。網址不帶 hash：只差 hash 的 replace 是頁內跳轉、不會重載，hash 由 ops-state 帶回
    location.replace(location.pathname + location.search);
  }

  // 載入：有 ops-state、路徑與查詢相符、網址沒帶 hash（自動更新的重載不帶）、hash 是合法格式、2 分鐘內＝自動更新回來，
  // 先把 hash 用 replaceState 放回網址再還原；過期、損壞或不符就丟棄，照 navigate（F5、上一頁、自己開都是 navigate）
  var st = null;
  try { var raw = sessionStorage.getItem(SKEY); sessionStorage.removeItem(SKEY); st = JSON.parse(raw || 'null'); } catch (e) { st = null; }   // 先刪再解析：損壞的也要清掉
  if (st && st.mode === 'refresh' && st.path === location.pathname && st.search === location.search && !location.hash
      && typeof st.hash === 'string' && /^(#[\w=&%.-]*)?$/.test(st.hash) && Date.now() - st.t < 120000 && Date.now() >= st.t) {
    if (st.hash) history.replaceState(null, '', location.pathname + location.search + st.hash);
    applyHash('refresh');
    function ids(a) { return Array.isArray(a) ? a.filter(function (x) { return typeof x === 'string'; }) : []; }   // 不是陣列或混了非字串就不還原那部分
    ids(st.closed).forEach(function (id) { var d = document.getElementById(id); if (d) d.open = false; });
    ids(st.opened).forEach(function (id) { var d = document.getElementById(id); if (d) d.open = true; });
    ids(st.showAll).forEach(function (id) { var d = document.getElementById(id); if (d && d.matches('details.secbox')) showAll(d); });
    window.scrollTo(0, +st.y || 0);
    restoreFocus(st.focus);
  } else {
    applyHash('navigate');
  }

  setInterval(function () { if (Date.now() - last >= EVERY) go(); }, 5000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden && Date.now() - last >= EVERY) go(); });
  var el = document.getElementById('autoref');
  var txt = el && el.textContent;
  setInterval(function () { if (el) el.textContent = busy() ? '編輯中，暫停自動更新' : txt; }, 2000);
})();
