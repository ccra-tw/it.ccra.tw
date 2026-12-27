<?php
// backup_login_reg_test.php 的並行工人：另開一個行程、自己的資料庫連線，等到約定時刻才同時送出，結果印 JSON（不印確認碼）。
// 用法：php backup_login_reg_worker.php <lib 目錄> <開始時刻 unix 秒> request|confirm <upn> <信箱或確認碼>
$LIB = $argv[1]; $start = (float)$argv[2]; $act = $argv[3];
putenv('ITCCRA_TEST_DB=1');
require $LIB . '/backup_login.php';
$d = itdb(BACKUP_LOGIN_SCHEMA);
if (!str_ends_with((string)$d->query('SELECT current_schema()')->fetchColumn(), '_test')) { echo json_encode(['ok' => false, 'reason' => 'not_test_schema']); exit(2); }
$secret = (string)getenv('BACKUP_LOGIN_TEST_SECRET');
while (microtime(true) < $start) usleep(500);
try {
    $r = $act === 'confirm' ? backup_login_confirm($d, $argv[4], $argv[5], $secret) : backup_login_request_code($d, $argv[4], $argv[5], $secret);
    unset($r['code']);
} catch (Throwable $e) { $r = ['ok' => false, 'reason' => 'exception:' . get_class($e)]; }
echo json_encode($r);
