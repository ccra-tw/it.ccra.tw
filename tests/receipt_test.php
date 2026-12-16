<?php
// 物資捐贈收據系統（lib/receipt.php）測試。純函式在任何機器可跑；配號與資料表要 ITCCRA_TEST_DB=1（寫 receipt_test schema）。
// 用法：php tests/receipt_test.php <lib 目錄> [db]
$LIB = $argv[1] ?? __DIR__ . '/../lib';
require $LIB . '/receipt.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
function throws(callable $f): bool { try { $f(); return false; } catch (Throwable $e) { return true; } }

echo "收據編號格式\n";
ok(rcpt_no('物', '2026-09-14', 1) === '物(115)09140001', '物(115)09140001');
ok(rcpt_no('物', '2026-07-31', 5375) === '物(115)07315375', '業務單位實例 物(115)07315375');
ok(rcpt_no('食', '2027-01-05', 12) === '食(116)01050012', '跨年：116 年');
ok(throws(fn() => rcpt_no('物', '2026-09-14', 0)), '流水號 0 擋下');
ok(throws(fn() => rcpt_no('物', '2026-09-14', 10000)), '流水號 10000 擋下');
ok(throws(fn() => rcpt_no('X', '2026-09-14', 1)), '未知字軌擋下');
ok(rcpt_range_text('物(115)09140001', '物(115)09145089') === '物(115)09140001~5089', '起訖字串與文中報關單號相同寫法');
ok(rcpt_range_text('物(115)09140001', '物(115)09140001') === '物(115)09140001', '只有一張時不加 ~');

echo "網頁測試環境判斷（/receipt-test/）\n";
ok(itdb_web_test('fpm-fcgi', ['ITCCRA_DB_SUFFIX' => '_web']) === true, 'nginx 設了 _web → 測試環境');
ok(itdb_web_test('fpm-fcgi', []) === false, '沒設 → 正式環境');
ok(itdb_web_test('fpm-fcgi', ['HTTP_ITCCRA_DB_SUFFIX' => '_web']) === false, '瀏覽器送同名標頭（變成 HTTP_*）蓋不到');
ok(itdb_web_test('fpm-fcgi', ['ITCCRA_DB_SUFFIX' => '_test']) === false, '值不是 _web 不算（含命令列測試用的 _test）');
ok(itdb_web_test('cli', ['ITCCRA_DB_SUFFIX' => '_web']) === false, '命令列不吃這個值（命令列另用 ITCCRA_TEST_DB）');

echo "民國日期\n";
ok(rcpt_roc_to_date('115/09/14') === '2026-09-14', '115/09/14');
ok(rcpt_roc_to_date('115/9/4') === '2026-09-04', '115/9/4');
ok(rcpt_roc_to_date('1150914') === '2026-09-14', '1150914');
ok(rcpt_roc_to_date('115/02/30') === null, '不存在的日期回 null');
ok(rcpt_roc_to_date('１１５／１１／１８') === '2026-11-18', '全形 １１５／１１／１８');
ok(rcpt_roc_to_date('115年11月18日') === '2026-11-18', '115年11月18日');
ok(rcpt_roc_to_date('民國115年1月8日') === '2026-01-08', '民國115年1月8日');
ok(rcpt_roc_to_date('2026-11-18') === '2026-11-18', '日曆欄位西元 2026-11-18');
ok(rcpt_roc_to_date('2026-02-30') === null, '西元不存在的日期回 null');
ok(rcpt_roc_to_date('') === null, '空白回 null');
ok(rcpt_date_to_roc('2026-09-14') === '115/09/14', '西元轉民國');

