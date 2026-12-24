<?php
// 戰情室「網站服務總表」與設備監控網站列的 動線／ER／泳道（資訊主任 2026-12-24 交辦；細節見 Planner 票 phFeHPjZ）。
// 本 repo 公開：盤點圖會透露內部結構與資料表名稱，所以圖與索引都不進 repo，只放主機上：
//   索引　SITESVC_FILE（/var/lib/it-ccra/site_services.json），由大蘇本機 site_services_push.py 推上來
//   圖檔　SITEAUDIT_DIR/<網站>/<檔名>.png，只能經 ops/siteimg.php 讀（資訊部帳號＋白名單）
// 索引格式（v=1）：
//   {"v":1, "at":"2026-12-24 15:00",
//    "sites":{"<網站，小寫網域>":{"host":"主機名稱", "status":"未開始|盤點中|完成", "updated":"YYYY-MM-DD 或空字串",
//             "flow":[{"title":"網站動線","file":"sitemap.png"}], "er":[…], "lane":[…], "sec_count":17, "note":"選填"}}}
// 檔案不在、讀不到、JSON 壞掉 → 頁面顯示「資料尚未產生」或格式錯誤說明，不出 PHP 警告；
// 單一網站格式不對 → 整筆略過；單一張圖格式不對 → 只略過那張。兩者都計入警示（比照 zbx_row_ok 逐欄驗型別）。

const SITESVC_FILE  = '/var/lib/it-ccra/site_services.json';
const SITEAUDIT_DIR = '/var/lib/it-ccra/siteaudit';
const SITESVC_KINDS = ['flow' => '動線', 'er' => 'ER', 'lane' => '泳道'];
const SITESVC_STATUS = ['未開始', '盤點中', '完成'];
const SITESVC_KEY_RE  = '/^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?)+$/';   // 網域；不含 / 與 ..
const SITESVC_FILE_RE = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}\.png$/';   // 不以點開頭（不收 ..png、.hidden.png）

/** 路徑：測試可用環境變數改，只限命令列／預覽站（php-fpm 一律用正式路徑；比照 systems_file） */
function sitesvc_path(string $which): string {
    $map = ['index' => ['ITCCRA_SITESVC_FILE', SITESVC_FILE], 'dir' => ['ITCCRA_SITEAUDIT_DIR', SITEAUDIT_DIR],
            'host_sites' => ['ITCCRA_HOST_SITES_FILE', '/var/lib/it-ccra/host_sites.json'],
            'zbx_cache' => ['ITCCRA_ZBX_CACHE_FILE', '/var/lib/it-ccra/zabbix_cache.json']];
    [$env, $def] = $map[$which];
    $test = PHP_SAPI === 'cli' || (function_exists('itccra_test_sapi') && itccra_test_sapi());
    $v = $test ? (string)getenv($env) : '';
    return $v !== '' ? $v : $def;
}

/** 設備監控網站列的字串 → 比對用的網站鍵（去掉「（已停止）」這類註記、小寫）；註記列（〔…〕開頭）回空字串 */
function sitesvc_key(string $s): string {
    $s = trim($s);
    if ($s === '' || str_starts_with($s, '〔')) return '';
    $s = strtolower(trim(preg_replace('/[（(].*$/u', '', $s)));
    return preg_match(SITESVC_KEY_RE, $s) ? $s : '';
}

/** 一張圖：{"title":字串,"file":檔名}；也收純字串檔名（標題用檔名）。不合格回 null */
function sitesvc_item($it): ?array {
    if (is_string($it)) $it = ['title' => '', 'file' => $it];
    if (!is_array($it) || array_is_list($it) && $it !== []) return null;
    $t = array_key_exists('title', $it) ? $it['title'] : ''; $f = $it['file'] ?? null;   // 明寫 null 的標題不收（比照 systems_entry）
    if (!is_string($t) || !is_string($f) || !preg_match(SITESVC_FILE_RE, $f)) return null;
    $t = trim($t);
    return ['title' => $t !== '' ? $t : $f, 'file' => $f];
}

