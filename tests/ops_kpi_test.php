<?php
// 戰情室摘要列（zC7F3Dr- 項目 A，PLAN v0.3.1）的測試。
// 一、行為：直接餵假資料給 lib/ops_kpi.php 的篩選函式，斷言每一格算到的筆數（含已處理、昨天、今天、明天）。
//     大沈 12/31 審查指出舊版只讀原始碼：把 intake 換成別的狀態，舊測試照樣通過。這一段在那種改法下會失敗。
// 二、格子：kpi_cells／kpi_html 的順序、分頁、合計＝三個小數字、0 灰色、原生錨點。
// 三、接線：site/ops/index.php 的區塊與摘要列都用同一組函式、每格指到頁面上存在且唯一的區塊、摘要列不另查資料庫。
// 整頁畫面另用 tests/ops_kpi_page.php 以同一組函式產生假資料頁（戰情室整頁在測試庫開不起來，見 svc_apply_test.php 末段）。
// 用法：php tests/ops_kpi_test.php <site 目錄> <lib 目錄>（由 deploy/run_tests.sh 呼叫）
$SITE = $argv[1];
$LIB = $argv[2];
require "$LIB/ops_kpi.php";
require __DIR__ . '/ops_kpi_fixture.php';
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }

echo "一、各格算哪些筆（假資料）\n";
$today = strtotime('2026-12-31 00:00:00');
$fx = ops_kpi_fixture('mixed', $today);
ok(count(kpi_svc_wait($fx['svc'])) === 2, '服務申請：review 1＋intake 1＋doing 1＋done 1 → 2（處理中與已完成不算）');
ok(array_column(kpi_svc_wait($fx['svc']), 'status') === ['review', 'intake'], '服務申請：算到的正是 review 與 intake');
ok(count(kpi_svc_wait([['status' => 'intake']])) === 1, '服務申請：只有一筆 intake 也要算 1');
ok(count(kpi_open_repairs($fx['repair'])) === 3, '報修：new／doing／hold 各 1＋done 2 → 3');
ok(count(kpi_undecided($fx['ai'])) === 1, 'AI：未決定 1＋已核准 1＋已婉拒 1 → 1');
ok(count(kpi_undecided($fx['shortlink'])) === 2, '縮址：未決定 2＋已核准 1 → 2');
ok(count(kpi_cafe_pending($fx['cafe'], $fx['members'])) === 3, '咖啡廳：未決定 3（其中大寫 email 1）＋已是成員 1＋已決定 1 → 3');
ok(count(kpi_meets_upcoming($fx['meet'], $today)) === 2, '主任有約：昨天 1＋今天 00:00 1＋明天 1 → 2（今天 00:00 算）');
ok(count(kpi_mon_bad($fx['mons'])) === 2, '網站監控：狀態 8 一筆＋9 一筆＋2 正常＋0 暫停 → 2');
ok(kpi_zb_bad($fx['zbx']) === 2, '設備：連不到 1＋有問題 1＋正常 2 → 2');
$z = ops_kpi_fixture('zero', $today);
$zc = [count(kpi_svc_wait($z['svc'])), count(kpi_open_repairs($z['repair'])), count(kpi_undecided($z['ai'])), count(kpi_undecided($z['shortlink'])),
       count(kpi_cafe_pending($z['cafe'], $z['members'])), count(kpi_meets_upcoming($z['meet'], $today)), count(kpi_mon_bad($z['mons'])), kpi_zb_bad($z['zbx'])];
ok($zc === [0, 0, 0, 0, 0, 0, 0, 0], '全零組：有資料但都已處理或昨天 → 八項都是 0（實得 ' . implode(',', $zc) . '）');
ok(kpi_zb_bad([]) === 0 && kpi_mon_bad([]) === [] && kpi_svc_wait([]) === [], '空清單 → 0');

