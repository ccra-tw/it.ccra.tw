#!/bin/sh
# deploy.sh「閘門判定」段與 deploy/gate_verdict.sh 的隔離測試（Planner hIFmYuhG；NR77Csvk 審查建議①②）。
# 逐字取 deploy.sh 裡「# >>> 閘門判定」到「# <<< 閘門判定」之間的程式，換上假的 gate_run.sh（照指定內容寫紀錄、回指定退出碼）
# 與替身 git／logger／sudo，在暫存目錄裡跑，驗證：
#   ・有略過標記行 → 拒絕；測試訊息中間提到同樣字樣 → 放行；正常通過 → 放行；閘門失敗 → 拒絕；測試沒實際跑完／紀錄不完整／判讀程式不見 → 拒絕
#   ・呼叫端帶 ITCCRA_CI=1，傳到 gate_run.sh 時已被清掉
#   ・it-ccra-deploy.service 有 UnsetEnvironment=ITCCRA_CI
# 用法：sh tests/deploy_gate_test.sh（在 repo 任何位置；不需要 root、不碰主機；只用一個 mktemp -d 暫存區）
set -u
HERE=$(cd "$(dirname "$0")/.." && pwd)
T=$(mktemp -d) || { echo "測試自己建不了暫存區" >&2; exit 2; }
trap 'rm -rf "$T"' EXIT
pass=0; failn=0
# 每一行輸出也記到 self.out，結尾檢查：本支輸出會進閘門紀錄，不得出現判讀程式要擋的字樣（round4 M1）
ok() { if [ "$1" = 0 ]; then pass=$((pass+1)); echo "PASS $2" | tee -a "$T/self.out"; else failn=$((failn+1)); echo "FAIL $2" | tee -a "$T/self.out"; fi; }

# 取出判定段：開頭、結尾標記各剛好一個
[ "$(grep -c '^# >>> 閘門判定' "$HERE/deploy/deploy.sh")" = 1 ] && [ "$(grep -c '^# <<< 閘門判定' "$HERE/deploy/deploy.sh")" = 1 ] \
    || { echo "FAIL deploy.sh 找不到唯一的「閘門判定」標記（結構變了，測試要跟著改）" >&2; exit 1; }
sed -n '/^# >>> 閘門判定/,/^# <<< 閘門判定/p' "$HERE/deploy/deploy.sh" > "$T/section.sh"
grep -q 'gate_verdict.sh' "$T/section.sh" && grep -q 'gate_run.sh' "$T/section.sh" \
    || { echo "FAIL 判定段沒有呼叫 gate_run.sh 與 gate_verdict.sh" >&2; exit 1; }

# 替身：git（只回短雜湊）、logger、sudo 都記到 ops.log
mkdir -p "$T/bin"
for c in git logger sudo; do
    cat > "$T/bin/$c" <<EOF
#!/bin/sh
echo "$c \$*" >> "$T/ops.log"
[ "$c" = git ] && echo oldhead
exit 0
EOF
done
chmod +x "$T/bin/"*

# 包裝：設好 deploy.sh 在判定段之前已有的變數，接上判定段；走到段尾就印 REACHED
{
    echo 'set -eu'
    echo "REPO=$T/repo; GATE=$T/gate; NEW=0123456789abcdef0123456789abcdef01234567; S=0123456"
    echo "T=$T/cand; mkdir -p \"\$T\""
    cat "$T/section.sh"
    echo 'echo REACHED'
} > "$T/run.sh"

# 假的 HEAD：gate_run.sh 把 FAKE_LOG 檔原樣寫進紀錄、記下收到的 ITCCRA_CI、回 FAKE_RC；gate_verdict.sh 用真的
mkdir -p "$T/repo/deploy"
cat > "$T/repo/deploy/gate_run.sh" <<'EOF'
#!/bin/sh
echo "gate_run ITCCRA_CI=${ITCCRA_CI-unset}" >> "$OPS"
cat "$FAKE_LOG" > "$2"
exit "$FAKE_RC"
EOF
cp "$HERE/deploy/gate_verdict.sh" "$T/repo/deploy/gate_verdict.sh"

# 紀錄範本：照 gate_run.sh／run_tests.sh 實際印的格式
HEAD_L='閘門 2026-12-24 01:00:00 鎖已取得，沙箱 run.ABCDEF'
END0='閘門結束 2026-12-24 01:05:00 rc=0'
END1='閘門結束 2026-12-24 01:05:00 rc=1'
printf '%s\n身分 itccra-gate；狀態目錄 dept_map.json form_secret pg.json\n✅ x\n全套測試通過\n%s\n' "$HEAD_L" "$END0" > "$T/log_pass"
printf '%s\n⚠️ CI 略過 addr_test.php（需要主機的 /opt/addr-tool，部署閘門照跑）\n全套測試通過\n%s\n' "$HEAD_L" "$END0" > "$T/log_ciskip"
printf '%s\n  ⚠️ CI 略過：原始檔經地址整理、「無名」判為不寄（需要 /opt/addr-tool，部署閘門照跑）\n全套測試通過\n%s\n' "$HEAD_L" "$END0" > "$T/log_ciskip2"
printf '%s\n❌ receipt_test.php\n全套測試有失敗\n%s\n' "$HEAD_L" "$END1" > "$T/log_fail"
printf '%s\n身分 itccra-gate；狀態目錄\n%s\n' "$HEAD_L" "$END0" > "$T/log_notrun"
printf '%s\n全套測試通過\n' "$HEAD_L" > "$T/log_noend"
printf '%s\n全套測試通過\n%s\n' "$HEAD_L" "$END1" > "$T/log_rc1end"
# 字樣不在行首（例：別支測試的名稱提到它）→ 不是略過標記，不可擋（round4 M1 的原樣）
printf '%s\nPASS 閘門回 0 但紀錄有「CI 略過」（addr_test）→ 拒絕（rc=1）\n全套測試通過\n%s\n' "$HEAD_L" "$END0" > "$T/log_midline"

