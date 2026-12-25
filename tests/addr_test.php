<?php
// 捐款名單地址整理（/addr/、lib/addr.php、deploy/addr_sweep.php）伺服器端測試。全部用假資料；主機需有 /opt/addr-tool。
// 用法：php tests/addr_test.php <site 目錄> <lib 目錄>（由 tests/run_svc_test.py 準備好暫存副本後呼叫）
$SITE = $argv[1]; $LIB = $argv[2];
require $LIB . '/addr.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
function req($email, $page, $method = 'GET', $post = []) {
    global $SITE;
    $r = ['page' => "$SITE/$page", 'method' => $method, 'get' => [], 'post' => $post];
    $env = 'ITCCRA_TEST_EMAIL=' . escapeshellarg($email) . ' ITCCRA_REQ=' . escapeshellarg(json_encode($r));
    return (string)shell_exec("env $env php " . escapeshellarg(__DIR__ . '/req.php') . ' 2>&1');
}
// 假名單：用 python3＋openpyxl 產生（與工具同一套函式庫）
function fake_xlsx(string $path, array $header, array $rows) {
    $py = 'import json,sys,openpyxl; d=json.loads(sys.argv[2]); wb=openpyxl.Workbook(); ws=wb.active; ws.title="訂單"; '
        . 'ws.append(d["h"]); [ws.append(r) for r in d["r"]]; wb.save(sys.argv[1])';
    shell_exec('python3 -c ' . escapeshellarg($py) . ' ' . escapeshellarg($path) . ' ' . escapeshellarg(json_encode(['h' => $header, 'r' => $rows], JSON_UNESCAPED_UNICODE)));
}
$root = sys_get_temp_dir() . '/addr-test-' . getmypid();
$scratch = sys_get_temp_dir() . '/addr-test-src-' . getmypid();
@mkdir($scratch, 0700, true);

echo "存取控制\n";
ok(str_contains(req('nobody@example.org', 'addr/index.php'), '只開放給捐款服務中心與資訊部'), '非資訊部、非捐款服務中心看不到');
$o = req('irenek@ccra.org.tw', 'addr/index.php');
ok(str_contains($o, 'name="files[]"') && str_contains($o, 'name="csrf"'), '資訊部看得到上傳表單');
ok(str_contains($o, '每 10 分鐘一次的排程補清'), '頁面寫的是實際補清方式（不承諾做不到的上限）');
ok(str_contains(req('irenek@ccra.org.tw', 'addr/index.php', 'POST', ['csrf' => 'x']), '頁面已過期'), '錯的 csrf 擋下');
$src = file_get_contents("$SITE/addr/index.php");
file_put_contents("$scratch/nosecret.php", str_replace("STATE_DIR . '/form_secret'", "'/nonexistent/form_secret'", $src));
ok(str_contains(req('irenek@ccra.org.tw', '../../' . basename($scratch) . '/nosecret.php'), '系統設定異常'), 'form_secret 讀不到：停用頁面，不用空金鑰');
unlink("$scratch/nosecret.php");

echo "檔名處理\n";
ok(addr_safe_name(0, '../../etc/passwd.xlsx') === '01_passwd.xlsx', '路徑跳脫被去掉');
ok(addr_safe_name(2, 'a:b*c?.xlsx') === '03_a_b_c_.xlsx', '特殊字元換成底線');

echo "搬檔失敗整批中止\n";
$job = addr_new_job($root);
ok($job !== null && (fileperms($job['dir']) & 0777) === 0700, '工單資料夾 0700');
fake_xlsx("$scratch/a.xlsx", ['收據號碼', '地址'], [['T1', '台北市大直街1號']]);
copy("$scratch/a.xlsx", "$scratch/b.xlsx");
$calls = 0;
$mover = function ($src, $dst) use (&$calls) { $calls++; return $calls === 2 ? false : copy($src, $dst); };   // 第二個檔失敗
ok(addr_stage($job['dir'], ["$scratch/a.xlsx", "$scratch/b.xlsx"], ['a.xlsx', 'b.xlsx'], $mover) === false, '第二個檔搬移失敗 → addr_stage 回 false');
ok(count(glob($job['dir'] . '/data/*')) === 1, '（只搬進一個，呼叫端據此中止，不會進整理）');
ok(addr_finish($job) === [] && !is_dir($job['dir']), '中止後工單刪除');

