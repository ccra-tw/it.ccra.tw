<?php
// 戰情室「網站服務總表」（lib/siteservices.php、site/ops/sites.php、site/ops/siteimg.php）測試。
// 用法：php tests/siteservices_test.php <site 目錄> <lib 目錄>（由 deploy/run_tests.sh 準備好暫存副本後呼叫）。
// 本 repo 公開：測試資料一律用 example.org 這類假網域與假主機名。
$SITE = $argv[1]; $LIB = $argv[2];
require $LIB . '/siteservices.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
$dir = sys_get_temp_dir() . '/sitesvc-test-' . getmypid() . '-' . bin2hex(random_bytes(4)); mkdir($dir, 0700, true);
$f = "$dir/site_services.json";
$img = "$dir/siteaudit";
$PNG = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32);
$good = ['v' => 1, 'at' => '2026-12-24 15:00', 'sites' => [
    'app.example.org' => ['host' => '測試主機甲', 'status' => '盤點中', 'updated' => '2026-12-24',
        'flow' => [['title' => '網站動線', 'file' => 'sitemap.png']],
        'er' => [['title' => '全部表', 'file' => 'er_full.png']],
        'lane' => [['title' => '流程一', 'file' => 'flow1.png'], 'flow2.png'],
        'sec_count' => 17, 'note' => '備註'],
    'todo.example.org' => ['host' => '測試主機乙', 'status' => '盤點中'],
    'done.example.org' => ['status' => '完成', 'updated' => '2026-12-01', 'er' => [['title' => 'ER', 'file' => 'er.png']], 'sec_count' => 0],
]];
$put = fn($d) => file_put_contents($f, is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE));

echo "讀檔：缺檔、壞檔要講出來，不出錯\n";
[$d, $at, $w] = sitesvc_data("$dir/missing.json");
ok($d === null && strpos($w, '資料尚未產生') !== false, '檔案不在 → 資料尚未產生');
foreach (['{bad', '[]', '"x"', 'null', '{"v":2,"sites":{}}', '{"v":1}', '{"v":1,"sites":[1]}', '{"v":"1","sites":{}}'] as $raw) {
    $put($raw);
    [$d, $at, $w] = sitesvc_data($f);
    ok($d === null && strpos($w, '格式不對') !== false, "整份格式錯（{$raw}）→ 說格式不對");
}
$put('{"v":1,"sites":{}}');
[$d, $at, $w] = sitesvc_data($f);
ok($d === [] && $w === '', '空的 sites → 沒有網站、沒有警示');

echo "有效資料\n";
$put($good);
[$d, $at, $w] = sitesvc_data($f);
ok(is_array($d) && count($d) === 3 && $w === '' && $at === '2026-12-24 15:00', '三個網站全部讀到');
ok($d['app.example.org']['lane'][1] === ['title' => 'flow2.png', 'file' => 'flow2.png'], '純字串檔名 → 標題用檔名');
ok($d['todo.example.org']['flow'] === [] && $d['todo.example.org']['sec_count'] === null, '沒給的圖是空清單、資安件數 null（未統計）');
ok($d['done.example.org']['sec_count'] === 0, '資安 0 件保留為 0，不當成未統計');

echo "欄位型別逐項驗（比照 zbx_row_ok）\n";
$bads = [
    'host 是數字' => ['host' => 3], 'status 不在清單' => ['status' => '進行中'], 'status 是 null' => ['status' => null],
    'updated 格式錯' => ['updated' => '12/24'], 'sec_count 是字串' => ['sec_count' => '17'], 'sec_count 負數' => ['sec_count' => -1],
    'sec_count 小數' => ['sec_count' => 1.5], 'flow 是物件' => ['flow' => ['a' => 'x.png']], 'er 是字串' => ['er' => 'er.png'],
    'note 是陣列' => ['note' => ['x']],
];
foreach ($bads as $why => $patch) {
    $g = $good; $g['sites']['app.example.org'] = array_merge($g['sites']['app.example.org'], $patch);
    $put($g);
    [$d, $at, $w] = sitesvc_data($f);
    ok(is_array($d) && !isset($d['app.example.org']) && count($d) === 2 && strpos($w, '1 個網站') !== false, "{$why} → 該網站略過並警示");
}
foreach (['../etc.example.org', 'UPPER.example.org', 'nodot', 'a/b.example.org', '.example.org', '0'] as $k) {
    $g = $good; $g['sites'][$k] = ['status' => '完成'];
    $put($g);
    [$d, $at, $w] = sitesvc_data($f);
    ok(is_array($d) && !isset($d[$k]) && count($d) === 3, "網站鍵 {$k} 不合格 → 略過");
}
$g = $good; $g['sites']['app.example.org']['lane'] = [['title' => 'ok', 'file' => 'a.png'], ['file' => '../x.png'], ['file' => 'x.PNG.php'],
    ['file' => '.hidden.png'], ['file' => 'a b.png'], ['title' => 3, 'file' => 'b.png'], ['file' => 'c.jpg'], 5, null, ['file' => 'd.png', 'title' => null]];
