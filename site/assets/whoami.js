// 頁首右上角顯示登入身分，點了到 M365「我的帳戶」（熊哥 2026-10-04）。
// 身分來自 Cloudflare Access 的 get-identity（已登入才進得來這個站，所以一定拿得到）。
// 資訊部帳號另外多一顆「戰情室」（名單與 lib/itstaff.php 一致；頁面本身另有伺服器端檢查，這裡只是顯示捷徑）
var IT_STAFF = ['black@ccra.org.tw', 'orionlin@cceaccra.onmicrosoft.com', 'irenek@ccra.org.tw', 'sarahshih@ccra.org.tw', 'jack@ccra.org.tw', 'ituncle@ccra.org.tw', 'marcus.yu@ccra.org.tw'];
(function () {
  var wrap = document.querySelector('.bar .wrap');
  if (!wrap) return;
  // 熊哥 12/16：Cloudflare 登入過期時頁面由瀏覽器快取顯示，頁首什麼都沒有，像「沒有戰情室按鈕、沒有登入狀態」。
  // 兩種失敗分開處理（大沈 12/16 複審）：
  //  ・確定過期：get-identity 回 400／401 且 JSON 的 err 提到 token
  //    （12/16 實測：沒有 cookie 回 400 {"err":"no app token set"}、壞 cookie 回 400 {"err":"app token is invalid"}）
  //    → 「登入已過期，點此重新登入」
  //  ・其他（網路錯誤、5xx、404、HTML、缺 email）→ 「暫時無法確認登入狀態，點此重試」，點了重查身分，不叫人重新登入
  // 按重試時焦點在重試鍵上（鍵盤或滑鼠），按鈕會被重建；結果出來後把焦點交給新的重試鍵或身分連結（大沈 12/17 建議）
  var refocus = false;
  // 回應到的時候，使用者若已用 Tab 移到別處就不搶焦點（大沈 12/17 二審）；
  // 焦點仍在重試鍵上，或因按鈕 disabled 掉回 BODY，才交給新的控制項
  function takeFocus() {
    if (!refocus) return false;
    refocus = false;
    var ae = document.activeElement;
    return !ae || ae === document.body || (ae.classList && ae.classList.contains('me-unknown'));
  }
  function clearNotice() {
    var n = wrap.querySelectorAll('.me-expired, .me-unknown');
    for (var i = 0; i < n.length; i++) n[i].remove();
  }
  function notice(kind) {
    if (wrap.querySelector('a.me:not(.me-expired)')) return;   // 已顯示身分就不動
    var focusIt = takeFocus();
    clearNotice();
    var ph = wrap.querySelector('.me'); if (ph) ph.remove();   // 頁面預設的占位文字（如「僅限協會 M365 帳號」）換成提示
    var el;
    if (kind === 'expired') {
      el = document.createElement('a');
      el.className = 'me me-expired';
      var u = new URL(location.href); u.searchParams.set('relogin', Date.now());   // 帶參數避開快取，Cloudflare 才會要求重新登入
      el.href = u.pathname + u.search + u.hash;
      el.textContent = '⚠ 登入已過期，點此重新登入';
    } else {
      el = document.createElement('button');
      el.type = 'button';
      el.className = 'me me-unknown';
      el.textContent = '⚠ 暫時無法確認登入狀態，點此重試';
      el.addEventListener('click', function () { refocus = document.activeElement === el; el.disabled = true; el.textContent = '確認中…'; check(); });
    }
    el.setAttribute('aria-label', el.textContent);
    wrap.appendChild(el);
    if (focusIt) el.focus();
  }
  function show(j) {
    var email = (j && j.email) || '', name = ((j && j.name) || email.split('@')[0] || '').replace(/^\d{3}-/, '');
    if (!email) { notice('unknown'); return; }
    var focusIt = takeFocus();
    clearNotice();
    var old = wrap.querySelector('.me'); if (old) old.remove();
    var a = document.createElement('a');
    a.className = 'me'; a.href = 'https://myaccount.microsoft.com/'; a.target = '_blank'; a.rel = 'noopener';
    a.title = email + '\n點一下開啟 M365 帳戶設定';
    a.setAttribute('aria-label', '登入身分：' + name + '（' + email + '），開啟 M365 帳戶設定');
    var av = document.createElement('span'); av.className = 'who-av'; av.textContent = name.charAt(0) || '?';
    // M365 大頭貼（熊哥 10-05）；沒設照片的人 avatar.php 回 404，就維持姓名第一個字
    var img = new Image(); img.alt = '';
    img.onload = function () { av.textContent = ''; av.appendChild(img); };
    img.src = '/live/avatar.php?e=' + encodeURIComponent(email);
    var tx = document.createElement('span'); tx.className = 'who-tx';
    var b = document.createElement('b'); b.textContent = name;
    var s = document.createElement('small'); s.textContent = email;
    tx.appendChild(b); tx.appendChild(s); a.appendChild(av); a.appendChild(tx);
    if (IT_STAFF.indexOf(email.toLowerCase()) >= 0 && location.pathname.indexOf('/ops/') !== 0 && !wrap.querySelector('.ops-link')) {
      var o = document.createElement('a'); o.className = 'ops-link'; o.href = '/ops/'; o.textContent = '🛰️ 戰情室';
      wrap.appendChild(o); a.style.marginLeft = '8px';
    }
    wrap.appendChild(a);
    if (focusIt) a.focus();
  }
  function check() {
    fetch('/cdn-cgi/access/get-identity', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
      if (r.ok) return r.json().then(show, function () { notice('unknown'); });
      if (r.status === 400 || r.status === 401) {
        return r.json().then(function (j) {
          notice(j && typeof j.err === 'string' && /token/i.test(j.err) ? 'expired' : 'unknown');
        }, function () { notice('unknown'); });
      }
      notice('unknown');
    }).catch(function () { notice('unknown'); });
  }
  check();
})();
