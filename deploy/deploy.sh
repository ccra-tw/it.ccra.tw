#!/bin/sh
# GitHub 發布：main 分支有新提交就部署（由 it-ccra-deploy.timer 每 2 分鐘觸發）。
# 採「主機自己拉」而不是 GitHub Actions 推：主機在內網、沒有對外入口；
# 而公開程式庫不宜掛 self-hosted runner（別人的 PR 可能在主機上跑程式）。
set -eu
REPO=/opt/it.ccra.tw
cd "$REPO"
# 一把鎖涵蓋整個部署（timer 與手動 --force 共用；大沈 ad4c7e3 審查第 2 點）。timer 拿不到就這輪略過，手動最多等 30 分鐘。
exec 8>/run/it-ccra-deploy.lock
if [ "${1:-}" = "--force" ]; then flock -w 1800 8; else flock -n 8 || exit 0; fi
git fetch -q origin main
# fetch 之後只解析一次，封存、測試、標記、切版全部用這個完整雜湊（不再各自重讀 origin/main）
NEW=$(git rev-parse --verify 'origin/main^{commit}')
[ "$(git rev-parse HEAD)" = "$NEW" ] && [ "${1:-}" != "--force" ] && exit 0
# 部署閘門（Planner MplBTsyx）：新版先在隔離沙箱跑全套測試（deploy/gate_run.sh → deploy/run_tests.sh），任何一項失敗就不換版、留舊版，
# 寫 syslog 並推戰情室。待測版本的程式只在 itccra-gate 沙箱裡跑（無 sudo、無正式資料、測試庫 itccra_gate），root 只收退出碼。
# 執行器用「目前已部署」的 deploy/gate_run.sh（$REPO 是 HEAD），不用待測版本的那份；HEAD 沒有執行器就不放行。
# 同一個失敗的提交不會每 2 分鐘重跑（記在 $GATE/failed），推下一個提交或 --force 才重測。沒有略過測試的開關
# （CI 專用的 ITCCRA_CI 在閘門一律清除，紀錄出現「CI 略過」也不部署；hIFmYuhG）。
GATE=/var/lib/it-ccra/deploy_gate
mkdir -p "$GATE"
if [ -f "$GATE/failed" ] && [ "$(cat "$GATE/failed")" = "$NEW" ] && [ "${1:-}" != "--force" ]; then exit 0; fi
T=$(mktemp -d /tmp/itccra-gate.XXXXXX)
git archive "$NEW" lib site tests deploy | tar -x -C "$T"
git show "${RCPT_BASELINE_REF:-eaef8b2}:site/receipt/print.php" > "$T/site/receipt/print_baseline.php"
S=$(git rev-parse --short "$NEW")
# >>> 閘門判定（tests/deploy_gate_test.sh 逐字取這兩個標記之間的程式來測，改這段要讓測試跟著過）
# hIFmYuhG（NR77Csvk 審查建議）：①閘門一律不帶 ITCCRA_CI（CI 專用略過開關；本支、gate_run.sh、systemd 單元三處都清）
# ②gate_run.sh 回 0 之後，再用 HEAD 的 deploy/gate_verdict.sh 判讀紀錄：有略過標記行（行首「⚠️ CI 略過」）、沒有「全套測試通過」、
#   結束行不是 rc=0 都不部署。判讀程式不存在或沒有輸出也不部署（fail closed）。
unset ITCCRA_CI
REASON=
if [ ! -f "$REPO/deploy/gate_run.sh" ]; then
    REASON="已部署版本沒有閘門執行器"
elif ! sh "$REPO/deploy/gate_run.sh" "$T" "$GATE/last.log"; then
    REASON="測試失敗"
else
    V=$(sh "$REPO/deploy/gate_verdict.sh" "$GATE/last.log" 2>&1) && VRC=0 || VRC=$?
    [ "$VRC" = 0 ] || REASON="閘門紀錄不合格：${V:-判讀程式沒有輸出（rc=$VRC）}"
