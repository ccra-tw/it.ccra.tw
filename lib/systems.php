<?php
// 戰情室次頁「已上線系統」（資訊主任 2026-12-07 同意）：列出已上線的系統、網址、使用者、備註。
// 本 repo 公開：使用者名單含同工姓名，所以資料不進 repo，只放主機上的 JSON 檔（SYSTEMS_FILE）。
// 資料格式：陣列，每筆 {"name": 必填, "url": "https://…" 或 "", "users": "", "note": ""}，四個欄位只收字串。
// 檔案不在、讀不到、JSON 壞掉 → 頁面顯示說明，不出 500；單筆格式不對 → 略過並在頁面註明略過幾筆。

const SYSTEMS_FILE = '/var/lib/it-ccra/systems.json';

/** 資料檔路徑。測試可用環境變數 ITCCRA_SYSTEMS_FILE 改路徑，只限命令列／預覽站（php-fpm 一律用正式路徑） */
function systems_file(): string {
    $test = PHP_SAPI === 'cli' || (function_exists('itccra_test_sapi') && itccra_test_sapi());
    $env = $test ? (string)getenv('ITCCRA_SYSTEMS_FILE') : '';
    return $env !== '' ? $env : SYSTEMS_FILE;
}

/** 單筆驗證：$e 是 JSON 物件（stdClass）或關聯陣列；回傳整理後的資料，不合格回傳 null。
 *  欄位沒給 → 空字串；有給就必須是字串（明寫 null、數字、陣列、物件都不收，大沈 12/07 審查） */
function systems_entry($e): ?array {
    if ($e instanceof stdClass) $e = get_object_vars($e);
    if (!is_array($e) || ($e !== [] && array_is_list($e))) return null;
    $out = [];
    foreach (['name', 'url', 'users', 'note'] as $k) {
        $v = array_key_exists($k, $e) ? $e[$k] : '';
        if (!is_string($v)) return null;
        $out[$k] = trim($v);
    }
    if ($out['name'] === '') return null;
    if ($out['url'] !== '' && !preg_match('#^https://[^\s<>"\']+$#i', $out['url'])) return null;
    return $out;
}

/** 讀資料檔：回傳 [系統清單或 null, 警示文字]。null 表示整份讀不到（不等於「沒有系統」） */
function systems_data(?string $file = null): array {
    $file = $file ?? systems_file();
    if (!is_file($file)) return [null, '還沒有已上線系統資料（主機上的資料檔不存在）。'];
    $raw = @file_get_contents($file);
    if ($raw === false) return [null, '已上線系統資料檔讀不到（請檢查檔案權限）。'];
    // 不用 assoc 解碼：JSON 物件會變 stdClass，才分得出 {} 與 []（assoc 解碼兩者都是空陣列；大沈 12/07 審查）
    $d = json_decode($raw);
    if (!is_array($d)) return [null, '已上線系統資料格式不對（應為 JSON 陣列）。'];
    $list = []; $bad = 0;
    foreach ($d as $e) {
        $ok = systems_entry($e);
        if ($ok === null) { $bad++; continue; }
        $list[] = $ok;
    }
    return [$list, $bad ? "有 {$bad} 筆資料格式不對，已略過（名稱必填；網址須為 https:// 開頭或留空）。" : ''];
}

function sys_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** 清單內文（不含外框）。$list 是 systems_data() 的清單，$warn 是警示文字 */
function systems_render(?array $list, string $warn): string {
    $o = '';
    if ($warn !== '') $o .= '<p class="sys-warn">⚠️ ' . sys_h($warn) . '</p>';
    if ($list === null) return $o;
    if (!$list) return $o . '<p class="meta">目前沒有列出的系統。</p>';
    foreach ($list as $s) {
        $link = $s['url'] !== ''
            ? '<a href="' . sys_h($s['url']) . '" target="_blank" rel="noopener">' . sys_h($s['url']) . '</a>'
            : '<span class="meta">（無網頁）</span>';
        $o .= '<div class="sys-item"><div class="sys-name"><b>' . sys_h($s['name']) . '</b></div>'
            . '<div class="sys-row"><span class="sys-k">網址</span><span class="sys-v">' . $link . '</span></div>'
            . '<div class="sys-row"><span class="sys-k">使用者</span><span class="sys-v">' . ($s['users'] !== '' ? sys_h($s['users']) : '<span class="meta">—</span>') . '</span></div>';
        if ($s['note'] !== '') $o .= '<div class="sys-row"><span class="sys-k">備註</span><span class="sys-v">' . sys_h($s['note']) . '</span></div>';
        $o .= '</div>';
    }
    return $o;
}
