#!/bin/sh
# 伺服器端全套測試（Planner MplBTsyx：部署前自動跑測試）。
# 用法：sh deploy/run_tests.sh <暫存目錄>
#   暫存目錄裡要有這一版的 lib/ site/ tests/ deploy/，以及 site/receipt/print_baseline.php（收據補印逐字比對的基準）。
# 呼叫端：tests/run_svc_test.py（送審前手動，在 itsu 身分下）與 deploy/deploy.sh（部署前，root 身分）。兩邊共用這一份清單，
# 新增測試檔只改這裡。測試資料都在 *_test schema，不動正式資料；兩邊同時跑會共用測試 schema，避免同時跑。
# 任何一項失敗回非零；結束時不刪暫存目錄（由呼叫端刪）。
set -u
T=${1:?需要暫存目錄}
cd "$T" || exit 2
grep -rl /var/www/it-lib/ site deploy/hostlog_cli.php | xargs sed -i "s#/var/www/it-lib/#$T/lib/#g"
chmod -R a+rX "$T"
rc=0
# 語法檢查：任何一個 PHP 檔不過就算失敗（測試沒載入的頁面也會被檢查到）
for f in $(find lib site deploy tests -name '*.php'); do
    php -l "$f" >/dev/null 2>&1 || { echo "❌ php -l $f"; php -l "$f"; rc=1; }
done
W="sudo -n -u www-data"
for t in svc_apply push_prefs survey addr devprojects systems prereview zabbix hostlog wish; do
    $W php "$T/tests/${t}_test.php" "$T/site" "$T/lib" || { echo "❌ ${t}_test.php"; rc=1; }
done
# 收據系統：原本只在送審前另外手動跑，12/09 起併進全套（MplBTsyx）
$W php "$T/tests/receipt_test.php" "$T/lib" db || { echo "❌ receipt_test.php"; rc=1; }
$W php "$T/tests/receipt_page_test.php" "$T/site" "$T/lib" || { echo "❌ receipt_page_test.php"; rc=1; }
$W python3 "$T/tests/receipt_read_test.py" "$T/lib" || { echo "❌ receipt_read_test.py"; rc=1; }
$W timeout 600 php -d memory_limit=512M "$T/tests/receipt_batchA_test.php" "$T/site" "$T/lib" || { echo "❌ receipt_batchA_test.php"; rc=1; }
sudo -n install -d -o www-data -g www-data -m 755 /var/lib/it-ccra/fpmprobe
$W python3 "$T/tests/fpm_probe.py" "$T/lib" || { echo "❌ fpm_probe.py"; rc=1; }
[ $rc -eq 0 ] && echo "全套測試通過" || echo "全套測試有失敗"
exit $rc
