<?php
// 戰情室摘要列（zC7F3Dr- 項目 A，PLAN v0.3.1）的靜態檢查：讀 site/ops/index.php 原始碼，不開整頁。
// 為什麼不開整頁：戰情室在測試資料表下開不起來（其他區塊的表不存在，見 svc_apply_test.php 末段註解），
// 數字與區塊筆數一致改在上線後以正式資料唯讀 GET 核對；這支守住「每格指到存在的區塊、數字只用既有變數、合計等於三個小數字」。
// 用法：php tests/ops_kpi_test.php <site 目錄> <lib 目錄>（由 deploy/run_tests.sh 呼叫）
$SITE = $argv[1];
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }
$src = file_get_contents("$SITE/ops/index.php");

echo "摘要列定義\n";
$a = strpos($src, '$kpis = [');
$b = $a === false ? false : strpos($src, '];', $a);
ok($a !== false && $b !== false, '找得到 $kpis 定義');
$block = ($a !== false && $b !== false) ? substr($src, $a, $b - $a) : '';
preg_match_all("/\['([a-z]+)',\s*'([a-z]+)',\s*(.+?),\s*'([^']+)'\]/u", $block, $m, PREG_SET_ORDER);
$rows = array_map(fn($x) => ['sec' => $x[1], 'tab' => $x[2], 'expr' => trim($x[3]), 'label' => $x[4]], $m);
ok(count($rows) === 6, '剛好 6 格（實得 ' . count($rows) . '）');
ok(array_column($rows, 'sec') === ['servers', 'hosts', 'repair', 'svc', 'ai', 'meet'], '順序：設備、網站監控、報修、服務申請、AI 合計、主任有約');
$tabOf = array_column($rows, 'tab', 'sec');
ok(($tabOf['servers'] ?? '') === 'infra' && ($tabOf['hosts'] ?? '') === 'infra', '設備與網站監控歸「設備」分頁');
ok(count(array_filter($rows, fn($r) => in_array($r['sec'], ['repair', 'svc', 'ai', 'meet'], true) && $r['tab'] === 'apply')) === 4, '其餘四格歸「申請」分頁');

echo "每格指到存在的區塊\n";
$subA = strpos($src, '$kpiSub = [');
$subB = $subA === false ? false : strpos($src, ']];', $subA);
$sub = ($subA !== false && $subB !== false) ? substr($src, $subA, $subB - $subA) : '';
preg_match_all("/\['([a-z]+)',\s*'([^']+)',\s*(count\(\\\$[A-Za-z]+\))\]/u", $sub, $sm, PREG_SET_ORDER);
$targets = array_merge(array_column($rows, 'sec'), array_column($sm, 1));
foreach (array_unique($targets) as $id) ok(preg_match_all('/\bid="' . preg_quote($id, '/') . '"/', $src) === 1, "id=\"$id\" 在頁面上剛好一個");
ok(array_column($sm, 1) === ['ai', 'shortlink', 'cafe'], '合計格下三個小連結：AI、縮址、咖啡廳');

echo "合計等於三個小數字\n";
$aiExpr = '';
foreach ($rows as $r) if ($r['sec'] === 'ai') $aiExpr = preg_replace('/\s+/', '', $r['expr']);
$subExpr = implode('+', array_column($sm, 3));
ok($aiExpr !== '' && $aiExpr === $subExpr, "大字 = 三個小數字（{$aiExpr}）");

echo "數字只用上方已算好的變數，不另查資料庫\n";
$kA = strpos($src, '摘要列（zC7F3Dr- 項目 A）');
$kB = $kA === false ? false : strpos($src, '<div class="kpi" id="summary">', $kA);
$kblk = ($kA !== false && $kB !== false) ? substr($src, $kA, $kB - $kA) : '';
ok($kblk !== '', '找得到摘要列區段');
ok(!preg_match('/itdb\(|->query\(|->prepare\(|db\(|curl_|file_get_contents\(/', $kblk), '摘要列區段沒有查詢或連線');
foreach (array_column($rows, 'expr') as $e) {
    preg_match_all('/\$([A-Za-z]+)/', $e, $vm);
    foreach ($vm[1] as $v) ok(preg_match('/\$' . $v . '\s*=/', substr($src, 0, $kA ?: 0)) === 1 || preg_match('/\$' . $v . '\s*=/', $kblk) === 1, "\${$v} 在摘要列之前已算好");
}

echo "呈現\n";
ok(str_contains($src, "<?= \$n ? 'hot' : 'zero' ?>"), '0 用灰色（zero），大於 0 用 hot');
ok(str_contains($src, '.kpi>a,.kpi .kcell{display:block') && !preg_match('/\.kpi \.ksub\{[^}]*position:absolute/', $src), '卡片外框畫在格子上、小連結在卡片內一般排版（不疊字）');
ok(preg_match('/<a href="#<\?= h\(\$anchor\) \?>" data-tab="<\?= h\(\$tab\) \?>" data-sec="<\?= h\(\$anchor\) \?>">/', $src) === 1, '每格是原生錨點並帶 data-tab／data-sec（沒有 JS 也能跳）');
ok(str_contains($src, '<b><?= (int)$n ?></b>'), '數字以整數輸出');
ok(substr_count($src, 'class="kpi"') === 1, '摘要列只有一列');

echo ($fail ? "🔴 失敗 {$fail}／{$n}\n" : "✅ 全部通過 {$n} 項\n");
exit($fail ? 1 : 0);
