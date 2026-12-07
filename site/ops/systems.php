<?php
// 戰情室次頁：已上線系統（資訊主任 2026-12-07 同意）。只給資訊部看。
// 資料在主機 /var/lib/it-ccra/systems.json（含同工姓名，不進公開 repo），讀檔與驗證見 lib/systems.php。
require '/var/www/it-lib/access.php';
require '/var/www/it-lib/itstaff.php';
require '/var/www/it-lib/systems.php';
$email = strtolower(access_identity()['email']);
if (!is_it_staff($email)) { http_response_code(403); exit('戰情室只開放給資訊部帳號。'); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
[$sysList, $sysWarn] = systems_data();
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>已上線系統｜戰情室</title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@500&family=Noto+Sans+TC:wght@400;700;800;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/site.css?v=dev">
<link rel="stylesheet" href="/assets/form.css?v=dev">
<script src="/assets/whoami.js?v=dev" defer></script>
<script src="/assets/footer.js?v=dev" defer></script>
<style>
.sec{display:flex;align-items:baseline;gap:10px;margin:0 0 10px}
.sec h2{margin:0;font-size:18px;white-space:nowrap}
.sec small{color:var(--muted)}
@media (max-width:600px){.sec{flex-direction:column;align-items:flex-start;gap:2px}}
.meta{color:var(--muted);font-size:13px;margin-top:3px}
.sys-warn{color:var(--red);font-weight:700}
.sys-item{padding:10px 0;border-top:1px solid var(--edge)}.sys-item:first-of-type{border-top:0}
.sys-name{overflow-wrap:anywhere}
.sys-row{display:grid;grid-template-columns:4.5em minmax(0,1fr);gap:8px;padding:2px 0;font-size:14px}
.sys-k{color:var(--muted)}
.sys-v{min-width:0;overflow-wrap:anywhere}   /* 長網址在 390px 寬也要能斷行，不撐破版面 */
</style>
</head>
<body>
<main class="wrap">
  <p><a href="./">← 回戰情室</a></p>
  <div class="box" id="systems">
    <div class="sec"><h2>🚀 已上線系統</h2><small>系統、網址與使用者</small></div>
    <?= systems_render($sysList, $sysWarn) ?>
  </div>
</main>
</body>
</html>
