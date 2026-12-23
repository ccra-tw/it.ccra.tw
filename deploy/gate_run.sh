#!/bin/sh
# 部署閘門的隔離執行器（Planner MplBTsyx；大沈 ad4c7e3 審查第 1、3 點）。以 root 執行，但待測版本的程式一律不在 root 下跑：
#   ・用 systemd-run 開一次性沙箱，身分 itccra-gate（系統帳號、無 sudo、NoNewPrivileges）
#   ・沙箱裡 /var/lib/it-ccra 換成這次執行專用的假狀態目錄（測試庫 itccra_gate 的連線、測試用 form_secret）
#   ・🔴 白名單式掛載（大沈 40189e5 審查第 2 點，12/23 改）：/opt、/var/www、/var/lib、/var/backups、/var/cache、/var/spool、
#     /var/mail、/var/log、/srv 都換成空的唯讀 tmpfs，只把測試需要的東西掛回去——
#       /var/lib/it-ccra ← 本次假狀態目錄（可寫）、/run/php ← 本次空目錄（可寫）、
#       /opt/addr-tool ← 本次從正式工具複製的「獨立唯讀測試副本」（只含 tools/ 與 post/ 對照表，data／report 給空目錄）
#     新增的資料目錄預設就看不到，不必再逐一列舉遮蔽；/etc 底下有機密或站台設定的目錄另外遮蔽
#   ・PrivateNetwork：沙箱只有自己的 loopback，連不到主機上的 nginx、MariaDB、Zabbix 等任何 TCP 服務；
#     測試庫改走 /var/run/postgresql unix socket（每次改寫本次 pg.json 的 host，範本不動）
#   ・可讀範圍與資料庫可連目標的原始紀錄：sh deploy/gate_run.sh --probe <待測目錄> <紀錄檔>（同一組沙箱參數跑 tests/gate_probe.sh）
#   ・itccra_gate 帳號在 pg_hba 只能連自己的測試庫，連 itccra／relief／zabbix 一律拒絕（主機一次性設定，見 Planner MplBTsyx）
#   ・沙箱只回傳退出碼與輸出文字；通過與否由呼叫端（deploy.sh）綁定完整提交雜湊記錄
# 鎖：/run/itccra-gate.lock 涵蓋整套測試。部署與手動送審（tests/run_svc_test.py）都經過這支，所以兩者不會同時用到測試庫。
# 用法：sh deploy/gate_run.sh [--probe] <待測目錄> <紀錄檔>
#   待測目錄：git archive 解出的 lib site tests deploy（＋site/receipt/print_baseline.php）。本支會複製一份給沙箱，不改原目錄。
# 退出碼：測試結果原樣傳回；75＝等不到鎖；78＝主機沒有隔離環境或準備沙箱任一步失敗（fail closed）
# 🔴 大沈 c1ed681 複審：mktemp 失敗或沒有輸出時 W 會是空字串，後續 install -d "$W/run" 會以 root 動到主機的 /run。
#    所以 W 必須確認是本次在 $G/work 底下新建的目錄才往下走、才註冊清理；之後每一步失敗都中止（退出 78）。
#    隔離測試：tests/gate_run_prep_test.sh（替身命令，不碰主機）
set -u
# hIFmYuhG：CI 專用的略過開關不得進閘門。這裡清一次，systemd-run 再加 UnsetEnvironment（擋 systemd 管理器全域環境帶進來的）
unset ITCCRA_CI
G=/var/lib/itccra-gate
LOCK=/run/itccra-gate.lock
fail() { echo "$1，不跑測試、不放行" >&2; exit 78; }
MODE=tests
[ "${1:-}" = --probe ] && { MODE=probe; shift; }
SRC=${1:?需要待測目錄}
LOG=${2:?需要紀錄檔}
[ "$(id -u)" = 0 ] || { echo "gate_run 需要 root（由 deploy.sh 或 sudo 呼叫）" >&2; exit 78; }
id itccra-gate >/dev/null 2>&1 && [ -s "$G/state-template/pg.json" ] && [ -s "$G/state-template/form_secret" ] \
    || { echo "主機缺少閘門隔離環境（itccra-gate 帳號或 $G/state-template），不跑測試、不放行" >&2; exit 78; }
