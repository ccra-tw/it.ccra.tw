<?php
// 備用登入資料表（PLAN 第 1 項）測試。用法：php tests/backup_login_test.php <site 目錄> <lib 目錄>
// 驗：migration 可重跑（重跑不掉資料、不報錯）；email_claim 主鍵擋重複；各 CHECK／UNIQUE 約定都擋得住。
// 只碰 backup_login_test（命令列＋ITCCRA_TEST_DB=1）；開頭確認 schema 名稱結尾是 _test 才動手。
$LIB = $argv[2];
putenv('ITCCRA_TEST_DB=1');
require $LIB . '/backup_login.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
/** 執行一句 SQL，回傳 SQLSTATE（成功回 null）；用 SAVEPOINT 包，失敗不影響外層交易。 */
function sqlstate(PDO $d, string $sql, array $args = []): ?string {
    $d->exec('SAVEPOINT t');
    try { $d->prepare($sql)->execute($args); $d->exec('RELEASE SAVEPOINT t'); return null; }
    catch (PDOException $e) { $d->exec('ROLLBACK TO SAVEPOINT t'); return (string)$e->getCode(); }
}
const TABLES = ['reg', 'pending', 'email_claim', 'audit', 'notify_event', 'notify_delivery'];

$d = itdb(BACKUP_LOGIN_SCHEMA);
$schema = (string)$d->query('SELECT current_schema()')->fetchColumn();
if (!str_ends_with($schema, '_test')) { echo "❌ 不在測試 schema（{$schema}），停止\n"; exit(2); }

echo "從零建表（{$schema}）\n";
$d->exec('DROP TABLE IF EXISTS notify_delivery, notify_event, audit, email_claim, pending, reg CASCADE');
backup_login_migrate($d);
$have = $d->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
ok(array_values(array_intersect(TABLES, $have)) === TABLES, '六張表都建好：' . implode('、', TABLES));
$cols = itdb_cols($d, 'reg');
$want = ['upn', 'private_email', 'version', 'synced_version', 'synced_at', 'status', 'confirmed_at', 'updated_at', 'm365_ok_at', 'm365_ever_ok', 'left_at'];
ok(!array_diff($want, $cols), 'reg 欄位齊（PLAN 第 1 項列的 11 欄）');
ok(!array_diff(['upn', 'new_email', 'code_hash', 'expires', 'attempts', 'issued_at'], itdb_cols($d, 'pending')), 'pending 欄位齊');
ok(!array_diff(['email', 'upn', 'kind', 'expires'], itdb_cols($d, 'email_claim')), 'email_claim 欄位齊');
ok(!array_diff(['id', 'ts', 'actor', 'via', 'action', 'upn', 'reason'], itdb_cols($d, 'audit')), 'audit 欄位齊');
ok(!array_diff(['event_id', 'kind', 'upn', 'created_at'], itdb_cols($d, 'notify_event')), 'notify_event 欄位齊');
ok(!array_diff(['event_id', 'destination', 'status', 'attempts', 'next_try', 'delivered_at', 'overdue_alerted'], itdb_cols($d, 'notify_delivery')), 'notify_delivery 欄位齊');

