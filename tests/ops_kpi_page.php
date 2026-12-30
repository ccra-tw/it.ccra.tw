<?php
// 戰情室摘要列的假資料頁：用正式頁同一份 CSS（從 site/ops/index.php 的 <style> 取）與同一組 lib/ops_kpi.php 函式，
// 畫出摘要列與 8 個區塊的替身（id 與正式頁相同，每區列出全部假資料、標出哪幾筆被算進去）。
// 為什麼不開正式整頁：戰情室在測試庫開不起來（見 svc_apply_test.php 末段），這頁只換掉「資料從哪來」，格子與條件都是同一份程式。
// 用法：php tests/ops_kpi_page.php <site 目錄> <lib 目錄> <zero|mixed> [今天 YYYY-MM-DD] > page.html
// 頁內 <script type="application/json" id="expected"> 是逐格預期值，給檢查人與瀏覽器自動比對用。不進部署、不在全套測試清單。
[$_, $SITE, $LIB, $set] = $argv + [null, null, null, 'mixed'];
require "$LIB/ops_kpi.php";
require __DIR__ . '/ops_kpi_fixture.php';
$today = strtotime(($argv[4] ?? date('Y-m-d')) . ' 00:00:00');
$fx = ops_kpi_fixture($set, $today);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$src = file_get_contents("$SITE/ops/index.php");
$a = strpos($src, '<style>'); $b = strpos($src, '</style>', $a);
$css = substr($src, $a, $b - $a + 8);
// 正式頁在 <style> 之前還載入共用樣式表（色票、卡片、字型大小），一起內嵌，畫面才與正式頁相同
$css = '<style>' . file_get_contents("$SITE/assets/site.css") . "\n" . file_get_contents("$SITE/assets/form.css") . "</style>\n" . $css;
[$kpis, $sub] = kpi_cells(ops_kpi_counts($fx, $today));
// 每個區塊：標題、分頁、全部假資料、被算進去的那幾筆、顯示欄位
$counted = [
    'servers' => [$fx['zbx'], array_values(array_filter($fx['zbx'], fn($x) => kpi_zb_bad([$x]) === 1)), 'name', 'infra', '主機監控'],
    'hosts' => [$fx['mons'], kpi_mon_bad($fx['mons']), 'friendly_name', 'infra', '網站監控'],
    'repair' => [$fx['repair'], kpi_open_repairs($fx['repair']), 'title', 'apply', '資訊報修'],
    'svc' => [$fx['svc'], kpi_svc_wait($fx['svc']), 'title', 'apply', '資訊服務申請'],
    'ai' => [$fx['ai'], kpi_undecided($fx['ai']), 'name', 'apply', 'AI 工具申請'],
    'shortlink' => [$fx['shortlink'], kpi_undecided($fx['shortlink']), 'name', 'apply', '縮址申請'],
    'cafe' => [$fx['cafe'], kpi_cafe_pending($fx['cafe'], $fx['members']), 'email', 'apply', '咖啡廳加入申請'],
    'meet' => [$fx['meet'], kpi_meets_upcoming($fx['meet'], $today), 'subject', 'apply', '主任有約'],
];
$expected = ['set' => $set, 'today' => date('Y-m-d', $today), 'cells' => [], 'sub' => [], 'sections' => []];
foreach ($kpis as [$id, $tab, $n, $label]) $expected['cells'][] = ['sec' => $id, 'tab' => $tab, 'n' => $n, 'label' => $label];
foreach ($sub['ai'] as [$id, $l, $n]) $expected['sub'][] = ['sec' => $id, 'label' => $l, 'n' => $n];
foreach ($counted as $id => [, $hit]) $expected['sections'][$id] = count($hit);
?><!DOCTYPE html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>戰情室摘要列假資料頁（<?= $e($set) ?>）</title>
<?= $css ?>
<style>.fake{min-height:900px}.fake li.hit{font-weight:700}.fake li.hit::before{content:'● 算入　'}.fake li:not(.hit)::before{content:'○ 不算　';color:var(--muted)}.fakenote{color:var(--muted);font-size:13px}</style>
</head><body><main class="wrap">
<p class="fakenote">假資料頁（<?= $e($set === 'zero' ? '全零組' : '混合組') ?>，今天＝<?= $e(date('Y-m-d', $today)) ?>）：摘要列與條件用正式頁同一份程式，區塊是替身，只列假資料。</p>
<div class="kpi" id="summary">
<?= kpi_html($kpis, $sub) ?>
</div>
<?php foreach ($counted as $id => [$all, $hit, $col, $tab, $title]): $hitIds = array_map(fn($r) => json_encode($r), $hit); ?>
<div class="box fake" id="<?= $e($id) ?>" data-pane="<?= $e($tab) ?>">
  <div class="sec"><h2><?= $e($title) ?></h2><small>分頁 <?= $e($tab) ?>・算入 <b class="cnt"><?= count($hit) ?></b> 筆／共 <?= count($all) ?> 筆</small></div>
  <ul><?php foreach ($all as $r): ?><li class="<?= in_array(json_encode($r), $hitIds, true) ? 'hit' : '' ?>"><?= $e($r[$col] ?? '') ?><?= isset($r['status']) ? '（' . $e($r['status']) . '）' : '' ?><?= array_key_exists('decision', $r) ? '（' . $e($r['decision'] ?: '未決定') . '）' : '' ?><?= isset($r['start']) ? '（' . $e(substr($r['start'], 0, 16)) . '）' : '' ?></li><?php endforeach; ?></ul>
</div>
<?php endforeach; ?>
</main>
<script type="application/json" id="expected"><?= json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
</body></html>
