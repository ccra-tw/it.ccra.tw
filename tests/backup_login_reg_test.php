<?php
// 備用登入 PLAN 第 2 項（登記的資料層：申請／重寄、確認）測試。用法：php tests/backup_login_reg_test.php <site 目錄> <lib 目錄>
// 對照 PLAN v0.4 第 2 項「驗」逐條：錯碼 5 次作廢（並行只累計到 5）、過期作廢、重寄（同本人同址不被自己擋、舊碼失效、新碼只能用一次、
// 期限一起重設、原期限過後別人仍不能占用）、A 的碼不能確認 B 或另一個信箱、兩人並行申請同一信箱只成立一筆、到期後別人可申請。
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
$reset = function () use ($d) { $d->exec('DELETE FROM notify_event'); $d->exec('DELETE FROM audit'); $d->exec('DELETE FROM email_claim'); $d->exec('DELETE FROM pending'); $d->exec('DELETE FROM reg'); };
$one = function (string $sql, array $a = []) use ($d) { $s = $d->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$req = fn(string $u, string $e) => backup_login_request_code($d, $u, $e, $SECRET);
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

$reset();
echo $fail ? "❌ backup_login_reg_test：$fail / $n 項失敗\n" : "✅ backup_login_reg_test：$n 項全部通過\n";
exit($fail ? 1 : 0);
