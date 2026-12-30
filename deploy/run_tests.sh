#!/bin/sh
# 伺服器端全套測試（Planner MplBTsyx：部署前自動跑測試）。
# 🔴 只在 deploy/gate_run.sh 開的沙箱裡跑（itccra-gate 身分、假狀態目錄、測試庫 itccra_gate、私有 /run/php）。
#   部署閘門（deploy.sh）與手動送審（tests/run_svc_test.py）都透過 gate_run.sh 呼叫這支，共用同一把鎖。
#   不在沙箱裡就拒絕執行：這支會在 /run/php 起一個私有 php-fpm，直接跑會碰到正式的 socket。
# 用法（由 gate_run.sh 代為呼叫）：sh deploy/run_tests.sh <暫存目錄>
#   暫存目錄裡要有這一版的 lib/ site/ tests/ deploy/，以及 site/receipt/print_baseline.php（收據補印逐字比對的基準）。
# 新增測試檔只改這裡。任何一項失敗回非零。
set -u
T=${1:?需要暫存目錄}
[ "${ITCCRA_GATE:-}" = 1 ] && [ ! -e /run/php/it-ccra.sock ] && [ ! -r /opt/it.ccra.tw ] \
    || { echo "❌ run_tests.sh 只能由 deploy/gate_run.sh 的沙箱執行"; exit 2; }
cd "$T" || exit 2
# 沙箱的假狀態目錄：部門對照表用 tests/fixtures 的假資料（不用正式的同工名單）；暫存放在沙箱工作目錄
# （addr_test 以 site 的上兩層找暫存檔，舊的 /tmp/itccra-test/site 剛好是 /tmp）
cp tests/fixtures/dept_map_fake.json /var/lib/it-ccra/dept_map.json
export TMPDIR="$(dirname "$T")"
grep -rl /var/www/it-lib/ site deploy/hostlog_cli.php | xargs sed -i "s#/var/www/it-lib/#$T/lib/#g"
# 測試與頁面同一個時區：頁面由 lib/access.php 設台北時間，命令列預設 UTC；不設的話 00:00–08:00 跑測試，
# 測試算的日期（CSRF、每日上限）會比頁面少一天而誤判失敗（12/23 01:2x 實際踩到）
rc=0
echo "身分 $(id -un)；狀態目錄 $(ls /var/lib/it-ccra | tr '\n' ' ')"
# 語法檢查：任何一個 PHP 檔不過就算失敗（測試沒載入的頁面也會被檢查到）
for f in $(find lib site deploy tests -name '*.php'); do
    php -l "$f" >/dev/null 2>&1 || { echo "❌ php -l $f"; php -l "$f"; rc=1; }
done
# addr_test 會呼叫主機上的地址整理工具 /opt/addr-tool（不在公開 repo）。只有 GitHub Actions（tests/ci_run.sh 設 ITCCRA_CI=1）
# 而且工具不存在時才略過並明白印出；部署閘門的沙箱一定掛著測試副本，也不會有 ITCCRA_CI，照舊必跑（NR77Csvk）
ADDR=addr
if [ "${ITCCRA_CI:-}" = 1 ] && [ ! -f /opt/addr-tool/tools/build.py ]; then ADDR=; echo "⚠️ CI 略過 addr_test.php（需要主機的 /opt/addr-tool，部署閘門照跑）"; fi
for t in svc_apply push_prefs survey $ADDR devprojects systems ops_kpi pcinv prereview zabbix hostlog wish news backup_login backup_login_reg; do
    php -d date.timezone=Asia/Taipei "$T/tests/${t}_test.php" "$T/site" "$T/lib" || { echo "❌ ${t}_test.php"; rc=1; }
done
php -d date.timezone=Asia/Taipei "$T/tests/security_test.php" "$T/lib" || { echo "❌ security_test.php"; rc=1; }   # 戰情室資安頁（12/23 併入全套）
sh "$T/tests/gate_run_prep_test.sh" || { echo "❌ gate_run_prep_test.sh"; rc=1; }   # 閘門準備階段（替身命令，不碰主機；大沈 c1ed681 複審）
sh "$T/tests/deploy_gate_test.sh" || { echo "❌ deploy_gate_test.sh"; rc=1; }   # deploy.sh 閘門判定＋gate_verdict.sh（替身命令，不碰主機；hIFmYuhG）
sh "$T/tests/gate_verdict_selflog_test.sh" || { echo "❌ gate_verdict_selflog_test.sh"; rc=1; }   # 判讀程式吃真實測試輸出的回歸測試（hIFmYuhG round4 M1）
# 收據系統：原本只在送審前另外手動跑，12/09 起併進全套（MplBTsyx）
php -d date.timezone=Asia/Taipei "$T/tests/receipt_test.php" "$T/lib" db || { echo "❌ receipt_test.php"; rc=1; }
php -d date.timezone=Asia/Taipei "$T/tests/receipt_page_test.php" "$T/site" "$T/lib" || { echo "❌ receipt_page_test.php"; rc=1; }
python3 "$T/tests/receipt_read_test.py" "$T/lib" || { echo "❌ receipt_read_test.py"; rc=1; }
timeout 600 php -d date.timezone=Asia/Taipei -d memory_limit=512M "$T/tests/receipt_batchA_test.php" "$T/site" "$T/lib" || { echo "❌ receipt_batchA_test.php"; rc=1; }
# fpm_probe：在 php-fpm 環境（不是命令列）跑 /addr/ 的程序控制。沙箱裡起一個私有 php-fpm，
# 池設定取自這一版的 deploy/it-ccra-addr-fpm.conf（去掉 user／group，非 root 不能切身分），socket 在私有 /run/php。
F="$T/.fpm"; mkdir -p "$F" /var/lib/it-ccra/fpmprobe /var/lib/it-ccra/addr-tmp/.upload
{ printf '[global]\npid = %s/fpm.pid\nerror_log = %s/error.log\ndaemonize = no\n' "$F" "$F"
  grep -vE '^\s*(user|group|listen\.owner|listen\.group)\s*=' deploy/it-ccra-addr-fpm.conf; } > "$F/fpm.conf"
php-fpm8.5 -F -y "$F/fpm.conf" > "$F/stdout.log" 2>&1 &
FPM=$!
i=0; while [ ! -S /run/php/it-ccra-addr.sock ] && [ $i -lt 50 ]; do sleep 0.2; i=$((i+1)); done
if [ -S /run/php/it-ccra-addr.sock ]; then
    python3 "$T/tests/fpm_probe.py" "$T/lib" || { echo "❌ fpm_probe.py"; rc=1; }
else
    echo "❌ 私有 php-fpm 沒起來"; cat "$F/stdout.log" "$F/error.log" 2>/dev/null; rc=1
fi
kill "$FPM" 2>/dev/null; wait "$FPM" 2>/dev/null
[ $rc -eq 0 ] && echo "全套測試通過" || echo "全套測試有失敗"
exit $rc
