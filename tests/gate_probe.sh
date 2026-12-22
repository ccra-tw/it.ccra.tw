#!/bin/sh
# 部署閘門沙箱的邊界探測（大沈 40189e5 審查第 2 點要的原始紀錄；Planner MplBTsyx）。
# 只由 sh deploy/gate_run.sh --probe <待測目錄> <紀錄檔> 呼叫，與全套測試用同一組沙箱參數。
# 只印路徑、數量與連線結果，不印任何檔案內容。
set -u
[ "${ITCCRA_GATE:-}" = 1 ] || { echo "❌ 只能由 gate_run.sh --probe 執行"; exit 2; }
T=${1:?需要待測目錄}
echo "== 身分：$(id)"
echo "== 一、資料位置（白名單式掛載後應只剩測試需要的）"
for d in /opt /var/www /var/lib /var/backups /var/cache /var/spool /var/mail /var/log /srv /home /root /mnt /media; do
    if [ -e "$d" ]; then
        n=$(find "$d" -xdev -type f -readable 2>/dev/null | wc -l)
        echo "$d：可讀檔 $n；第一層：$(ls -A "$d" 2>/dev/null | tr '\n' ' ')"
    else
        echo "$d：不存在"
    fi
done
echo "== 二、/opt/addr-tool（獨立唯讀測試副本）"
find /opt/addr-tool -maxdepth 2 2>/dev/null | sort
touch /opt/addr-tool/tools/.w 2>/dev/null && { echo "❌ 測試副本可寫"; rm -f /opt/addr-tool/tools/.w; } || echo "寫入測試副本：拒絕（正確）"
echo "== 三、/etc 底下可讀、內文含帳密字樣的檔案（只列路徑）"
find /etc -type f -readable 2>/dev/null | while read -r f; do
    grep -qiE 'password|passwd *=|secret|token|api[_-]?key|private key' "$f" 2>/dev/null && echo "$f"
done | grep -vE '^/etc/(ssl/certs|ca-certificates|ssh/ssh_config|ssh/sshd_config|login\.defs|security/|pam\.d/|apparmor|php/[0-9.]+/[a-z]+/php\.ini|bash_completion|lighttpd/conf-available|apache2/|debconf\.conf|ssh/ssh_config\.d|ssh/sshd_config\.d)' | sort
echo "== 四、可寫位置（除本次工作目錄與 /tmp）"
for d in / /etc /opt /var /var/lib /usr /srv; do [ -w "$d" ] && echo "❌ 可寫：$d"; done
echo "（列完）"
echo "== 五、資料庫可連目標（itccra_gate 角色，用沙箱假狀態目錄的連線設定）"
php -r '
$c = json_decode(file_get_contents("/var/lib/it-ccra/pg.json"), true);
foreach (["itccra_gate","itccra","relief","zabbix","church_db_demo","postgres"] as $db) {
  try { new PDO("pgsql:host={$c["host"]};dbname=$db", $c["user"], $c["pass"], [PDO::ATTR_TIMEOUT=>5]); echo "{$db}：可連\n"; }
  catch (Throwable $e) { $m = $e->getMessage(); echo "{$db}：拒絕（" . (preg_match("/pg_hba.conf rejects connection|no pg_hba.conf entry|permission denied|does not exist/", $m, $x) ? $x[0] : "其他錯誤") . "）\n"; }
}'
echo "== 六、本機服務埠（只測 TCP 能不能連）"
php -r 'foreach ([22,80,443,3306,5432,6379,8080,10050,10051] as $p) { $s = @fsockopen("127.0.0.1", $p, $e, $m, 3); echo "127.0.0.1:$p " . ($s ? "可連" : "不通") . "\n"; if ($s) fclose($s); }'
echo "== 六之二、MariaDB 不帶密碼（本機 socket）"
php -r 'foreach (["root","itccra-gate",""] as $u) { try { new PDO("mysql:unix_socket=/run/mysqld/mysqld.sock", $u, ""); echo "使用者「{$u}」：可登入\n"; } catch (Throwable $e) { echo "使用者「{$u}」：拒絕\n"; } }'
echo "== 七、sudo"
sudo -n true 2>&1 | head -1
echo "== 探測結束"
