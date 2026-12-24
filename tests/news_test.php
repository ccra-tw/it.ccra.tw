<?php
// 資訊部近況（site/news/news.json、首頁區塊、/news/ 頁）測試（Planner phFeHPjZ）。
// 用法：php tests/news_test.php <site 目錄> <lib 目錄>（lib 用不到，與其他測試同一個呼叫格式）。
// 檢查：news.json 能解析、items 是陣列、每則都是 {date: YYYY-MM-DD（真實日期）, title, body} 字串；
//       兩個頁面讀同一支 news.json、不用 innerHTML 塞資料（內容只走 textContent）。
$SITE = $argv[1];
$fail = 0; $n = 0;
function ok($cond, $msg) { global $fail, $n; $n++; echo ($cond ? "  ✅ " : "  ❌ ") . $msg . "\n"; if (!$cond) $fail++; }

echo "news.json 格式\n";
$raw = @file_get_contents("$SITE/news/news.json");
ok($raw !== false, 'site/news/news.json 存在');
$j = json_decode((string)$raw, true);
ok(json_last_error() === JSON_ERROR_NONE, 'JSON 能解析');
ok(is_array($j) && isset($j['items']) && is_array($j['items']) && array_is_list($j['items']), '最外層是物件、items 是陣列');
foreach (($j['items'] ?? []) as $i => $it) {
    $k = '#' . ($i + 1);
    ok(is_array($it) && !array_is_list($it), "$k 是物件");
    if (!is_array($it)) continue;
    $d = $it['date'] ?? null;
    ok(is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]), "$k date 是 YYYY-MM-DD 的真實日期");
    ok(is_string($it['title'] ?? null) && trim($it['title']) !== '', "$k title 是非空字串");
    ok(is_string($it['body'] ?? null) && trim($it['body']) !== '', "$k body 是非空字串");
    ok(array_diff(array_keys($it), ['date', 'title', 'body']) === [], "$k 只有 date、title、body 三個欄位");
}

echo "頁面\n";
$home = (string)@file_get_contents("$SITE/index.html");
$page = (string)@file_get_contents("$SITE/news/index.html");
ok(strpos($home, 'id="news" hidden') !== false, '首頁區塊預設隱藏（讀不到就不顯示）');
ok(strpos($home, "/news/news.json', {cache: 'no-cache'}") !== false && strpos($page, "/news/news.json', {cache: 'no-cache'}") !== false, '首頁與 /news/ 都以 no-cache 讀 news.json');
ok(strpos($home, 'href="/news/"') !== false, '首頁有「看全部」連到 /news/');
$html = '/\.(innerHTML|outerHTML)\s*\+?=|insertAdjacentHTML|document\.write/';
ok(!preg_match($html, $home) && !preg_match($html, $page), '首頁與 /news/ 不以 innerHTML／insertAdjacentHTML 等方式寫入 HTML');

echo $fail ? "❌ news_test：$fail / $n 項失敗\n" : "✅ news_test：$n 項全部通過\n";
exit($fail ? 1 : 0);