$put($g);
[$d, $at, $w] = sitesvc_data($f);
ok(is_array($d) && count($d['app.example.org']['lane']) === 1 && strpos($w, '9 張圖') !== false, '不合格的 9 張圖只略過那幾張，其餘照常');

echo "網站鍵與反查主機\n";
ok(sitesvc_key('App.Example.org') === 'app.example.org', '大小寫統一');
ok(sitesvc_key('old.example.org（已停止）') === 'old.example.org', '去掉（已停止）註記');
ok(sitesvc_key('〔NAT〕x.example.org') === '' && sitesvc_key('localsys（10.0.0.1:80）') === '', '註記列、非網域 → 不當網站');
$hs = "$dir/host_sites.json"; $zc = "$dir/zabbix_cache.json";
file_put_contents($hs, json_encode(['updated_at' => '12/24 06:00', 'hosts' => [
    '101' => ['app.example.org', 'old.example.org（已停止）', '〔NAT〕註記'], '102' => ['app.example.org', 'web.example.org'], '103' => 'bad']], JSON_UNESCAPED_UNICODE));
file_put_contents($zc, json_encode(['hosts' => [['hostid' => '101', 'name' => '測試主機甲'], ['hostid' => 102, 'name' => '型別錯']]], JSON_UNESCAPED_UNICODE));
[$hm, $hat] = sitesvc_hosts($hs, $zc);
ok($hat === '12/24 06:00' && $hm['app.example.org']['hosts'] === ['測試主機甲', '主機 102'], '一個網站在兩台主機 → 兩台都列；hostid 型別不對的快取列不採用');
ok($hm['old.example.org']['stopped'] === true && $hm['web.example.org']['stopped'] === false, '已停止註記保留');
ok(count($hm) === 3, '註記列與非陣列主機略過');
[$hm0] = sitesvc_hosts("$dir/none.json", "$dir/none2.json");
ok($hm0 === [], '主機對照檔不在 → 空，不出錯');

echo "總表的列\n";
$put($good);
[$d] = sitesvc_data($f);
$rows = sitesvc_rows($d, $hm);
$keys = array_column($rows, 'key');
ok(count($rows) === 5 && in_array('todo.example.org', $keys, true) && in_array('web.example.org', $keys, true), '主機對照與盤點資料取聯集');
$byk = array_combine($keys, $rows);
ok($byk['todo.example.org']['hosts'] === ['測試主機乙'], '主機對照沒有的網站 → 用盤點資料寫的主機');
ok($byk['app.example.org']['hosts'] === ['測試主機甲', '主機 102'], '主機對照有的網站以主機對照為準');
ok(sitesvc_rows(null, []) === [], '兩邊都沒資料 → 沒有列');

echo "設備監控的小連結\n";
$l = sitesvc_links($d['app.example.org'], 'app.example.org');
ok(strpos($l, '#flow">動線') !== false && strpos($l, '#er">ER') !== false && strpos($l, '#lane">泳道') !== false, '三類都有圖 → 三個連結');
$l = sitesvc_links($d['done.example.org'], 'done.example.org');
ok(strpos($l, 'ER') !== false && strpos($l, '動線') === false && strpos($l, '泳道') === false, '只有 ER → 只列 ER');
ok(strpos(sitesvc_links($d['todo.example.org'], 'todo.example.org'), '盤點中') !== false, '盤點中但還沒有圖 → 淡色「盤點中」');
ok(sitesvc_links(null, 'x.example.org') === '' && sitesvc_links($d['app.example.org'], '') === '', '沒有資料 → 什麼都不顯示');

