<?php
// 戰情室「資安戰情」lib/security.php 測試。用法：php tests/security_test.php <lib 目錄>
// 重點是大沈 v0 的規則：失敗或過期不可顯示成正常、只有完整查詢回空才算 0。
$lib = $argv[1] ?? 'lib';
if (!defined('STATE_DIR')) define('STATE_DIR', sys_get_temp_dir());
require $lib . '/security.php';
$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) $pass++; else { $fail++; echo "FAIL: $m\n"; } }
$now = 2000000000;

// sec_section_state
ok(sec_section_state(null, $now)['ok'] === false, '沒有資料要標不正常');
ok(sec_section_state(['ok' => true, 'at' => $now - 60], $now)['ok'] === true, '一分鐘前成功＝正常');
$s = sec_section_state(['ok' => false, 'at' => $now - 60, 'err' => 'x'], $now);
ok($s['ok'] === false && str_contains($s['note'], '失敗'), '收集失敗要標過期且說明');
ok(sec_section_state(['ok' => true, 'at' => $now - 3 * 3600], $now)['ok'] === false, '三小時前的資料算過期');
ok(sec_section_state(['ok' => true, 'at' => '123'], $now)['ok'] === false, 'at 型別錯誤不採用');
ok(sec_section_state(['ok' => true, 'at' => $now - 20 * 60], $now, SEC_ZBX_STALE_SEC)['ok'] === false, '設備快取 20 分鐘沒動算過期');

// sec_zbx_problems：只取警告以上，依嚴重度再依時間排序；壞列略過不拋錯
$zc = ['hosts' => [
    ['name' => '甲機', 'problems' => [['name' => '資訊', 'severity' => 1, 'clock' => 5], ['name' => '警告A', 'severity' => 2, 'clock' => 10]]],
    ['name' => '乙機', 'problems' => [['name' => '嚴重B', 'severity' => 4, 'clock' => 3], ['name' => '壞', 'severity' => '4']]],
    'not-array',
]];
$p = sec_zbx_problems($zc);
ok(count($p) === 2, '只留警告以上且略過型別錯誤：' . count($p));
ok($p[0]['name'] === '嚴重B' && $p[1]['name'] === '警告A', '嚴重度高的排前面');
ok(sec_zbx_problems(null) === [], '沒有快取回空陣列');

// sec_tickets_by_host：其他／跨主機排最後、主機名不分大小寫排序
$g = sec_tickets_by_host([
    ['title' => 'a', 'host' => '其他／跨主機'], ['title' => 'b', 'host' => 'eclass'],
    ['title' => 'c', 'host' => 'CCEAW2012'], ['title' => 'd', 'host' => 'eclass'], 'bad',
]);
ok(array_keys($g) === ['CCEAW2012', 'eclass', '其他／跨主機'], '歸群順序：' . implode(',', array_keys($g)));
ok(count($g['eclass']) === 2, '同主機歸在一起');

// sec_backup_late
ok(sec_backup_late(['at' => date('c', $now - 3600), 'max_h' => 30], $now) === false, '一小時前備份不算逾時');
ok(sec_backup_late(['at' => date('c', $now - 31 * 3600), 'max_h' => 30], $now) === true, '31 小時前算逾時');
ok(sec_backup_late(['at' => 'garbage'], $now) === true, '時間讀不懂要當逾時（不可當正常）');
ok(sec_backup_late([], $now) === true, '沒有時間要當逾時');

ok(sec_sev_label('high') === '高' && sec_sev_label('') === '—', '嚴重度標籤');
ok(zbx_sev_label(4) === '嚴重', 'Zabbix 等級標籤');

// sec_key_issues：只取高風險票（逾期排前）、嚴重以上告警、逾時備份
$k = sec_key_issues(
    [['title' => 'a', 'sev' => 'high', 'due' => '2027-01-01'], ['title' => 'b', 'sev' => 'mid'],
     ['title' => 'c', 'sev' => 'high', 'due' => '2026-12-01', 'overdue' => true], 'bad'],
    [['host' => 'x', 'name' => 'n', 'sev' => 2, 'clock' => 1], ['host' => 'y', 'name' => 'm', 'sev' => 4, 'clock' => 1]],
    [['name' => '舊', 'at' => date('c', $now - 40 * 3600)], ['name' => '新', 'at' => date('c', $now - 3600)]], $now);
