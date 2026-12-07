<?php
// 戰情室次頁「已上線系統」（lib/systems.php、site/ops/systems.php）測試。
// 用法：php tests/systems_test.php <site 目錄> <lib 目錄>（由 tests/run_svc_test.py 準備好暫存副本後呼叫；
//       單獨跑也行：php tests/systems_test.php site lib，頁面實跑那段需要 lib 路徑已改指向暫存 lib，否則略過）。
// 本 repo 公開：測試資料一律用假名（測試甲、測試乙），不放同工真名。
$SITE = $argv[1]; $LIB = $argv[2];
require $LIB . '/systems.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
$dir = sys_get_temp_dir() . '/systems-test-' . getmypid(); @mkdir($dir, 0700, true);
$f = "$dir/systems.json";

echo "讀檔：缺檔、壞檔要講出來，不出錯\n";
@unlink($f);
[$d, $w] = systems_data($f);
ok($d === null && strpos($w, '還沒有') !== false, '檔案不在 → 無資料並說明');
file_put_contents($f, '{not json');
[$d, $w] = systems_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '壞掉的 JSON → 說格式不對');
file_put_contents($f, json_encode(['name' => '單筆物件']));
[$d, $w] = systems_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '最外層不是陣列 → 說格式不對');
file_put_contents($f, '[]');
[$d, $w] = systems_data($f);
ok($d === [] && $w === '', '空陣列 → 沒有系統、沒有警示');
ok(strpos(systems_render($d, $w), '目前沒有列出的系統') !== false, '空清單顯示空狀態');
file_put_contents($f, '{}');
[$d, $w] = systems_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '空物件 {} → 說格式不對，不當成空清單（大沈 12/07）');
foreach (['"x"', '3', 'null', 'true'] as $raw) {
    file_put_contents($f, $raw);
    [$d, $w] = systems_data($f);
    ok($d === null && strpos($w, '格式不對') !== false, "最外層是 $raw → 說格式不對");
}

echo "欄位明寫 null 不收（沒給才算空字串；大沈 12/07）\n";
foreach (['name', 'url', 'users', 'note'] as $k) {
    $e = ['name' => '系統甲', 'url' => 'https://example.org/', 'users' => '測試甲', 'note' => '備註'];
    $e[$k] = null;
    file_put_contents($f, json_encode([$e, ['name' => '系統乙']], JSON_UNESCAPED_UNICODE));
    [$d, $w] = systems_data($f);
    ok(is_array($d) && count($d) === 1 && $d[0]['name'] === '系統乙' && strpos($w, '1 筆') !== false, "\"$k\": null → 這筆略過並警示");
}
file_put_contents($f, '[{"name":"系統甲","users":{"a":"測試甲"}},["系統乙"],{}]');
[$d, $w] = systems_data($f);
ok($d === [] && strpos($w, '3 筆') !== false, '欄位是物件、項目是陣列、空物件 → 都略過');
ok(systems_entry((object)['name' => '物件甲']) !== null && systems_entry(['name' => '陣列甲']) !== null, 'systems_entry 接受 JSON 物件與關聯陣列');

echo "有效資料與驗證\n";
$good = [
    ['name' => '系統甲', 'url' => 'https://example.org/a/', 'users' => '測試甲、測試乙'],
    ['name' => '系統乙', 'url' => '', 'users' => '測試丙', 'note' => '自動寄信'],
    ['name' => '系統丙', 'users' => '各區測試'],
];
file_put_contents($f, json_encode($good, JSON_UNESCAPED_UNICODE));
[$d, $w] = systems_data($f);
ok(is_array($d) && count($d) === 3 && $w === '', '三筆有效 → 全部讀到、沒有警示');
ok($d[2]['url'] === '' && $d[2]['note'] === '', '沒給的欄位補空字串');

$mixed = array_merge($good, [
    ['name' => '壞網址甲', 'url' => 'http://example.org/'],
    ['name' => '壞網址乙', 'url' => 'javascript:alert(1)'],
    ['name' => '壞網址丙', 'url' => 'https://example.org/"onmouseover="x'],
    ['name' => '', 'url' => 'https://example.org/'],
    ['url' => 'https://example.org/'],
    ['name' => ['陣列'], 'url' => ''],
    ['name' => '數字使用者', 'users' => 3],
    '不是物件',
]);
file_put_contents($f, json_encode($mixed, JSON_UNESCAPED_UNICODE));
[$d, $w] = systems_data($f);
ok(is_array($d) && count($d) === 3, '不合格的 8 筆略過，合格的 3 筆照常顯示');
ok(strpos($w, '8 筆') !== false, '警示寫出略過幾筆');
$names = array_column($d, 'name');
ok(!in_array('壞網址甲', $names, true), 'http:// 網址不收（只收 https://）');
ok(!in_array('壞網址乙', $names, true), 'javascript: 網址不收');
ok(!in_array('壞網址丙', $names, true), '含引號的網址不收');
ok(!in_array('數字使用者', $names, true), '非字串欄位不收');

