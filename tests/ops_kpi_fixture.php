<?php
// 戰情室摘要列的假資料（測試與假資料頁共用，不含真實姓名、email 用 example.org）。
// 兩組：zero＝每類都有資料但都已處理或在昨天 → 全部 0；mixed＝每類混合已處理／待處理，含昨天、今天、明天。
// 欄位只放篩選會看的幾個，與正式資料表同名。$today 是今天 00:00 的 Unix 時間。
function ops_kpi_fixture(string $set, int $today): array {
    $d = fn(int $days, string $hm = '10:00') => date('c', strtotime(date('Y-m-d', $today + $days * 86400) . " $hm"));
    if ($set === 'zero') {
        return [
            'svc' => [['id' => 1, 'status' => 'done', 'title' => '已結案的申請'], ['id' => 2, 'status' => 'rejected', 'title' => '不核准的申請']],
            'repair' => [['id' => 1, 'status' => 'done', 'title' => '已修好的印表機']],
            'ai' => [['id' => 1, 'decision' => 'approve', 'name' => '測試甲']],
            'shortlink' => [['id' => 1, 'decision' => 'approve', 'name' => '測試乙']],
            'cafe' => [['id' => 1, 'decision' => 'approve', 'email' => 'a@example.org'], ['id' => 2, 'decision' => null, 'email' => 'member@example.org']],
            'members' => ['member@example.org'],
            'meet' => [['id' => 1, 'start' => $d(-1), 'subject' => '昨天的約']],
            'mons' => [['friendly_name' => '站台一', 'status' => 2], ['friendly_name' => '站台二', 'status' => 0]],
            'zbx' => [['name' => '主機一', 'avail' => 1, 'problems' => 0]],
        ];
    }
    return [
        'svc' => [['id' => 1, 'status' => 'review', 'title' => '待主任核准'], ['id' => 2, 'status' => 'intake', 'title' => '待受理'],
                  ['id' => 3, 'status' => 'doing', 'title' => '處理中'], ['id' => 4, 'status' => 'done', 'title' => '已結案']],
        'repair' => [['id' => 1, 'status' => 'new', 'title' => '新報修'], ['id' => 2, 'status' => 'doing', 'title' => '處理中報修'],
                     ['id' => 3, 'status' => 'hold', 'title' => '等零件'], ['id' => 4, 'status' => 'done', 'title' => '已修好甲'], ['id' => 5, 'status' => 'done', 'title' => '已修好乙']],
        'ai' => [['id' => 1, 'decision' => null, 'name' => '測試丙'], ['id' => 2, 'decision' => 'approve', 'name' => '測試丁'], ['id' => 3, 'decision' => 'reject', 'name' => '測試戊']],
        'shortlink' => [['id' => 1, 'decision' => null, 'name' => '測試己'], ['id' => 2, 'decision' => '', 'name' => '測試庚'], ['id' => 3, 'decision' => 'approve', 'name' => '測試辛']],
        'cafe' => [['id' => 1, 'decision' => null, 'email' => 'c1@example.org'], ['id' => 2, 'decision' => null, 'email' => 'c2@example.org'],
                   ['id' => 3, 'decision' => null, 'email' => 'C3@Example.org'], ['id' => 4, 'decision' => null, 'email' => 'member@example.org'],
                   ['id' => 5, 'decision' => 'reject', 'email' => 'c5@example.org']],
        'members' => ['member@example.org'],
        'meet' => [['id' => 1, 'start' => $d(-1, '15:00'), 'subject' => '昨天的約'], ['id' => 2, 'start' => $d(0, '00:00'), 'subject' => '今天 00:00 的約'],
                   ['id' => 3, 'start' => $d(1), 'subject' => '明天的約']],
        'mons' => [['friendly_name' => '疑似斷線站', 'status' => 8], ['friendly_name' => '斷線站', 'status' => 9],
                   ['friendly_name' => '正常站', 'status' => 2], ['friendly_name' => '暫停站', 'status' => 0]],
        'zbx' => [['name' => '連不到的主機', 'avail' => 2, 'problems' => 0], ['name' => '有問題的主機', 'avail' => 1, 'problems' => 1],
                  ['name' => '正常主機甲', 'avail' => 1, 'problems' => 0], ['name' => '正常主機乙', 'avail' => 1, 'problems' => 0]],
    ];
}

// 照 site/ops/index.php 的接法算出 kpi_cells 要的 8 個數字
function ops_kpi_counts(array $fx, int $today): array {
    return ['servers' => kpi_zb_bad($fx['zbx']), 'hosts' => count(kpi_mon_bad($fx['mons'])), 'repair' => count(kpi_open_repairs($fx['repair'])),
            'svc' => count(kpi_svc_wait($fx['svc'])), 'ai' => count(kpi_undecided($fx['ai'])), 'shortlink' => count(kpi_undecided($fx['shortlink'])),
            'cafe' => count(kpi_cafe_pending($fx['cafe'], $fx['members'])), 'meet' => count(kpi_meets_upcoming($fx['meet'], $today))];
}