ok(array_column($k['tickets'], 'title') === ['c', 'a'], '重點票只取高風險、逾期排前：' . implode(',', array_column($k['tickets'], 'title')));
ok(count($k['zbx']) === 1 && $k['zbx'][0]['host'] === 'y', '只取嚴重以上告警');
ok(count($k['backups']) === 1 && $k['backups'][0]['name'] === '舊', '只取逾時備份');

// 大沈 12/16 審查：缺來源不可顯示 0
ok(sec_cf_total(null)['num'] === '未知', 'Cloudflare 沒有資料顯示未知');
ok(sec_cf_total(['zones' => [['name' => 'a', 'err' => 'x']]])['num'] === '未知', '只有失敗網域顯示未知');
$c = sec_cf_total(['zones' => [['name' => 'a', 'blocked' => 5], ['name' => 'b', 'err' => 'x']]]);
ok($c['num'] === '至少 5' && $c['bad_zones'] === 1, '部分失敗顯示至少 N：' . $c['num']);
ok(sec_cf_total(['zones' => [['name' => 'a', 'blocked' => 0], ['name' => 'b', 'blocked' => 0]]])['num'] === '0', '完整查詢都是 0 才顯示 0');
ok(sec_cf_total(['zones' => [['name' => 'a', 'blocked' => '7']]])['num'] === '未知', 'blocked 型別錯誤當失敗');
ok(sec_ticket_count(null) === null && sec_ticket_count(['ok' => false, 'err' => 'x']) === null, '沒有計數時張數未知');
ok(sec_ticket_count(['count' => 0, 'items' => []]) === 0, '完整查詢 0 張才是 0');
ok(str_contains(sec_section_state(['ok' => true, 'at' => $now - 20 * 60], $now, SEC_ZBX_STALE_SEC)['note'], '15 分鐘'), '15 分鐘門檻用分鐘顯示');
ok(sec_dur(7200) === '2 小時' && sec_dur(5400) === '1.5 小時', '小時門檻文字');

// 大沈 12/16 22:31 複審：明細與總覽共用網域有效性
ok(sec_zone_valid(['name' => 'a', 'blocked' => 7]) === true, '有整數 blocked 的網域有效');
ok(sec_zone_valid(['name' => 'b']) === false, '缺 blocked 的網域無效（明細顯示未知，不顯示 0）');
ok(sec_zone_valid(['name' => 'c', 'blocked' => 3, 'err' => 'x']) === false, '有 err 的網域無效');
ok(sec_zone_valid(['name' => 'd', 'blocked' => '0']) === false, 'blocked 是字串時無效');
ok(sec_zone_valid('x') === false, '非陣列無效');
$c = sec_cf_total(['zones' => [['name' => 'a', 'blocked' => 7], ['name' => 'b'], ['name' => 'c', 'err' => 'x']]]);
ok($c['num'] === '至少 7' && $c['bad_zones'] === 2, '大沈假資料：總覽至少 7、2 個網域不完整');