echo "重跑 migration\n";
$A = 'tester.a@ccra.example'; $B = 'tester.b@ccra.example';
$d->prepare("INSERT INTO reg (upn, private_email) VALUES (?, ?)")->execute([$A, 'a.private@example.org']);
$d->prepare("INSERT INTO email_claim (email, upn, kind) VALUES (?, ?, 'active')")->execute(['a.private@example.org', $A]);
$snapshot = fn() => $d->query("SELECT table_name || '.' || column_name || ':' || data_type FROM information_schema.columns WHERE table_schema = current_schema() ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$before = $snapshot();
$err = null;
try { backup_login_migrate($d); backup_login_migrate($d); } catch (Throwable $e) { $err = $e->getMessage(); }
ok($err === null, '連跑兩次不報錯' . ($err ? "：$err" : ''));
ok($snapshot() === $before, '重跑後欄位與型別不變');
ok((int)$d->query('SELECT count(*) FROM reg')->fetchColumn() === 1 && (int)$d->query('SELECT count(*) FROM email_claim')->fetchColumn() === 1, '重跑不動既有資料');
ok(!$d->inTransaction(), 'migration 結束後沒有殘留交易');
backup_login_db(); backup_login_db();
ok(true, 'backup_login_db() 取兩次正常');

echo "寫入前格式驗證（backup_login_clean_address，大沈 12/24）\n";
ok(backup_login_clean_address('A.Private@Example.org') === 'a.private@example.org', '正常信箱轉小寫');
ok(backup_login_clean_address('  a@example.org ') === 'a@example.org', '頭尾一般空格去掉');
$bad = [
    "a@example.org\t" => '結尾 Tab', "\ta@example.org" => '開頭 Tab', "a\t@example.org" => '中間 Tab',
    "a@example.org\n" => '結尾 LF', "a@example.org\r\n" => '結尾 CRLF', "a@exa\rmple.org" => '中間 CR',
    "a@example.org\nBcc: x@evil.example" => '換行接標頭（標頭注入）', "a@example.org\0" => 'NUL',
    "a@example.org\x0b" => '垂直定位 VT', "a@example.org\x7f" => 'DEL', "a@example.org\u{3000}" => '全形空白',
    "a@example.org\u{a0}" => '不換行空白 NBSP', "a@example.org\u{200b}" => '零寬空白', "a b@example.org" => '中間一般空格',
    "a@例子.org" => '非 ASCII 網域', '' => '空字串', '   ' => '只有空格', 'not-an-email' => '沒有 @', 'a@@example.org' => '兩個 @',
    '@example.org' => '@ 前空', 'a@' => '@ 後空', 'a@localhost' => '網域沒有點', 'a@.example.org' => '網域點開頭',
    'a@example.org.' => '網域點結尾', 'a@example..org' => '網域連續點', str_repeat('a', 250) . '@x.org' => '超過 254 字',
];
foreach ($bad as $in => $why) ok(backup_login_clean_address((string)$in) === null, "拒收：$why");
$thrown = null; try { backup_login_require_address("a@example.org\n"); } catch (InvalidArgumentException $e) { $thrown = $e->getMessage(); }
ok($thrown !== null && !str_contains($thrown, "\n") && !str_contains($thrown, 'example'), 'require 版丟例外，訊息不含輸入原文');

$d->beginTransaction();   // 以下約束測試全在一個交易裡，最後回滾

echo "資料表層也擋控制字元（寫入端漏驗時的最後一道）\n";
foreach (["b@example.org\t" => 'Tab', "b@example.org\n" => 'LF', "b@exa\rmple.org" => 'CR', "b@example.org\x0b" => 'VT',
          "b@example.org\u{3000}" => '全形空白', "b@例子.org" => '非 ASCII', 'b@@example.org' => '兩個 @'] as $em => $why) {
    ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind) VALUES (?, ?, 'active')", [$em, $B]) === '23514', "email_claim 信箱含$why → 23514");
}
ok(sqlstate($d, "INSERT INTO reg (upn, private_email) VALUES (?, 'x@example.org')", ["tester.b@ccra.example\n"]) === '23514', 'reg upn 結尾換行 → 23514');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email) VALUES (?, ?)", [$B, "x@example.org\t"]) === '23514', 'reg 私人信箱結尾 Tab → 23514');
ok(sqlstate($d, "INSERT INTO pending (upn, new_email, code_hash, expires) VALUES (?, ?, ?, now())", [$B, "x\n@example.org", str_repeat('0', 64)]) === '23514', 'pending 新信箱含換行 → 23514');

echo "email_claim 占用\n";
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind, expires) VALUES ('a.private@example.org', ?, 'pending', now() + interval '15 minutes')", [$B]) === '23505', '別人占同一信箱（主鍵）→ 23505');
$s = $d->prepare("INSERT INTO email_claim (email, upn, kind, expires) VALUES ('a.private@example.org', ?, 'pending', now() + interval '15 minutes') ON CONFLICT DO NOTHING");
$s->execute([$B]);
ok($s->rowCount() === 0, 'ON CONFLICT DO NOTHING：沒插入（rowCount 0，PLAN 第 2 項靠這個判斷「被搶先」）');
ok((string)$d->query("SELECT upn FROM email_claim WHERE email = 'a.private@example.org'")->fetchColumn() === $A, '占用者仍是原本的人');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind) VALUES ('A.Private@Example.org', ?, 'active')", [$B]) === '23514', '大寫信箱被擋（不能用大小寫繞過主鍵）→ 23514');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind) VALUES (' b@example.org', ?, 'active')", [$B]) === '23514', '帶空白的信箱被擋 → 23514');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind) VALUES ('a2@example.org', ?, 'active')", [$A]) === '23505', '同一人第二筆 active 占用 → 23505（UNIQUE upn, kind）');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind) VALUES ('b@example.org', ?, 'pending')", [$B]) === '23514', 'pending 沒有到期時間 → 23514');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind, expires) VALUES ('b@example.org', ?, 'active', now())", [$B]) === '23514', 'active 帶到期時間 → 23514');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind) VALUES ('b@example.org', ?, 'other')", [$B]) === '23514', 'kind 亂寫 → 23514');
ok(sqlstate($d, "INSERT INTO email_claim (email, upn, kind, expires) VALUES ('b@example.org', ?, 'pending', now() + interval '15 minutes')", [$A]) === null, '同一人一筆 active＋一筆 pending 可以並存（改址中）');

