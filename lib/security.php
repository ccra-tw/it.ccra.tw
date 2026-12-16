<?php
// 戰情室「資安戰情」頁的讀檔與整理（Planner -E67UgIE，熊哥 12/13 交辦；指標依大沈 12/13 v0）。
// 資料：STATE_DIR/security.json（本機 sec_dashboard.py 收集後推上來：Cloudflare、資安票、備份）
//       STATE_DIR/zabbix_cache.json（設備監控同一份，未解除告警）
// 規則（大沈 v0）：每段都標資料時間；收集失敗時保留上次的值並標「資料過期」；只有完整查詢回空才顯示 0。

const SEC_STALE_SEC = 45 * 60;       // 收集排程每 15 分鐘一次，連三輪（45 分鐘）沒更新就算過期（大沈 12/16 第七次複審）
const SEC_ZBX_STALE_SEC = 15 * 60;   // 設備監控快取每分鐘刷新，15 分鐘沒動就算過期

function sec_read(?string $file = null): array {
    $file = $file ?? STATE_DIR . '/security.json';
    $d = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    return is_array($d) ? $d : [];
}

// 一段資料的狀態：['ok'=>bool, 'at'=>int|null, 'note'=>string]
// ok=false 表示沒有資料、上次收集失敗、或太久沒更新——頁面要把數字標成「可能不是最新」，不可當成 0
function sec_section_state($sec, int $now, int $staleSec = SEC_STALE_SEC): array {
    if (!is_array($sec) || !isset($sec['at']) || !is_int($sec['at'])) {
        return ['ok' => false, 'at' => null, 'note' => '尚無資料'];
    }
    if (($sec['ok'] ?? false) !== true) {
        return ['ok' => false, 'at' => $sec['at'], 'note' => '最近一次收集失敗，顯示的是上次成功的資料'];
    }
    if ($now - $sec['at'] > $staleSec) {
        return ['ok' => false, 'at' => $sec['at'], 'note' => '超過 ' . sec_dur($staleSec) . '沒有更新，以下是上次成功的結果，目前狀態未知'];
    }
    return ['ok' => true, 'at' => $sec['at'], 'note' => ''];
}

// 設備段狀態（大沈 12/16 第九次複審）：zabbix_hosts() 這次刷新失敗時，即使快取還在 15 分鐘內，也要標「本次刷新失敗、目前狀態未知」，
// 保留上次成功的時間與內容；沒有快取＝尚無資料；刷新成功才依時間判斷是否過期。
function sec_zbx_state($zc, string $zErr, int $now): array {
    if (!is_array($zc)) return ['ok' => false, 'at' => null, 'note' => $zErr !== '' ? '本次向 Zabbix 刷新失敗，也沒有上次的資料' : '尚無資料'];
    $at = isset($zc['at']) && is_int($zc['at']) ? $zc['at'] : null;
    if ($zErr !== '') return ['ok' => false, 'at' => $at, 'note' => '本次向 Zabbix 刷新失敗，以下是上次成功的資料，目前狀態未知'];
    return sec_section_state(['ok' => true, 'at' => $at], $now, SEC_ZBX_STALE_SEC);
}

// 門檻文字：未滿一小時用分鐘（大沈 12/16：15 分鐘門檻曾顯示成「0 小時」）
function sec_dur(int $sec): string {
    return $sec < 3600 ? intdiv($sec, 60) . ' 分鐘' : rtrim(rtrim(number_format($sec / 3600, 1), '0'), '.') . ' 小時';
}

// Cloudflare 總數怎麼顯示（大沈 v0 定版：缺來源顯示未知、部分成功明示、完整查詢確定無資料才顯示 0）
// 回傳 ['num'=>string, 'note'=>string, 'ok_zones'=>int, 'bad_zones'=>int]
// 單一網域的擋下數是否可信：有陣列、沒有 err、blocked 是整數。總覽與明細共用這一個判斷（大沈 12/16）。
function sec_zone_valid($z): bool {
    return is_array($z) && !isset($z['err']) && is_int($z['blocked'] ?? null);
}
function sec_cf_total($cf): array {
    $zones = is_array($cf['zones'] ?? null) ? $cf['zones'] : null;
    if ($zones === null) return ['num' => '未知', 'note' => '沒有收集資料', 'ok_zones' => 0, 'bad_zones' => 0];
    $ok = 0; $bad = 0; $sum = 0;
    foreach ($zones as $z) {
        if (!sec_zone_valid($z)) { $bad++; continue; }
        $ok++; $sum += $z['blocked'];
    }
    if ($ok === 0) return ['num' => '未知', 'note' => '所有網域都查詢失敗', 'ok_zones' => 0, 'bad_zones' => $bad];
    if ($bad > 0) return ['num' => '至少 ' . number_format($sum), 'note' => "{$bad} 個網域查詢失敗，總數不完整", 'ok_zones' => $ok, 'bad_zones' => $bad];
    return ['num' => number_format($sum), 'note' => '', 'ok_zones' => $ok, 'bad_zones' => 0];
}

