#!/bin/sh
# 部署閘門的隔離執行器（Planner MplBTsyx；大沈 ad4c7e3 審查第 1、3 點）。以 root 執行，但待測版本的程式一律不在 root 下跑：
#   ・用 systemd-run 開一次性沙箱，身分 itccra-gate（系統帳號、無 sudo、NoNewPrivileges）
#   ・沙箱裡 /var/lib/it-ccra 換成這次執行專用的假狀態目錄（測試庫 itccra_gate 的連線、測試用 form_secret），
#     正式狀態、/var/www、/opt 底下各站原始碼（addr-tool 除外，addr_test 要用）、/var/backups、relief／esign／glpi／zabbix 設定與資料都看不到；/run/php 換成沙箱自己的空目錄（不碰正式 php-fpm）
#   ・itccra_gate 帳號在 pg_hba 只能連自己的測試庫，連 itccra／relief／zabbix 一律拒絕（主機一次性設定，見 Planner MplBTsyx）
#   ・沙箱只回傳退出碼與輸出文字；通過與否由呼叫端（deploy.sh）綁定完整提交雜湊記錄
# 鎖：/run/itccra-gate.lock 涵蓋整套測試。部署與手動送審（tests/run_svc_test.py）都經過這支，所以兩者不會同時用到測試庫。
# 用法：sh deploy/gate_run.sh <待測目錄> <紀錄檔>
#   待測目錄：git archive 解出的 lib site tests deploy（＋site/receipt/print_baseline.php）。本支會複製一份給沙箱，不改原目錄。
# 退出碼：測試結果原樣傳回；75＝等不到鎖；78＝主機沒有隔離環境（fail closed）
set -u
SRC=${1:?需要待測目錄}
LOG=${2:?需要紀錄檔}
G=/var/lib/itccra-gate
[ "$(id -u)" = 0 ] || { echo "gate_run 需要 root（由 deploy.sh 或 sudo 呼叫）" >&2; exit 78; }
id itccra-gate >/dev/null 2>&1 && [ -s "$G/state-template/pg.json" ] && [ -s "$G/state-template/form_secret" ] \
    || { echo "主機缺少閘門隔離環境（itccra-gate 帳號或 $G/state-template），不跑測試、不放行" >&2; exit 78; }
exec 9>/run/itccra-gate.lock
flock -w 1800 9 || { echo "等不到測試鎖（另一次測試超過 30 分鐘）" >&2; exit 75; }
W=$(mktemp -d "$G/work/run.XXXXXX")
trap 'rm -rf "$W"' EXIT
cp -a "$SRC" "$W/t"
install -d -m 0700 "$W/state" "$W/run"
cp "$G/state-template/pg.json" "$G/state-template/form_secret" "$W/state/"
chown -R itccra-gate:itccra-gate "$W"
chmod 0750 "$W"
echo "閘門 $(date '+%F %T') 鎖已取得，沙箱 $(basename "$W")" > "$LOG"
systemd-run --quiet --wait --pipe --collect --service-type=exec \
    -p User=itccra-gate -p Group=itccra-gate \
    -p NoNewPrivileges=yes -p PrivateTmp=yes -p ProtectHome=yes -p ProtectSystem=strict \
    -p "ReadWritePaths=$W /var/lib/it-ccra /run/php" \
    -p "BindPaths=$W/state:/var/lib/it-ccra $W/run:/run/php" \
    -p "InaccessiblePaths=/var/www /opt/it.ccra.tw /opt/relief.ccra.tw /opt/relief-preview /opt/esign.ccra.tw /opt/church-census-demo /var/backups -/etc/relief -/etc/esign -/etc/glpi -/etc/zabbix -/var/lib/relief -/var/lib/esign -/var/lib/glpi -/var/lib/postgresql -/var/lib/glpi-agent $G/state-template" \
    -p Environment=ITCCRA_GATE=1 -p RuntimeMaxSec=1500 \
    sh "$W/t/deploy/run_tests.sh" "$W/t" >> "$LOG" 2>&1
rc=$?
echo "閘門結束 $(date '+%F %T') rc=$rc" >> "$LOG"
exit $rc
