<?php
// 戰情室次頁「個人電腦」（Planner f2iGUOFf）。
// 熊哥 2026-12-02：「主要要看 GLPI 為主」，Entra 只補「近 30 天有人登入但沒裝 GLPI」的清單。
// 資料：IT大蘇本機 pc_inventory.py 彙整（GLPI 資料庫唯讀＋Graph /devices）推到 STATE_DIR/pc_inventory.json；
//       這台主機只讀檔，不為此另拿 Graph 權杖。頁面唯讀。

const PCINV_FILE  = '/var/lib/it-ccra/pc_inventory.json';
const PCINV_STALE = 172800;      // 每天推一次，超過兩天沒動就明講（排程可能停了）
const PCINV_LATE_DAYS = 7;       // GLPI 代理超過 7 天沒回報，標成「久未回報」

function pc_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** 讀資料檔：回傳 [資料或 null, 警示文字]。缺檔、壞檔、過期都要講出來，不當成「沒有電腦」 */
function pcinv_data($file = PCINV_FILE, $now = null) {
    $now = $now ?? time();
    if (!is_file($file)) return [null, '還沒有個人電腦資料（本機彙整排程尚未推送）。'];
    $raw = (string)@file_get_contents($file);
    $d = json_decode($raw, true);
    // 大沈 12/09 複審：json_decode(..., true) 會把 {} 解成空陣列，分不出「空清單」與「空物件」。
    // 另以物件模式再解一次，記下兩個清單欄位在 JSON 裡是不是真的陣列（list），供後面判斷。
    $o = json_decode($raw, false);
    if (!is_array($d) || !is_object($o)) return [null, '個人電腦資料格式不對。'];
    $d['__list'] = [];
    foreach (['glpi', 'not_in_glpi_recent30'] as $k)
        if (property_exists($o, $k)) $d['__list'][$k] = is_array($o->$k);
    if (!isset($d['glpi']) || !pc_is_list($d, 'glpi')) return [null, '個人電腦資料格式不對。'];
    $age = $now - (int)@filemtime($file);
    return [$d, $age > PCINV_STALE ? '個人電腦資料超過兩天沒有更新（本機排程可能停了）。' : ''];
}

/** 欄位是不是 JSON 陣列（list）。由 pcinv_data 讀檔時記在 __list；直接給 PHP 陣列時（測試）看 array_is_list。 */
function pc_is_list($d, $k) {
    if (isset($d['__list'][$k])) return $d['__list'][$k] && is_array($d[$k] ?? null);
    return is_array($d[$k] ?? null) && array_is_list($d[$k]);
}

/** MB → 「8 GB」「1.5 TB」；0 或缺值回「—」 */
function pc_size($mb) {
    $mb = (float)$mb;
    if ($mb <= 0) return '—';
    if ($mb >= 1000 * 1024) return rtrim(rtrim(number_format($mb / 1024 / 1024, 1), '0'), '.') . ' TB';
    return rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.') . ' GB';
}

/** 「近 30 天有登入但未裝 GLPI」：回傳 [列, 問題文字]。
 *  舊格式是字串陣列，新格式是 {name, os, last_signin}；兩種都收。
 *  大沈 12/09 審查：缺欄、類型錯誤、無效列都要講出來，不能顯示成「都已裝 GLPI」。問題文字非空時，這一區不可下「沒有未裝」的結論。 */
function pc_missing_rows($d) {
    $probs = [];
    if (!array_key_exists('not_in_glpi_recent30', $d)) $probs[] = '缺少未裝 GLPI 清單';
    elseif (!pc_is_list($d, 'not_in_glpi_recent30')) $probs[] = '未裝 GLPI 清單格式不對';   // 大沈 12/09 複審：{} 與非空物件都不是清單
    foreach (['entra_total', 'entra_recent30'] as $k)
        if (!isset($d[$k]) || !is_int($d[$k])) { $probs[] = '缺少 Entra 台數'; break; }
    $out = []; $bad = 0;
    foreach (pc_is_list($d, 'not_in_glpi_recent30') ? $d['not_in_glpi_recent30'] : [] as $x) {
        if (is_string($x) && $x !== '') $out[] = ['name' => $x, 'os' => '', 'last_signin' => ''];
        elseif (is_array($x) && isset($x['name']) && is_string($x['name']) && $x['name'] !== '')
            $out[] = ['name' => $x['name'], 'os' => (string)($x['os'] ?? ''), 'last_signin' => (string)($x['last_signin'] ?? '')];
        else $bad++;
    }
    if ($bad) $probs[] = "{$bad} 筆格式不對、已略過";
    if (!$probs && count($out) > $d['entra_recent30']) $probs[] = '未裝台數大於近 30 天登入台數，資料前後不一致';
    return [$out, implode('；', $probs)];
}

