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
    ['name' => 'PC<b>甲</b>', 'user' => '余<i>孟昕</i>', 'os' => 'Windows 11 Pro', 'os_ver' => '24H2', 'last_report' => '2026-12-08 09:00', 'cpu' => 'i5', 'ram_mb' => 16384, 'disk_mb' => 512000, 'software' => 88],
    ['name' => 'Mac乙', 'os' => 'macOS', 'os_ver' => '15', 'last_report' => '2026-11-20 09:00', 'cpu' => '', 'ram_mb' => 0, 'disk_mb' => 2097152, 'software' => 5],
    'not-an-array',
  ],
  'entra_total' => 239, 'entra_recent30' => 136,
  'not_in_glpi_recent30' => ['110-107', ['name' => 'NB<script>', 'os' => 'Windows', 'last_signin' => '2026-12-07']],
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
ok(strpos($h, '其中 2 台還沒裝 GLPI') !== false && strpos($h, '（2 台）') !== false && strpos($h, '不完整') === false, '未裝清單：字串與物件兩種格式都收');
ok(strpos($h, '110-107') !== false && strpos($h, '2026-12-07') !== false, '未裝清單顯示名稱與最後登入');
ok(strpos($h, '16 GB') !== false && strpos($h, '2 TB') !== false, '記憶體／硬碟換算 GB、TB');
ok(substr_count($h, '久未回報') === 1, '只有超過 7 天沒回報的那台標「久未回報」');
ok(strpos($h, 'Windows 11 Pro 24H2') !== false, '作業系統與版本合併顯示');
ok(strpos($h, '<th>使用者</th>') !== false && strpos($h, '余&lt;i&gt;孟昕') !== false && strpos($h, '<i>孟昕') === false, '使用者欄顯示並 HTML 跳脫');
ok(strpos($h, '<td class="pc-user"><span>—</span></td>') !== false, '沒填使用者顯示 —');
$h2 = pcinv_render($d2, $w2, $now);
ok(strpos($h2, 'pc-warn') !== false && strpos($h2, 'Mac乙') !== false, '過期時警示與資料同時出現');
$h3 = pcinv_render(null, '還沒有個人電腦資料');
ok(strpos($h3, '還沒有個人電腦資料') !== false && strpos($h3, 'pc-table') === false, '無資料時只顯示說明');
$h4 = pcinv_render(['glpi' => [], 'entra_total' => 5, 'entra_recent30' => 3, 'not_in_glpi_recent30' => []], '', $now);
ok(strpos($h4, 'GLPI 目前沒有任何電腦回報') !== false && strpos($h4, '都已裝 GLPI') !== false, '兩張表都空時各自說明');

echo "Entra 來源不完整不可顯示成「都已裝」（大沈 12/09 審查）\n";
$e1 = pcinv_render(['glpi' => [], 'entra_recent30' => 9], '', $now);
ok(strpos($e1, '都已裝 GLPI') === false && strpos($e1, '資料不完整') !== false, '缺未裝清單與 Entra 台數：不說都已裝、標資料不完整');
$e2 = pcinv_render(['glpi' => $data['glpi'], 'entra_total' => 10, 'entra_recent30' => 9, 'not_in_glpi_recent30' => 'oops'], '', $now);
ok(strpos($e2, '格式不對') !== false && strpos($e2, '都已裝 GLPI') === false && strpos($e2, 'Mac乙') !== false, '清單類型錯誤：標不完整、GLPI 主表照常顯示');
$e3 = pcinv_render(['glpi' => [], 'entra_total' => 10, 'entra_recent30' => 9, 'not_in_glpi_recent30' => ['A', ['no-name' => 1], 7]], '', $now);
ok(strpos($e3, '2 筆格式不對') !== false && strpos($e3, '<td>A</td>') !== false, '無效列：可用的列照列、計數並標不完整');
$e4 = pcinv_render(['glpi' => [], 'entra_total' => '10', 'entra_recent30' => 9, 'not_in_glpi_recent30' => []], '', $now);
ok(strpos($e4, '都已裝 GLPI') === false && strpos($e4, '缺少 Entra 台數') !== false, '台數不是整數：當成缺欄');
$e5 = pcinv_render(['glpi' => [], 'entra_total' => 10, 'entra_recent30' => 1, 'not_in_glpi_recent30' => ['A', 'B']], '', $now);
ok(strpos($e5, '前後不一致') !== false, '未裝台數大於登入台數：標不一致');

echo "JSON 清單與物件要分清楚（大沈 12/09 複審 23dc83f）\n";
$base = '"entra_total":9,"entra_recent30":4';
file_put_contents($f, '{"glpi":[],' . $base . ',"not_in_glpi_recent30":{}}');
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
$o1 = pcinv_render($d, $w, $now);
ok(is_array($d) && strpos($o1, '都已裝 GLPI') === false && strpos($o1, '未裝 GLPI 清單格式不對') !== false, '未裝清單是空物件 {}：標格式不對，不說都已裝');
file_put_contents($f, '{"glpi":[],' . $base . ',"not_in_glpi_recent30":{"a":"X"}}');
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
$o2 = pcinv_render($d, $w, $now);
ok(strpos($o2, '都已裝 GLPI') === false && strpos($o2, '未裝 GLPI 清單格式不對') !== false && strpos($o2, '<td>X</td>') === false, '未裝清單是非空物件：標格式不對、不把物件值當成列');
file_put_contents($f, '{"glpi":[],' . $base . ',"not_in_glpi_recent30":[]}');
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
$o3 = pcinv_render($d, $w, $now);
ok(strpos($o3, '都已裝 GLPI') !== false && strpos($o3, '不完整') === false, '對照組：真的空清單 [] 才說都已裝');
file_put_contents($f, '{"glpi":{},' . $base . ',"not_in_glpi_recent30":[]}');
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
ok($d === null && strpos($w, '格式不對') !== false, 'glpi 是空物件 {}：當成格式不對');
file_put_contents($f, '{"glpi":{"x":{"name":"PC丙"}},' . $base . ',"not_in_glpi_recent30":[]}');
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
ok($d === null && strpos($w, '格式不對') !== false, 'glpi 是非空物件：當成格式不對');
file_put_contents($f, '[1,2]');
[$d, $w] = pcinv_data($f, filemtime($f) + 60);
ok($d === null && strpos($w, '格式不對') !== false, '整個檔是陣列不是物件：格式不對');
$o4 = pcinv_render(['glpi' => [], 'entra_total' => 9, 'entra_recent30' => 4, 'not_in_glpi_recent30' => ['k' => 'X']], '', $now);
ok(strpos($o4, '未裝 GLPI 清單格式不對') !== false, '直接給 PHP 關聯陣列：同樣當成格式不對');

echo "次頁與入口\n";
$ops = file_get_contents("$SITE/ops/index.php");
$pc = file_get_contents("$SITE/ops/pc.php");
ok(strpos($pc, "pcinv.php'") !== false && strpos($pc, 'pcinv_render(') !== false, '次頁載入 pcinv.php 並輸出');
ok(strpos($pc, 'is_it_staff(') !== false && strpos($pc, '403') !== false, '次頁只開放資訊部帳號');
ok(strpos($ops, 'href="pc.php"') !== false, '首頁有次頁入口');

@unlink($f); @rmdir($dir);
echo "\n個人電腦頁：$n 項，" . ($fail ? "$fail 項失敗" : '全部通過') . "\n";
exit($fail ? 1 : 0);
