<?php
// 戰情室：網站盤點圖（動線／ER／泳道）閘門。圖放主機 /var/lib/it-ccra/siteaudit/，不進公開 repo（細節見 Planner 票 phFeHPjZ）。
// 只給資訊部帳號；網站與檔名都必須列在 site_services.json 裡、檔名只收 [A-Za-z0-9_.-]+.png、實際路徑不可跑出該網站資料夾、內容必須是 PNG。
require '/var/www/it-lib/access.php';
require '/var/www/it-lib/itstaff.php';
require '/var/www/it-lib/siteservices.php';
$email = strtolower(access_identity()['email']);
if (!is_it_staff($email)) { http_response_code(403); exit('戰情室只開放給資訊部帳號。'); }
[$svc] = sitesvc_data();
$p = sitesvc_image_path($svc, $_GET['site'] ?? null, $_GET['f'] ?? null);
if ($p === null) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('找不到這張圖。'); }
header('Content-Type: image/png');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
header('Content-Disposition: inline');
header('Content-Length: ' . filesize($p));
readfile($p);
