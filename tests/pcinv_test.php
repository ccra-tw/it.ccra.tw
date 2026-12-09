<?php
// 戰情室次頁「個人電腦」（lib/pcinv.php，Planner f2iGUOFf）的讀檔與呈現測試。
// 用法：php tests/pcinv_test.php <site 目錄> <lib 目錄>（由 tests/run_svc_test.py 準備好暫存副本後呼叫）
$SITE = $argv[1]; $LIB = $argv[2];
require $LIB . '/pcinv.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
$dir = sys_get_temp_dir() . '/pcinv-test-' . getmypid(); @mkdir($dir, 0700, true);
$f = "$dir/pc_inventory.json";

echo "讀檔：缺檔、壞檔、過期都要講出來\n";
@unlink($f);
[$d, $w] = pcinv_data($f);
ok($d === null && strpos($w, '還沒有') !== false, '缺檔：回 null 並說明尚未推送');
file_put_contents($f, '{壞掉');
[$d, $w] = pcinv_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '壞檔：回 null 並說格式不對');
file_put_contents($f, json_encode(['entra_total' => 3]));
[$d, $w] = pcinv_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '少了 glpi 欄位：當成格式不對');

$now = strtotime('2026-12-09 12:00');
$data = [
  'generated_at' => '2026-12-09T03:00:00+08:00',
  'glpi' => [
    ['name' => 'PC<b>甲</b>', 'os' => 'Windows 11 Pro', 'os_ver' => '24H2', 'last_report' => '2026-12-08 09:00', 'cpu' => 'i5', 'ram_mb' => 16384, 'disk_mb' => 512000, 'software' => 88],
    ['name' => 'Mac乙', 'os' => 'macOS', 'os_ver' => '15', 'last_report' => '2026-11-20 09:00', 'cpu' => '', 'ram_mb' => 0, 'disk_mb' => 2097152, 'software' => 5],
    'not-an-array',
  ],
  'entra_total' => 239, 'entra_recent30' => 136,
  'not_in_glpi_recent30' => ['110-107', ['name' => 'NB<script>', 'os' => 'Windows', 'last_signin' => '2026-12-07'], ['no-name' => 1]],
];
file_put_contents($f, json_encode($data, JSON_UNESCAPED_UNICODE));
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
ok(is_array($d) && $w === '', '新鮮資料：沒有警示');
[$d2, $w2] = pcinv_data($f, filemtime($f) + PCINV_STALE + 1);
ok(is_array($d2) && strpos($w2, '兩天') !== false, '超過兩天：資料照給、加警示');

echo "呈現\n";
$h = pcinv_render($d, '', $now);
ok(strpos($h, '<b>甲</b>') === false && strpos($h, 'PC&lt;b&gt;甲') !== false, 'GLPI 名稱 HTML 跳脫');
ok(strpos($h, '<script>') === false && strpos($h, 'NB&lt;script&gt;') !== false, '未裝清單名稱 HTML 跳脫');
ok(strpos($h, 'GLPI 回報 2 台') !== false, '非陣列列略過，GLPI 計 2 台');
ok(strpos($h, '其中 2 台還沒裝 GLPI') !== false && strpos($h, '（2 台）') !== false, '未裝清單：字串與物件兩種格式都收、缺名稱的略過');
ok(strpos($h, '110-107') !== false && strpos($h, '2026-12-07') !== false, '未裝清單顯示名稱與最後登入');
ok(strpos($h, '16 GB') !== false && strpos($h, '2 TB') !== false, '記憶體／硬碟換算 GB、TB');
ok(substr_count($h, '久未回報') === 1, '只有超過 7 天沒回報的那台標「久未回報」');
ok(strpos($h, 'Windows 11 Pro 24H2') !== false, '作業系統與版本合併顯示');
$h2 = pcinv_render($d2, $w2, $now);
ok(strpos($h2, 'pc-warn') !== false && strpos($h2, 'Mac乙') !== false, '過期時警示與資料同時出現');
$h3 = pcinv_render(null, '還沒有個人電腦資料');
ok(strpos($h3, '還沒有個人電腦資料') !== false && strpos($h3, 'pc-table') === false, '無資料時只顯示說明');
$h4 = pcinv_render(['glpi' => [], 'not_in_glpi_recent30' => []], '', $now);
ok(strpos($h4, 'GLPI 目前沒有任何電腦回報') !== false && strpos($h4, '都已裝 GLPI') !== false, '兩張表都空時各自說明');

echo "次頁與入口\n";
$ops = file_get_contents("$SITE/ops/index.php");
$pc = file_get_contents("$SITE/ops/pc.php");
ok(strpos($pc, "pcinv.php'") !== false && strpos($pc, 'pcinv_render(') !== false, '次頁載入 pcinv.php 並輸出');
ok(strpos($pc, 'is_it_staff(') !== false && strpos($pc, '403') !== false, '次頁只開放資訊部帳號');
ok(strpos($ops, 'href="pc.php"') !== false, '首頁有次頁入口');

@unlink($f); @rmdir($dir);
echo "\n個人電腦頁：$n 項，" . ($fail ? "$fail 項失敗" : '全部通過') . "\n";
exit($fail ? 1 : 0);