echo "二、格子\n";
[$kpis, $sub] = kpi_cells(ops_kpi_counts($fx, $today));
ok(array_column($kpis, 0) === ['servers', 'hosts', 'repair', 'svc', 'ai', 'meet'], '順序：設備、網站監控、報修、服務申請、AI 合計、主任有約');
ok(array_column($kpis, 1) === ['infra', 'infra', 'apply', 'apply', 'apply', 'apply'], '設備與網站監控在「設備」分頁，其餘四格在「申請」分頁');
ok(array_column($kpis, 2) === [2, 2, 3, 2, 6, 2], '混合組六格數字 2／2／3／2／6／2（實得 ' . implode('／', array_column($kpis, 2)) . '）');
ok(array_column($sub['ai'], 0) === ['ai', 'shortlink', 'cafe'] && array_column($sub['ai'], 2) === [1, 2, 3], '合計格小連結 AI 1｜縮址 2｜咖啡廳 3');
ok($kpis[4][2] === array_sum(array_column($sub['ai'], 2)), '合計大字＝三個小數字相加（1＋2＋3＝6）');
$html = kpi_html($kpis, $sub);
ok(substr_count($html, '<div class="kcell ') === 6, '畫出 6 格');
ok(preg_match_all('/<div class="kcell hot"><a href="#(\w+)" data-tab="(\w+)" data-sec="\1"><b>(\d+)<\/b>/', $html, $hm) === 6 && $hm[1] === array_column($kpis, 0), '每格是原生錨點 #區塊，帶 data-tab／data-sec，數字大於 0 用 hot');
ok(preg_match_all('/<a href="#(ai|shortlink|cafe)" data-tab="apply" data-sec="\1">(AI|縮址|咖啡廳) (\d)<\/a>/u', $html) === 3, '三個小連結各指自己的區塊');
ok(!preg_match('/<a [^>]*>(?:(?!<\/a>).)*<a /s', $html), '沒有巢狀連結');
[$zk] = kpi_cells(ops_kpi_counts($z, $today));
$zh = kpi_html($zk, []);
ok(substr_count($zh, 'class="kcell zero"') === 6 && !str_contains($zh, 'hot'), '全零組：6 格都是灰色 zero');
ok(str_contains(kpi_html([['x', 'apply', 1, '<b>標籤</b>']], []), '&lt;b&gt;標籤&lt;/b&gt;') && !str_contains(kpi_html([['x"><script>', 'apply', 1, 'L']], []), '<script>'), '標籤與 id 會跳脫');

echo "三、接線（site/ops/index.php）\n";
$src = file_get_contents("$SITE/ops/index.php");
// 閘門與 CI 會把 /var/www/it-lib/ 改指向暫存 lib，所以只比對檔名
ok(preg_match_all("~require '[^']*/ops_kpi\\.php';~", $src) === 1, '頁面載入 lib/ops_kpi.php');
foreach ([
    '$openRep = kpi_open_repairs($repairs);' => '報修區塊',
    '$cafePending = kpi_cafe_pending($cafe, $members);' => '咖啡廳區塊',
    '$slPending = kpi_undecided($slApply);' => '縮址區塊',
    '$meets = kpi_meets_upcoming(' => '主任有約區塊',
    '$bad = kpi_mon_bad($mons);' => '網站監控區塊',
    '$zbBad = kpi_zb_bad($zh);' => '設備區塊',
    "'svc' => count(kpi_svc_wait(\$svcOpen))" => '服務申請格',
    "'ai' => count(kpi_undecided(\$ai))" => 'AI 格',
] as $needle => $what) ok(substr_count($src, $needle) === 1, "{$what}用同一組函式：{$needle}");
ok(!preg_match('/array_filter\(\$(repairs|cafe|slApply|mons|zh|ai)\b[^;]*(decision|avail|\[8, 9\])/', $src), '頁面上沒有另一份自寫的摘要列篩選條件');
foreach (['servers', 'hosts', 'repair', 'svc', 'ai', 'meet', 'shortlink', 'cafe'] as $id) ok(preg_match_all('/\bid="' . $id . '"/', $src) === 1, "id=\"{$id}\" 在頁面上剛好一個");
$kA = strpos($src, '摘要列（zC7F3Dr- 項目 A）');
$kD = $kA === false ? false : strpos($src, '<div class="kpi" id="summary">', $kA);
$kB = $kD === false ? false : strpos($src, '</div>', $kD);
$kblk = ($kA !== false && $kB !== false) ? substr($src, $kA, $kB - $kA) : '';
ok($kblk !== '' && !preg_match('/itdb\(|->query\(|->prepare\(|\bdb\(|curl_|file_get_contents\(/', $kblk), '摘要列區段沒有查詢或連線');
ok(str_contains($kblk, '<?= kpi_html($kpis, $kpiSub) ?>') && substr_count($src, 'class="kpi"') === 1, '摘要列只有一列、由 kpi_html 畫出');
$lib = file_get_contents("$LIB/ops_kpi.php");
ok(!preg_match('/itdb\(|->query\(|->prepare\(|\bdb\(|curl_|file_get_contents\(/', $lib), 'lib/ops_kpi.php 不查資料庫');
ok(str_contains($src, '.kpi>a,.kpi .kcell{display:block') && !preg_match('/\.kpi \.ksub\{[^}]*position:absolute/', $src), '卡片外框畫在格子上、小連結在卡片內一般排版（不疊字）');