echo "實際整理（假資料）\n";
$job = addr_new_job($root);
fake_xlsx($job['dir'] . '/data/01_測試.xlsx', ['收據號碼', '訂購人', '收件人', '地址'], [
    ['T1', '測試甲', '測試甲', '新北市永和區保生路1號20樓'],
    ['T2', '測試乙', '測試乙', '台北市大直街1號'],
    ['T3', '無名', '無名', '愛心捐贈'],
]);
$r = addr_run($job['dir']);
ok($r['ok'] === true && $r['reports'] === 2, '產出兩份 xlsx（整理檔＋摘要）');
ok($r['ok'] && is_file($r['zip']) && filesize($r['zip']) > 0, '打包成 zip');
if ($r['ok']) {
    $list = shell_exec('python3 -c ' . escapeshellarg('import zipfile,sys;print("\n".join(zipfile.ZipFile(sys.argv[1]).namelist()))') . ' ' . escapeshellarg($r['zip']));
    ok(str_contains($list, '00_處理摘要與待確認清單.xlsx') && str_contains($list, '01_測試_地址整理.xlsx'), 'zip 內容是兩份整理結果');
    $py = 'import pandas as pd,sys; d=pd.read_excel(sys.argv[1],dtype=str); print("|".join(d["zip"].fillna("")+":"+d["收據"]))';
    $got = trim((string)shell_exec('python3 -c ' . escapeshellarg($py) . ' ' . escapeshellarg($job['dir'] . '/report/01_測試_地址整理.xlsx')));
    ok($got === '234:Y|104:Y|:N', "郵遞區號與收據判斷正確（{$got}）");
}
ok(addr_finish($job) === [] && !is_dir($job['dir']), '整理完工單刪除');

echo "失敗路徑\n";
$job = addr_new_job($root);
fake_xlsx($job['dir'] . '/data/01_沒有收據欄.xlsx', ['姓名', '地址'], [['測試丙', '台北市大直街1號']]);
$r = addr_run($job['dir']);
ok($r['ok'] === false && str_contains($r['err'], '收據號碼'), '沒有收據欄位：回清楚的錯誤說明');
addr_finish($job);
$job = addr_new_job($root);
fake_xlsx($job['dir'] . '/data/01_測試.xlsx', ['收據號碼', '地址'], [['T1', '台北市大直街1號']]);
$r = addr_run($job['dir'], '/nonexistent/build.py');
ok($r['ok'] === false && !isset($r['zip']), '工具不存在：不會產出 zip');
addr_finish($job);

echo "郵局補判開關（PLAN v6.2 第 6 項）\n";
$envOn = fn(string $k) => ['ADDR_NSDA' => '1', 'ADDR_NSDA_BUDGET' => '180'][$k] ?? false;
$envOff = fn(string $k) => ['ADDR_NSDA' => '0'][$k] ?? false;
$envNone = fn(string $k) => false;
$staff = fn(string $e) => $e === 'irenek@ccra.org.tw';
ok(addr_nsda_on('irenek@ccra.org.tw', ['test' => '1'], $envOn, $staff) === true, '主機開＋測試單＋資訊部 → 開');
ok(addr_nsda_on('IreneK@CCRA.org.tw', ['test' => '1'], $envOn, $staff) === true, '…信箱大小寫不同也認得');
ok(addr_nsda_on('irenek@ccra.org.tw', ['test' => '1'], $envOff, $staff) === false, '主機開關 0 → 關');
ok(addr_nsda_on('irenek@ccra.org.tw', ['test' => '1'], $envNone, $staff) === false, '主機沒設開關（預設）→ 關');
ok(addr_nsda_on('irenek@ccra.org.tw', [], $envOn, $staff) === false, '資訊部但沒勾測試單（普通單）→ 關');
ok(addr_nsda_on('donor@ccra.org.tw', ['test' => '1'], $envOn, $staff) === false, '非資訊部偽造 test=1 → 關（伺服器端重查）');
// 非字串的 test：一律關，而且不得有任何 PHP 警告（大沈 12/26：test[]=1 曾觸發 Array to string conversion）
$warns = [];
set_error_handler(function (int $no, string $msg) use (&$warns) { $warns[] = $msg; return true; });
foreach ([['1'], 1, true, 1.0, null, '1 ', ' 1', '01'] as $bad) {
    $label = var_export($bad, true);
    ok(addr_nsda_on('irenek@ccra.org.tw', ['test' => $bad], $envOn, $staff) === false, "test 送 $label → 關");
}
ok(addr_nsda_on('irenek@ccra.org.tw', ['test' => 'on'], $envOn, $staff) === false, 'test 不是 1 → 關');
restore_error_handler();
ok($warns === [], '判斷 test 時沒有任何警告（' . count($warns) . ' 則：' . implode('；', array_slice($warns, 0, 2)) . '）');
ok(addr_nsda_budget_label(fn($k) => '180') === '3 分鐘' && addr_nsda_budget_label(fn($k) => '90') === '1.5 分鐘'
   && addr_nsda_budget_label(fn($k) => '45') === '45 秒', '提示文字依補判秒數：180→3 分鐘、90→1.5 分鐘、45→45 秒');
