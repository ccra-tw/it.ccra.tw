<?php
// 戰情室分頁（zC7F3Dr- 項目 B）的假資料頁：摘要列、分頁列、data-tabs 與 JS 都用正式程式（lib/ops_kpi.php、site/assets/ops_tabs.js），
// 區塊是替身：每列一個 form.act（隱藏欄位 act、id＋按鈕「處理」），報修 12 列（測第 6 筆焦點），服務申請內含一個初始關閉的小 details。
// 正式整頁在測試庫開不起來（見 ops_kpi_page.php 開頭），所以這頁只換資料來源。不進部署、不在全套測試清單。
// 用法：php tests/ops_tabs_page.php <site 目錄> <lib 目錄> <zero|mixed> [今天 YYYY-MM-DD] > page.html
[$_, $SITE, $LIB, $set] = $argv + [null, null, null, 'mixed'];
require "$LIB/ops_kpi.php";
require __DIR__ . '/ops_kpi_fixture.php';
$today = strtotime(($argv[4] ?? date('Y-m-d')) . ' 00:00:00');
$fx = ops_kpi_fixture($set, $today);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$src = file_get_contents("$SITE/ops/index.php");
$a = strpos($src, '<style>'); $b = strpos($src, '</style>', $a);
$css = '<style>' . file_get_contents("$SITE/assets/site.css") . "\n" . file_get_contents("$SITE/assets/form.css") . "</style>\n" . substr($src, $a, $b - $a + 8);
$cnt = ops_kpi_counts($fx, $today);
[$kpis, $sub] = kpi_cells($cnt);
$hot = $cnt + ['planner' => $set === 'zero' ? 0 : 2];
const LINKBOX = ['devprojects', 'pcinv', 'security', 'systems', 'hosts'];   // 正式頁是 <a> 卡片、不收合
$secs = [   // id => [分頁, 標題, 列數]（項目 C：縮址 0 列、AI 3 列、報修 12 列，看收合與「顯示全部」）
    'planner' => ['tasks', 'Planner 任務', 3], 'devprojects' => ['tasks', '開發案狀態', 0], 'pcinv' => ['infra', '個人電腦', 0],
    'security' => ['infra', '資安戰情', 0], 'systems' => ['tasks', '已上線系統', 0], 'hosts' => ['infra', '網站監控', 2], 'servers' => ['infra', '設備監控', 2],
    'repair' => ['apply', '資訊報修', 12], 'svc' => ['apply', '資訊服務申請', 3], 'ai' => ['apply', 'AI 工具申請', 3],
    'shortlink' => ['apply', '縮址申請', 0], 'cafe' => ['apply', '咖啡廳加入申請', 2], 'meet' => ['apply', '主任有約', 2],
];
?><!DOCTYPE html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>戰情室分頁假資料頁（<?= $e($set) ?>）</title>
<?= $css ?>
<style>.fake{min-height:420px}.fakenote{color:var(--muted);font-size:13px}</style>
</head><body><main class="wrap">
<p class="fakenote">分頁假資料頁（<?= $e($set === 'zero' ? '全零組' : '混合組') ?>）：摘要列、分頁列、data-tabs、JS 用正式程式，區塊是替身。</p>
<p class="autoref" id="autoref">每分鐘自動更新・<?= date('H:i:s') ?></p>
<div class="kpi" id="summary">
<?= kpi_html($kpis, $sub) ?>
</div>
<?= ops_tabbar_html($hot) ?>
<?php foreach ($secs as $id => [$tab, $title, $rows]): $col = !in_array($id, LINKBOX, true); $tag = $col ? 'details' : 'div'; ?>
<<?= $tag ?> class="box fake<?= $col ? ' secbox' : '' ?>" id="<?= $e($id) ?>"<?= ops_tabs_attr($hot, $id, $tab) ?><?= $col ? ops_sec_open($hot, $id) : '' ?>>
  <<?= $col ? 'summary' : 'div' ?> class="sec"><h2><?= $e($title) ?></h2><small>分頁 <?= $e($tab) ?>・待處理 <?= (int)($hot[$id] ?? 0) ?>・<?= $rows ?> 列</small><?= $col ? ops_sec_nohot($hot, $id) : '' ?></<?= $col ? 'summary' : 'div' ?>>
  <?php if ($id === 'svc'): ?><details id="svc-who"><summary>依同工查歷年申請</summary><p>（替身）</p></details><?php endif; ?>
  <?php if ($id === 'servers'): ?><details class="zh badh" open><summary>異常主機（伺服器預設展開）</summary><p>（替身）</p></details><?php endif; ?>
  <?php for ($i = 1; $i <= $rows; $i++): ?>
  <div class="item"><form method="post" class="act" data-row-id="<?= $e("$id-$i") ?>" onsubmit="return false">
    <input type="hidden" name="csrf" value="x"><input type="hidden" name="act" value="<?= $e($id) ?>"><input type="hidden" name="id" value="<?= $i ?>">
    <span>第 <?= $i ?> 筆</span> <button>處理</button>
  </form></div>
  <?php endfor; ?>
</<?= $tag ?>>
<?php endforeach; ?>
</main>
<script><?= file_get_contents("$SITE/assets/ops_tabs.js") ?></script>
</body></html>