echo "reg\n";
ok(sqlstate($d, "INSERT INTO reg (upn, private_email) VALUES (?, 'a.private@example.org')", [$B]) === '23505', 'reg 同一私人信箱兩人 → 23505');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email) VALUES ('Tester.B@ccra.example', 'x@example.org')") === '23514', 'upn 大寫 → 23514');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email) VALUES (?, 'not-an-email')", [$B]) === '23514', '信箱沒有 @ → 23514');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email, status) VALUES (?, 'x@example.org', 'gone')", [$B]) === '23514', 'status 只能 active／paused／left');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email, status) VALUES (?, 'x@example.org', 'left')", [$B]) === '23514', 'left 沒有 left_at → 23514');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email, left_at) VALUES (?, 'x@example.org', now())", [$B]) === '23514', '非 left 卻有 left_at → 23514');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email, m365_ever_ok) VALUES (?, 'x@example.org', true)", [$B]) === '23514', 'm365_ever_ok 為真卻沒有 m365_ok_at → 23514');
ok(sqlstate($d, "INSERT INTO reg (upn, private_email, version, synced_version) VALUES (?, 'x@example.org', 2, 3)", [$B]) === '23514', 'synced_version 不可大於 version');
$r = $d->query("SELECT version, synced_version, status, m365_ever_ok, m365_ok_at, synced_at FROM reg WHERE upn = '$A'")->fetch(PDO::FETCH_ASSOC);
ok((int)$r['version'] === 1 && (int)$r['synced_version'] === 0 && $r['status'] === 'active' && $r['m365_ever_ok'] === false && $r['m365_ok_at'] === null && $r['synced_at'] === null,
   '預設值：version 1、尚未同步、active、從未查過 M365（站內第 3 項會因此拒絕）');
ok(sqlstate($d, "UPDATE reg SET version = version + 1, private_email = 'a.new@example.org' WHERE upn = ?", [$A]) === null
   && (int)$d->query("SELECT version - synced_version FROM reg WHERE upn = '$A'")->fetchColumn() === 2, '改址 version+1 後 synced_version 落後（同步才補上）');

echo "pending\n";
$h = hash_hmac('sha256', "$B\x00b@example.org\x00123456", 'test-key');
ok(sqlstate($d, "INSERT INTO pending (upn, new_email, code_hash, expires) VALUES (?, 'b@example.org', ?, now() + interval '15 minutes')", [$B, $h]) === null, '正常寫入一筆');
ok(sqlstate($d, "INSERT INTO pending (upn, new_email, code_hash, expires) VALUES (?, 'c@example.org', ?, now())", [$B, $h]) === '23505', '同一人第二筆 pending → 23505（換址要覆蓋，不是新增）');
ok(sqlstate($d, "INSERT INTO pending (upn, new_email, code_hash, expires) VALUES (?, 'c@example.org', '123456', now())", [$A]) === '23514', 'code_hash 不是 64 位十六進位（例如誤存原碼）→ 23514');
ok(sqlstate($d, "UPDATE pending SET attempts = 6 WHERE upn = ?", [$B]) === '23514', 'attempts 超過 5 → 23514');
$s = $d->prepare("UPDATE pending SET attempts = attempts + 1 WHERE upn = ? AND attempts < 5 AND expires > now()");
$hits = 0; for ($i = 0; $i < 7; $i++) { $s->execute([$B]); $hits += $s->rowCount(); }
ok($hits === 5 && (int)$d->query("SELECT attempts FROM pending WHERE upn = '$B'")->fetchColumn() === 5, '條件式計次：連送 7 次只成立 5 次，停在 5');