// 置頂區：沒有成功紀錄的來源寫未知、不寫 0
$none = ['tickets' => [], 'zbx' => [], 'backups' => []];
$h = sec_key_header($none, ['tickets' => false, 'zbx' => false, 'backups' => false], ['tickets' => false, 'zbx' => false, 'backups' => false]);
ok(!preg_grep('/ 0 /u', $h['parts']) && count(preg_grep('/未知$/u', $h['parts'])) === 3, '三個來源都無紀錄時標頭三項都寫未知：' . implode('、', $h['parts']));
ok(str_starts_with($h['empty'], '未知：') && $h['empty_stale'], '三個來源都無紀錄時空狀態寫未知，不說沒有高風險：' . $h['empty']);
$h = sec_key_header($none, ['tickets' => true, 'zbx' => false, 'backups' => true], ['tickets' => true, 'zbx' => false, 'backups' => true]);
ok(str_contains($h['empty'], '嚴重設備告警') && str_starts_with($h['empty'], '未知：'), '單一來源無紀錄也不能說沒有高風險：' . $h['empty']);
$h = sec_key_header($none, ['tickets' => true, 'zbx' => true, 'backups' => true], ['tickets' => true, 'zbx' => false, 'backups' => true]);
ok($h['empty'] === '上次成功的結果沒有高風險項目；目前狀態未知。', '有紀錄但過期時寫上次結果');
$h = sec_key_header($none, ['tickets' => true, 'zbx' => true, 'backups' => true], ['tickets' => true, 'zbx' => true, 'backups' => true]);
ok($h['empty'] === '目前沒有高風險項目。' && !$h['empty_stale'], '三個來源都有且最新才說目前沒有');
$h = sec_key_header(['tickets' => [['sev' => 'high']], 'zbx' => [], 'backups' => []], ['tickets' => true, 'zbx' => false, 'backups' => true], ['tickets' => true, 'zbx' => false, 'backups' => true]);
ok($h['empty'] === null && !$h['all_fresh'] && $h['unknown'] === ['嚴重設備告警'], '有項目但部分來源未知時提示遺漏');

// 備份：沒有經驗證的成功時間＝未知，並列入置頂
ok(sec_backup_unknown(['name' => 'x', 'at' => null]) && sec_backup_unknown(['name' => 'x']) && sec_backup_unknown(['at' => 'bad-date']), '缺 at 或無法解析＝未知');
ok(!sec_backup_unknown(['at' => '2026-12-16T02:17:02+08:00']), '有效時間不是未知');
$k = sec_key_issues([], [], [['name' => 'a', 'at' => null], ['name' => 'b', 'at' => date('c', $now)]], $now);
ok(count($k['backups']) === 1 && $k['backups'][0]['name'] === 'a', '未知備份列入置頂、正常的不列');

// 大沈 12/16 第三次複審：資安票新鮮時間、items=[]、缺 count → 置頂與明細一樣是未知
$fresh = ['ok' => true, 'at' => $now, 'note' => ''];
$tkNoCount = ['ok' => true, 'at' => $now, 'items' => []];
$kn = sec_key_known($tkNoCount, $fresh, ['at' => $now, 'hosts' => []], $fresh, ['ok' => true, 'at' => $now, 'items' => []], $fresh);
ok($kn['tickets'] === false && sec_ticket_count($tkNoCount) === null, '缺 count 的資安票在置頂也判為不完整');
$h = sec_key_header(['tickets' => [], 'zbx' => [], 'backups' => []], $kn, ['tickets' => true, 'zbx' => true, 'backups' => true]);
ok(in_array('高風險資安票 未知', $h['parts'], true) && str_starts_with((string)$h['empty'], '未知：'), '缺 count 時置頂不說 0 張、不說目前沒有：' . implode('、', $h['parts']));
$kn2 = sec_key_known(['ok' => true, 'at' => $now, 'count' => 0, 'items' => []], $fresh, ['at' => $now], $fresh, ['ok' => true, 'at' => $now, 'items' => []], $fresh);
ok($kn2 === ['tickets' => true, 'zbx' => true, 'backups' => true], '三來源都完整時皆為 true');

// sec_read：壞檔回空陣列
$f = tempnam(sys_get_temp_dir(), 'sec');
file_put_contents($f, '{bad');
ok(sec_read($f) === [], '壞 JSON 回空陣列');
file_put_contents($f, json_encode(['v' => 1, 'cf' => ['ok' => true]]));
ok((sec_read($f)['v'] ?? 0) === 1, '正常檔讀得到');
unlink($f);

// 過期門檻 45 分鐘（15 分鐘排程連三輪沒更新）
ok(sec_section_state(['ok' => true, 'at' => $now - 30 * 60], $now)['ok'] === true, '30 分鐘前成功＝正常');
ok(sec_section_state(['ok' => true, 'at' => $now - 44 * 60], $now)['ok'] === true, '44 分鐘前成功＝正常');
ok(sec_section_state(['ok' => true, 'at' => $now - 46 * 60], $now)['ok'] === false, '46 分鐘沒更新＝過期');

