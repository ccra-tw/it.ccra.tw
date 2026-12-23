#!/bin/sh
# gate_run.sh 準備沙箱階段的隔離測試（大沈 c1ed681 複審）：所有外部命令換成替身，只記錄呼叫、不碰主機。
# 驗證：mktemp 失敗／沒有輸出／回傳非預期路徑時退出 78 且「零操作」（mktemp 之後沒有任何檔案命令被呼叫）；
#       之後任一步失敗退出 78，清理只刪本次 W；全部成功才會呼叫 systemd-run。
# 用法：sh tests/gate_run_prep_test.sh（不需要 root，不需要主機；只用一個 mktemp -d 出來的暫存區）
set -u
HERE=$(cd "$(dirname "$0")/.." && pwd)
T=$(mktemp -d) || { echo "測試自己建不了暫存區" >&2; exit 2; }
trap 'rm -rf "$T"' EXIT
G="$T/gate"
mkdir -p "$G/state-template" "$G/work" "$T/bin" "$T/src"
echo '{"host":"x"}' > "$G/state-template/pg.json"; echo s > "$G/state-template/form_secret"

# 待測腳本副本：只換 G 與 LOCK 兩行，各必須剛好換到一次
sed -e "s|^G=/var/lib/itccra-gate\$|G=$G|" -e "s|^LOCK=/run/itccra-gate.lock\$|LOCK=$T/lock|" "$HERE/deploy/gate_run.sh" > "$T/gate_run.sh"
[ "$(grep -c "^G=$G\$" "$T/gate_run.sh")" = 1 ] && [ "$(grep -c "^LOCK=$T/lock\$" "$T/gate_run.sh")" = 1 ] \
    || { echo "FAIL 無法在副本換掉 G／LOCK（腳本結構變了，測試要跟著改）" >&2; exit 1; }

# 替身：記錄「名稱 參數」到 ops.log；STUB_FAIL_<名稱>=1 時回 1
for c in cp install chown chmod rm python3 systemd-run flock; do
    cat > "$T/bin/$c" <<EOF
#!/bin/sh
echo "$c \$*" >> "$T/ops.log"
[ "$c" = systemd-run ] && echo "envci \${ITCCRA_CI-unset}" >> "$T/ops.log"   # hIFmYuhG：呼叫 systemd-run 時環境裡不可有 ITCCRA_CI
[ "$c" = systemd-run ] && [ "\${STUB_BREAK_LOG:-0}" = 1 ] && { /bin/rm -f "$T/run.log"; /bin/mkdir "$T/run.log"; }
eval "f=\\\${STUB_FAIL_$(echo $c | tr -- - _):-0}"
[ "\$f" = 1 ] && exit 1
exit 0
EOF
done
cat > "$T/bin/id" <<EOF
#!/bin/sh
echo "id \$*" >> "$T/ops.log"
[ "\${1:-}" = -u ] && echo 0
exit 0
EOF
# mktemp 替身：MKTEMP_MODE 決定行為
cat > "$T/bin/mktemp" <<EOF
#!/bin/sh
echo "mktemp \$*" >> "$T/ops.log"
case "\${MKTEMP_MODE}" in
  fail_empty) exit 1 ;;
  ok_empty)   exit 0 ;;
  outside)    echo /run; exit 0 ;;
  missing)    echo "$G/work/run.NOPE00"; exit 0 ;;
  symlink)    ln -s "$T/src" "$G/work/run.LINK00"; echo "$G/work/run.LINK00"; exit 0 ;;
  ok)         mkdir -p "$G/work/run.OKOK01"; echo "$G/work/run.OKOK01"; exit 0 ;;
esac
exit 1
EOF
chmod +x "$T/bin/"*