ok(addr_nsda_budget(fn($k) => '180') === 180 && addr_nsda_budget($envNone) === 180 && addr_nsda_budget(fn($k) => 'abc') === 180
   && addr_nsda_budget(fn($k) => '999') === 240 && addr_nsda_budget(fn($k) => '0') === 1, '補判秒數：預設 180、上限 240、最少 1');
// 工具實際拿到的環境變數：假工具把兩個變數寫到 report/env.txt，另放一個空的整理檔讓 addr_run 走到打包
file_put_contents("$scratch/envdump.py", "import os\nr=os.environ['ADDR_REPORT']\nopen(os.path.join(r,'env.txt'),'w').write(os.environ.get('ADDR_NSDA','-')+'|'+os.environ.get('ADDR_NSDA_BUDGET','-'))\nopen(os.path.join(r,'x_地址整理.xlsx'),'w').close()\n");
putenv('ADDR_NSDA=1'); putenv('ADDR_NSDA_BUDGET=60');          // 模擬池的開關已開
$jobA = addr_new_job($root); $jobB = addr_new_job($root);
$rA = addr_run($jobA['dir'], "$scratch/envdump.py", 30, null, true);    // 測試單
$rB = addr_run($jobB['dir'], "$scratch/envdump.py", 30, null, false);   // 同時段的普通單
$eA = (string)@file_get_contents($jobA['dir'] . '/report/env.txt'); $eB = (string)@file_get_contents($jobB['dir'] . '/report/env.txt');
ok($rA['ok'] && $eA === '1|60', "測試單：工具拿到 ADDR_NSDA=1 與秒數（{$eA}）");
ok($rB['ok'] && $eB === '-|-', "普通單：池開關開著，工具仍看不到 ADDR_NSDA（{$eB}）——不繼承池的環境");
putenv('ADDR_NSDA'); putenv('ADDR_NSDA_BUDGET');
addr_finish($jobA); addr_finish($jobB);
$jobC = addr_new_job($root);
$rC = addr_run($jobC['dir'], "$scratch/envdump.py", 30);                // 舊的呼叫寫法（收據系統 /receipt/ 用這個）
ok($rC['ok'] && (string)@file_get_contents($jobC['dir'] . '/report/env.txt') === '-|-', '不帶第五個參數＝關（/receipt/ 與舊呼叫不受影響）');
addr_finish($jobC);
// 頁面：測試單勾選只在「資訊部＋主機開關開」時出現
function req_env(string $extra, $email, $page) {
    global $SITE;
    $r = ['page' => "$SITE/$page", 'method' => 'GET', 'get' => [], 'post' => []];
    $env = $extra . ' ITCCRA_TEST_EMAIL=' . escapeshellarg($email) . ' ITCCRA_REQ=' . escapeshellarg(json_encode($r));
    return (string)shell_exec("env $env php " . escapeshellarg(__DIR__ . '/req.php') . ' 2>&1');
}
ok(str_contains(req_env('ADDR_NSDA=1', 'irenek@ccra.org.tw', 'addr/index.php'), 'name="test"'), '資訊部＋開關開：看得到測試單勾選');
ok(str_contains(req_env('ADDR_NSDA=1 ADDR_NSDA_BUDGET=90', 'irenek@ccra.org.tw', 'addr/index.php'), '單次最多約 1.5 分鐘'), '提示的預估時間依主機補判秒數顯示（90 秒→1.5 分鐘）');
ok(!str_contains(req_env('ADDR_NSDA=0', 'irenek@ccra.org.tw', 'addr/index.php'), 'name="test"'), '開關關：資訊部也看不到');
ok(!str_contains(req('irenek@ccra.org.tw', 'addr/index.php'), 'name="test"'), '沒設開關（預設）：看不到');

