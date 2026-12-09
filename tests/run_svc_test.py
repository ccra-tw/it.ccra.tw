# -*- coding: utf-8 -*-
"""在 ITSrv01 暫存目錄跑資訊服務申請的伺服器端測試（不動正式站）。
把 repo 的 lib/、site/、deploy/ 複製到 /tmp/itccra-test/，把頁面裡的 /var/www/it-lib/ 改指向暫存 lib，
再以 www-data 身分執行 tests/svc_apply_test.php（測試資料表為 *_test schema）。
用法：python tests/run_svc_test.py"""
import os, subprocess, sys
sys.stdout.reconfigure(encoding="utf-8")
HOST = os.environ.get("ITCCRA_HOST", "itsu@itsrv01")
KEY = os.path.expanduser("~/.ssh/id_ed25519_itsu")
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
T = "/tmp/itccra-test"
ssh = ["ssh", "-i", KEY, "-o", "BatchMode=yes", HOST]
subprocess.run(ssh + [f"rm -rf {T} && mkdir -p {T}"], check=True)
# 收據補印逐字相同的基準（tests/receipt_batchA_test.php）：從 git 取出改版前 main 的 site/receipt/print.php，
# 只放進這次的暫存目錄（site/receipt/print_baseline.php），不進 repo、不會部署。RCPT_BASELINE_REF 可改基準提交。
import tempfile
BASE_REF = os.environ.get("RCPT_BASELINE_REF", "eaef8b2")
bdir = tempfile.mkdtemp(prefix="rcpt-baseline-")
os.makedirs(os.path.join(bdir, "site", "receipt"))
with open(os.path.join(bdir, "site", "receipt", "print_baseline.php"), "wb") as fh:
    fh.write(subprocess.run(["git", "-C", ROOT, "show", f"{BASE_REF}:site/receipt/print.php"], capture_output=True, check=True).stdout)
subprocess.run(["tar", "-C", ROOT, "-cf", "-", "lib", "site", "tests", "deploy", "-C", bdir, "site/receipt/print_baseline.php"], stdout=open(os.path.join(os.environ.get("TEMP", "/tmp"), "itccra-test.tar"), "wb"), check=True)
subprocess.run(["scp", "-q", "-i", KEY, os.path.join(os.environ.get("TEMP", "/tmp"), "itccra-test.tar"), f"{HOST}:{T}/t.tar"], check=True)
cmd = (f"cd {T} && tar -xf t.tar && grep -rl /var/www/it-lib/ site deploy/hostlog_cli.php | xargs sed -i 's#/var/www/it-lib/#{T}/lib/#g' && "
       f"chmod -R a+rX {T} && sudo -n -u www-data php {T}/tests/svc_apply_test.php {T}/site {T}/lib; rc=$?; sudo -n -u www-data php {T}/tests/push_prefs_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/survey_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/addr_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/devprojects_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/systems_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/pcinv_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/prereview_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/zabbix_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/hostlog_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data php {T}/tests/wish_test.php {T}/site {T}/lib || rc=1; sudo -n -u www-data timeout 600 php -d memory_limit=512M {T}/tests/receipt_batchA_test.php {T}/site {T}/lib || rc=1; sudo -n install -d -o www-data -g www-data -m 755 /var/lib/it-ccra/fpmprobe; sudo -n -u www-data python3 {T}/tests/fpm_probe.py {T}/lib || rc=1; rm -rf {T}; exit $rc")
sys.exit(subprocess.run(ssh + [cmd]).returncode)
