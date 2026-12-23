#!/bin/sh
# gate_verdict.sh 的回歸測試：拿「真實的測試輸出」而不是 printf 造的假紀錄去餵判讀程式（Planner hIFmYuhG round4，小薇／小霏必修 M1）。
# 起因：deploy_gate_test.sh 的 PASS 訊息含略過字樣，輸出進閘門紀錄後被判讀程式的子字串比對命中 → 每一次正常部署都會被擋，
#       而判讀程式自己的測試只餵過假紀錄，沒有抓到。
# 驗證：
#   ・deploy_gate_test.sh、gate_run_prep_test.sh 本身都通過
#   ・把兩支的真實輸出（stdout＋stderr，與 gate_run.sh 的 >> "$LOG" 2>&1 相同）接成一份正常通過的閘門紀錄 → 放行
#   ・同一份紀錄插入 run_tests.sh、receipt_page_test.php 原始碼裡實際印的略過行（從原始碼取，不手抄）→ 擋下
#   ・repo 裡每一處「印出」略過字樣的程式，都用判讀程式認得的格式（行首可有空白＋「⚠️ CI 略過」），否則新增的略過分支會被漏掉
#   ・本支自己的輸出也不含該字樣（本支同樣在全套測試裡、輸出同樣進閘門紀錄）
# 用法：sh tests/gate_verdict_selflog_test.sh（不需要 root、不碰主機；只用一個 mktemp -d 暫存區）
set -u
HERE=$(cd "$(dirname "$0")/.." && pwd)
T=$(mktemp -d) || { echo "測試自己建不了暫存區" >&2; exit 2; }
trap 'rm -rf "$T"' EXIT
pass=0; failn=0
ok() { if [ "$1" = 0 ]; then pass=$((pass+1)); echo "PASS $2" | tee -a "$T/self.out"; else failn=$((failn+1)); echo "FAIL $2" | tee -a "$T/self.out"; fi; }
V="$HERE/deploy/gate_verdict.sh"
HEAD_L='閘門 2026-12-24 01:00:00 鎖已取得，沙箱 run.ABCDEF'
END0='閘門結束 2026-12-24 01:05:00 rc=0'

# 兩支子測試的真實輸出
sh "$HERE/tests/deploy_gate_test.sh" > "$T/sub1" 2>&1; r1=$?
sh "$HERE/tests/gate_run_prep_test.sh" > "$T/sub2" 2>&1; r2=$?
[ "$r1" = 0 ]; ok $? "deploy_gate_test.sh 本身通過（rc=${r1}）"
[ "$r2" = 0 ]; ok $? "gate_run_prep_test.sh 本身通過（rc=${r2}）"
[ -s "$T/sub1" ] && [ -s "$T/sub2" ]; ok $? "兩支都有輸出（空輸出等於沒測到）"

# mk <檔名> [插在「全套測試通過」前面的一行]
mk() {
    { echo "$HEAD_L"; echo "身分 itccra-gate；狀態目錄 dept_map.json form_secret pg.json"
      cat "$T/sub1" "$T/sub2"
      [ $# -ge 2 ] && printf '%s\n' "$2"
      echo "全套測試通過"; echo "$END0"; } > "$T/$1"
}
verdict() { o=$(sh "$V" "$T/$1" 2>&1); vr=$?; }

mk log_real
verdict log_real; [ "$vr" = 0 ]; ok $? "兩支真實輸出接成正常紀錄 → 判讀放行（rc=${vr}；${o}）"

# 從原始碼取實際印的略過行
L1=$(grep -o '⚠️ CI 略過[^"]*' "$HERE/deploy/run_tests.sh" | head -n 1)
L2=$(grep -o ' *⚠️ CI 略過[^"\\]*' "$HERE/tests/receipt_page_test.php" | head -n 1)
[ -n "$L1" ] && [ -n "$L2" ]; ok $? "從 run_tests.sh、receipt_page_test.php 取得實際印的略過行"
mk log_skip1 "$L1"
verdict log_skip1; [ "$vr" = 1 ]; ok $? "真實紀錄＋run_tests.sh 的略過行 → 擋下（rc=${vr}）"
mk log_skip2 "$L2"
verdict log_skip2; [ "$vr" = 1 ]; ok $? "真實紀錄＋receipt_page_test.php 的略過行（行首有空白）→ 擋下（rc=${vr}）"

# 每一處印出略過字樣的程式（echo／print／printf；排除判讀程式本身與這兩支測試的假紀錄）都要用判讀程式認得的格式
grep -rnE 'CI 略過' "$HERE/deploy" "$HERE/tests" "$HERE/site" "$HERE/lib" 2>/dev/null \
    | grep -E '(echo|print|printf)[[:space:]]*[("'\'']' \
    | grep -v -e '/deploy/gate_verdict.sh:' -e '/tests/deploy_gate_test.sh:' -e '/tests/gate_verdict_selflog_test.sh:' > "$T/emitters"
n=$(wc -l < "$T/emitters" | tr -d ' ')
bad=$(grep -vcE '["'\''][[:space:]]*⚠️ CI 略過' "$T/emitters")
[ "$n" -ge 2 ] && [ "$bad" = 0 ]; ok $? "印出略過字樣的程式 ${n} 處，格式全部是判讀程式認得的略過標記行（不符 ${bad} 處）"
[ "$bad" = 0 ] || sed 's/^/   /' "$T/emitters" | grep -vE '["'\''][[:space:]]*⚠️ CI 略過'

! grep -qF 'CI 略過' "$T/self.out"; ok $? "本支輸出沒有判讀程式要擋的字樣"
echo "閘門判讀回歸測試（真實輸出）：通過 $pass、失敗 $failn"
[ "$failn" = 0 ]