echo "圖檔閘門\n";
mkdir("$img/app.example.org", 0700, true); mkdir("$img/other.example.org", 0700, true);
file_put_contents("$img/app.example.org/sitemap.png", $PNG);
file_put_contents("$img/app.example.org/er_full.png", '<?php echo 1;');   // 列在索引裡但不是 PNG
file_put_contents("$img/app.example.org/flow2.png", $PNG);
file_put_contents("$img/other.example.org/secret.png", $PNG);
file_put_contents("$img/app.example.org/unlisted.png", $PNG);
@symlink("$img/other.example.org/secret.png", "$img/app.example.org/flow1.png");   // 列在索引裡、但連到別的資料夾
ok(sitesvc_image_path($d, 'app.example.org', 'sitemap.png', $img) === realpath("$img/app.example.org/sitemap.png"), '列在索引裡的 PNG → 給路徑');
ok(sitesvc_image_path($d, 'app.example.org', 'unlisted.png', $img) === null, '資料夾裡有、但沒列在索引 → 拒絕');
ok(sitesvc_image_path($d, 'app.example.org', 'er_full.png', $img) === null, '內容不是 PNG → 拒絕');
ok(sitesvc_image_path($d, 'app.example.org', 'flow1.png', $img) === null, '符號連結指到別的網站資料夾 → 拒絕');
ok(sitesvc_image_path($d, 'other.example.org', 'secret.png', $img) === null, '網站不在索引 → 拒絕');
// 網站資料夾本身是符號連結、解析後在核准根目錄外（大沈 12/24 審查）：裡面放真的 PNG，仍要拒絕
$outside = sys_get_temp_dir() . '/sitesvc_outside_' . getmypid();
@mkdir($outside, 0700, true); file_put_contents("$outside/er.png", $PNG);
$linked = @symlink($outside, "$img/done.example.org");
ok($linked, '（前置）建得出網站資料夾的符號連結');
ok(sitesvc_image_path($d, 'done.example.org', 'er.png', $img) === null, '網站資料夾是符號連結、指到核准根目錄外 → 拒絕');
@unlink("$img/done.example.org"); @unlink("$outside/er.png"); @rmdir($outside);
ok(sitesvc_image_path($d, 'app.example.org', '../other.example.org/secret.png', $img) === null, '檔名含 ../ → 拒絕');
ok(sitesvc_image_path($d, 'done.example.org', 'er.png', $img) === null, '列在索引但檔案不存在 → 拒絕，不出警告');
ok(sitesvc_image_path($d, ['app.example.org'], 'sitemap.png', $img) === null && sitesvc_image_path($d, 'app.example.org', ['x'], $img) === null, '參數是陣列 → 拒絕');
ok(sitesvc_image_path(null, 'app.example.org', 'sitemap.png', $img) === null, '索引讀不到 → 拒絕');

echo "測試路徑接縫\n";
putenv('ITCCRA_SITESVC_FILE=' . $f);
ok(sitesvc_path('index') === $f, '命令列：ITCCRA_SITESVC_FILE 生效');
putenv('ITCCRA_SITESVC_FILE');
ok(sitesvc_path('index') === SITESVC_FILE && SITESVC_FILE === '/var/lib/it-ccra/site_services.json', '沒設 → 正式路徑（repo 外）');
ok(SITEAUDIT_DIR === '/var/lib/it-ccra/siteaudit', '圖檔目錄在 repo 外');

echo "頁面與入口\n";
$ops = file_get_contents("$SITE/ops/index.php");
ok(strpos($ops, 'href="sites.php"') !== false && strpos($ops, 'sitesvc_links(') !== false, '戰情室首頁有總表入口、設備監控網站列有小連結');
foreach (['sites.php', 'siteimg.php'] as $pg) {
    $src = file_get_contents("$SITE/ops/$pg");
    ok(strpos($src, 'is_it_staff(') !== false && strpos($src, 'http_response_code(403)') !== false, "{$pg} 只給資訊部看");
}

