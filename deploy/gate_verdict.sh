#!/bin/sh
# 部署閘門紀錄的最後判讀（Planner hIFmYuhG；NR77Csvk 審查建議②）。
# deploy.sh 在 gate_run.sh 回 0 之後呼叫這支，用的是「目前已部署」那份（$REPO＝HEAD），不是待測版本的——
# 待測版本的 run_tests.sh／測試檔都可能被改，可信的只有 HEAD 的 deploy.sh、gate_run.sh 與本支。
# 放行條件全部成立才回 0：
#   1. 沒有「CI 略過」字樣（那是 GitHub Actions 專用的略過分支；出現在閘門紀錄＝有測試沒在閘門跑）
#   2. 沒有「全套測試有失敗」這一行
#   3. 有一行剛好是「全套測試通過」（run_tests.sh 跑到最後才印；沒有＝測試沒實際跑完）
#   4. 最後一行是 gate_run.sh 自己寫的「閘門結束 … rc=0」（紀錄完整、沙箱真的回 0）
# 不放行：stdout 印一行原因、回 1。紀錄檔不存在或讀不到也回 1（fail closed）。
# 用法：sh deploy/gate_verdict.sh <閘門紀錄檔>　　測試：tests/deploy_gate_test.sh
set -u
L=${1:-}
[ -n "$L" ] && [ -f "$L" ] && [ -r "$L" ] || { echo "閘門紀錄不存在或讀不到（${L:-未指定}）"; exit 1; }
if grep -qF 'CI 略過' "$L"; then echo "閘門紀錄出現「CI 略過」：有測試沒在閘門執行"; exit 1; fi
if grep -qxF '全套測試有失敗' "$L"; then echo "閘門紀錄有「全套測試有失敗」"; exit 1; fi
if ! grep -qxF '全套測試通過' "$L"; then echo "閘門紀錄沒有「全套測試通過」：測試沒有實際跑完"; exit 1; fi
if ! tail -n 1 "$L" | grep -qE '^閘門結束 .* rc=0$'; then echo "閘門紀錄最後一行不是「閘門結束 … rc=0」：紀錄不完整"; exit 1; fi
echo "閘門紀錄判讀通過"
exit 0