echo "總期限、提前收尾與殘留程序\n";
// 用 [a]ddrmark 這種寫法：比對字串本身不會出現在 pgrep 外面那層 sh 的命令列，避免數到自己。
// ⚠️ 標記程序不能用 sleep 60 <tag>：GNU sleep 遇到多餘參數會直接結束，殘留檢查會因此永遠通過（10/21 自我檢查抓到）。
function residue(string $tag): int { return (int)trim((string)shell_exec('pgrep -fc ' . escapeshellarg('[a]ddrmark-' . $tag) . ' || true')); }
$tag = 'addrtest' . getmypid();
$probe = proc_open(['python3', '-c', 'import time;time.sleep(60)', "addrmark-$tag-z"], [], $pp); usleep(300000);
ok(residue("$tag-z") === 1, '（自我檢查：殘留偵測看得到真的在跑的程序）');
proc_terminate($probe, 9); proc_close($probe);
file_put_contents("$scratch/slow.py", "import time\ntime.sleep(60)\n");
file_put_contents("$scratch/closer.py", "import os,subprocess,time\nsubprocess.Popen(['python3','-c','import time;time.sleep(60)','addrmark-$tag-a'])\nos.close(1); os.close(2)\ntime.sleep(60)\n");
file_put_contents("$scratch/flood.py", "import subprocess,sys,time\nsubprocess.Popen(['python3','-c','import time;time.sleep(60)','addrmark-$tag-b'])\nsys.stdout.write('y'*20000000); sys.stdout.flush()\ntime.sleep(60)\n");
file_put_contents("$scratch/slowzip.py", "import subprocess,time\nsubprocess.Popen(['python3','-c','import time;time.sleep(60)','addrmark-$tag-c'])\ntime.sleep(60)\n");
$job = addr_new_job($root);
$t0 = microtime(true); $r = addr_run($job['dir'], "$scratch/slow.py", 2); $dt = microtime(true) - $t0;
ok($r['ok'] === false && str_contains($r['err'], '5 分鐘') && $dt < 15, sprintf('整理超過期限被中止（%.1f 秒）', $dt));
$t0 = microtime(true); $r = addr_run($job['dir'], "$scratch/closer.py", 3); $dt = microtime(true) - $t0;
ok($r['ok'] === false && $dt >= 2.5 && $dt < 15, sprintf('關掉兩個輸出後繼續跑：不提前收尾，等到期限（%.1f 秒）', $dt));
ok(residue("$tag-a") === 0, '…返回後子程序（含孫程序）都已結束');
$t0 = microtime(true); $r = addr_run($job['dir'], "$scratch/flood.py", 3); $dt = microtime(true) - $t0;
ok($r['ok'] === false && $dt < 15, sprintf('輸出 20MB 後掛住：期限內收尾（%.1f 秒）', $dt));
ok(residue("$tag-b") === 0, '…返回後沒有殘留程序');
addr_finish($job);
$job = addr_new_job($root);
fake_xlsx($job['dir'] . '/data/01_測試.xlsx', ['收據號碼', '地址'], [['T1', '台北市大直街1號']]);
$t0 = microtime(true); $r = addr_run($job['dir'], ADDR_TOOL, 12, "$scratch/slowzip.py"); $dt = microtime(true) - $t0;
ok($r['ok'] === false && str_contains($r['err'], '5 分鐘') && $dt < 25, sprintf('打包階段逾時也被中止（%.1f 秒）', $dt));
ok(residue("$tag-c") === 0, '…打包的子程序沒有殘留');
addr_finish($job);