// 資安票張數：沒有有效計數就是未知，不顯示 0
function sec_ticket_count($tk): ?int {
    return (is_array($tk) && is_int($tk['count'] ?? null) && is_array($tk['items'] ?? null)) ? $tk['count'] : null;
}

// Zabbix 未解除告警（警告以上，severity >= 2），依嚴重度、時間排序
function sec_zbx_problems(?array $zc): array {
    $out = [];
    if (!$zc || !isset($zc['hosts']) || !is_array($zc['hosts'])) return $out;
    foreach ($zc['hosts'] as $h) {
        if (!is_array($h) || !isset($h['problems']) || !is_array($h['problems'])) continue;
        foreach ($h['problems'] as $p) {
            if (!is_array($p) || !is_int($p['severity'] ?? null) || $p['severity'] < 2) continue;
            $out[] = ['host' => (string)($h['name'] ?? $h['host'] ?? '?'), 'name' => (string)($p['name'] ?? ''),
                      'sev' => $p['severity'], 'clock' => (int)($p['clock'] ?? 0)];
        }
    }
    usort($out, fn($a, $b) => [$b['sev'], $b['clock']] <=> [$a['sev'], $a['clock']]);
    return $out;
}

// 資安票依主機歸群；「其他／跨主機」放最後
function sec_tickets_by_host(array $items): array {
    $g = [];
    foreach ($items as $t) {
        if (!is_array($t) || !isset($t['title'])) continue;
        $g[(string)($t['host'] ?? '其他／跨主機')][] = $t;
    }
    uksort($g, function ($a, $b) {
        $oa = $a === '其他／跨主機'; $ob = $b === '其他／跨主機';
        return $oa !== $ob ? ($oa ? 1 : -1) : strcasecmp($a, $b);
    });
    return $g;
}

// 作業系統／資料庫問題另外標示（熊哥 12/16「作業系統、資料庫等問題另外標示出來」）。
// 依票標題判斷，一張票可同時屬兩類（如「Windows Server 2012 R2 與 SQL 2012」）；「SQL 注入」是網站問題，不算資料庫。
// 英文詞不分大小寫且要整詞（前後不接英數字），中文詞直接比對。
const SEC_OS_RE = '/(?<![A-Za-z0-9])(?:Windows|Ubuntu|Debian|CentOS|Linux|DSM|SMBv1|NLA|SSH|ufw|fail2ban|Defender)(?![A-Za-z0-9])|作業系統|遠端桌面|本機密碼原則|密碼原則為空|密碼最短長度|本機管理員|防毒/iu';
// 「SQL 注入／SQL injection／SQLi」是網站程式問題，不算資料庫。
const SEC_DB_RE = '/(?<![A-Za-z0-9])(?:MSSQL|MySQL|MariaDB|PostgreSQL|SQLite|sysadmin)(?![A-Za-z0-9])|(?<![A-Za-z0-9])SQL(?![A-Za-z0-9])(?!\s*(?:注入|injection))|資料庫|(?<![A-Za-z0-9])sa 啟用/iu';
function sec_ticket_kinds(string $title): array {
    $k = [];
    if (preg_match(SEC_OS_RE, $title)) $k[] = 'os';
    if (preg_match(SEC_DB_RE, $title)) $k[] = 'db';
    return $k;
}
// 清單短標題：去掉開頭的【…】標籤與風險燈號；冒號前「剛好是主機名」才去掉（列上已另列主機），否則整句保留
function sec_short_title(string $title, string $host): string {
    $t = preg_replace('/^(?:【[^】]*】\s*)*[🔴🟠🟡🟢]?\s*/u', '', $title);
    if ($host !== '' && str_starts_with($t, $host . '：')) $t = substr($t, strlen($host . '：'));
    return $t;
}
function sec_kind_label(string $k): string {
    return ['os' => '作業系統', 'db' => '資料庫'][$k] ?? $k;
}
// 回傳 ['os'=>[], 'db'=>[]]，各自依風險高→低、再依主機排序；壞列略過
function sec_osdb(array $items): array {
    $out = ['os' => [], 'db' => []];
    foreach ($items as $t) {
        if (!is_array($t) || !isset($t['title']) || !is_string($t['title'])) continue;
        foreach (sec_ticket_kinds($t['title']) as $k) $out[$k][] = $t;
    }
    $rank = ['high' => 0, 'mid' => 1, 'low' => 2];
    $cmp = function ($a, $b) use ($rank) {
        $ra = $rank[(string)($a['sev'] ?? '')] ?? 3; $rb = $rank[(string)($b['sev'] ?? '')] ?? 3;
        return ($ra <=> $rb) ?: strcasecmp((string)($a['host'] ?? ''), (string)($b['host'] ?? ''));
    };
    usort($out['os'], $cmp); usort($out['db'], $cmp);
    return $out;
}