// 作業系統／資料庫分類（熊哥 12/16）
ok(sec_ticket_kinds('【資安】🔴 CCEAW2012：Windows Server 2012 R2 與 SQL 2012 已停止安全更新') === ['os', 'db'], '同時屬兩類');
ok(sec_ticket_kinds('【資安】🔴 Kuo56：Windows Server 2003（2015 年已停止支援）') === ['os'], 'OS 停止支援');
ok(sec_ticket_kinds('【資安】🟠 eclass：Moodle 主機 Ubuntu 20.04 標準支援已結束') === ['os'], 'Ubuntu');
ok(sec_ticket_kinds('【資安】🟠 HQ：HQ 啟用 SMBv1') === ['os'], 'SMBv1 算作業系統設定');
ok(sec_ticket_kinds('【資安】🟠 HQoffice：SQL Server 2016 已過延伸支援') === ['db'], 'SQL Server 版本只算資料庫，不因 Server 字樣算作業系統');
ok(sec_ticket_kinds('【資安】🔴 HQ：網站用 jackchiang（sysadmin）連資料庫＋web.config 明文密碼') === ['db'], '資料庫帳號');
ok(sec_ticket_kinds('【資安】🟠 HQ：SQL 帳號：sa 啟用、密碼原則未套用') === ['db'], 'SQL 帳號');
ok(sec_ticket_kinds('【資安】🔴 Nymphas：食物銀行 FOODBANK 資料庫 14 個月沒有備份') === ['db'], '資料庫備份');
ok(sec_ticket_kinds('【資安】11/15 SQL 注入掃描 www.ccra.org.tw') === [], 'SQL 注入是網站問題，不算資料庫');
ok(sec_ticket_kinds('【資安】🔴 GLS 線上商城：結帳金額由瀏覽器傳入') === [], '網站程式問題不分類');
ok(sec_ticket_kinds('【資安】🟠 700H：DMZ_to_DMZ 全開') === [], '防火牆規則不分類');
$o = sec_osdb([
    ['title' => 'x：SQL Server 2016 已過支援', 'host' => 'Nymphas', 'sev' => 'mid'],
    ['title' => 'x：Windows Server 2003', 'host' => 'Wang40', 'sev' => 'high'],
    ['title' => 'x：SQL 2012 與 Windows Server 2012', 'host' => 'CCEAW2012', 'sev' => 'high'],
    ['title' => 'x：SQL 稽核未啟用', 'host' => 'HQ', 'sev' => 'low'],
    ['title' => 'x：SQL 無風險標記', 'host' => 'A'],
    ['title' => 'x：GLS 金額', 'host' => 'GLS', 'sev' => 'high'],
    'bad', ['host' => 'no-title'], ['title' => ['array'], 'host' => 'z'],
]);
ok(array_column($o['os'], 'host') === ['CCEAW2012', 'Wang40'], 'OS 依風險再依主機：' . implode(',', array_column($o['os'], 'host')));
ok(array_column($o['db'], 'host') === ['CCEAW2012', 'Nymphas', 'HQ', 'A'], 'DB 高→中→低→未標：' . implode(',', array_column($o['db'], 'host')));
ok(sec_osdb([]) === ['os' => [], 'db' => []], '空清單');
// 大沈 12/16 第八次複審：中英文、大小寫、整詞邊界
ok(sec_ticket_kinds('SQL injection 網站程式修補') === [], 'SQL injection 不算資料庫');
ok(sec_ticket_kinds('sql Injection 掃描') === [], '小寫 sql injection 不算資料庫');
ok(sec_ticket_kinds('SQLi 掃描結果') === [], 'SQLi 不算資料庫');
ok(sec_ticket_kinds('SQL注入（無空白）') === [], 'SQL注入無空白也不算');
ok(sec_ticket_kinds('ubuntu 安全更新') === ['os'], '小寫 ubuntu 算作業系統');
ok(sec_ticket_kinds('UBUNTU 22.04') === ['os'], '大寫 UBUNTU');
ok(sec_ticket_kinds('windows server 更新') === ['os'], '小寫 windows');
ok(sec_ticket_kinds('Linux 主機核心更新') === ['os'], 'Linux');
ok(sec_ticket_kinds('ssh 密碼登入') === ['os'], '小寫 ssh');
ok(sec_ticket_kinds('mssql 版本過舊') === ['db'], 'mssql');
ok(sec_ticket_kinds('mysql 帳號') === ['db'], '小寫 mysql');
ok(sec_ticket_kinds('PostgreSQL 18 升級') === ['db'], 'PostgreSQL 不被 SQL 注入排除');
ok(sec_ticket_kinds('MariaDB root 遠端登入') === ['db'], 'MariaDB');
ok(sec_ticket_kinds('sql server 2016') === ['db'], '小寫 sql server');
ok(sec_ticket_kinds('NLAB 專案') === [], 'NLAB 不是 NLA');
ok(sec_ticket_kinds('DSMX 報表') === [], 'DSMX 不是 DSM');
ok(sec_ticket_kinds('Windowsill 文件') === [], 'Windowsill 不是 Windows');
ok(sec_ticket_kinds('MySQLx 工具') === [], 'MySQLx 不是 MySQL');
ok(sec_ticket_kinds('NoSQL 評估') === [], 'NoSQL 不算');
ok(sec_ticket_kinds('visa 啟用') === [], 'visa 啟用 不是 sa 啟用');
ok(sec_ticket_kinds('Wang40：Windows Server 2003 與 SQL 2000') === ['os', 'db'], '兩類同時');
ok(sec_short_title('【資安】🔴 Kuo56：Windows Server 2003', 'Kuo56') === 'Windows Server 2003', '去標籤與主機名');
ok(sec_short_title('【暫緩】【資安】🟡 CCEAW2012、May41：本機密碼原則', 'CCEAW2012') === 'CCEAW2012、May41：本機密碼原則', '冒號前不是單一主機名就保留');
ok(sec_short_title('資料庫加密分層規劃：逐台現況與做法', '其他／跨主機') === '資料庫加密分層規劃：逐台現況與做法', '沒有主機前綴的標題不可被截掉');
ok(sec_short_title('【資安】主機架構圖＋網站／資料庫', '其他／跨主機') === '主機架構圖＋網站／資料庫', '只去標籤');