echo "補清（被殺留下的工單）\n";
$old = addr_new_job($root);                  // 模擬 worker 被殺：鎖釋放、資料夾還在
fake_xlsx($old['dir'] . '/data/01_x.xlsx', ['收據號碼'], [['T9']]);
flock($old['lock'], LOCK_UN); fclose($old['lock']);
$busy = addr_new_job($root);                 // 仍在處理中：鎖還握著
$young = addr_new_job($root);                // 剛建立、沒人用
flock($young['lock'], LOCK_UN); fclose($young['lock']);
foreach ([$old['dir'], $busy['dir']] as $d) touch($d, time() - 3600);
@mkdir("$root/not-a-job", 0700); touch("$root/not-a-job", time() - 3600);
[$del, $failed] = addr_sweep($root, ADDR_MAX_AGE, null, []);
ok($del === 1 && $failed === [] && !is_dir($old['dir']), '超過 30 分鐘、沒人在用的工單被刪');
ok(is_dir($busy['dir']), '還握著鎖的工單不刪');
ok(is_dir($young['dir']), '未滿 30 分鐘的不刪');
ok(is_dir("$root/not-a-job"), '不是工單格式的資料夾不碰');
addr_finish($busy); addr_cleanup($young['dir']); @rmdir("$root/not-a-job");
$lk = addr_new_job($root); flock($lk['lock'], LOCK_UN); fclose($lk['lock']);
unlink($lk['dir'] . '/.lock'); mkdir($lk['dir'] . '/.lock'); touch($lk['dir'], time() - 3600);   // 鎖檔開不了
[$del, $failed] = addr_sweep($root, ADDR_MAX_AGE, null, []);
ok($del === 0 && count($failed) === 1 && str_starts_with($failed[0], 'lock ') && is_dir($lk['dir']), '工單鎖開不了：不刪、回報失敗');
rmdir($lk['dir'] . '/.lock'); addr_cleanup($lk['dir']);
chmod($root, 0000);
[$del, $failed] = addr_sweep($root, ADDR_MAX_AGE, null, []);
chmod($root, 0700);
ok($failed && str_starts_with($failed[0], 'scan '), '補清讀不到根目錄：回報失敗，不當成功');
// 專用上傳暫存（.upload／.nginx-body）：只清滿 30 分鐘、沒人開著的；其他地方一律不碰
$sp = "$root/.upload"; mkdir($sp, 0700, true);
$sibling = "$root-other"; mkdir($sibling, 0700, true);                       // 模擬其他功能的暫存（不在清單內）
file_put_contents("$sp/phpOLD", 'x'); touch("$sp/phpOLD", time() - 3600);
file_put_contents("$sp/phpNEW", 'x');
file_put_contents("$sp/phpBUSY", 'x'); touch("$sp/phpBUSY", time() - 3600);
$busyfh = fopen("$sp/phpBUSY", 'r');                                         // 仍被開著的舊檔
file_put_contents("$sibling/phpOLD", 'x'); touch("$sibling/phpOLD", time() - 3600);
[$del, $failed] = addr_sweep($root, ADDR_MAX_AGE, null, ['.upload']);
ok(!file_exists("$sp/phpOLD") && $failed === [], '專用暫存：滿 30 分鐘、沒人開著的被清');
ok(file_exists("$sp/phpNEW"), '專用暫存：未滿 30 分鐘的保留');
ok(file_exists("$sp/phpBUSY"), '專用暫存：仍被程序開著的舊檔保留');
ok(file_exists("$sibling/phpOLD"), '不在清單內的其他暫存（其他功能）不碰');
fclose($busyfh);
chmod($sp, 0000);
[$del, $failed] = addr_sweep($root, ADDR_MAX_AGE, null, ['.upload']);
chmod($sp, 0700);
ok(in_array("scan $sp", $failed, true), '專用暫存目錄讀不到：列入失敗（會告警），不當成沒東西');
addr_cleanup($sp); addr_cleanup($sibling);