// 備份：超過 max_h 小時沒有新的成功紀錄就標紅
// 備份沒有經驗證的成功時間（at 缺或讀不懂）＝未知，與「有時間但逾時」分開。
function sec_backup_unknown(array $b): bool {
    return !isset($b['at']) || !is_string($b['at']) || strtotime($b['at']) === false;
}
function sec_backup_late(array $b, int $now): bool {
    $t = isset($b['at']) ? strtotime((string)$b['at']) : false;
    if ($t === false) return true;
    return $now - $t > 3600 * (int)($b['max_h'] ?? 30);
}

function sec_sev_label(string $s): string {
    return ['high' => '高', 'mid' => '中', 'low' => '低'][$s] ?? '—';
}

function zbx_sev_label(int $s): string {
    return [2 => '警告', 3 => '一般', 4 => '嚴重', 5 => '災難'][$s] ?? (string)$s;
}

// 置頂「重點問題」（熊哥 12/16「重點問題要再上方加強描述」）：高風險資安票（附發現／建議／最新進度）、
// 嚴重以上設備告警、逾時備份。回傳 ['tickets'=>[], 'zbx'=>[], 'backups'=>[]]
// 置頂區的標頭與空狀態：每個來源分「有成功資料（known）」「是否最新（fresh）」。
// 沒有成功紀錄的來源一律寫未知，不寫 0；全部來源都有資料且最新，才可以說「目前沒有高風險項目」。
// 置頂區各來源是否「有完整資料」：與各段明細用同一套判定（資安票＝sec_ticket_count 不為 null；備份＝items 是陣列）。
function sec_key_known($tk, array $tkSt, $zc, array $zSt, $bk, array $bkSt): array {
    return [
        'tickets' => $tkSt['at'] !== null && sec_ticket_count($tk) !== null,
        'zbx'     => $zc !== null && $zSt['at'] !== null,
        'backups' => $bkSt['at'] !== null && is_array($bk['items'] ?? null),
    ];
}
function sec_key_header(array $key, array $known, array $fresh): array {
    $label = ['tickets' => ['高風險資安票', '張'], 'zbx' => ['嚴重設備告警', '件'], 'backups' => ['備份逾時或未知', '項']];
    $parts = []; $unknown = [];
    foreach ($label as $k => [$name, $unit]) {
        if (empty($known[$k])) { $parts[] = $name . ' 未知'; $unknown[] = $name; continue; }
        $parts[] = $name . ' ' . count($key[$k] ?? []) . ' ' . $unit . (empty($fresh[$k]) ? '（上次成功的結果）' : '');
    }
    $n = count($key['tickets'] ?? []) + count($key['zbx'] ?? []) + count($key['backups'] ?? []);
    $allFresh = !array_filter(array_keys($label), fn($k) => empty($known[$k]) || empty($fresh[$k]));
    $empty = null; $emptyStale = false;
    if ($n === 0) {
        if ($unknown) { $empty = '未知：' . implode('、', $unknown) . '沒有成功的收集紀錄，無法判斷有沒有高風險項目。'; $emptyStale = true; }
        elseif (!$allFresh) { $empty = '上次成功的結果沒有高風險項目；目前狀態未知。'; $emptyStale = true; }
        else { $empty = '目前沒有高風險項目。'; }
    }
    return ['parts' => $parts, 'unknown' => $unknown, 'all_fresh' => $allFresh, 'empty' => $empty, 'empty_stale' => $emptyStale];
}
function sec_key_issues(array $items, array $probs, array $backups, int $now): array {
    $tk = array_values(array_filter($items, fn($t) => is_array($t) && ($t['sev'] ?? '') === 'high'));
    usort($tk, fn($a, $b) => [empty($a['overdue']) ? 1 : 0, ($a['due'] ?? '') ?: '9'] <=> [empty($b['overdue']) ? 1 : 0, ($b['due'] ?? '') ?: '9']);
    return [
        'tickets' => $tk,
        'zbx'     => array_values(array_filter($probs, fn($p) => $p['sev'] >= 4)),
        'backups' => array_values(array_filter($backups, fn($b) => is_array($b) && (sec_backup_unknown($b) || sec_backup_late($b, $now)))),
    ];
}