// ── 項目 B：分頁（PLAN v0.3.2 規則一）──
ok(ops_tabs_attr(['repair' => 3], 'repair', 'apply') === ' data-tabs="overview apply"', '有待處理的區塊另加 overview');
ok(ops_tabs_attr(['repair' => 0], 'repair', 'apply') === ' data-tabs="apply"' && ops_tabs_attr([], 'pcinv', 'infra') === ' data-tabs="infra"', '沒有待處理只屬原分頁');
$tb = ops_tabbar_html(['servers' => 1, 'hosts' => 0, 'repair' => 2, 'cafe' => 1, 'planner' => 0]);
ok(str_contains($tb, 'id="tabbar"') && str_contains($tb, 'hidden>') && substr_count($tb, 'role="tab"') === 4, '分頁列四顆、預設 hidden（沒有 JS 不出現）');
foreach (['overview', 'infra', 'apply', 'tasks'] as $t) ok(str_contains($tb, 'href="#tab=' . $t . '" data-tab="' . $t . '"'), "分頁 {$t} 的連結用 #tab= 格式");
ok(preg_match('~data-tab="infra">[^<]*<span class="tbadge"[^>]*>1<~u', $tb) && preg_match('~data-tab="apply">[^<]*<span class="tbadge"[^>]*>2<~u', $tb) && !preg_match('~data-tab="tasks">[^<]*<span~u', $tb), '徽章＝該分頁有待處理的區塊數，0 不顯示');
$secIds = ['planner' => 'tasks', 'devprojects' => 'tasks', 'systems' => 'tasks', 'pcinv' => 'infra', 'security' => 'infra', 'hosts' => 'infra', 'servers' => 'infra',
    'repair' => 'apply', 'svc' => 'apply', 'ai' => 'apply', 'shortlink' => 'apply', 'cafe' => 'apply', 'meet' => 'apply'];
foreach ($secIds as $id => $tab) {
    $fixed = in_array($id, ['devprojects', 'systems', 'pcinv', 'security'], true);
    ok($fixed ? str_contains($src, 'id="' . $id . '" data-tabs="' . $tab . '"') : str_contains($src, 'id="' . $id . '"<?= $T(\'' . $id . '\', \'' . $tab . '\') ?>'), "區塊 {$id} 屬於分頁 {$tab}");
}
ok(str_contains($src, '<?= ops_tabbar_html($hotN) ?>') && str_contains($src, '/assets/ops_tabs.js?v='), '頁面輸出分頁列並載入 ops_tabs.js');
ok(!str_contains($src, "location.replace(location.pathname + location.search)") && !str_contains($src, "'ops-scroll'"), '舊的整頁重載腳本已移到 ops_tabs.js（頁面上沒有第二份）');
$js = (string)@file_get_contents("$SITE/assets/ops_tabs.js");
ok(str_contains($js, "location.replace(location.pathname + location.search);") && str_contains($js, "SKEY = 'ops-state'"), 'ops_tabs.js：重載不帶 hash（只差 hash 不會重載），hash 由 ops-state 帶回');
ok(str_contains($js, "sessionStorage.removeItem(SKEY); st = JSON.parse("), 'ops_tabs.js：ops-state 先刪再解析（損壞的也清掉）');
ok(str_contains($js, "d.open && d.dataset.init === '0'") && !str_contains($js, "document.querySelector('details[open]')"), 'ops_tabs.js：忙碌只看「目前開啟且初始關閉」的小 details');
ok(str_contains($js, "} catch (e) { return { tab: '', sec: '', bad: true }; }") && str_contains($js, "if (o.bad) history.replaceState("), 'ops_tabs.js：片段解碼失敗丟棄並回總覽，不中止初始化（大沈 12/31）');
ok(str_contains($js, "Array.isArray(a) ? a.filter(") && !str_contains($js, "(st.closed || []).forEach"), 'ops_tabs.js：closed／opened 先確認是陣列、只取字串（大沈 12/31）');
ok(str_contains($src, '.tabbar[hidden]{display:none}'), '分頁列的 display:flex 不會蓋過 hidden');

echo ($fail ? "🔴 失敗 {$fail}／{$n}\n" : "✅ 全部通過 {$n} 項\n");
exit($fail ? 1 : 0);
