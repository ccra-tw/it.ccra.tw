<?php
// 戰情室次頁：資安戰情（熊哥 2026-12-13 交辦，Planner -E67UgIE；指標依大沈 12/13 v0）。只給資訊部看。
// 資料：security.json（本機 sec_dashboard.py 每 15 分鐘推）＋ zabbix_cache.json（設備監控同一份）。讀檔與整理見 lib/security.php。
require '/var/www/it-lib/access.php';
require '/var/www/it-lib/itstaff.php';
require '/var/www/it-lib/zabbix.php';
require '/var/www/it-lib/security.php';
$email = strtolower(access_identity()['email']);
if (!is_it_staff($email)) { http_response_code(403); exit('戰情室只開放給資訊部帳號。'); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function tw($ts) { return $ts ? (new DateTime('@' . (int)$ts))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('m/d H:i') : '—'; }   // 明訂台灣時間，不靠 php.ini

$now = time();
$sd  = sec_read();
[$zc, $zErr] = zabbix_hosts();   // 與戰情室首頁同一支：快取超過 60 秒就向 Zabbix 重抓；重抓失敗才用舊快取（依 at 標過期）。只讀快取時，沒人開首頁就會一直是舊的
$zSt = sec_section_state($zc ? ['ok' => true, 'at' => (int)($zc['at'] ?? 0)] : null, $now, SEC_ZBX_STALE_SEC);
$cf  = $sd['cf'] ?? null;       $cfSt = sec_section_state($cf, $now);
$tk  = $sd['tickets'] ?? null;  $tkSt = sec_section_state($tk, $now);
$bk  = $sd['backups'] ?? null;  $bkSt = sec_section_state($bk, $now);
$probs = sec_zbx_problems($zc);
$groups = sec_tickets_by_host(is_array($tk['items'] ?? null) ? $tk['items'] : []);
$osdb = sec_osdb(is_array($tk['items'] ?? null) ? $tk['items'] : []);
$key = sec_key_issues(is_array($tk['items'] ?? null) ? $tk['items'] : [], $probs, is_array($bk['items'] ?? null) ? $bk['items'] : [], $now);
$keyN = count($key['tickets']) + count($key['zbx']) + count($key['backups']);
$cfT = sec_cf_total($cf);
$tkN = sec_ticket_count($tk);   // 置頂與明細共用同一個完整性判定（大沈 12/16 第三次複審）
$kh  = sec_key_header($key,
    sec_key_known($tk, $tkSt, $zc, $zSt, $bk, $bkSt),
    ['tickets' => $tkSt['ok'], 'zbx' => $zSt['ok'], 'backups' => $bkSt['ok']]);

function stamp(array $st): string {
    $t = '資料時間 ' . tw($st['at']);
    return $st['ok'] ? '<small>' . h($t) . '</small>' : '<small class="stale">⚠ ' . h($t . '｜' . $st['note']) . '</small>';
}
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>資安戰情｜戰情室</title>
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
.stale{color:var(--red);font-weight:700}
.meta{color:var(--muted);font-size:13px}
.big{font-size:28px;font-weight:800}
table.t{width:100%;border-collapse:collapse;font-size:14px}
table.t th,table.t td{text-align:left;padding:5px 6px;border-top:1px solid var(--edge);vertical-align:top;overflow-wrap:anywhere}
table.t th{color:var(--muted);font-weight:700}
.num{text-align:right;white-space:nowrap}
.sv-high,.sv-5,.sv-4{color:var(--red);font-weight:700}
.sv-mid,.sv-3{color:#c46a00;font-weight:700}
.late{color:var(--red);font-weight:700}
.hostg{margin:12px 0 0}.hostg h3{margin:0 0 4px;font-size:15px}
.tk{display:grid;grid-template-columns:2.2em minmax(0,1fr) auto;gap:6px;padding:4px 0;border-top:1px solid var(--edge);font-size:14px}
.tk .who{color:var(--muted);font-size:13px;white-space:nowrap}
.kd{display:inline-block;font-size:12px;padding:0 6px;border-radius:9px;margin-left:4px;font-weight:700;white-space:nowrap}
.kd-os{background:#e3edf9;color:#1d4f91}.kd-db{background:#f3e6f7;color:#6b2a86}
.osdb{display:grid;grid-template-columns:1fr 1fr;gap:16px}.osdb h3{margin:0 0 4px;font-size:15px}
@media (max-width:900px){.osdb{grid-template-columns:1fr}}
.keybox{border:2px solid var(--red)}
.ki{padding:10px 0;border-top:1px solid var(--edge)}.ki:first-of-type{border-top:0}
.ki h3{margin:0 0 4px;font-size:16px}.ki h3 .hn{color:var(--red)}
.ki dl{display:grid;grid-template-columns:4.5em minmax(0,1fr);gap:2px 8px;margin:0;font-size:14px}
.ki dt{color:var(--muted);font-weight:700}.ki dd{margin:0;overflow-wrap:anywhere}
@media (max-width:600px){.tk{grid-template-columns:2.2em minmax(0,1fr)}.tk .who{grid-column:2}}
</style>
</head>
<body>
<main class="wrap">
  <p><a href="./">← 回戰情室</a></p>

  <div class="box keybox" id="key">
    <div class="sec"><h2>🚨 重點問題</h2><small><?= h(implode('、', $kh['parts'])) ?></small><?= stamp($tkSt) ?></div>
    <?php if ($keyN && !$kh['all_fresh']): ?><p class="stale">部分來源<?= $kh['unknown'] ? '（' . h(implode('、', $kh['unknown'])) . '）沒有成功的收集紀錄，' : '不是最新，' ?>以下只列有資料的來源，可能有遺漏。</p><?php endif; ?>
    <?php if ($kh['empty'] !== null): ?><p<?= $kh['empty_stale'] ? ' class="stale"' : '' ?>><?= h($kh['empty']) ?></p><?php endif; ?>
    <?php foreach ($key['zbx'] as $p): ?>
      <div class="ki"><h3><span class="hn"><?= h($p['host']) ?></span>　設備告警（<?= h(zbx_sev_label($p['sev'])) ?>）</h3>
        <dl><dt>狀況</dt><dd><?= h($p['name']) ?>（<?= h(tw($p['clock'])) ?> 起）</dd></dl></div>
    <?php endforeach; ?>
    <?php foreach ($key['backups'] as $b): ?>
      <?php if (sec_backup_unknown($b)): ?><div class="ki"><h3><span class="hn"><?= h($b['name'] ?? '?') ?></span>　備份成功時間未知</h3>
        <dl><dt>狀況</dt><dd>找不到可驗證的成功備份<?= !empty($b['evidence']) ? '（' . h($b['evidence']) . '）' : '' ?></dd></dl></div>
      <?php else: ?><div class="ki"><h3><span class="hn"><?= h($b['name'] ?? '?') ?></span>　備份逾時</h3>
        <dl><dt>狀況</dt><dd>最後成功 <?= h(tw(strtotime((string)$b['at']))) ?>，已超過 <?= (int)($b['max_h'] ?? 30) ?> 小時沒有新的成功備份</dd></dl></div><?php endif; ?>
    <?php endforeach; ?>
    <?php foreach ($key['tickets'] as $t): $br = is_array($t['brief'] ?? null) ? $t['brief'] : []; ?>
      <div class="ki"><h3><span class="hn"><?= h($t['host'] ?? '') ?></span>　<?= h(preg_replace('/^【資安】\s*[🔴🟠🟡🟢]?\s*[^：]*：/u', '', (string)$t['title'])) ?></h3>
        <dl>
          <?php if (!empty($br['found'])): ?><dt>風險</dt><dd><?= h($br['found']) ?></dd><?php endif; ?>
          <?php if (!empty($br['todo'])): ?><dt>要做</dt><dd><?= h($br['todo']) ?></dd><?php endif; ?>
          <?php if (!empty($br['latest'])): ?><dt>進度</dt><dd><?= h($br['latest']) ?></dd><?php endif; ?>
          <dt>負責</dt><dd><?= h(implode('、', (array)($t['who'] ?? [])) ?: '未指派') ?>｜<span class="<?= !empty($t['overdue']) ? 'late' : '' ?>">到期 <?= h(($t['due'] ?? '') ?: '—') ?><?= !empty($t['overdue']) ? '（已逾期）' : '' ?></span><?= !empty($t['boss']) ? '｜待主任裁示' : '' ?></dd>
        </dl></div>
    <?php endforeach; ?>
  </div>

  <div class="box" id="zbx">
    <div class="sec"><h2>🖥️ 設備未解除告警</h2><?= stamp($zSt) ?><small>涵蓋 Zabbix 監控的 <?= $zc ? count($zc['hosts']) : '?' ?> 台設備，警告以上</small></div>
    <?php if (!$zc): ?><p class="stale">讀不到設備監控資料，請到 <a href="https://mon.ccra.tw/" target="_blank" rel="noopener">Zabbix</a> 查看。</p>
    <?php elseif (!$probs): ?><p<?= $zSt['ok'] ? '' : ' class="stale"' ?>><?= $zSt['ok'] ? '目前沒有警告以上的告警。' : '上次成功的結果（' . h(tw($zSt['at'])) . '）沒有警告以上的告警；目前狀態未知。' ?></p>
    <?php else: ?>
      <table class="t"><tr><th>等級</th><th>主機</th><th>告警</th><th>開始</th></tr>
      <?php foreach ($probs as $p): ?>
        <tr><td class="sv-<?= (int)$p['sev'] ?>"><?= h(zbx_sev_label($p['sev'])) ?></td><td><?= h($p['host']) ?></td><td><?= h($p['name']) ?></td><td class="num"><?= h(tw($p['clock'])) ?></td></tr>
      <?php endforeach; ?></table>
    <?php endif; ?>
  </div>

  <div class="box" id="cf">
    <div class="sec"><h2>🛡️ Cloudflare 近 24 小時擋下</h2><?= stamp($cfSt) ?></div>
    <?php if (!is_array($cf['zones'] ?? null)): ?><p class="stale">未知：沒有收集資料。</p>
    <?php else: ?>
      <p><span class="big"><?= h($cfT['num']) ?></span><?= $cfT['num'] === '未知' ? '' : ' 次' ?><?= $cfT['note'] ? '　<span class="stale">' . h($cfT['note']) . '</span>' : '' ?><?= $cfSt['ok'] ? '' : '　<span class="stale">（上次成功的結果）</span>' ?></p>
      <p class="meta">涵蓋 <?= $cfT['ok_zones'] ?> 個網域<?= $cfT['bad_zones'] ? '（另 ' . $cfT['bad_zones'] . ' 個查詢失敗）' : '' ?>；規則排名取自防火牆事件抽樣，每區最多 1000 筆。</p>
      <table class="t"><tr><th>網域</th><th class="num">擋下</th><th>主要規則（抽樣）</th></tr>
      <?php foreach ($cf['zones'] as $z): if (!is_array($z)) { ?><tr><td>?</td><td class="num stale">未知</td><td class="meta">資料格式錯誤，未計入總數</td></tr><?php continue; } ?>
        <tr><td><?= h($z['name'] ?? '?') ?></td>
        <?php if (isset($z['err'])): ?><td class="num stale">查詢失敗</td><td class="meta"><?= h($z['err']) ?></td>
        <?php elseif (!sec_zone_valid($z)): ?><td class="num stale">未知</td><td class="meta">資料缺漏，未計入總數</td>
        <?php else: ?><td class="num"><?= number_format($z['blocked']) ?></td>
          <td><?php foreach (array_slice($z['top'] ?? [], 0, 5) as $r) echo h($r['rule'] ?: $r['source']) . ' <span class="meta">×' . (int)$r['n'] . '</span><br>'; ?>
          <?= !empty($z['sampled']) ? '<span class="meta">（事件超過 1000 筆，規則排名為抽樣）</span>' : '' ?></td>
        <?php endif; ?></tr>
      <?php endforeach; ?></table>
    <?php endif; ?>
  </div>

  <div class="box" id="osdb">
    <div class="sec"><h2>🧱 作業系統與資料庫問題</h2><?= stamp($tkSt) ?><small>從未結資安票標題分類；一張票可同時屬兩類</small></div>
    <?php if ($tkN === null): ?><p class="stale">未知：沒有收集資料。</p>
    <?php else: ?><div class="osdb">
      <?php foreach (['os', 'db'] as $kd): ?><div>
        <h3><span class="kd kd-<?= $kd ?>"><?= h(sec_kind_label($kd)) ?></span>　<span class="meta"><?= count($osdb[$kd]) ?> 張<?= $tkSt['ok'] ? '' : '（上次成功的結果）' ?></span></h3>
        <?php if (!$osdb[$kd]): ?><p class="meta<?= $tkSt['ok'] ? '' : ' stale' ?>"><?= $tkSt['ok'] ? '目前沒有。' : '上次成功的結果沒有；目前狀態未知。' ?></p><?php endif; ?>
        <?php foreach ($osdb[$kd] as $t): ?>
          <div class="tk"><span class="sv-<?= h($t['sev'] ?? '') ?>"><?= h(sec_sev_label((string)($t['sev'] ?? ''))) ?></span>
            <span><b><?= h($t['host'] ?? '') ?></b>　<?= h(sec_short_title((string)$t['title'], (string)($t['host'] ?? ''))) ?></span>
            <span class="who"><?= h(implode('、', (array)($t['who'] ?? [])) ?: '未指派') ?>｜<span class="<?= !empty($t['overdue']) ? 'late' : '' ?>">到期 <?= h(($t['due'] ?? '') ?: '—') ?></span></span></div>
        <?php endforeach; ?></div>
      <?php endforeach; ?></div>
    <?php endif; ?>
  </div>

  <div class="box" id="tickets">
    <div class="sec"><h2>📋 各主機未結資安問題</h2><?= stamp($tkSt) ?><small><?= $tkN === null ? '張數未知' : '共 ' . $tkN . ' 張' . ($tkSt['ok'] ? '' : '（上次成功的結果）') ?>（涵蓋 Planner 資訊部共同事務的未完成資安票）</small></div>
    <?php if ($tkN === null): ?><p class="stale">未知：沒有收集資料。</p>
    <?php elseif (!$groups): ?><p<?= $tkSt['ok'] ? '' : ' class="stale"' ?>><?= $tkSt['ok'] ? '目前沒有未結的資安票。' : '上次成功的結果沒有未結資安票；目前狀態未知。' ?></p><?php endif; ?>
    <?php foreach ($groups as $host => $items): ?>
      <div class="hostg"><h3><?= h($host) ?>　<span class="meta"><?= count($items) ?> 張</span></h3>
      <?php foreach ($items as $t): ?>
        <div class="tk"><span class="sv-<?= h($t['sev'] ?? '') ?>"><?= h(sec_sev_label((string)($t['sev'] ?? ''))) ?></span>
          <span><?= h(preg_replace('/^【資安】\s*[🔴🟠🟡🟢]?\s*/u', '', (string)$t['title'])) ?><?= !empty($t['boss']) ? ' <span class="tag">待主任</span>' : '' ?><?php foreach (sec_ticket_kinds((string)$t['title']) as $kd): ?><span class="kd kd-<?= $kd ?>"><?= h(sec_kind_label($kd)) ?></span><?php endforeach; ?></span>
          <span class="who"><?= h(implode('、', (array)($t['who'] ?? [])) ?: '未指派') ?>｜<span class="<?= !empty($t['overdue']) ? 'late' : '' ?>">到期 <?= h($t['due'] ?: '—') ?></span></span></div>
      <?php endforeach; ?></div>
    <?php endforeach; ?>
  </div>

  <div class="box" id="backups">
    <div class="sec"><h2>💾 備份最後成功時間</h2><?= stamp($bkSt) ?></div>
    <?php if (!is_array($bk['items'] ?? null) || !$bk['items']): ?><p class="stale">未知：沒有收集資料。</p>
    <?php else: ?>
      <table class="t"><tr><th>備份</th><th class="num">最後成功</th><th>依據</th></tr>
      <?php foreach ($bk['items'] as $b): if (!is_array($b)) continue; $unk = sec_backup_unknown($b); $late = !$unk && sec_backup_late($b, $now); ?>
        <tr><td><?= h($b['name'] ?? '?') ?></td><?php if ($unk): ?><td class="num late">未知</td><?php else: ?><td class="num <?= $late ? 'late' : '' ?>"><?= h(tw(strtotime((string)$b['at']))) ?><?= $late ? '（逾時）' : '' ?></td><?php endif; ?><td class="meta"><?= h((string)($b['evidence'] ?? '')) ?></td></tr>
      <?php endforeach; ?></table>
    <?php endif; ?>
    <p class="meta">主機修補狀態、WordPress 待更新、新 CVE 比對三項，待檢查人定版後加入。</p>
  </div>
</main>
</body>
</html>