echo "使用中判斷（跨程序、看不到的情況）\n";
$sp = "$root/.upload"; mkdir($sp, 0700, true);
file_put_contents("$sp/phpHELD", 'x'); touch("$sp/phpHELD", time() - 3600);
// 另一個程序開著舊檔（不是測試程序自己）
$holder = proc_open(['python3', '-c', 'import sys,time; f=open(sys.argv[1]); time.sleep(30)', "$sp/phpHELD"], [], $hp); usleep(500000);
ok(addr_in_use("$sp/phpHELD") === 'busy', '另一個程序開著 → busy');
[$del, $failed] = addr_sweep($root, ADDR_MAX_AGE, null, ['.upload']);
ok(file_exists("$sp/phpHELD"), '…補清時保留');
proc_terminate($holder, 9); proc_close($holder); usleep(300000);
ok(addr_in_use("$sp/phpHELD") === 'free', '持有的程序結束後 → free');
// 假的 /proc：我們自己的程序 fd 讀不到 → unknown；別人的程序 fd 讀不到 → 略過
$fp = "$scratch/fakeproc"; mkdir("$fp/111/fd", 0700, true); mkdir("$fp/222/fd", 0700, true); mkdir("$fp/333/fd", 0700, true);
symlink(realpath("$sp/phpHELD"), "$fp/333/fd/9");                         // 333 確實開著（測 busy 能被看見）
chmod("$fp/111/fd", 0000); chmod("$fp/222/fd", 0000);
$me = posix_geteuid();
$uidOf = fn($d) => str_ends_with($d, '/222') ? 0 : $me;                   // 222 假裝是 root 的程序
ok(addr_in_use("$sp/phpHELD", $fp, $uidOf) === 'busy', '假 /proc：有人開著時看得到（busy 優先）');
unlink("$fp/333/fd/9");
ok(addr_in_use("$sp/phpHELD", $fp, $uidOf) === 'unknown', '假 /proc：自己的程序 fd 讀不到 → unknown（不當沒人用）');
$uidOnlyRoot = fn($d) => str_ends_with($d, '/111') || str_ends_with($d, '/222') ? 0 : $me;
ok(addr_in_use("$sp/phpHELD", $fp, $uidOnlyRoot) === 'free', '假 /proc：讀不到的都是別人的程序 → 略過，不永遠擋住');
chmod("$fp/111/fd", 0000);
$cmdOther = fn($d) => "php-fpm: pool it-ccra\0\0";
$cmdMine  = fn($d) => "php-fpm: pool it-ccra-addr\0\0";
$cmdNone  = fn($d) => false;
$only111 = fn($d) => str_ends_with($d, '/222') ? 0 : $me;
chmod("$fp/222/fd", 0700);
ok(addr_in_use("$sp/phpHELD", $fp, $only111, $cmdOther) === 'free', '讀不到 fd 的是其他 PHP 池的 worker → 略過');
ok(addr_in_use("$sp/phpHELD", $fp, $only111, $cmdMine) === 'unknown', '讀不到 fd 的是 /addr/ 本池 worker → unknown');
ok(addr_in_use("$sp/phpHELD", $fp, $only111, $cmdNone) === 'unknown', '連命令列都讀不到 → unknown');
// 10/22 偶發 unknown 的候選來源：其他池剛 fork 出、還沒改名的 worker 仍顯示 master 的命令列
$cmdMaster = fn($d) => "php-fpm: master process (/etc/php/8.3/fpm/php-fpm.conf)\0";
ok(addr_in_use("$sp/phpHELD", $fp, $only111, $cmdMaster, $why) === 'unknown', '讀不到 fd 且命令列還是 master（剛 fork）→ unknown');
ok(count($why) === 1 && str_contains($why[0], 'cmd=fpm-master') && !str_contains($why[0], '/etc/'), '…記下原因（類別，不記命令列原文）');
$calls = 0;
$cmdForking = function ($d) use (&$calls) { return ++$calls === 1 ? "php-fpm: master process\0" : "php-fpm: pool it-ccra\0"; };
ok(addr_in_use_settled("$sp/phpHELD", $fp, $only111, $cmdForking, 1000) === 'free', '重掃：第二次看清是其他池 worker → free（有依據才改判）');
ok(addr_in_use_settled("$sp/phpHELD", $fp, $only111, $cmdMine, 1000) === 'unknown', '重掃：仍是本池 worker → 維持 unknown');
chmod("$fp/111/fd", 0700); chmod("$fp/222/fd", 0700);
ok(addr_in_use("$sp/phpHELD", "$scratch/no-such-proc") === 'unknown', '/proc 本身讀不到 → unknown');
addr_cleanup($fp);
addr_cleanup($sp);
@rmdir($root);
ok(!is_dir($root), '測試暫存根目錄清乾淨');
addr_cleanup($scratch);

echo "php-fpm 相容（10/22 實際上傳 500）
";
$src = preg_replace('#//[^
]*#', '', file_get_contents($LIB . '/addr.php'));   // 註解裡提到 SIGTERM 不算
ok(!preg_match('/(?<![A-Z_])SIG(TERM|KILL|INT|HUP)(?![A-Z_])|pcntl_/', $src), 'lib/addr.php 不用 pcntl 常數或函式（php-fpm 沒有 pcntl，命令列測試抓不到）');

echo "$n 項，失敗 $fail\n";
exit($fail ? 1 : 0);