/** 頁面內文（不含外框）。$now 給測試用 */
function pcinv_render($d, $warn, $now = null) {
    $now = $now ?? time();
    $o = '';
    if ($warn !== '') $o .= '<p class="pc-warn">⚠️ ' . pc_h($warn) . '</p>';
    if (!$d) return $o;
    $rows = array_values(array_filter($d['glpi'], 'is_array'));
    [$miss, $mprob] = pc_missing_rows($d);
    $o .= '<p class="meta">GLPI 回報 ' . count($rows) . ' 台；' . ($mprob !== ''
        ? 'Entra 資料不完整，未裝 GLPI 台數無法判斷。'
        : 'Entra 登記 Windows／Mac ' . $d['entra_total'] . ' 台，近 30 天有登入 ' . $d['entra_recent30'] . ' 台，其中 ' . count($miss) . ' 台還沒裝 GLPI。') . '</p>';

    $o .= '<h3>GLPI 回報中的電腦</h3>';
    if (!$rows) {
        $o .= '<p class="meta">GLPI 目前沒有任何電腦回報。</p>';
    } else {
        $o .= '<div class="pc-scroll"><table class="pc-table"><thead><tr><th>名稱</th><th>使用者</th><th>作業系統</th><th>最後回報</th><th>處理器</th><th>記憶體</th><th>硬碟</th><th>軟體數</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $last = (string)($r['last_report'] ?? '');
            $t = $last !== '' ? strtotime($last) : false;
            $late = $t === false || ($now - $t) > PCINV_LATE_DAYS * 86400;
            $os = trim(($r['os'] ?? '') . ' ' . ($r['os_ver'] ?? ''));
            $o .= '<tr' . ($late ? ' class="pc-late"' : '') . '><td>' . pc_h($r['name'] ?? '') . '</td><td class="pc-user"><span>' . pc_h((is_string($r['user'] ?? null) && $r['user'] !== '') ? $r['user'] : '—') . '</span></td><td>' . pc_h($os !== '' ? $os : '—') . '</td><td>'
                . pc_h($last !== '' ? $last : '—') . ($late ? ' <span class="tag pc-late-tag">久未回報</span>' : '') . '</td><td>' . pc_h(($r['cpu'] ?? '') !== '' ? $r['cpu'] : '—')
                . '</td><td>' . pc_h(pc_size($r['ram_mb'] ?? 0)) . '</td><td>' . pc_h(pc_size($r['disk_mb'] ?? 0)) . '</td><td>' . (int)($r['software'] ?? 0) . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }

    $o .= '<h3>近 30 天有登入但未裝 GLPI（' . ($mprob !== '' ? '資料不完整' : count($miss) . ' 台') . '）</h3>';
    if ($mprob !== '') {
        $o .= '<p class="pc-warn">⚠️ Entra 來源不完整（' . pc_h($mprob) . '），這一區不能當成完整清單。</p>';
    }
    if (!$miss && $mprob === '') {
        $o .= '<p class="meta">沒有：近 30 天有登入的電腦都已裝 GLPI。</p>';
    } elseif ($miss) {
        $o .= '<p class="meta">來源：Entra 裝置登記（只有名稱、系統與最後登入）。裝上 GLPI Agent 後就會移到上表。</p>';
        $o .= '<div class="pc-scroll"><table class="pc-table"><thead><tr><th>名稱</th><th>系統</th><th>最後登入</th></tr></thead><tbody>';
        foreach ($miss as $m) {
            $o .= '<tr><td>' . pc_h($m['name']) . '</td><td>' . pc_h($m['os'] !== '' ? $m['os'] : '—') . '</td><td>' . pc_h($m['last_signin'] !== '' ? $m['last_signin'] : '—') . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
    }
    return $o;
}