echo "呈現\n";
$html = systems_render($d, $w);
ok(strpos($html, 'href="https://example.org/a/"') !== false, '有網址 → 可點的連結');
ok(strpos($html, '（無網頁）') !== false, '沒有網址 → 顯示（無網頁）');
ok(strpos($html, '測試甲、測試乙') !== false && strpos($html, '自動寄信') !== false, '使用者與備註有顯示');
ok(strpos($html, 'sys-warn') !== false, '有略過的資料時顯示警示');
ok(substr_count($html, 'class="sys-item"') === 3, '每個系統一個項目');
$x = systems_render([systems_entry(['name' => '<script>alert(1)</script>', 'url' => 'https://example.org/?a=1&b=2', 'users' => '甲&乙', 'note' => '"引號"'])], '');
ok(strpos($x, '<script>') === false && strpos($x, '&lt;script&gt;') !== false, '名稱裡的 HTML 會跳脫');
ok(strpos($x, 'a=1&amp;b=2') !== false && strpos($x, '甲&amp;乙') !== false && strpos($x, '&quot;引號&quot;') !== false, '網址、使用者、備註都跳脫');
$h0 = systems_render(null, '還沒有已上線系統資料');
ok(strpos($h0, '還沒有已上線系統資料') !== false && strpos($h0, 'sys-item') === false, '無資料時只顯示說明');

echo "測試路徑接縫（命令列才可用環境變數改路徑）\n";
putenv('ITCCRA_SYSTEMS_FILE=' . $f);
ok(systems_file() === $f, '命令列：ITCCRA_SYSTEMS_FILE 生效');
putenv('ITCCRA_SYSTEMS_FILE');
ok(systems_file() === SYSTEMS_FILE, '沒設環境變數 → 用正式路徑');
ok(SYSTEMS_FILE === '/var/lib/it-ccra/systems.json', '正式路徑在網站根目錄與 repo 之外');

echo "頁面與入口\n";
$ops = file_get_contents("$SITE/ops/index.php");
$page = file_get_contents("$SITE/ops/systems.php");
ok(strpos($ops, 'href="systems.php"') !== false, '戰情室首頁有「已上線系統」入口');
ok(strpos($page, "systems.php'") !== false && strpos($page, 'is_it_staff(') !== false && strpos($page, 'http_response_code(403)') !== false, '次頁載入 lib 並只給資訊部看');
ok(strpos($page, 'overflow-wrap:anywhere') !== false, '長網址在窄螢幕可斷行');

// 頁面實跑（需要 run_svc_test.py 把 /var/www/it-lib/ 改指向暫存 lib；替身身分走 access.php 的 itccra_test_sapi 接縫）
if (strpos($page, '/var/www/it-lib/') === false) {
    $req = __DIR__ . '/req.php';
    $run = function ($email, $file) use ($SITE, $req) {
        $r = json_encode(['page' => "$SITE/ops/systems.php", 'method' => 'GET']);
        $env = 'ITCCRA_TEST_EMAIL=' . escapeshellarg($email) . ' ITCCRA_SYSTEMS_FILE=' . escapeshellarg($file) . ' ITCCRA_REQ=' . escapeshellarg($r);
        return (string)shell_exec("env $env php " . escapeshellarg($req) . ' 2>&1');
    };
    file_put_contents($f, json_encode([['name' => '<b>粗</b>系統', 'url' => 'https://example.org/', 'users' => '測試甲']], JSON_UNESCAPED_UNICODE));
    $out = $run('ituncle@ccra.org.tw', $f);
    ok(strpos($out, '已上線系統') !== false && strpos($out, '&lt;b&gt;粗') !== false && strpos($out, '<b>粗</b>') === false, '頁面實跑：資訊部看得到，名稱已跳脫');
    $out = $run('nobody@example.org', $f);
    ok(strpos($out, '只開放給資訊部') !== false && strpos($out, '粗') === false, '頁面實跑：非資訊部帳號擋下');
    $out = $run('ituncle@ccra.org.tw', "$dir/missing.json");
    ok(strpos($out, '還沒有已上線系統資料') !== false && stripos($out, 'Fatal') === false, '頁面實跑：資料檔不在 → 顯示說明、不出錯');
    file_put_contents($f, '{bad');
    $out = $run('ituncle@ccra.org.tw', $f);
    ok(strpos($out, '格式不對') !== false && stripos($out, 'Fatal') === false, '頁面實跑：壞 JSON → 顯示說明、不出錯');
} else {
    echo "  （略過頁面實跑：lib 路徑未改指向暫存目錄）\n";
}

@unlink($f); @rmdir($dir);
echo "$n 項，失敗 $fail\n";
exit($fail ? 1 : 0);
