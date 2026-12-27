<?php
// 備用登入 PLAN 第 2 項（登記的資料層：申請／重寄、確認）測試。用法：php tests/backup_login_reg_test.php <site 目錄> <lib 目錄>
// 對照 PLAN v0.4 第 2 項「驗」逐條：錯碼 5 次作廢（並行只累計到 5）、過期作廢、重寄（同本人同址不被自己擋、舊碼失效、新碼只能用一次、
// 期限一起重設、原期限過後別人仍不能占用）、A 的碼不能確認 B 或另一個信箱、兩人並行申請同一信箱只成立一筆、到期後別人可申請。
// 交錯（確認讀完狀態後另一交易停權並先提交）、重寄頻率（60 秒一次、每小時 5 次，按帳號）見後段（大沈 12/26 審查）。
// 只碰 backup_login_test；並行項目用 backup_login_reg_worker.php 另開行程（各自連線）。
$LIB = $argv[2];
putenv('ITCCRA_TEST_DB=1');
$SECRET = str_repeat('k', 16) . bin2hex(random_bytes(16));
putenv('BACKUP_LOGIN_TEST_SECRET=' . $SECRET);
require $LIB . '/backup_login.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }

$d = itdb(BACKUP_LOGIN_SCHEMA);
$schema = (string)$d->query('SELECT current_schema()')->fetchColumn();
if (!str_ends_with($schema, '_test')) { echo "❌ 不在測試 schema（{$schema}），停止\n"; exit(2); }
backup_login_migrate($d);
$reset = function () use ($d) { if ($d->query("SELECT to_regclass('code_send') IS NOT NULL")->fetchColumn()) $d->exec('DELETE FROM code_send'); $d->exec('DELETE FROM notify_event'); $d->exec('DELETE FROM audit'); $d->exec('DELETE FROM email_claim'); $d->exec('DELETE FROM pending'); $d->exec('DELETE FROM reg'); };
$one = function (string $sql, array $a = []) use ($d) { $s = $d->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
// 重寄頻率限制（60 秒一次、每小時 5 次）有自己的段落測；其他段落每次申請前先把此前的寄送紀錄推到 2 小時前，不受頻率限制干擾
$cool = function () use ($d) { if ($d->query("SELECT to_regclass('code_send') IS NOT NULL")->fetchColumn()) $d->exec("UPDATE code_send SET ts = ts - interval '2 hours'"); };
$raw = fn(string $u, string $e) => backup_login_request_code($d, $u, $e, $SECRET);
$req = function (string $u, string $e) use ($cool, $raw) { $cool(); return $raw($u, $e); };
$cfm = fn(string $u, string $c) => backup_login_confirm($d, $u, $c, $SECRET);
$expire = function (string $upn) use ($d) {   // 模擬時間過了：把此人的待確認與占用期限改成已過
    $d->prepare("UPDATE pending SET expires = now() - interval '1 second' WHERE upn = ?")->execute([$upn]);
    $d->prepare("UPDATE email_claim SET expires = now() - interval '1 second' WHERE upn = ? AND kind = 'pending'")->execute([$upn]);
};
$wrongOf = fn(string $c) => sprintf('%06d', ((int)$c + 1) % 1000000);
/** 同時開多個工人行程，約定 1.5 秒後一起送出；回傳各自的結果陣列。 */
function par(array $jobs): array {
    global $LIB;
    $start = sprintf('%.3f', microtime(true) + 1.5); $procs = [];
    foreach ($jobs as $j) {
        $p = proc_open(array_merge([PHP_BINARY, __DIR__ . '/backup_login_reg_worker.php', $LIB, $start], $j), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[] = [$p, $pipes];
    }
    $out = [];
    foreach ($procs as [$p, $pipes]) { $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); proc_close($p); $out[] = json_decode($o, true) ?? ['ok' => false, 'reason' => 'bad_output:' . substr($o . $e, 0, 120)]; }
    return $out;
}
$A = 'tester.a@ccra.example'; $B = 'tester.b@ccra.example';
$X = 'x.private@example.org'; $Y = 'y.private@example.org'; $Z = 'z.private@example.org';

echo "前置檢查\n";
$e = null; try { backup_login_code_hash('short', $A, $X, '123456'); } catch (InvalidArgumentException $ex) { $e = $ex; }
ok($e !== null, '密鑰短於 32 字元 → 例外');
$e = null; try { $req($A, "x@example.org\nBcc: y@evil.example"); } catch (InvalidArgumentException $ex) { $e = $ex; }
ok($e !== null && !str_contains($e->getMessage(), 'evil'), '信箱含換行 → 例外（不寫入，訊息不含原文）');
ok((int)$one('SELECT count(*) FROM pending') === 0, '格式不符沒有留下任何待確認');

echo "申請與確認\n";
$reset();
$r = $req(' Tester.A@CCRA.example ', 'X.Private@Example.org');
ok($r['ok'] && preg_match('/^[0-9]{6}$/', $r['code']) && !$r['resent'], '申請成功，回 6 位數確認碼（帳號、信箱自動轉小寫）');
$code = $r['code'];
ok($one('SELECT new_email FROM pending WHERE upn = ?', [$A]) === $X && (int)$one('SELECT attempts FROM pending WHERE upn = ?', [$A]) === 0, '待確認寫入，attempts 0');
ok($one("SELECT upn FROM email_claim WHERE email = ? AND kind = 'pending'", [$X]) === $A, '信箱占用寫入（pending）');
ok((bool)$one("SELECT p.expires = c.expires FROM pending p JOIN email_claim c ON c.email = p.new_email WHERE p.upn = ?", [$A]), '待確認與占用期限相同');
$mins = (float)$one("SELECT extract(epoch FROM expires - now()) / 60 FROM pending WHERE upn = ?", [$A]);
ok($mins > 9.9 && $mins <= 10.0, '期限 10 分鐘');
ok($one('SELECT code_hash FROM pending WHERE upn = ?', [$A]) === backup_login_code_hash($SECRET, $A, $X, $code), '只存 HMAC（綁帳號＋信箱＋碼）');
ok((int)$one("SELECT count(*) FROM pending WHERE code_hash LIKE '%' || ? || '%'", [$code]) === 0, '資料庫不存確認碼原文');
ok($cfm($A, 'abc') === ['ok' => false, 'reason' => 'bad_code'] && (int)$one('SELECT attempts FROM pending WHERE upn = ?', [$A]) === 0, '非 6 位數字 → bad_code，不計次');
$r = $cfm($A, " $code ");
ok($r === ['ok' => true, 'version' => 1], '正確碼（頭尾空格可）→ 登記成功 version 1');
ok($one('SELECT private_email FROM reg WHERE upn = ?', [$A]) === $X && (int)$one('SELECT synced_version FROM reg WHERE upn = ?', [$A]) === 0 && $one('SELECT status FROM reg WHERE upn = ?', [$A]) === 'active', 'reg 寫入：信箱、status active、synced_version 0（等同步）');
ok($one('SELECT kind FROM email_claim WHERE email = ?', [$X]) === 'active' && $one('SELECT expires FROM email_claim WHERE email = ?', [$X]) === null && (int)$one('SELECT count(*) FROM pending') === 0, '占用轉 active、待確認刪除');
ok($cfm($A, $code) === ['ok' => false, 'reason' => 'no_pending'], '同一個碼再送一次 → 拒（只能用一次）');
ok($req($A, $X) === ['ok' => false, 'reason' => 'same'], '再申請自己目前的信箱 → same');
ok($req($B, $X) === ['ok' => false, 'reason' => 'in_use'], '別人申請已生效的信箱 → in_use');

echo "換信箱\n";
$r = $req($A, $Y); $code = $r['code'];
ok($r['ok'] && $one('SELECT private_email FROM reg WHERE upn = ?', [$A]) === $X, '申請新信箱：確認前舊信箱照舊生效');
ok($req($B, $Y) === ['ok' => false, 'reason' => 'in_use'], '待確認中的信箱別人不能申請');
$r = $cfm($A, $code);
ok($r === ['ok' => true, 'version' => 2] && $one('SELECT private_email FROM reg WHERE upn = ?', [$A]) === $Y, '確認後 reg 換新信箱、version 2');
ok($d->query("SELECT kind || ':' || email FROM email_claim WHERE upn = '$A' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) === ['active:' . $Y], '只剩新信箱一筆 active，舊信箱占用已釋放');
ok($req($B, $X)['ok'] === true, '舊信箱放出後別人可以申請');

echo "錯碼 5 次作廢、重寄\n";
$reset();
$code = $req($A, $X)['code']; $bad = $wrongOf($code);
$lefts = []; for ($i = 0; $i < 5; $i++) $lefts[] = $cfm($A, $bad)['left'] ?? null;
ok($lefts === [4, 3, 2, 1, 0], '錯 5 次，剩餘次數 4→0');
ok($cfm($A, $code) === ['ok' => false, 'reason' => 'locked'], '第 6 次就算碼對也拒（locked）');
ok((int)$one('SELECT attempts FROM pending WHERE upn = ?', [$A]) === 5, 'attempts 停在 5');
$r = $req($A, $X);
ok($r['ok'] && $r['resent'] === true, '同本人同址重寄：不被自己的占用擋下');
ok((int)$one('SELECT attempts FROM pending WHERE upn = ?', [$A]) === 0 && (int)$one("SELECT count(*) FROM email_claim WHERE upn = ?", [$A]) === 1, '重寄後 attempts 歸 0、占用仍只有一筆');
$new = $r['code'];
if ($new !== $code) ok(($cfm($A, $code)['reason'] ?? '') === 'wrong', '重寄後舊碼無效');
else ok(true, '（新舊碼碰巧相同，略過舊碼檢查）');
ok($cfm($A, $new) === ['ok' => true, 'version' => 1], '新碼可確認');
ok($cfm($A, $new) === ['ok' => false, 'reason' => 'no_pending'], '新碼也只能用一次');

echo "過期\n";
$reset();
$code = $req($A, $X)['code'];
$expire($A);
ok($cfm($A, $code) === ['ok' => false, 'reason' => 'expired'], '過期 → expired');
ok($req($B, $X)['ok'] === true, '過期的占用會被清掉，別人可以申請');
ok((int)$one('SELECT count(*) FROM pending WHERE upn = ?', [$A]) === 0, 'A 過期的待確認已刪除');

echo "原到期前重寄，過了原期限再驗\n";
$reset();
$req($A, $X);
$d->prepare("UPDATE pending SET expires = now() + interval '1 second' WHERE upn = ?")->execute([$A]);
$d->prepare("UPDATE email_claim SET expires = now() + interval '1 second' WHERE upn = ?")->execute([$A]);
$new = $req($A, $X)['code'];
ok((bool)$one("SELECT p.expires = c.expires AND p.expires > now() + interval '9 minutes' FROM pending p JOIN email_claim c ON c.email = p.new_email WHERE p.upn = ?", [$A]), '重寄同時更新兩邊期限（相同、約 10 分鐘後）');
sleep(2);
ok($req($B, $X) === ['ok' => false, 'reason' => 'in_use'], '過了原期限，別人仍不能占用');
ok($cfm($A, $new) === ['ok' => true, 'version' => 1], '過了原期限，新碼仍可確認');

echo "確認碼綁本人＋信箱\n";
$reset();
$ca = $req($A, $X)['code']; $cb = $req($B, $Y)['code'];
if ($ca !== $cb) ok(($cfm($B, $ca)['reason'] ?? '') === 'wrong', 'A 的碼不能確認 B');
else ok(true, '（兩碼碰巧相同，略過）');
$cz = $req($A, $Z)['code'];
ok($one('SELECT new_email FROM pending WHERE upn = ?', [$A]) === $Z && (int)$one('SELECT count(*) FROM email_claim WHERE email = ?', [$X]) === 0, 'A 改申請另一個信箱：覆蓋待確認、釋放原信箱占用');
if ($ca !== $cz) ok(($cfm($A, $ca)['reason'] ?? '') === 'wrong', '原信箱的碼不能確認新信箱');
else ok(true, '（兩碼碰巧相同，略過）');
ok($req($B, $X)['ok'] === true, '被釋放的信箱別人可以申請');

echo "暫停／離職\n";
$reset();
$code = $req($A, $X)['code']; $cfm($A, $code);
$code = $req($A, $Y)['code'];
$d->prepare("UPDATE reg SET status = 'paused' WHERE upn = ?")->execute([$A]);
ok($cfm($A, $code) === ['ok' => false, 'reason' => 'not_allowed'], '申請後被暫停 → 確認拒（not_allowed）');
ok($req($A, $Z) === ['ok' => false, 'reason' => 'not_allowed'], '暫停中不能申請');
$d->prepare("UPDATE reg SET status = 'left', left_at = now() WHERE upn = ?")->execute([$A]);
ok($req($A, $Z) === ['ok' => false, 'reason' => 'not_allowed'], '離職不能申請');
ok($one('SELECT private_email FROM reg WHERE upn = ?', [$A]) === $X, '信箱沒有被改');

echo "稽核\n";
$acts = $d->query("SELECT action FROM audit WHERE upn = '$A' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
ok($acts === ['request_code', 'confirm', 'request_code'], '申請、確認都記稽核（被拒的不記）：' . implode(',', $acts));
ok((int)$one("SELECT count(*) FROM audit WHERE reason LIKE '%example.org%' OR upn LIKE '%example.org%'") === 0, '稽核不含私人信箱');

echo "並行\n";
$reset();
$res = par([['request', $A, $X], ['request', $B, $X]]);
$okc = count(array_filter($res, fn($r) => $r['ok'] ?? false));
ok($okc === 1 && in_array('in_use', array_column($res, 'reason'), true), '兩個帳號同時申請同一信箱：只成立一筆，另一筆 in_use（' . json_encode($res) . '）');
ok((int)$one('SELECT count(*) FROM email_claim WHERE email = ?', [$X]) === 1 && (int)$one('SELECT count(*) FROM pending WHERE new_email = ?', [$X]) === 1, '占用與待確認各只有一筆');
$reset();
$code = $req($A, $X)['code']; $bad = $wrongOf($code);
$res = par(array_fill(0, 7, ['confirm', $A, $bad]));
$reasons = array_count_values(array_column($res, 'reason'));
ok(($reasons['wrong'] ?? 0) === 5 && ($reasons['locked'] ?? 0) === 2, '7 個錯碼同時送：5 個 wrong、2 個 locked（' . json_encode($reasons) . '）');
ok((int)$one('SELECT attempts FROM pending WHERE upn = ?', [$A]) === 5, '並行後 attempts 正好 5');
ok($cfm($A, $code)['reason'] === 'locked', '之後正確碼也拒');

echo "交錯：確認讀完狀態後，另一交易停權並先提交（停權端不取 advisory lock）\n";
/** 另開一條連線（itdb() 會共用同一條），search_path 同測試 schema。 */
function conn2(string $schema): PDO {
    $c = json_decode((string)file_get_contents(PG_CONF), true);
    $x = new PDO("pgsql:host={$c['host']};dbname={$c['db']}", $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $x->exec("SET search_path TO $schema");
    return $x;
}
/** 背景開一個工人（不等約定時刻），回傳 handle；reap() 收結果。 */
function spawn(array $job) { global $LIB; $p = proc_open(array_merge([PHP_BINARY, __DIR__ . '/backup_login_reg_worker.php', $LIB, '0'], $job), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); return [$p, $pipes]; }
function reap(array $h): array { [$p, $pipes] = $h; $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); proc_close($p); return json_decode($o, true) ?? ['ok' => false, 'reason' => 'bad_output:' . substr($o . $e, 0, 160)]; }
/** 等到有別的連線卡在鎖上（最多 15 秒）。用第二條連線查：交易內查 pg_stat_activity 會拿到同一份快照。 */
function wait_blocked(PDO $c2): bool {
    for ($i = 0; $i < 150; $i++) {
        if ((int)$c2->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND pid <> pg_backend_pid()")->fetchColumn() > 0) return true;
        usleep(100000);
    }
    return false;
}
$W = 'w.private@example.org';
// 做法：主行程先鎖住 A 的 pending 列，讓確認交易「讀完 reg 狀態之後」卡在計次那一步；此時第二條連線停權並提交（lock_timeout 1.5 秒），
// 再放開 pending。合格的結果只有兩種序列：停權等到確認結束才提交（確認成立、之後才停權），或停權先提交而確認回 not_allowed、信箱不動。
$reset();
$c0 = $req($A, $X)['code']; $cfm($A, $c0);
$code = $req($A, $Y)['code'];
$c2 = conn2($schema);
$d->beginTransaction();
$d->prepare('SELECT 1 FROM pending WHERE upn = ? FOR UPDATE')->execute([$A]);
$h = spawn(['confirm', $A, $code]);
$blocked = wait_blocked($c2);
$c2->exec("SET lock_timeout = '1500ms'");
$pauseFirst = true;
try { $c2->prepare("UPDATE reg SET status = 'paused', updated_at = now() WHERE upn = ?")->execute([$A]); } catch (PDOException $e) { $pauseFirst = false; }
$d->rollBack();
$r = reap($h);
$c2->exec('SET lock_timeout = 0');
if (!$pauseFirst) $c2->prepare("UPDATE reg SET status = 'paused', updated_at = now() WHERE upn = ?")->execute([$A]);
ok($blocked, '確認交易已讀完狀態、卡在計次（測試前提成立）');
ok(!($pauseFirst && ($r['ok'] ?? false)), '停權先提交時確認不得成功（停權先提交＝' . ($pauseFirst ? '是' : '否，被列鎖擋到確認結束') . '；確認結果 ' . json_encode($r) . '）');
$em = $one('SELECT private_email FROM reg WHERE upn = ?', [$A]); $ver = (int)$one('SELECT version FROM reg WHERE upn = ?', [$A]);
ok($pauseFirst ? ($em === $X && $ver === 1) : ($em === $Y && $ver === 2 && ($r['ok'] ?? false)), '結果等於某一個先後順序（信箱 ' . ($em === $X ? '舊' : ($em === $Y ? '新' : '?')) . "、version {$ver}）");
ok($one('SELECT status FROM reg WHERE upn = ?', [$A]) === 'paused', '最後狀態是暫停');

// 第一次登記（reg 還沒有這個人）：確認讀到「沒有列」之後，另一交易新增一筆暫停中的 reg 並提交——確認不得改到那一列的信箱
$reset();
$code = $req($A, $X)['code'];
$d->beginTransaction();
$d->prepare('SELECT 1 FROM pending WHERE upn = ? FOR UPDATE')->execute([$A]);
$h = spawn(['confirm', $A, $code]);
$blocked = wait_blocked($c2);
$c2->exec("SET lock_timeout = '1500ms'");
$ins = true;
try { $c2->prepare("INSERT INTO reg (upn, private_email, status) VALUES (?, ?, 'paused')")->execute([$A, $W]); } catch (PDOException $e) { $ins = false; }
$d->rollBack();
$r = reap($h);
$c2->exec('SET lock_timeout = 0');
ok($blocked && $ins, '確認交易卡在計次時，另一交易新增暫停中的登記並提交（測試前提成立）');
ok(($r['reason'] ?? '') === 'not_allowed', '確認回 not_allowed（' . json_encode($r) . '）');
ok($one('SELECT private_email FROM reg WHERE upn = ?', [$A]) === $W && $one('SELECT status FROM reg WHERE upn = ?', [$A]) === 'paused', '暫停中那一列的信箱沒有被改');
ok((int)$one("SELECT count(*) FROM email_claim WHERE upn = ? AND kind = 'active'", [$A]) === 0, '整筆回滾：沒有留下 active 占用');
$c2 = null;

echo "重寄頻率（伺服器端，按帳號：60 秒一次、每小時 5 次）\n";
$shift = function (string $upn, int $sec) use ($d) { $d->prepare("UPDATE code_send SET ts = ts - (? || ' seconds')::interval WHERE upn = ?")->execute([$sec, $upn]); };
$secs = fn(array $r) => isset($r['retry_after']) ? strtotime($r['retry_after']) - time() : null;
$reset(); $cool();
$r = $raw($A, $X);
ok($r['ok'] && ($s = $secs($r)) !== null && $s >= 55 && $s <= 61, '申請成功也回何時可再寄（約 60 秒後；寄信失敗時畫面據此提示）：' . var_export($secs($r), true));
$h1 = $one('SELECT code_hash FROM pending WHERE upn = ?', [$A]);
$r = $raw($A, $X);
ok(($r['ok'] ?? null) === false && ($r['reason'] ?? '') === 'too_soon' && ($s = $secs($r)) !== null && $s >= 50 && $s <= 61, '60 秒內重寄 → too_soon，附何時可重試：' . json_encode(array_diff_key($r, ['code' => 1])));
ok($one('SELECT code_hash FROM pending WHERE upn = ?', [$A]) === $h1 && (int)$one("SELECT count(*) FROM audit WHERE upn = ? AND action = 'resend_code'", [$A]) === 0, '被擋的重寄不換碼、不記稽核');
ok(($raw($A, $Y)['reason'] ?? '') === 'too_soon', '同帳號改申請別的信箱也受同一限制');
ok(($raw($B, $Y)['ok'] ?? false) === true, '別的帳號不受影響');
$shift($A, 61);
$r = $raw($A, $X);
ok(($r['ok'] ?? false) && $r['resent'] === true, '過了 60 秒可以重寄');
for ($i = 3; $i <= 5; $i++) { $shift($A, 61); $r = $raw($A, $X); }
ok(($r['ok'] ?? false) === true && ($s = $secs($r)) !== null && $s > 3000, '一小時內第 5 次可寄，回的可重試時間是最早那次滿 1 小時（約 ' . var_export($secs($r), true) . ' 秒後）');
$shift($A, 61);
$r = $raw($A, $X);
ok(($r['reason'] ?? '') === 'too_soon' && ($s = $secs($r)) !== null && $s >= 3200 && $s <= 3300, '一小時內第 6 次 → too_soon，可重試時間＝最早那次＋1 小時：' . var_export($secs($r), true));
$shift($A, 3600);
ok(($raw($A, $X)['ok'] ?? false) === true, '最早那次滿 1 小時後又可以寄');
$reset(); $cool();
$code = $req($A, $X)['code']; $cfm($A, $code);
ok($raw($A, $X) === ['ok' => false, 'reason' => 'same'], '剛寄過碼，申請自己現有的信箱仍回 same（不被頻率限制蓋掉）');
$reset();
$res = par(array_fill(0, 3, ['request', $A, $X]));
$reasons = array_count_values(array_map(fn($r) => ($r['ok'] ?? false) ? 'ok' : ($r['reason'] ?? '?'), $res));
ok(($reasons['ok'] ?? 0) === 1 && ($reasons['too_soon'] ?? 0) === 2, '同帳號 3 個申請同時送：1 個成立、2 個 too_soon（' . json_encode($reasons) . '）');
ok((int)$one('SELECT count(*) FROM code_send WHERE upn = ?', [$A]) === 1, '寄送紀錄只有一筆');

$reset();
echo $fail ? "❌ backup_login_reg_test：$fail / $n 項失敗\n" : "✅ backup_login_reg_test：$n 項全部通過\n";
exit($fail ? 1 : 0);
