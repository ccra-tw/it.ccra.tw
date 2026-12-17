<?php
// 戰情室次頁：個人電腦（Planner f2iGUOFf；熊哥 12-02：GLPI 為主，Entra 只補近 30 天有登入但未裝 GLPI 的電腦）。唯讀。
require '/var/www/it-lib/access.php';
require '/var/www/it-lib/itstaff.php';
require '/var/www/it-lib/pcinv.php';
$email = strtolower(access_identity()['email']);
if (!is_it_staff($email)) { http_response_code(403); exit('戰情室只開放給資訊部帳號。'); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
[$pcData, $pcWarn] = pcinv_data();
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>個人電腦｜戰情室</title>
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
h3{font-size:16px;margin:18px 0 6px}
.meta{color:var(--muted);font-size:13px;margin:3px 0 8px}
.pc-warn{color:var(--red);font-weight:700}
.pc-scroll{overflow-x:auto}
.pc-table{border-collapse:collapse;width:100%;font-size:14px}
.pc-table th,.pc-table td{text-align:left;padding:6px 8px;border-top:1px solid var(--edge);vertical-align:top;overflow-wrap:anywhere}
.pc-table th{white-space:nowrap;font-weight:800}
.pc-late td{color:var(--muted)}
/* 使用者欄：依內容寬度不換行，最多 5 個中文字寬，超過才換行（孟昕 12/17） */
.pc-table td.pc-user{white-space:nowrap}
.pc-table td.pc-user span{display:inline-block;width:max-content;max-width:5em;white-space:normal;overflow-wrap:anywhere}
.tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:12px;font-weight:800}
.pc-late-tag{background:color-mix(in srgb,var(--yellow) 22%,var(--panel))}
</style>
</head>
<body>
<main class="wrap">
  <p><a href="./">← 回戰情室</a></p>
  <div class="box" id="pcinv">
    <div class="sec"><h2>💻 個人電腦</h2><small><?= $pcData ? '更新於 ' . h(str_replace('T', ' ', substr((string)($pcData['generated_at'] ?? ''), 0, 16))) . '・每天更新' : '' ?></small></div>
    <?= pcinv_render($pcData, $pcWarn) ?>
  </div>
</main>
</body>
</html>
