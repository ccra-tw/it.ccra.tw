# -*- coding: utf-8 -*-
"""在 ITSrv01 暫存目錄跑資訊服務申請的伺服器端測試（不動正式站）。
把 repo 的 lib/、site/、deploy/ 複製到 /tmp/itccra-test/，把頁面裡的 /var/www/it-lib/ 改指向暫存 lib，
再經 deploy/gate_run.sh 隔離沙箱執行 deploy/run_tests.sh（與部署閘門同一份測試清單與同一把鎖；測試庫 itccra_gate）。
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
# 測試清單在 deploy/run_tests.sh，一律經 deploy/gate_run.sh 的隔離沙箱跑（itccra-gate 身分、測試庫 itccra_gate），
# 與部署閘門共用同一把鎖（/run/itccra-gate.lock），兩邊不會同時用到測試庫（大沈 ad4c7e3 審查第 3 點）。
# 執行器只用正式站已部署、可信的那份；找不到就中止，絕不用這次上傳的候選版（候選版會以 sudo 執行，
# 等於讓待審程式碼以 root 跑，大沈 40189e5 審查第 1 點）。閘門首次啟用要在隔離環境另外驗。
GR = "/opt/it.ccra.tw/deploy/gate_run.sh"
cmd = (f"cd {T} && mkdir src && tar -xf t.tar -C src && "
       f"if [ ! -f {GR} ]; then echo \"中止：正式站沒有已部署的 {GR}，不用候選版執行器\"; rm -rf {T}; exit 3; fi; "
       f"sudo -n sh {GR} {T}/src {T}/gate.log; rc=$?; cat {T}/gate.log; rm -rf {T}; exit $rc")
sys.exit(subprocess.run(ssh + [cmd]).returncode)