fi
if [ -n "$REASON" ]; then
    echo "$NEW" > "$GATE/failed"
    rm -rf "$T"
    logger -t it-ccra-deploy "$REASON，未部署 $S（留舊版 $(git rev-parse --short HEAD)；紀錄 $GATE/last.log）"
    sudo -u www-data php "$REPO/deploy/push_send.php" --kind deploy --title "it.ccra.tw 部署擋下：$REASON" \
        --body "提交 $S 沒有通過部署閘門（$REASON），正式站維持舊版。紀錄在主機 $GATE/last.log" --url /ops/ --tag deploy-gate >/dev/null 2>&1 || true
    echo "$REASON，未部署 $S" >&2
    exit 1
fi
rm -rf "$T"
rm -f "$GATE/failed"
echo "$NEW $(date '+%F %T')" > "$GATE/passed"
# <<< 閘門判定
grep -E "全套測試" "$GATE/last.log" | tail -1 | logger -t it-ccra-deploy
git reset -q --hard "$NEW"
[ "$(git rev-parse HEAD)" = "$NEW" ] || { logger -t it-ccra-deploy "切版後 HEAD 不是通過測試的 $S，停止"; exit 1; }
rsync -a --delete --exclude=/receipt-test site/ /var/www/it.ccra.tw/
# 收據系統網頁測試環境：同一套程式，nginx 在這個路徑改用 receipt_test 資料（見 nginx 設定與 lib/db.php）
# 2026-11-19：receipt-test 若變成真的資料夾（11/18 起被一份舊程式佔住），ln -sfn 只會在資料夾裡面再建一個連結、測試頁停在舊版而沒有任何錯誤
# → 先把真資料夾移到網站目錄外留存，再建連結。
if [ -d /var/www/it.ccra.tw/receipt-test ] && [ ! -L /var/www/it.ccra.tw/receipt-test ]; then
    mv /var/www/it.ccra.tw/receipt-test /var/www/receipt-test.stale-$(date +%Y%m%d-%H%M%S)
    logger -t it-ccra-deploy "receipt-test 是真資料夾，已移開改回連結"
fi
ln -sfn receipt /var/www/it.ccra.tw/receipt-test
# 靜態檔帶版本號（?v=提交雜湊），避免 Cloudflare／瀏覽器拿舊的 CSS（10-03 熊哥看到舊樣式）
V=$(git rev-parse --short HEAD)
grep -rlE '(site|form|whoami|edgetip|live|footer|push|receipt)\.(css|js)\?v=' /var/www/it.ccra.tw | xargs -r sed -i -E "s/(site|form|whoami|edgetip|live|footer|push|receipt)\.(css|js)\?v=[A-Za-z0-9]*/\1.\2?v=$V/g"
install -m 644 lib/*.php /var/www/it-lib/
install -m 644 lib/*.py /var/www/it-lib/   # receipt_read.py 等由 PHP 呼叫的 Python（#21）
# systemd 單元有變才重新載入
for u in it-ccra-deploy.service it-ccra-deploy.timer it-ccra-ccnda.service it-ccra-ccnda.timer it-ccra-push.service it-ccra-push.timer it-ccra-addr-sweep.service it-ccra-addr-sweep.timer; do
    if ! cmp -s deploy/$u /etc/systemd/system/$u; then cp deploy/$u /etc/systemd/system/$u; RELOAD_UNITS=1; fi
done
if [ "${RELOAD_UNITS:-}" ]; then systemctl daemon-reload; systemctl enable --now it-ccra-ccnda.timer it-ccra-deploy.timer it-ccra-push.timer it-ccra-addr-sweep.timer; fi
# PHP 程序池、/addr/ 暫存目錄、nginx：任何一步失敗就還原並以非零結束（不會走到下面印 deployed）
sh deploy/apply_web_config.sh || exit 1
logger -t it-ccra-deploy "deployed $(git rev-parse --short HEAD)"
echo "deployed $(git rev-parse --short HEAD)"