pass=0; failn=0
run() {  # run <名稱> <預期退出碼> <ops 檢查函式> [環境變數…]
    name=$1; want=$2; check=$3; shift 3
    rm -rf "$T/ops.log" "$T/err" "$T/run.log"; : > "$T/ops.log"
    rm -rf "$G/work"; mkdir -p "$G/work"
    env PATH="$T/bin:/usr/bin:/bin" "$@" sh "$T/gate_run.sh" "$T/src" "$T/run.log" 2> "$T/err" > /dev/null
    rc=$?
    if [ "$rc" = "$want" ] && $check; then
        pass=$((pass+1)); echo "PASS $name rc=${rc}｜$(head -c 160 "$T/err" | tr '\n' ' ')"
    else
        failn=$((failn+1)); echo "FAIL $name rc=${rc}（預期 $want）"; sed 's/^/   ops: /' "$T/ops.log"; sed 's/^/   err: /' "$T/err"
    fi
}
# 零操作：ops.log 只能有 id／flock／mktemp
zero_ops() { ! grep -qvE '^(id|flock|mktemp) ' "$T/ops.log"; }
# 失敗後清理只刪本次 W：rm 只能有一筆，且完整參數逐字等於本次目錄（大沈 e9624ca 複審）
only_w_removed() { [ "$(grep -c '^rm ' "$T/ops.log")" = 1 ] && grep -qxF "rm -rf $G/work/run.OKOK01" "$T/ops.log"; }
no_sandbox() { ! grep -q '^systemd-run ' "$T/ops.log"; }
cp_fail_check() { only_w_removed && no_sandbox && [ "$(grep -c '^cp ' "$T/ops.log")" = 1 ] && ! grep -q '^install ' "$T/ops.log"; }
inst_fail_check() { only_w_removed && no_sandbox && ! grep -q '^chown ' "$T/ops.log"; }
chown_fail_check() { only_w_removed && no_sandbox && ! grep -q '^chmod ' "$T/ops.log"; }
ok_check() { only_w_removed && grep -q '^systemd-run ' "$T/ops.log"; }

run "mktemp 回 1、無輸出" 78 zero_ops MKTEMP_MODE=fail_empty
run "mktemp 回 0、無輸出" 78 zero_ops MKTEMP_MODE=ok_empty
run "mktemp 回傳 /run"     78 zero_ops MKTEMP_MODE=outside
run "mktemp 回傳不存在的目錄" 78 zero_ops MKTEMP_MODE=missing
if ln -s "$T/src" "$T/linkprobe" 2>/dev/null && [ -L "$T/linkprobe" ]; then
    run "mktemp 回傳連結"      78 zero_ops MKTEMP_MODE=symlink
else
    echo "SKIP mktemp 回傳連結（這台的 ln -s 做不出符號連結，例如 Windows Git Bash）"
fi
run "複製待測版本失敗"      78 cp_fail_check MKTEMP_MODE=ok STUB_FAIL_cp=1
run "建立狀態目錄失敗"      78 inst_fail_check MKTEMP_MODE=ok STUB_FAIL_install=1
run "設定擁有者失敗"        78 chown_fail_check MKTEMP_MODE=ok STUB_FAIL_chown=1
py_fail_check() { only_w_removed && no_sandbox; }
run "改寫測試庫連線失敗"    78 py_fail_check MKTEMP_MODE=ok STUB_FAIL_python3=1
run "全部成功（沙箱回 0）"  0 ok_check MKTEMP_MODE=ok
run "全部成功（沙箱回 1）"  1 ok_check MKTEMP_MODE=ok STUB_FAIL_systemd_run=1
run "沙箱回 0 但結束紀錄寫不進去" 78 ok_check MKTEMP_MODE=ok STUB_BREAK_LOG=1
# hIFmYuhG：呼叫端帶 ITCCRA_CI=1 進來，gate_run.sh 要自己清掉，且 systemd-run 一定帶 UnsetEnvironment=ITCCRA_CI
ci_check() { ok_check && grep -qx 'envci unset' "$T/ops.log" && grep -qE '^systemd-run .* -p UnsetEnvironment=ITCCRA_CI( |$)' "$T/ops.log"; }
run "呼叫端帶 ITCCRA_CI=1：清除並加 UnsetEnvironment" 0 ci_check MKTEMP_MODE=ok ITCCRA_CI=1
echo "gate_run 準備階段隔離測試：通過 $pass、失敗 $failn"
[ "$failn" = 0 ]
