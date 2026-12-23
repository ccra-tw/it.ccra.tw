#!/bin/sh
# GitHub Actions 的測試入口（Planner NR77Csvk，MplBTsyx 第②項）：review/* 分支推上來時跑和部署閘門同一份 deploy/run_tests.sh，
# 審查人不必等主機。由 .github/workflows/review-tests.yml 呼叫，只在 GitHub 的一次性 runner 上跑。
#   ・待測版本照 deploy.sh 的做法：git archive 出 lib site tests deploy，補上收據補印的基準 print_baseline.php
#   ・假狀態目錄 /var/lib/it-ccra：pg.json 指向 workflow 的 PostgreSQL 服務容器（拋棄式帳密，只存在這次 runner），
#     form_secret 每次隨機產生；部門對照表由 run_tests.sh 自己複製 tests/fixtures 的假資料
#   ・沒有任何正式資料、密鑰或主機位址；/opt/addr-tool（主機私有工具）不存在，run_tests.sh 會略過 addr_test 並印出
# 🔴 不在 GitHub Actions 就拒絕執行：這支會用 sudo 建 /var/lib/it-ccra、改 /run/php 擁有者，不可在主機或個人電腦上跑。
# 用法（workflow 內）：sh tests/ci_run.sh
set -eu
[ "${GITHUB_ACTIONS:-}" = true ] && [ "${CI:-}" = true ] && [ ! -e /opt/it.ccra.tw ] \
    || { echo "❌ tests/ci_run.sh 只在 GitHub Actions runner 上執行" >&2; exit 2; }
: "${PGHOST:?需要 PGHOST}" "${PGDATABASE:?需要 PGDATABASE}" "${PGUSER:?需要 PGUSER}" "${PGPASSWORD:?需要 PGPASSWORD}"
REPO=$(cd "$(dirname "$0")/.." && pwd)
W=$(mktemp -d "${RUNNER_TEMP:-/tmp}/itccra-ci.XXXXXX")
T="$W/t"
mkdir -p "$T"
git -C "$REPO" archive HEAD lib site tests deploy | tar -x -C "$T"
git -C "$REPO" show "${RCPT_BASELINE_REF:-eaef8b2}:site/receipt/print.php" > "$T/site/receipt/print_baseline.php"
ME=$(id -un)
sudo install -d -o "$ME" -g "$ME" -m 0700 /var/lib/it-ccra
sudo install -d -o "$ME" -g "$ME" -m 0755 /run/php
python3 -c 'import json,os,sys;json.dump({"host":os.environ["PGHOST"],"db":os.environ["PGDATABASE"],"user":os.environ["PGUSER"],"pass":os.environ["PGPASSWORD"]},open(sys.argv[1],"w"))' /var/lib/it-ccra/pg.json
python3 -c 'import secrets;print(secrets.token_hex(32))' > /var/lib/it-ccra/form_secret
chmod 0600 /var/lib/it-ccra/pg.json /var/lib/it-ccra/form_secret
echo "CI：$(php -r 'echo PHP_VERSION;')、$(php-fpm8.5 -v 2>/dev/null | head -1 | cut -c1-20)、PostgreSQL $(psql -tAc 'show server_version' 2>/dev/null)"
ITCCRA_GATE=1 ITCCRA_CI=1 sh "$T/deploy/run_tests.sh" "$T"
