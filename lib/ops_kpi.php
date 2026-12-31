<?php
// 戰情室摘要列（zC7F3Dr- 項目 A，PLAN v0.3.1）：每一格「算哪些筆」的條件都寫在這裡，
// site/ops/index.php 的各區塊與摘要列共用同一組函式，數字與區塊不會各算各的。
// 函式只吃陣列、不查資料庫，tests/ops_kpi_test.php 直接餵假資料驗筆數（大沈 12/31 審查：靜態比對原始碼驗不出條件被改）。

// 資訊報修：狀態不是 done 的都算未完成
function kpi_open_repairs(array $rows): array {
    return array_values(array_filter($rows, fn($r) => ($r['status'] ?? '') !== 'done'));
}

// AI 申請、縮址申請：還沒有決定（核准／不核准）的
function kpi_undecided(array $rows): array {
    return array_values(array_filter($rows, fn($r) => empty($r['decision'])));
}

// 咖啡廳加入申請：沒有決定、而且還不是頻道成員（成員清單由本機同步，email 已是小寫）
function kpi_cafe_pending(array $rows, array $members): array {
    return array_values(array_filter($rows, fn($r) => empty($r['decision']) && !in_array(strtolower((string)($r['email'] ?? '')), $members, true)));
}

// 資訊服務申請：摘要列只算「待主任核准（review）」與「待受理（intake）」，處理中（doing）不算
const KPI_SVC_WAIT = ['review', 'intake'];
function kpi_svc_wait(array $rows): array {
    return array_values(array_filter($rows, fn($r) => in_array($r['status'] ?? '', KPI_SVC_WAIT, true)));
}

// 主任有約：開始時間在今天 00:00（含）以後的；$todayStart 是今天 00:00 的 Unix 時間
function kpi_meets_upcoming(array $rows, int $todayStart): array {
    return array_values(array_filter($rows, function ($r) use ($todayStart) {
        $t = strtotime((string)($r['start'] ?? ''));
        return $t !== false && $t >= $todayStart;
    }));
}

// 網站監控：UptimeRobot 狀態 8（疑似斷線）、9（斷線）
function kpi_mon_bad(array $mons): array {
    return array_values(array_filter($mons, fn($m) => in_array((int)($m['status'] ?? 0), [8, 9], true)));
}

// 設備異常：Zabbix 主機連不到（avail 不是 1）或有未解除的問題
function kpi_zb_bad(array $hosts): int {
    return count(array_filter($hosts, fn($x) => ($x['avail'] ?? null) !== 1 || !empty($x['problems'])));
}

// 6 格與合計格的三個小連結。$n 是各區塊的筆數：servers hosts repair svc ai shortlink cafe meet。
// 每格：[區塊 id, 所屬分頁, 數字, 標籤]；合計格的大字＝三個小數字相加
function kpi_cells(array $n): array {
    $g = fn($k) => (int)($n[$k] ?? 0);
    $kpis = [
        ['servers', 'infra', $g('servers'), '設備異常'],
        ['hosts', 'infra', $g('hosts'), '網站監控異常'],
        ['repair', 'apply', $g('repair'), '資訊報修未完成'],
        ['svc', 'apply', $g('svc'), '服務申請待核准／受理'],
        ['ai', 'apply', $g('ai') + $g('shortlink') + $g('cafe'), 'AI／縮址／咖啡廳待處理'],
        ['meet', 'apply', $g('meet'), '主任有約（今天起）'],
    ];
    $sub = ['ai' => [['ai', 'AI', $g('ai')], ['shortlink', '縮址', $g('shortlink')], ['cafe', '咖啡廳', $g('cafe')]]];
    return [$kpis, $sub];
}

// 摘要列的格子（不含外層 div.kpi）。href 用原生錨點 #<區塊 id>，沒有 JS 也能跳；
// data-tab／data-sec 給項目 B 的 hash 導覽用（PLAN v0.3.1 規則一、二）。小連結不能包進格子的 <a>（巢狀連結不合法），放在同一格內、大字下方
function kpi_html(array $kpis, array $sub): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $o = '';
    foreach ($kpis as [$anchor, $tab, $n, $label]) {
        $o .= '<div class="kcell ' . ($n ? 'hot' : 'zero') . '"><a href="#' . $e($anchor) . '" data-tab="' . $e($tab) . '" data-sec="' . $e($anchor) . '"><b>' . (int)$n . '</b><span>' . $e($label) . '</span></a>';
        if (isset($sub[$anchor])) {
            $o .= '<span class="ksub">';
            foreach ($sub[$anchor] as $i => [$sid, $sl, $sn]) {
                $o .= ($i ? '｜' : '') . '<a href="#' . $e($sid) . '" data-tab="' . $e($tab) . '" data-sec="' . $e($sid) . '">' . $e($sl) . ' ' . (int)$sn . '</a>';
            }
            $o .= '</span>';
        }
        $o .= "</div>\n";
    }
    return $o;
}

// ── 分頁（zC7F3Dr- 項目 B，PLAN v0.3.2 規則一）──
// 四個分頁；區塊歸屬同原型 v0.1。總覽不複製區塊：有待處理的區塊在 data-tabs 另加 overview。
const OPS_TABS = ['overview' => '總覽', 'infra' => '設備與資安', 'apply' => '申請與報修', 'tasks' => '任務與開發'];
const OPS_TAB_HOT = ['infra' => ['servers', 'hosts'], 'apply' => ['repair', 'svc', 'ai', 'shortlink', 'cafe', 'meet'], 'tasks' => ['planner']];

// 區塊的 data-tabs 屬性（含前導空白）；$hot 是各區塊待處理筆數
function ops_tabs_attr(array $hot, string $id, string $tab): string {
    return ' data-tabs="' . (!empty($hot[$id]) ? 'overview ' : '') . htmlspecialchars($tab, ENT_QUOTES, 'UTF-8') . '"';
}

// 分頁列：預設 hidden，沒有 JS 時不出現（全部區塊照順序顯示）；徽章＝該分頁有待處理的區塊數
function ops_tabbar_html(array $hot): string {
    $o = '<nav class="tabbar" id="tabbar" role="tablist" aria-label="戰情室分頁" hidden>';
    foreach (OPS_TABS as $k => $label) {
        $n = count(array_filter(OPS_TAB_HOT[$k] ?? [], fn($id) => !empty($hot[$id])));
        $o .= '<a role="tab" href="#tab=' . $k . '" data-tab="' . $k . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . ($n ? '<span class="tbadge" title="有待處理的區塊數">' . $n . '</span>' : '') . '</a>';
    }
    return $o . "</nav>\n" . '<p class="empty" id="ov-empty" data-tabs="overview" hidden>目前沒有待處理的事項，其他分頁可看完整清單。</p>';
}

// ── 收合（zC7F3Dr- 項目 C）──
// 區塊是 <details class="box secbox">：有待處理加 open；沒有的預設收合，標題後面加「無待處理」。沒有 JS 時照原生方式開合。
function ops_sec_open(array $hot, string $id): string {
    return !empty($hot[$id]) ? ' open' : '';
}
function ops_sec_nohot(array $hot, string $id): string {
    return !empty($hot[$id]) ? '' : '<span class="nohot">無待處理</span>';
}
