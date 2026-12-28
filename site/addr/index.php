<?php
// 捐款名單地址整理（網頁版）。繁英姊的 Python 工具原樣執行，網頁只負責上傳、呼叫、打包下載。
// 熊哥 10/19 同意做成網頁（Planner SDCCCf4C、GitHub #17）。
// 🔴 檔案含捐款人個資：每次上傳一個獨立暫存資料夾（不在網站根目錄），處理完不論成敗立刻刪除；
//    紀錄只寫誰、幾個檔、成功與否，不寫檔名以外的內容。
// 開放對象：資訊部名單＋捐款服務中心（依 dept_map.json，由 it_dept_map.py 每小時更新）。
require '/var/www/it-lib/access.php';
require '/var/www/it-lib/itstaff.php';
require '/var/www/it-lib/addr.php';
$email = strtolower(access_identity()['email']);
$who = (json_decode((string)@file_get_contents(STATE_DIR . '/dept_map.json'), true) ?: [])[$email] ?? ['name' => '', 'dept' => ''];
if (!is_it_staff($email) && ($who['dept'] ?? '') !== '捐款服務中心') {
    http_response_code(403);
    exit('這個工具只開放給捐款服務中心與資訊部。');
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$secret = trim((string)@file_get_contents(STATE_DIR . '/form_secret'));
if (strlen($secret) < 16) {             // 金鑰讀不到或太短：CSRF 會變成可預測，寧可停用（小鹿互審）
    error_log('it.ccra.tw addr: form_secret missing or too short, refusing');
    http_response_code(503);
    exit('系統設定異常，暫時無法使用，請通知資訊部（分機 181）。');
}
$csrf = hash_hmac('sha256', 'addr' . $email . date('Y-m-d'), $secret);
function addr_log($email, $n, $ok, $msg = '', $nsda = false) {
    error_log(sprintf('it.ccra.tw addr: %s files=%d ok=%s nsda=%s %s', $email, $n, $ok ? 'yes' : 'no', $nsda ? 'yes' : 'no', $msg));
}
// 測試單勾選只給資訊部、而且主機開關有開時才出現（送出時伺服器端再用 addr_nsda_on() 重查一次）
$showTest = is_it_staff($email) && getenv('ADDR_NSDA') === '1';
$nsda = false;

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) $err = '頁面已過期，請重新整理後再上傳。';
    $nsda = !$err && addr_nsda_on($email, $_POST);
    $f = $_FILES['files'] ?? null;
    $names = $f ? (array)$f['name'] : [];
    if (!$err && (!$names || $names[0] === '')) $err = '請選擇要整理的 Excel 檔。';
    if (!$err && count($names) > ADDR_MAX_FILES) $err = '一次最多 ' . ADDR_MAX_FILES . ' 個檔案。';
    if (!$err) foreach ($names as $i => $n) {
        if ((int)$f['error'][$i] !== UPLOAD_ERR_OK) { $err = '上傳失敗（檔案可能太大，單檔上限 20MB）。'; break; }
        if (!preg_match('/\.xlsx?$/i', $n)) { $err = '只接受 Excel 檔（.xlsx／.xls）：' . $n; break; }
    }
    if (!$err) {
        $job = addr_new_job();
        if (!$job) { addr_log($email, count($names), false, 'job'); $err = '系統暫時無法處理，請稍後再試；仍不行請找資訊部（分機 181）。'; }
    }
    if (!$err) {
        register_shutdown_function('addr_finish', $job);   // 正常結束、exit、逾時都會跑；被殺時由 addr-sweep 補清
        if (!addr_stage($job['dir'], (array)$f['tmp_name'], $names)) {
            addr_log($email, count($names), false, 'stage');
            $err = '有檔案上傳不完整，這一批沒有處理，請重新上傳。';
        } else {
            $r = addr_run($job['dir'], ADDR_TOOL, ADDR_DEADLINE, null, $nsda);
            addr_log($email, count($names), $r['ok'], $r['ok'] ? '' : 'rc=' . $r['rc'], $nsda);
            if (!$r['ok']) $err = $r['err'];
        }
        if (!$err) {
            header('Content-Type: application/zip');
            header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('地址整理結果_' . date('Ymd_Hi') . '.zip'));
            header('Content-Length: ' . filesize($r['zip']));
            header('Cache-Control: no-store');
            // 下載不會換頁，按鈕會一直停在「整理中」：回一個以本次代號命名的短效 cookie，頁面看到就把按鈕恢復（2026-12-28 繁英姊回報）。
            // 每次一個名字，兩個分頁同時下載不會互相蓋掉（大沈 12/28 審查）。只當畫面提示用，不代表授權，也不代表檔案已存好。
            $dl = (string)($_POST['dl'] ?? '');
            if (preg_match('/^[a-f0-9]{16}$/', $dl)) setcookie('addr_dl_' . $dl, '1', ['expires' => time() + 120, 'path' => '/addr/', 'secure' => true, 'httponly' => false, 'samesite' => 'Strict']);
            readfile($r['zip']);
            exit;
        }
    }
}
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>捐款名單地址整理｜資訊服務</title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+TC:wght@400;700;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/site.css?v=dev">
<style>
.box{max-width:720px;margin:0 auto;padding:16px}
.note{font-size:.95em;line-height:1.7}
.err{background:#fde8e8;color:#9b1c1c;padding:10px 12px;border-radius:8px;margin:12px 0}
input[type=file]{display:block;margin:12px 0}
button{padding:10px 20px;font-size:1em}
</style>
</head>
<body>
<div class="box">
<h1>捐款名單地址整理</h1>
<p class="note">上傳含「收據號碼」或「收據編號」欄的 Excel（一次最多 <?= ADDR_MAX_FILES ?> 個、單檔 20MB、整批合計 60MB），系統會補上郵遞區號、縣市區、整理後地址與收據判斷，下載回來是一個壓縮檔：每個檔一份「_地址整理.xlsx」，外加「00_處理摘要與待確認清單.xlsx」。</p>
<?php if ($showTest): ?><p class="note">需郵局補判的地址每筆約 1 秒，單次最多約 <?= h(addr_nsda_budget_label()) ?>，其餘列待確認（只有勾「測試單」的會送郵局查詢）。</p><?php endif; ?>
<p class="note">🔒 上傳的檔案只在整理當下暫存，下載完成即刪除；萬一處理中斷，暫存滿 30 分鐘後會由每 10 分鐘一次的排程補清；清除失敗會通知資訊部。</p>
<?php if ($err): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
<form id="addrform" method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="dl" value="">
    <input type="file" name="files[]" accept=".xlsx,.xls" multiple required>
<?php if ($showTest): ?>    <label class="note"><input type="checkbox" name="test" value="1"> 測試單：本批需補判的地址送郵局查詢（資訊部測試用，請只放假資料）</label>
<?php endif; ?>    <button type="submit">整理並下載</button>
</form>
<p class="note" id="dlok" hidden>已開始下載，請到瀏覽器的下載清單確認檔案；可以直接再選下一個檔案上傳。</p>
<p class="note" id="dlslow" hidden>等了 7 分鐘還沒收到結果。如果瀏覽器沒有出現下載的檔案，請重新整理頁面（F5）後再上傳一次；檔案很多時請分批上傳。</p>
<script>
(function () {
  var f = document.getElementById('addrform'), b = f.querySelector('button'), ok = document.getElementById('dlok'),
      slow = document.getElementById('dlslow'), label = b.textContent, t = null, LIMIT = 420; // 伺服器最多 300 秒，多留打包與傳輸時間
  function reset() { if (t) clearInterval(t); t = null; b.disabled = false; b.textContent = label; }
  f.addEventListener('submit', function () {
    var a = new Uint8Array(8); crypto.getRandomValues(a);
    var tok = Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    var name = 'addr_dl_' + tok, n = 0;
    f.elements.dl.value = tok; ok.hidden = true; slow.hidden = true;
    if (t) clearInterval(t);
    b.disabled = true; b.textContent = '整理中，請稍候…';
    t = setInterval(function () {
      n++;
      if (document.cookie.split('; ').indexOf(name + '=1') >= 0) {
        document.cookie = name + '=; path=/addr/; max-age=0; secure; samesite=strict';
        reset(); f.querySelector('input[type=file]').value = ''; ok.hidden = false;
      } else if (n >= LIMIT) {
        reset(); slow.hidden = false;
      }
    }, 1000);
  });
  window.addEventListener('pageshow', function (e) { if (e.persisted) reset(); });
})();
</script>
<p class="note">整理規則沿用捐款服務組現行的工具（行政區補判、門牌中文數字、不需收據關鍵字等）；發現判錯請告訴資訊部。</p>
</div>
</body>
</html>