echo "audit／通知\n";
ok(sqlstate($d, "INSERT INTO audit (actor, via, action, upn, reason) VALUES ('ituncle@ccra.example', 'cli', 'pause', ?, '演練')", [$A]) === null, 'audit 正常寫入');
ok(sqlstate($d, "INSERT INTO audit (actor, via, action) VALUES ('x', 'web', 'pause')") === '23514', 'audit via 只能 main／backup／cli');
ok($d->query("SELECT ts IS NOT NULL AND id > 0 FROM audit ORDER BY id DESC LIMIT 1")->fetchColumn() === true, 'audit 自動帶時間與編號');
$ev = (string)$d->query("INSERT INTO notify_event (kind, upn) VALUES ('register', '$A') RETURNING event_id")->fetchColumn();
ok((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-/', $ev), 'notify_event 自動產生 UUID v4');
$ev2 = (string)$d->query("INSERT INTO notify_event (kind, upn) VALUES ('register', '$A') RETURNING event_id")->fetchColumn();
ok($ev !== $ev2, '同一人同一種事件兩次＝兩個事件（不去重）');
ok(sqlstate($d, "INSERT INTO notify_delivery (event_id, destination) VALUES (?, 'self'), (?, 'it_channel')", [$ev, $ev]) === null, '一個事件對兩個目的地各一筆');
ok(sqlstate($d, "INSERT INTO notify_delivery (event_id, destination) VALUES (?, 'self')", [$ev]) === '23505', '同事件同目的地重複 → 23505');
ok(sqlstate($d, "INSERT INTO notify_delivery (event_id, destination) VALUES ('00000000-0000-4000-8000-000000000000', 'self')") === '23503', '不存在的事件 → 23503');
ok(sqlstate($d, "UPDATE notify_delivery SET status = 'delivered' WHERE event_id = ? AND destination = 'self'", [$ev]) === '23514', '標送達卻沒有 delivered_at → 23514');
ok(sqlstate($d, "UPDATE notify_delivery SET status = 'delivered', delivered_at = now() WHERE event_id = ? AND destination = 'self'", [$ev]) === null
   && (string)$d->query("SELECT status FROM notify_delivery WHERE event_id = '$ev' AND destination = 'it_channel'")->fetchColumn() === 'pending', '一個目的地送達不影響另一個');
$d->exec("DELETE FROM notify_event WHERE event_id = '$ev'");
ok((int)$d->query("SELECT count(*) FROM notify_delivery WHERE event_id = '$ev'")->fetchColumn() === 0, '刪事件連帶刪送達紀錄');

echo "換信箱：同一交易先釋舊 active 再把 pending 轉 active，失敗整筆回滾（schema 層驗證；實際寫入程式在 PLAN 第 2 項）\n";
// 此時 A 有 active a.private@example.org、pending b@example.org（上面「可以並存」那筆）
$claims = fn() => $d->query("SELECT kind || ':' || email FROM email_claim WHERE upn = '$A' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$orig = $claims();
ok($orig === ['active:a.private@example.org', 'pending:b@example.org'], '起始：舊 active＋新 pending');
ok(sqlstate($d, "UPDATE email_claim SET kind = 'active', expires = NULL WHERE upn = ? AND kind = 'pending'", [$A]) === '23505', '順序反了（先轉新再釋舊）→ 23505，不會出現兩筆 active');
$d->exec('SAVEPOINT swap_fail');
$d->prepare("DELETE FROM email_claim WHERE upn = ? AND kind = 'active'")->execute([$A]);
$st = sqlstate($d, "UPDATE email_claim SET kind = 'active' WHERE upn = ? AND kind = 'pending'", [$A]);   // 故意漏清 expires → CHECK 失敗
$d->exec('ROLLBACK TO SAVEPOINT swap_fail');
ok($st === '23514' && $claims() === $orig, '釋舊後轉新失敗 → 整段回滾，舊 active 還在、信箱沒被放出去');
$d->exec('SAVEPOINT swap_ok');
$d->prepare("DELETE FROM email_claim WHERE upn = ? AND kind = 'active'")->execute([$A]);
$st = sqlstate($d, "UPDATE email_claim SET kind = 'active', expires = NULL WHERE upn = ? AND kind = 'pending'", [$A]);
ok($st === null && $claims() === ['active:b@example.org'], '正確順序：只剩新信箱一筆 active');
$d->exec('ROLLBACK TO SAVEPOINT swap_ok');

$d->rollBack();
ok((int)$d->query('SELECT count(*) FROM reg')->fetchColumn() === 1, '約束測試全部回滾，只剩重跑前那一筆');
$d->exec('DELETE FROM email_claim'); $d->exec('DELETE FROM reg');

echo $fail ? "❌ backup_login_test：$fail / $n 項失敗\n" : "✅ backup_login_test：$n 項全部通過\n";
exit($fail ? 1 : 0);
