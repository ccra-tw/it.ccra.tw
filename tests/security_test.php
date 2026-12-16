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

// sec_read：壞檔回空陣列
$f = tempnam(sys_get_temp_dir(), 'sec');
file_put_contents($f, '{bad');
ok(sec_read($f) === [], '壞 JSON 回空陣列');
file_put_contents($f, json_encode(['v' => 1, 'cf' => ['ok' => true]]));
ok((sec_read($f)['v'] ?? 0) === 1, '正常檔讀得到');
unlink($f);

echo "security_test: $pass pass, $fail fail\n";
exit($fail ? 1 : 0);
