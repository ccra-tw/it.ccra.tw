<?php
// 戰情室「開發案狀態」卡片（lib/devprojects.php，GitHub #18）的讀檔與呈現測試。
// 用法：php tests/devprojects_test.php <site 目錄> <lib 目錄>（由 tests/run_svc_test.py 準備好暫存副本後呼叫）
$SITE = $argv[1]; $LIB = $argv[2];
require $LIB . '/devprojects.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
$dir = sys_get_temp_dir() . '/devproj-test-' . getmypid(); @mkdir($dir, 0700, true);
$f = "$dir/dev_projects.json";

echo "讀檔：缺檔、壞檔、過期都要講出來\n";
@unlink($f);
[$d, $w] = devprojects_data($f);
ok($d === null && strpos($w, '還沒有') !== false, '檔案不在 → 無資料並說明，不當成「沒有開發案」');
file_put_contents($f, '{not json');
[$d, $w] = devprojects_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '壞掉的 JSON → 說格式不對');
file_put_contents($f, json_encode(['updated_at' => 'x']));
[$d, $w] = devprojects_data($f);
ok($d === null && strpos($w, '格式不對') !== false, '少了 projects → 說格式不對');
$good = ['updated_at' => '2026-10-21T19:00+08:00', 'projects' => [
    ['name' => '資訊站', 'url' => 'https://example.org', 'repo_url' => 'https://github.com/example/a', 'version' => '2.2.0', 'deployed' => '10/21 18:47',
     'items' => [
        ['title' => '項目甲', 'stage' => 'dev', 'src' => 'planner', 'link' => 'https://example.org/t/1', 'who' => '測試者', 'note' => '10/21 進度一句'],
        ['title' => '<script>alert(1)</script>', 'stage' => 'confirm', 'src' => 'github', 'link' => 'javascript:alert(1)'],
        ['title' => '怪階段', 'stage' => '亂寫的', 'src' => 'planner', 'link' => 'https://example.org/t/3'],
     ]],
    ['name' => '空專案', 'url' => 'ftp://example.org', 'items' => []],
    'not-an-array',
]];
file_put_contents($f, json_encode($good, JSON_UNESCAPED_UNICODE));
[$d, $w] = devprojects_data($f, filemtime($f) + 60);
ok(is_array($d) && $w === '', '新的資料 → 有資料、沒有警示');
[$d2, $w2] = devprojects_data($f, filemtime($f) + DEVPROJ_STALE + 1);
ok(is_array($d2) && strpos($w2, '超過 2 小時') !== false, '超過兩小時沒更新 → 仍顯示資料但加警示');

echo "呈現\n";
$html = devprojects_render($d, '');
ok(strpos($html, '<script>') === false && strpos($html, '&lt;script&gt;') !== false, '標題裡的 HTML 會跳脫');
ok(strpos($html, 'javascript:') === false, 'javascript: 連結不輸出成連結');
ok(strpos($html, 'href="ftp:') === false && strpos($html, '空專案') !== false, '非 http(s) 的專案網址只留文字');
ok(strpos($html, '未分類') !== false, '認不得的階段顯示「未分類」，不猜');
ok(strpos($html, 'dp-dev') !== false && strpos($html, '開發中') !== false, '已知階段顯示對應文字與樣式');
ok(strpos($html, '等主任確認') !== false, 'confirm → 等主任確認');
ok(strpos($html, 'v2.2.0') !== false && strpos($html, '部署 10/21 18:47') !== false, '版本與部署時間有顯示');
ok(strpos($html, '目前沒有進行中的項目') !== false, '沒有項目的專案明講「沒有進行中的項目」');
ok(strpos($html, '10/21 進度一句') !== false && strpos($html, '測試者') !== false, '最新進度與負責人有顯示');
ok(substr_count($html, 'class="dp-proj"') === 2, '不是陣列的專案略過，不讓整張卡壞掉');
$h2 = devprojects_render($d2, $w2);
ok(strpos($h2, 'dp-warn') !== false && strpos($h2, '項目甲') !== false, '過期時警示與資料同時出現');
$h3 = devprojects_render(null, '還沒有開發案資料');
ok(strpos($h3, '還沒有開發案資料') !== false && strpos($h3, 'dp-proj') === false, '無資料時只顯示說明');

echo "開發案狀態在次頁 ops/dev.php，首頁只留入口（熊哥 11-20：戰情室資料太多）\n";
$ops = file_get_contents("$SITE/ops/index.php");
$dev = file_get_contents("$SITE/ops/dev.php");
ok(strpos($dev, "devprojects.php'") !== false, '次頁有載入 devprojects.php');
ok(strpos($dev, 'devprojects_render(') !== false, '次頁有輸出卡片');
ok(strpos($ops, 'devprojects_render(') === false, '首頁不再輸出開發案卡片');
ok(strpos($ops, 'href="dev.php"') !== false, '首頁有次頁入口');

echo "結案專區（熊哥 11-30；大沈審查：連結限 http(s)、長名稱不撐破）
";
$cl = ['closed' => [
  ['name' => '案<b>甲</b>', 'closed' => '2026-11-30', 'features' => '功能&說明', 'reason' => '原因"一"', 'archive' => '歸檔位置甲', 'repo_url' => 'javascript:alert(1)', 'planner' => ['AAA', 'BBB']],
  ['name' => '案乙', 'repo_url' => 'https://github.com/x/y'],
  'not-an-array',
]];
$hc = devprojects_render_closed($cl);
ok(strpos($hc, '<b>甲</b>') === false && strpos($hc, '&lt;b&gt;甲') !== false, '結案：案名 HTML 跳脫');
ok(strpos($hc, 'javascript:') === false, '結案：javascript: 程式庫連結不輸出');
ok(strpos($hc, 'href="https://github.com/x/y"') !== false, '結案：https 程式庫連結正常');
ok(strpos($hc, '功能說明：') !== false && strpos($hc, '結案原因：') !== false && strpos($hc, '歸檔位置：') !== false, '結案：功能、原因、歸檔三欄都有');
ok(strpos($hc, 'AAA、BBB') !== false, '結案：Planner 票列出');
ok(substr_count($hc, 'class="dp-proj"') === 2, '結案：非陣列項目略過、欄位缺漏不報錯');
ok(strpos(devprojects_render_closed(['projects' => []]), '目前沒有結案的開發案') !== false, '結案：沒有 closed 欄位顯示空狀態');
ok(strpos(devprojects_render_closed(['closed' => ['不是記錄', 3]]), '目前沒有結案的開發案') !== false, '結案：全部無效項目也顯示空狀態');
ok(strpos(devprojects_render_closed(null), '目前沒有結案的開發案') !== false, '結案：無資料顯示空狀態');
ok(strpos($dev, 'devprojects_render_closed(') !== false && strpos($dev, 'overflow-wrap:anywhere') !== false, '結案：次頁有輸出且案名可斷行');

@unlink($f); @rmdir($dir);
echo "$n 項，失敗 $fail\n";
exit($fail ? 1 : 0);