// 設備段：刷新失敗（大沈 12/16 第九次複審）
$zcOk = ['at' => $now - 120, 'hosts' => []];
$z = sec_zbx_state($zcOk, '', $now);
ok($z['ok'] === true && $z['at'] === $now - 120, '刷新成功、兩分鐘前＝正常');
$z = sec_zbx_state($zcOk, '暫時讀不到 Zabbix，以下為上次取得的資料。', $now);
ok($z['ok'] === false && $z['at'] === $now - 120 && str_contains($z['note'], '刷新失敗') && str_contains($z['note'], '目前狀態未知'), '刷新失敗即使兩分鐘內也標未知、保留上次時間');
$z = sec_zbx_state(['at' => $now - 20 * 60, 'hosts' => []], '', $now);
ok($z['ok'] === false && str_contains($z['note'], '目前狀態未知'), '刷新成功但快取 20 分鐘＝過期');
$z = sec_zbx_state(null, '讀不到 Zabbix，請稍後再試。', $now);
ok($z['ok'] === false && $z['at'] === null, '沒有快取又刷新失敗＝無資料');
ok(sec_zbx_state(null, '', $now)['note'] === '尚無資料', '沒有快取＝尚無資料');
$z = sec_zbx_state(['at' => '123', 'hosts' => []], '', $now);
ok($z['ok'] === false, 'at 型別錯誤不採用');
$k = sec_key_header(['tickets' => [], 'zbx' => [], 'backups' => []], ['tickets' => true, 'zbx' => true, 'backups' => true],
    ['tickets' => true, 'zbx' => sec_zbx_state($zcOk, 'x', $now)['ok'], 'backups' => true]);
ok($k['empty_stale'] === true && !str_contains($k['empty'], '目前沒有高風險'), '置頂匯總：設備刷新失敗時不可說目前沒有高風險');

echo "security_test: $pass pass, $fail fail\n";
exit($fail ? 1 : 0);
