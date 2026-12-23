<?php
// 戰情室次頁：網站服務總表（資訊主任 2026-12-24 交辦；細節見 Planner 票 phFeHPjZ）。只給資訊部看。
// 一列一個網站：所在主機（反查設備監控的網站對照 host_sites.json）、動線／ER／泳道、盤點進度、資安件數。
// ?site=<網站> 顯示該網站的盤點圖。圖與索引在主機上（site_services.json、siteaudit/），讀檔與驗證見 lib/siteservices.php。
require '/var/www/it-lib/access.php';
require '/var/www/it-lib/itstaff.php';
require '/var/www/it-lib/siteservices.php';
$email = strtolower(access_identity()['email']);
if (!is_it_staff($email)) { http_response_code(403); exit('戰情室只開放給資訊部帳號。'); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

[$svc, $svcAt, $svcWarn] = sitesvc_data();
[$hosts, $hostsAt] = sitesvc_hosts();
$rows = sitesvc_rows($svc, $hosts);
$one = is_string($_GET['site'] ?? null) ? (string)$_GET['site'] : '';
$cur = ($one !== '' && $svc !== null && isset($svc[$one])) ? $svc[$one] : null;
$curHosts = $cur ? ($hosts[$one]['hosts'] ?? ($cur['host'] !== '' ? [$cur['host']] : [])) : [];
$img = fn($site, $f) => 'siteimg.php?site=' . rawurlencode($site) . '&f=' . rawurlencode($f);
$stCls = ['未開始' => '', '盤點中' => 'doing', '完成' => 'done'];
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $cur ? h($one) . '｜' : '' ?>網站服務總表｜戰情室</title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@500&family=Noto+Sans+TC:wght@400;700;800;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/site.css?v=dev">
<link rel="stylesheet" href="/assets/form.css?v=dev">
<script src="/assets/whoami.js?v=dev" defer></script>
<script src="/assets/footer.js?v=dev" defer></script>
<style>
.sec{display:flex;align-items:baseline;gap:10px;margin:0 0 10px;flex-wrap:wrap}
.sec h2{margin:0;font-size:18px;white-space:nowrap}
.sec small{color:var(--muted)}
.meta{color:var(--muted);font-size:13px}
.warn{color:var(--red);font-weight:700}
.tw{overflow-x:auto}
table.t{width:100%;border-collapse:collapse;font-size:14px}
table.t th,table.t td{text-align:left;padding:5px 6px;border-top:1px solid var(--edge);vertical-align:top}
table.t th{color:var(--muted);font-weight:700;white-space:nowrap}
table.t td.site{overflow-wrap:anywhere;min-width:12em}
table.t tr.stopped td{color:var(--muted)}
.num{text-align:right;white-space:nowrap}
.lk a{margin-right:6px;white-space:nowrap}
.tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:12px;font-weight:800;background:var(--cream);border:1px solid var(--edge);white-space:nowrap}
.tag.doing{background:color-mix(in srgb,var(--yellow) 22%,var(--panel));border-color:transparent}
.tag.done{background:color-mix(in srgb,var(--green) 16%,var(--panel));color:var(--green);border-color:transparent}
.fig{margin:10px 0 18px}.fig h3{margin:0 0 6px;font-size:15px}
.fig a.img{display:block;overflow:auto;max-height:80vh;border:1px solid var(--edge);border-radius:10px;background:#fff}
.fig img{display:block;max-width:100%;height:auto}
</style>
</head>
<body>
<main class="wrap">
  <p><a href="./">← 回戰情室</a><?php if ($one !== ''): ?>　<a href="sites.php">← 網站服務總表</a><?php endif; ?></p>

<?php if ($one !== ''): ?>
  <div class="box" id="detail">
    <?php if (!$cur): ?>
      <div class="sec"><h2>🌐 <?= h($one) ?></h2></div>
      <p class="<?= $svc === null ? 'warn' : 'meta' ?>"><?= $svc === null ? h($svcWarn) : '這個網站還沒有盤點資料。' ?></p>
    <?php else: ?>
      <div class="sec"><h2>🌐 <?= h($one) ?></h2><small>所在主機：<?= h(implode('、', $curHosts) ?: '未知') ?>　<span class="tag <?= $stCls[$cur['status']] ?>"><?= h($cur['status']) ?></span><?= $cur['updated'] !== '' ? '　' . h($cur['updated']) : '' ?><?php if ($cur['sec_count'] !== null): ?>　<a href="security.php#tickets">資安 <?= (int)$cur['sec_count'] ?> 項</a><?php endif; ?></small></div>
      <?php if ($cur['note'] !== ''): ?><p class="meta"><?= h($cur['note']) ?></p><?php endif; ?>
      <?php foreach (SITESVC_KINDS as $k => $label): ?>
        <section id="<?= $k ?>">
          <h2 style="font-size:17px;margin:14px 0 4px"><?= h($label) ?></h2>
          <?php if (!$cur[$k]): ?><p class="meta"><?= $cur['status'] === '盤點中' ? '盤點中，尚未產生。' : '尚未產生。' ?></p><?php endif; ?>
          <?php foreach ($cur[$k] as $it): $u = $img($one, $it['file']); ?>
            <div class="fig"><h3><?= h($it['title']) ?></h3>
              <a class="img" href="<?= h($u) ?>" target="_blank" rel="noopener" title="開新分頁看原尺寸"><img src="<?= h($u) ?>" alt="<?= h($it['title']) ?>" loading="lazy"></a></div>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
<?php else: ?>
  <div class="box" id="sites">
    <div class="sec"><h2>🌐 網站服務總表</h2><small>一列一個網站：所在主機、動線／ER／泳道、盤點進度、資安件數</small></div>
    <?php if ($svcWarn !== ''): ?><p class="warn">⚠️ <?= h($svcWarn) ?></p><?php endif; ?>
    <?php if (!$rows): ?><p class="meta">目前沒有網站資料（設備監控的網站對照與盤點資料都還沒有）。</p>
    <?php else: ?>
    <div class="tw"><table class="t">
      <tr><th>網站</th><th>所在主機</th><th>動線／ER／泳道</th><th>盤點進度</th><th class="num">資安</th></tr>
      <?php foreach ($rows as $r): $e = $r['svc']; $st = $e['status'] ?? '未開始'; ?>
        <tr class="<?= $r['stopped'] ? 'stopped' : '' ?>">
          <td class="site"><?= h($r['key']) ?><?= $r['stopped'] ? ' <span class="meta">（已停止）</span>' : '' ?></td>
          <td><?= h(implode('、', $r['hosts']) ?: '—') ?></td>
          <td class="lk"><?php $any = false; if ($e) foreach (SITESVC_KINDS as $k => $label) if ($e[$k]) { $any = true; ?><a href="sites.php?site=<?= h(rawurlencode($r['key'])) ?>#<?= $k ?>"><?= h($label) ?></a><?php } ?><?= $any ? '' : '<span class="meta">—</span>' ?></td>
          <td><span class="tag <?= $stCls[$st] ?>"><?= h($st) ?></span><?= ($e && $e['updated'] !== '') ? ' <span class="meta">' . h($e['updated']) . '</span>' : '' ?></td>
          <td class="num"><?= ($e && $e['sec_count'] !== null) ? '<a href="security.php#tickets">' . (int)$e['sec_count'] . '</a>' : '<span class="meta">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <p class="meta">所在主機取自設備監控的網站對照<?= $hostsAt !== '' ? '（更新於 ' . h($hostsAt) . '）' : '（尚未產生）' ?>；盤點資料<?= $svcAt !== '' ? '更新於 ' . h($svcAt) : ($svc === null ? '尚未產生' : '') ?>。資安件數為該網站盤點報告列出的資安項目，處理進度看<a href="security.php">資安戰情</a>。</p>
  </div>
<?php endif; ?>
</main>
</body>
</html>