if (($argv[2] ?? '') === 'db') {
    putenv('ITCCRA_TEST_DB=1');
    echo "配號（receipt_test schema）\n";
    itdb('receipt')->exec('DROP SCHEMA IF EXISTS receipt_test CASCADE; CREATE SCHEMA receipt_test');   // 測試 schema 每次重建，資料表定義改了也跟得上
    $d = rcpt_db();
    $d->exec('TRUNCATE batch, batch_item, donation, print_log, audit RESTART IDENTITY CASCADE');
    $mk = function (string $wms, string $date, int $rows) use ($d) {
        $d->prepare("INSERT INTO batch (source, track, po_no, in_date, created_by) VALUES ('ibon','物',?,?,'t@x')")->execute([$wms, $date]);
        $id = (int)$d->lastInsertId();
        $s = $d->prepare('INSERT INTO donation (batch_id, row_no, name) VALUES (?,?,?)');
        for ($i = 1; $i <= $rows; $i++) $s->execute([$id, $i, "測試$i"]);
        return $id;
    };
    $a = $mk('T001', '2026-09-14', 3);
    $r = rcpt_assign($d, $a, 't@x');
    ok($r['first'] === '物(115)09140001' && $r['last'] === '物(115)09140003', '第一批 0001～0003');
    $b = $mk('T002', '2026-09-14', 2);
    $r = rcpt_assign($d, $b, 't@x');
    ok($r['first'] === '物(115)09140004' && $r['range'] === '物(115)09140004~0005', '同日第二批接續 0004～0005');
    ok(throws(fn() => rcpt_assign($d, $b, 't@x')), '已配號批次不能重配');
    $c = $mk('T003', '2026-09-15', 1);
    ok(rcpt_assign($d, $c, 't@x')['first'] === '物(115)09150001', '換日從 0001 起');
    $d->exec("UPDATE donation SET void = true WHERE receipt_no = '物(115)09140005'");
    $e = $mk('T004', '2026-09-14', 1);
    ok(rcpt_assign($d, $e, 't@x')['first'] === '物(115)09140006', '作廢號碼不重用');
    $d->exec("UPDATE donation SET order_no = 'ORD-' || row_no || '-' || batch_id");
    $dup = rcpt_dup_orders($d, ['ORD-1-' . $a, 'ORD-9-9', ''], $b);
    ok(isset($dup['ORD-1-' . $a]) && $dup['ORD-1-' . $a][1] === '物(115)09140001' && count($dup) === 1, '訂單編號重複檢查：找得到已開過的、找不到的不列');
    ok(rcpt_dup_orders($d, ['ORD-1-' . $a], $a) === [], '同一批自己不算重複');
    // 12/07 業務單位（B 批）：訂單編號＋字軌判重複——物、食兩個檔的訂單編號會重複，各可開一張
    $d->prepare("INSERT INTO batch (source, track, po_no, in_date, created_by) VALUES ('家庭雲端','食','T006','2026-09-14','t@x')")->execute();
    $g = (int)$d->lastInsertId();
    $d->prepare("INSERT INTO batch_item (batch_id, name, qty, unit) VALUES (?, '測試餐盒', 1, '盒')")->execute([$g]);   // 食字軌要有品名與單位才能配號
    $d->prepare("INSERT INTO donation (batch_id, row_no, name, order_no, product, qty) VALUES (?, 1, '食測試', ?, '測試餐盒', 1)")->execute([$g, 'ORD-1-' . $a]);
    ok(rcpt_dup_orders($d, ['ORD-1-' . $a], $g) === [], '食字軌批次：同訂單編號只在物字軌開過 → 不算重複');
    $r = rcpt_assign($d, $g, 't@x');
    ok($r['first'] === '食(115)09140001', '物字軌已開過的訂單編號，食字軌照樣可配號');
    $gid = (int)$d->query("SELECT id FROM donation WHERE batch_id = $g")->fetchColumn();
    ok(rcpt_order_taken($d, 'ORD-1-' . $a, $gid) === null, '補登訂單編號：只有別的字軌開過 → 不擋');
    $d->prepare("INSERT INTO batch (source, track, po_no, in_date, created_by) VALUES ('家庭雲端','食','T007','2026-09-14','t@x')")->execute();
    $h = (int)$d->lastInsertId();
    $d->prepare("INSERT INTO batch_item (batch_id, name, qty, unit) VALUES (?, '測試餐盒', 1, '盒')")->execute([$h]);
    $d->prepare("INSERT INTO donation (batch_id, row_no, name, order_no, product, qty) VALUES (?, 1, '食測試2', ?, '測試餐盒', 1)")->execute([$h, 'ORD-1-' . $a]);
    $dh = rcpt_dup_orders($d, ['ORD-1-' . $a], $h);
    ok(isset($dh['ORD-1-' . $a]) && $dh['ORD-1-' . $a][1] === '食(115)09140001', '同字軌（食）已開過 → 算重複，指出食字軌那張');
    $hid = (int)$d->query("SELECT id FROM donation WHERE batch_id = $h")->fetchColumn();
    ok(rcpt_order_taken($d, 'ORD-1-' . $a, $hid) === '食(115)09140001', '補登訂單編號：同字軌開過 → 擋下並指出那張');
    ok(throws(fn() => rcpt_assign($d, $h, 't@x')), '同字軌同訂單編號：配號擋下');
    $ok23505 = false;
    try { $d->prepare("UPDATE donation SET receipt_no = '食(115)09140099', seq = 99 WHERE id = ?")->execute([$hid]); }
    catch (PDOException $e) { $ok23505 = ($e->errorInfo[0] ?? '') === '23505'; }
    ok($ok23505, '資料庫唯一索引：同訂單同字軌第二張有效收據被擋（23505）');
    ok($d->query("SELECT count(*) FROM pg_indexes WHERE schemaname = current_schema() AND indexname = 'donation_order_issued'")->fetchColumn() == 0, '舊的全域唯一索引不存在');
    // 12/10 繁英姊：整批套用收據品項（取代 12/08 整批統一填品名）
    $d->prepare("INSERT INTO batch (source, track, po_no, in_date, created_by) VALUES ('企業團體','食','T008','2026-09-20','t@x')")->execute();
    $k = (int)$d->lastInsertId();
    $d->prepare("INSERT INTO batch_item (batch_id, name, qty, unit, receipt_name) VALUES (?, '民生包進貨名', 3, '包', '2026愛無限救助民生包')")->execute([$k]);
    $kit = (int)$d->lastInsertId();
    $d->prepare("INSERT INTO batch_item (batch_id, name, qty, unit) VALUES (?, '餐盒', 5, '盒')")->execute([$k]);
    $box = (int)$d->lastInsertId();
    $ins = $d->prepare("INSERT INTO donation (batch_id, row_no, name, product, qty) VALUES (?,?,?,?,1)");
    $ins->execute([$k, 1, '甲', '']); $ins->execute([$k, 2, '乙', '別的品名']); $ins->execute([$k, 3, '丙', '別的品名']); $ins->execute([$k, 4, '多品項', '舊品項']);
    $rid = fn($n) => (int)$d->query("SELECT id FROM donation WHERE batch_id = $k AND row_no = $n")->fetchColumn();
    $d->prepare("INSERT INTO donation_item (donation_id, product, qty) VALUES (?, '舊品項', 1), (?, '另一項', 2)")->execute([$rid(4), $rid(4)]);
    $state = fn() => $d->query("SELECT string_agg(dn.row_no || ':' || dn.product || '×' || dn.qty || '[' || COALESCE((SELECT string_agg(di.product || '×' || di.qty, ',' ORDER BY di.sort, di.id) FROM donation_item di WHERE di.donation_id = dn.id), '') || ']', '|' ORDER BY dn.row_no) FROM donation dn WHERE dn.batch_id = $k")->fetchColumn();
    $two = [['item' => $kit, 'qty' => '2'], ['item' => $box, 'qty' => '3']];
    $sig = fn() => rcpt_open_sig($d->query("SELECT id, void, receipt_no FROM donation WHERE batch_id = $k")->fetchAll());
    $r = rcpt_bulk_items($d, $k, [$rid(1), $rid(2)], $two, 't@x');
    ok($r['rows'] === 2 && count($r['items']) === 2, '勾選 2 列套 2 個品項：回報 2 列');
    ok($state() === '1:2026愛無限救助民生包×2[2026愛無限救助民生包×2,餐盒×3]|2:2026愛無限救助民生包×2[2026愛無限救助民生包×2,餐盒×3]|3:別的品名×1[]|4:舊品項×1[舊品項×1,另一項×2]', '勾選的列變多品項（品名用收據品名、數量照填的），沒勾的列不動');
    $r = rcpt_bulk_items($d, $k, [$rid(4), $rid(1)], [['item' => $box, 'qty' => '5']], 't@x');
    ok($r['rows'] === 2 && str_starts_with(explode('|', $state())[0], '1:餐盒×5[]') && str_ends_with($state(), '|4:餐盒×5[]'), '只勾一項：多品項的列回到單品項（明細清掉、數量照填的）');
    $r = rcpt_bulk_items($d, $k, null, $two, 't@x', $sig());
    ok($r['rows'] === 4 && substr_count($state(), '[2026愛無限救助民生包×2,餐盒×3]') === 4, '全部列：4 列都套用');
    ok((int)$d->query("SELECT count(*) FROM audit WHERE batch_id = $k AND action = 'bulk_items'")->fetchColumn() === 3, '每次都留稽核紀錄');
    $snap = $state();
    ok(throws(fn() => rcpt_bulk_items($d, $k, [], $two, 't@x')) && $state() === $snap, '勾選的列是空的：擋下');
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(1), 999999], [['item' => $box, 'qty' => '1']], 't@x')) && $state() === $snap, '有一列不在這一批：整個拒絕、什麼都沒改');
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(1)], [['item' => 999999, 'qty' => '1']], 't@x')) && $state() === $snap, '品項不是這一批的進貨明細：擋下');
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(1)], [['item' => $box, 'qty' => '1.5']], 't@x')) && $state() === $snap, '數量是小數：擋下');
    $d->prepare("INSERT INTO batch_item (batch_id, name, qty, unit) VALUES (?, '無單位品', 1, '')")->execute([$k]);
    $noUnit = (int)$d->lastInsertId();
    ok(throws(fn() => rcpt_bulk_items($d, $k, null, [['item' => $noUnit, 'qty' => '1']], 't@x', $sig())) && $state() === $snap, '未填單位的進貨明細：擋下、整批沒改');
    $d->prepare('DELETE FROM batch_item WHERE id = ?')->execute([$noUnit]);
    $d->exec("UPDATE donation SET void = true WHERE id = " . $rid(3));
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(1), $rid(3)], [['item' => $box, 'qty' => '1']], 't@x')) && $state() === $snap, '勾到作廢的列：整個拒絕');
    $r = rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '7']], 't@x', $sig());
    ok($r['rows'] === 3 && str_contains($state(), '3:2026愛無限救助民生包×2[2026愛無限救助民生包×2,餐盒×3]'), '全部列：略過作廢的列');
    $d->exec("UPDATE donation SET void = false WHERE id = " . $rid(3));
    $d->exec("UPDATE donation SET receipt_no = '食(115)09209999', seq = 9999 WHERE batch_id = $k AND row_no = 1");
    $snap = $state();
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(1), $rid(2)], [['item' => $box, 'qty' => '1']], 't@x')) && $state() === $snap, '勾到已有收據編號的列：整個拒絕、什麼都沒改');
    ok(rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '1']], 't@x', $sig())['rows'] === 3 && str_starts_with($state(), '1:餐盒×7[]'), '全部列：略過已有收據編號的列');
    ok(throws(fn() => rcpt_bulk_items($d, $a, null, [['item' => $box, 'qty' => '1']], 't@x')), '已配號批次：擋下');
    // 大沈 12/10 審查第 1 項：開頁確認的範圍在送出前被別的視窗改了，要整個拒絕
    $snap = $state(); $old = $sig();
    ok(throws(fn() => rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '1']], 't@x')) && $state() === $snap, '全部列沒帶開頁簽章：擋下');
    ok(throws(fn() => rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '1']], 't@x', 'x')) && $state() === $snap, '全部列簽章不對：擋下');
    $ins->execute([$k, 5, '戊', '']);   // 第二個視窗追加一列
    $snap = $state();
    ok(throws(fn() => rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '2']], 't@x', $old)) && $state() === $snap, '開頁後另一視窗追加一列：拒絕、什麼都沒改');
    $d->exec("UPDATE donation SET void = true WHERE id = " . $rid(2));   // 再作廢一列 → 未配號列數與開頁時相同，但不是同一組
    ok(count(array_filter($d->query("SELECT void, receipt_no FROM donation WHERE batch_id = $k")->fetchAll(), fn($r) => !$r['void'] && $r['receipt_no'] === null)) === 3, '（前提）未配號列數回到開頁時的 3 筆');
    $snap = $state();
    ok(throws(fn() => rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '2']], 't@x', $old)) && $state() === $snap, '等量互換（加一列、作廢一列）：拒絕、什麼都沒改');
    ok(rcpt_bulk_items($d, $k, null, [['item' => $box, 'qty' => '2']], 't@x', $sig())['rows'] === 3, '重新整理拿到新簽章：套用 3 列');
    // 12/16 靖妍：保留各列原本數量，只換品名
    $d->exec("UPDATE donation SET qty = 5 WHERE batch_id = $k AND row_no = 4");
    $d->exec("DELETE FROM donation_item WHERE donation_id IN (SELECT id FROM donation WHERE batch_id = $k)");
    $r = rcpt_bulk_items($d, $k, [$rid(4), $rid(5)], [['item' => $kit, 'qty' => '']], 't@x', null, true);   // 大沈 45e271e：保留模式數量留空也能換名
    ok($r['rows'] === 2 && str_contains($state(), '4:2026愛無限救助民生包×5[]') && str_contains($state(), '5:2026愛無限救助民生包×2[]'), '保留原本數量：只換品名、數量 5／2 不變');
    ok(str_contains((string)$d->query("SELECT detail FROM audit WHERE batch_id = $k AND action = 'bulk_items' ORDER BY id DESC LIMIT 1")->fetchColumn(), '數量不動'), '保留數量：稽核寫明數量不動');
    $snap = $state();
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(4)], $two, 't@x', null, true)) && $state() === $snap, '保留數量勾兩個品項：擋下');
    $d->prepare("INSERT INTO donation_item (donation_id, product, qty) VALUES (?, '甲項', 1), (?, '乙項', 2)")->execute([$rid(5), $rid(5)]);
    $snap = $state();
    ok(throws(fn() => rcpt_bulk_items($d, $k, [$rid(4), $rid(5)], [['item' => $box, 'qty' => '1']], 't@x', null, true)) && $state() === $snap, '保留數量碰到多品項列：整個拒絕、什麼都沒改');
    $d->prepare("INSERT INTO batch (source, track, po_no, in_date, created_by) VALUES ('ibon','物','T009','2026-09-20','t@x')")->execute();
    $w = (int)$d->lastInsertId();
    $d->prepare("INSERT INTO batch_item (batch_id, name, unit) VALUES (?, '物品', '件')")->execute([$w]);
    ok(throws(fn() => rcpt_bulk_items($d, $w, null, [['item' => (int)$d->lastInsertId(), 'qty' => '1']], 't@x')), '物字軌：擋下（不印品項）');
    $f = $mk('T005', '2026-09-16', 0);
    ok(throws(fn() => rcpt_assign($d, $f, 't@x')), '沒有明細不能配號');
    ok($d->query("SELECT status FROM batch WHERE po_no = 'T005'")->fetchColumn() === 'draft', '配號失敗時批次保持草稿（交易回復）');
}
echo "地址完整性（繁英姊 11/20：要有路／街／大道＋號，巷、村里可無）\n";
ok(!rcpt_addr_incomplete('新北市', '不用') && rcpt_addr_nomail('不用'), '「不用」→ 本來就不寄、不標紅（繁英 11/20 更正）');
ok(!rcpt_addr_incomplete('新北市永和區', '') && rcpt_addr_nomail(''), '地址空白 → 不寄、不標紅');
ok(rcpt_addr_nomail('愛心捐贈') && rcpt_addr_nomail('空白') && rcpt_addr_nomail('永和'), '愛心捐贈／空白／少於4字 → 本來就不寄');
ok(!rcpt_addr_nomail('保生路1號'), '保生路1號 → 不是本來就不寄');
ok(!rcpt_addr_incomplete('', '祝天好心情~') && rcpt_addr_nomail('祝天好心情~', ''), '沒有縣市的留言「祝天好心情~」→ 本來就不寄、不標紅');
ok(rcpt_addr_incomplete('', '新北市中正路'), '縣市欄空但地址有市、缺號 → 仍標紅');
ok(rcpt_addr_incomplete('新北市永和區', '保生路一段'), '有路沒有號 → 不完整');
ok(!rcpt_addr_incomplete('新北市永和區', '保生路1號20樓'), '保生路1號20樓 → 完整');
ok(!rcpt_addr_incomplete('臺北市中正區', '重慶南路一段122號'), '一段＋號 → 完整');
ok(!rcpt_addr_incomplete('高雄市', '中山二路100巷3號'), '有巷 → 完整');
ok(!rcpt_addr_incomplete('臺中市', '臺灣大道三段99號'), '大道 → 完整');
ok(!rcpt_addr_incomplete('花蓮縣', '中正街5號'), '街 → 完整');
ok(!rcpt_addr_incomplete('南投縣', '信義鄉東埔村') && rcpt_addr_nomail('信義鄉東埔村', '南投縣'), '只有村、沒有路號 → 本來就不寄（繁英 11/20）');
ok(rcpt_addr_nomail('一木衛生行', '嘉義市'), '店名、沒有路號 → 本來就不寄');
ok(!rcpt_addr_incomplete('臺北市', '台北郵局第12號信箱') && !rcpt_addr_nomail('台北郵局第12號信箱', '臺北市'), '郵政信箱有號 → 完整、要寄（繁英 11/20）');
ok(!rcpt_addr_incomplete('新北市永和區', '郵政1234號信箱'), '郵政 1234 號信箱 → 完整');
ok(rcpt_addr_incomplete('新北市三重區', '大義街16號新北市'), '門牌後又接縣市 → 標紅');
ok(!rcpt_addr_incomplete('新北市三重區', '大義街16號3樓'), '門牌後接樓層 → 完整');
ok(rcpt_addr_incomplete('新北市蘆洲區', '中山一路路204號1樓'), '「路路」重複字 → 標紅');
ok(!rcpt_addr_incomplete('新北市蘆洲區', '中山一路204號1樓'), '改好後 → 完整');
echo $fail ? "❌ 失敗 $fail／$n\n" : "✅ 全部通過 $n 項\n";
exit($fail ? 1 : 0);