# run <名稱> <紀錄範本> <gate_run 退出碼> [環境變數…]；結果放 rc／out／ops.log
run() {
    rm -rf "$T/gate" "$T/cand" "$T/ops.log" "$T/out"; mkdir -p "$T/gate"; : > "$T/ops.log"
    name=$1; FAKE_LOG=$2; FAKE_RC=$3; shift 3
    env PATH="$T/bin:/usr/bin:/bin" OPS="$T/ops.log" FAKE_LOG="$FAKE_LOG" FAKE_RC="$FAKE_RC" "$@" sh "$T/run.sh" > "$T/out" 2>&1
    rc=$?
}
passed() { [ "$rc" = 0 ] && grep -qx REACHED "$T/out" && [ ! -e "$T/gate/failed" ] && grep -q '^0123456789abcdef' "$T/gate/passed" && [ ! -e "$T/cand" ]; }
# 拒絕：非零、沒走到段尾、記下 failed＝完整雜湊、沒有 passed、待測目錄已清、logger 有寫原因 $1
rejected() { [ "$rc" != 0 ] && ! grep -qx REACHED "$T/out" && [ "$(cat "$T/gate/failed" 2>/dev/null)" = 0123456789abcdef0123456789abcdef01234567 ] \
    && [ ! -e "$T/gate/passed" ] && [ ! -e "$T/cand" ] && grep -q "^logger -t it-ccra-deploy .*$1.*未部署 0123456" "$T/ops.log"; }

run "正常通過" "$T/log_pass" 0
passed; ok $? "正常通過 → 放行（rc=${rc}）"
run "略過標記 addr_test" "$T/log_ciskip" 0
rejected '有測試沒在閘門執行'; ok $? "閘門回 0 但紀錄有略過標記行（addr_test）→ 拒絕（rc=${rc}）"
run "略過標記 receipt_page" "$T/log_ciskip2" 0
rejected '有測試沒在閘門執行'; ok $? "閘門回 0 但紀錄有略過標記行（receipt_page 兩項，行首有空白）→ 拒絕（rc=${rc}）"
run "字樣在行中" "$T/log_midline" 0
passed; ok $? "略過字樣只出現在行中（別支測試的名稱）→ 放行（rc=${rc}）"
run "閘門失敗" "$T/log_fail" 1
rejected '測試失敗'; ok $? "閘門回 1 → 拒絕（rc=${rc}）"
run "閘門 78" "$T/log_pass" 78
rejected '測試失敗'; ok $? "閘門回 78（準備沙箱失敗），紀錄看起來正常也拒絕（rc=${rc}）"
run "測試沒跑" "$T/log_notrun" 0
rejected '沒有「全套測試通過」'; ok $? "閘門回 0 但沒有「全套測試通過」→ 拒絕（rc=${rc}）"
run "沒有結束行" "$T/log_noend" 0
rejected '最後一行'; ok $? "閘門回 0 但紀錄沒有結束行 → 拒絕（rc=${rc}）"
run "結束行 rc=1" "$T/log_rc1end" 0
rejected '最後一行'; ok $? "閘門回 0 但結束行是 rc=1 → 拒絕（rc=${rc}）"
mv "$T/repo/deploy/gate_verdict.sh" "$T/verdict.bak"
run "判讀程式不見" "$T/log_pass" 0
rejected '閘門紀錄不合格'; ok $? "HEAD 沒有 gate_verdict.sh → 拒絕（rc=${rc}）"
mv "$T/verdict.bak" "$T/repo/deploy/gate_verdict.sh"
mv "$T/repo/deploy/gate_run.sh" "$T/gaterun.bak"
run "執行器不見" "$T/log_pass" 0
rejected '沒有閘門執行器'; ok $? "HEAD 沒有 gate_run.sh → 拒絕（rc=${rc}）"
mv "$T/gaterun.bak" "$T/repo/deploy/gate_run.sh"
run "呼叫端帶 ITCCRA_CI" "$T/log_pass" 0 ITCCRA_CI=1
passed && grep -qx 'gate_run ITCCRA_CI=unset' "$T/ops.log"; ok $? "呼叫端帶 ITCCRA_CI=1 → 傳到 gate_run.sh 時已清除（rc=${rc}）"
grep -qx 'UnsetEnvironment=ITCCRA_CI' "$HERE/deploy/it-ccra-deploy.service"; ok $? "it-ccra-deploy.service 有 UnsetEnvironment=ITCCRA_CI"

# 判讀程式單獨：沒給檔名、檔案不存在都回 1 並印原因
o=$(sh "$HERE/deploy/gate_verdict.sh" 2>&1); r=$?; [ $r = 1 ] && [ -n "$o" ]; ok $? "gate_verdict.sh 沒給紀錄檔 → 回 1 並印原因"
o=$(sh "$HERE/deploy/gate_verdict.sh" "$T/nope.log" 2>&1); r=$?; [ $r = 1 ] && [ -n "$o" ]; ok $? "gate_verdict.sh 紀錄檔不存在 → 回 1 並印原因"

! grep -qF 'CI 略過' "$T/self.out"; ok $? "本支輸出沒有判讀程式要擋的字樣"
echo "部署閘門判定隔離測試：通過 $pass、失敗 $failn"
[ "$failn" = 0 ]