/** 一個網站。不合格回 null；$badItems 累加被略過的圖數 */
function sitesvc_entry($e, int &$badItems = 0): ?array {
    if (!is_array($e) || array_is_list($e)) return null;
    $out = [];
    foreach (['host', 'status', 'updated', 'note'] as $k) {
        $v = array_key_exists($k, $e) ? $e[$k] : '';
        if (!is_string($v)) return null;
        $out[$k] = trim($v);
    }
    if ($out['status'] === '') $out['status'] = '未開始';
    if (!in_array($out['status'], SITESVC_STATUS, true)) return null;
    if ($out['updated'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $out['updated'])) return null;
    $sc = $e['sec_count'] ?? null;
    if ($sc !== null && (!is_int($sc) || $sc < 0)) return null;
    $out['sec_count'] = $sc;   // null＝未統計（不等於 0）
    foreach (array_keys(SITESVC_KINDS) as $k) {
        $list = $e[$k] ?? [];
        if (!is_array($list) || !array_is_list($list)) return null;
        $out[$k] = [];
        foreach ($list as $it) {
            $ok = sitesvc_item($it);
            if ($ok === null) { $badItems++; continue; }
            $out[$k][] = $ok;
        }
    }
    return $out;
}

/** 讀索引：回傳 [ {網站鍵: 資料} 或 null, 資料時間, 警示 ]。null＝整份讀不到（不等於「沒有網站做過盤點」） */
function sitesvc_data(?string $file = null): array {
    $file = $file ?? sitesvc_path('index');
    if (!is_file($file)) return [null, '', '網站盤點資料尚未產生。'];
    $raw = @file_get_contents($file);
    if ($raw === false) return [null, '', '網站盤點資料檔讀不到（請檢查檔案權限）。'];
    $d = json_decode($raw, true);
    if (!is_array($d) || array_is_list($d) || ($d['v'] ?? null) !== 1 || !is_array($d['sites'] ?? null)
        || ($d['sites'] !== [] && array_is_list($d['sites'])))
        return [null, '', '網站盤點資料格式不對。'];
    $at = is_string($d['at'] ?? null) ? $d['at'] : '';
    $out = []; $bad = 0; $badItems = 0;
    foreach ($d['sites'] as $k => $e) {
        $k = (string)$k;
        $ok = preg_match(SITESVC_KEY_RE, $k) ? sitesvc_entry($e, $badItems) : null;
        if ($ok === null) { $bad++; continue; }
        $out[$k] = $ok;
    }
    $w = [];
    if ($bad) $w[] = "有 {$bad} 個網站的資料格式不對，已略過";
    if ($badItems) $w[] = "有 {$badItems} 張圖的資料格式不對，已略過";
    return [$out, $at, $w ? implode('；', $w) . '。' : ''];
}

/** 網站 → 所在主機（反查 host_sites.json，主機名稱用 Zabbix 快取；快取讀不到就顯示 hostid）。回傳 [ {網站鍵: [主機名…]}, 更新時間 ] */
function sitesvc_hosts(?string $hostSites = null, ?string $zbxCache = null): array {
    $hostSites = $hostSites ?? sitesvc_path('host_sites');
    $zbxCache = $zbxCache ?? sitesvc_path('zbx_cache');
    $j = is_file($hostSites) ? json_decode((string)@file_get_contents($hostSites), true) : null;
    if (!is_array($j) || !is_array($j['hosts'] ?? null)) return [[], ''];
    $names = [];
    $z = is_file($zbxCache) ? json_decode((string)@file_get_contents($zbxCache), true) : null;
    if (is_array($z) && is_array($z['hosts'] ?? null))
        foreach ($z['hosts'] as $r)
            if (is_array($r) && is_string($r['hostid'] ?? null) && is_string($r['name'] ?? null)) $names[$r['hostid']] = $r['name'];
    $out = [];
    foreach ($j['hosts'] as $hid => $list) {
        if (!is_array($list)) continue;
        $hn = $names[(string)$hid] ?? ('主機 ' . $hid);
        foreach ($list as $s) {
            if (!is_string($s) || ($k = sitesvc_key($s)) === '') continue;
            $stopped = str_contains($s, '已停止');
            $out[$k] ??= ['hosts' => [], 'stopped' => true];
            if (!in_array($hn, $out[$k]['hosts'], true)) $out[$k]['hosts'][] = $hn;
            if (!$stopped) $out[$k]['stopped'] = false;   // 任一台還在跑就不算停止
        }
    }
    return [$out, is_string($j['updated_at'] ?? null) ? $j['updated_at'] : ''];
}