// 頁面實跑（run_tests.sh 會把 /var/www/it-lib/ 改指向暫存 lib；替身身分走 access.php 的 itccra_test_sapi 接縫）
if (strpos(file_get_contents("$SITE/ops/sites.php"), '/var/www/it-lib/') === false) {
    $req = __DIR__ . '/req.php';
    $run = function ($email, $page, $get, $file) use ($SITE, $req, $img, $hs, $zc) {
        $r = json_encode(['page' => "$SITE/ops/$page", 'method' => 'GET', 'get' => $get]);
        $env = 'ITCCRA_TEST_EMAIL=' . escapeshellarg($email) . ' ITCCRA_SITESVC_FILE=' . escapeshellarg($file)
            . ' ITCCRA_SITEAUDIT_DIR=' . escapeshellarg($img) . ' ITCCRA_HOST_SITES_FILE=' . escapeshellarg($hs)
            . ' ITCCRA_ZBX_CACHE_FILE=' . escapeshellarg($zc) . ' ITCCRA_REQ=' . escapeshellarg($r);
        return (string)shell_exec("env $env php -d display_errors=1 -d error_reporting=-1 " . escapeshellarg($req) . ' 2>&1');
    };
    $clean = fn($o) => stripos($o, 'Warning') === false && stripos($o, 'Notice') === false && stripos($o, 'Fatal') === false && stripos($o, 'Deprecated') === false;
    $out = $run('ituncle@ccra.org.tw', 'sites.php', [], $f);
    ok(strpos($out, '網站服務總表') !== false && strpos($out, 'app.example.org') !== false && strpos($out, '測試主機甲') !== false && $clean($out), '總表實跑：列出網站與主機、無 PHP 警告');
    ok(strpos($out, 'security.php#tickets">17') !== false && strpos($out, 'sites.php?site=app.example.org#lane') !== false, '總表實跑：資安件數與泳道連結');
    $out = $run('ituncle@ccra.org.tw', 'sites.php', ['site' => 'app.example.org'], $f);
    ok(strpos($out, 'siteimg.php?site=app.example.org&amp;f=sitemap.png') !== false && strpos($out, 'id="lane"') !== false && $clean($out), '單站實跑：顯示圖');
    $out = $run('ituncle@ccra.org.tw', 'sites.php', ['site' => '<script>x</script>'], $f);
    ok(strpos($out, '<script>x') === false && strpos($out, '&lt;script&gt;') !== false && $clean($out), '單站實跑：網址參數已跳脫');
    $out = $run('ituncle@ccra.org.tw', 'sites.php', ['site' => ['a']], $f);
    ok(strpos($out, '網站服務總表') !== false && $clean($out), 'site 參數是陣列 → 當成總表，不出錯');
    $out = $run('ituncle@ccra.org.tw', 'sites.php', [], "$dir/missing.json");
    ok(strpos($out, '資料尚未產生') !== false && $clean($out), '總表實跑：索引不在 → 資料尚未產生、無警告');
    $out = $run('nobody@example.org', 'sites.php', [], $f);
    ok(strpos($out, '只開放給資訊部') !== false && strpos($out, 'app.example.org') === false, '總表實跑：非資訊部擋下');
    $out = $run('ituncle@ccra.org.tw', 'siteimg.php', ['site' => 'app.example.org', 'f' => 'sitemap.png'], $f);
    ok($out === $PNG, '圖檔實跑：送出 PNG 原始內容');
    $out = $run('ituncle@ccra.org.tw', 'siteimg.php', ['site' => 'app.example.org', 'f' => 'unlisted.png'], $f);
    ok(strpos($out, '找不到這張圖') !== false && $clean($out), '圖檔實跑：未列在索引 → 404 說明');
    $out = $run('nobody@example.org', 'siteimg.php', ['site' => 'app.example.org', 'f' => 'sitemap.png'], $f);
    ok(strpos($out, '只開放給資訊部') !== false && strpos($out, "\x89PNG") === false, '圖檔實跑：非資訊部擋下');
} else {
    echo "  （略過頁面實跑：lib 路徑未改指向暫存目錄）\n";
}

exec('rm -rf ' . escapeshellarg($dir));
echo "$n 項，失敗 $fail\n";
exit($fail ? 1 : 0);
