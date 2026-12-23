#!/bin/sh
# 部署閘門紀錄的最後判讀（Planner hIFmYuhG；NR77Csvk 審查建議②）。
# deploy.sh 在 gate_run.sh 回 0 之後呼叫這支，用的是「目前已部署」那份（$REPO＝HEAD），不是待測版本的——
# 待測版本的 run_tests.sh／測試檔都可能被改，可信的只有 HEAD 的 deploy.sh、gate_run.sh 與本支。
# 放行條件全部成立才回 0：
#   1. 沒有「略過標記行」：行首（可有空白）是「⚠️ CI 略過」——run_tests.sh 與 receipt_page_test.php 的 GitHub Actions 專用略過分支
#      實際印的就是這個格式；出現在閘門紀錄＝有測試沒在閘門跑。錨定行首：其他測試的訊息（例如測試名稱）提到這四個字不算
#      （round4 M1：deploy_gate_test.sh 的 PASS 訊息含這四個字，子字串比對會擋掉每一次正常部署；回歸測試 tests/gate_verdict_selflog_test.sh）
#      新增任何略過分支都要印成這個格式，gate_verdict_selflog_test.sh 會檢查 repo 裡每一處印出的地方
#   2. 沒有「全套測試有失敗」這一行
#   3. 有一行剛好是「全套測試通過」（run_tests.sh 跑到最後才印；沒有＝測試沒實際跑完）
#   4. 最後一行是 gate_run.sh 自己寫的「閘門結束 … rc=0」（紀錄完整、沙箱真的回 0）
# 不放行：stdout 印一行原因、回 1。紀錄檔不存在或讀不到也回 1（fail closed）。
# 用法：sh deploy/gate_verdict.sh <閘門紀錄檔>　　測試：tests/deploy_gate_test.sh
set -u
L=${1:-}
[ -n "$L" ] && [ -f "$L" ] && [ -r "$L" ] || { echo "閘門紀錄不存在或讀不到（${L:-未指定}）"; exit 1; }
if grep -qE '^[[:space:]]*⚠️ CI 略過' "$L"; then echo "閘門紀錄出現「CI 略過」：有測試沒在閘門執行"; exit 1; fi
if grep -qxF '全套測試有失敗' "$L"; then echo "閘門紀錄有「全套測試有失敗」"; exit 1; fi
if ! grep -qxF '全套測試通過' "$L"; then echo "閘門紀錄沒有「全套測試通過」：測試沒有實際跑完"; exit 1; fi
if ! tail -n 1 "$L" | grep -qE '^閘門結束 .* rc=0$'; then echo "閘門紀錄最後一行不是「閘門結束 … rc=0」：紀錄不完整"; exit 1; fi
echo "閘門紀錄判讀通過"
exit 0