( : >>"$LOCK" ) 2>/dev/null || fail "開不了測試鎖檔"   # 先在子 shell 試開：exec 的轉向失敗會讓 sh 直接以 2 結束，不是 78
exec 9>"$LOCK"
flock -w 1800 9 || { echo "等不到測試鎖（另一次測試超過 30 分鐘）" >&2; exit 75; }
W=$(mktemp -d "$G/work/run.XXXXXX") || fail "建立暫存工作目錄失敗（mktemp）"
case "$W" in
    "$G/work/run."??????) ;;
    *) fail "暫存工作目錄不是預期位置（mktemp 回傳「$W」）" ;;
esac
[ -d "$W" ] && [ ! -L "$W" ] || fail "暫存工作目錄不存在或是連結（$W）"
trap 'rm -rf "$W"' EXIT
cp -a "$SRC" "$W/t" || fail "複製待測版本失敗"
install -d -m 0700 "$W/state" "$W/run" || fail "建立沙箱狀態目錄失敗"
cp "$G/state-template/pg.json" "$G/state-template/form_secret" "$W/state/" || fail "複製測試庫設定失敗"
# 沙箱沒有網路（PrivateNetwork），測試庫改走 unix socket；pg_hba 只准 itccra_gate 以 socket 連 itccra_gate 庫
python3 -c 'import json,sys;p=sys.argv[1];d=json.load(open(p));d["host"]="/var/run/postgresql";json.dump(d,open(p,"w"))' "$W/state/pg.json" \
    || fail "改寫測試庫連線失敗"
chown -R itccra-gate:itccra-gate "$W" || fail "設定沙箱目錄擁有者失敗"
chmod 0750 "$W" || fail "設定沙箱目錄權限失敗"
# 地址整理工具的獨立唯讀測試副本：每次從正式工具複製 tools/ 與 post/（不含備份與 data／report），root 擁有、沙箱身分只能讀
A="$W/addr"
install -d -m 0755 "$A" "$A/data" "$A/report" || fail "建立地址工具副本目錄失敗"
cp -a /opt/addr-tool/tools /opt/addr-tool/post "$A/" || fail "複製地址工具測試副本失敗"
chown -R root:root "$A" || fail "設定地址工具副本擁有者失敗"
chmod -R a-w,a+rX "$A" || fail "設定地址工具副本唯讀失敗"
echo "閘門 $(date '+%F %T') 鎖已取得，沙箱 $(basename "$W")" > "$LOG" || fail "寫不了紀錄檔"
systemd-run --quiet --wait --pipe --collect --service-type=exec \
    -p User=itccra-gate -p Group=itccra-gate \
    -p NoNewPrivileges=yes -p PrivateTmp=yes -p ProtectHome=yes -p ProtectSystem=strict -p PrivateNetwork=yes \
    -p "TemporaryFileSystem=/opt:ro /var/www:ro /var/lib:ro /var/backups:ro /var/cache:ro /var/spool:ro /var/mail:ro /var/log:ro /srv:ro" \
    -p "BindPaths=$W:$W $W/state:/var/lib/it-ccra $W/run:/run/php" \
    -p "BindReadOnlyPaths=$A:/opt/addr-tool" \
    -p "ReadWritePaths=$W /var/lib/it-ccra /run/php" \
    -p "InaccessiblePaths=-/etc/relief -/etc/esign -/etc/glpi -/etc/zabbix -/etc/it-ccra -/etc/ssl/private -/etc/cloudflared -/etc/postgresql -/etc/mysql -/etc/glpi-agent -/etc/nginx -/etc/systemd/system -/etc/cloud" \
    -p Environment=ITCCRA_GATE=1 -p UnsetEnvironment=ITCCRA_CI -p RuntimeMaxSec=1500 \
    sh "$W/t/$( [ $MODE = probe ] && echo tests/gate_probe.sh || echo deploy/run_tests.sh )" "$W/t" >> "$LOG" 2>&1
rc=$?
echo "閘門結束 $(date '+%F %T') rc=$rc" >> "$LOG" \
    || { echo "寫不了結束紀錄（沙箱 rc=$rc），不放行" >&2; exit 78; }   # 大沈 e9624ca 複審：紀錄寫不完整不可回 0
exit $rc