function sitesvc_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** 設備監控網站列後面的小連結：有圖才列該類；做過盤點但還沒有圖 → 淡色「盤點中」；沒資料 → 空字串 */
function sitesvc_links(?array $e, string $key): string {
    if ($e === null || $key === '') return '';
    $a = [];
    foreach (SITESVC_KINDS as $k => $label)
        if ($e[$k]) $a[] = '<a href="sites.php?site=' . sitesvc_h(rawurlencode($key)) . '#' . $k . '">' . $label . '</a>';
    if ($a) return ' <span class="svc-links">' . implode(' ', $a) . '</span>';
    return $e['status'] === '盤點中' ? ' <span class="svc-links meta">盤點中</span>' : '';
}

/** 總表的列：網站鍵 → {key, hosts, stopped, svc}。host_sites 的網站與索引裡的網站取聯集，依網域排序 */
function sitesvc_rows(?array $svc, array $hosts): array {
    $keys = array_unique(array_merge(array_keys($hosts), array_keys($svc ?? [])));
    $rows = [];
    foreach ($keys as $k) {
        $e = $svc[$k] ?? null;
        $hs = $hosts[$k]['hosts'] ?? [];
        if (!$hs && $e && $e['host'] !== '') $hs = [$e['host']];   // 主機對照沒有這個網站 → 用盤點資料寫的主機
        $rows[] = ['key' => $k, 'hosts' => $hs, 'stopped' => $hosts[$k]['stopped'] ?? false, 'svc' => $e];
    }
    // 依主網域再依子網域排序，同一個網域的站排在一起
    $rev = fn($k) => implode('.', array_reverse(explode('.', $k)));
    usort($rows, fn($a, $b) => strcmp($rev($a['key']), $rev($b['key'])));
    return $rows;
}

/** 圖檔閘門用：檢查網站與檔名在索引裡，回傳圖檔實際路徑；任何一項不符回 null */
function sitesvc_image_path(?array $svc, $site, $file, ?string $dir = null): ?string {
    if ($svc === null || !is_string($site) || !is_string($file)) return null;
    if (!preg_match(SITESVC_KEY_RE, $site) || !preg_match(SITESVC_FILE_RE, $file) || !isset($svc[$site])) return null;
    $listed = false;
    foreach (array_keys(SITESVC_KINDS) as $k) foreach ($svc[$site][$k] as $it) if ($it['file'] === $file) $listed = true;
    if (!$listed) return null;
    // 核准根目錄先解析：網站資料夾本身若是符號連結、解析後跑出根目錄，一律拒絕（大沈 12/24 審查）
    $root = realpath($dir ?? sitesvc_path('dir'));
    if ($root === false) return null;
    $base = realpath($root . '/' . $site);
    if ($base === false || !str_starts_with($base, $root . DIRECTORY_SEPARATOR)) return null;
    $p = realpath($base . '/' . $file);
    if ($p === false || !str_starts_with($p, $base . DIRECTORY_SEPARATOR) || !is_file($p) || !is_readable($p)) return null;
    $fh = @fopen($p, 'rb');
    $magic = $fh ? fread($fh, 8) : '';
    if ($fh) fclose($fh);
    return $magic === "\x89PNG\r\n\x1a\n" ? $p : null;   // 只送真的 PNG
}
