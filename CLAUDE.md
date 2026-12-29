# it.ccra.tw（CCRA 資訊服務站）

部署流程、目錄結構見 README.md。版本號規則：site/changelog/versions.json（X.Y.Z＝升級服務．大修．小修）。

**本 repo 公開，Issues 全世界看得到**（熊哥 2026-10-14：「公開 issues 可以避開內部資訊，搭配 Planner 處理」）。
Issue 只寫功能、需求與技術決定；**不寫**：主機 IP、內部網段、帳號密碼與金鑰、同工或捐贈者姓名與個資、內部流程爭議。
這些細節放 CCRA Planner「資訊部共同事務」對應的票，Issue 內只寫「細節見 Planner 票 <前 8 碼>」。

## 開發專案流程（資訊主任 2026-11-10 定）

新功能、新服務、別的部門提出的開發請求，一律照這個順序，**主任同意前不答應、不承諾日期、不動手**：

1. **收到需求**：回覆「收到，整理需求與建議給主任確認」。
2. **評估，第一題必問：會不會給辦公室以外的人使用？**
   - 只有同工用 → 內部主機，可走 Zero Trust／協會帳號登入。
   - 有外部人員 → 正式版放外部主機（獨立網址、獨立資料庫），不走 Zero Trust，要自建登入、資料隔離與保存期限；內部只放測試版。
   - 一併列出：使用人數與裝置、是否涉及個資或位置資料、離線需求、時程、費用（含第三方 API 額度）、可用的現成工具。
3. **送主任判斷**：需求＋評估＋建議做法，主任同意（並採納他的建議）才開工。
4. **開工**：開 Planner 票並寫明「檢查人」（新服務兩位），Issue 只寫功能與技術決定。
5. **上線前**：檢查人驗收通過、留下驗收紀錄，才給使用者網址。

理由：這一題沒有在一開始問清楚，事後才發現要給外部人員用，就得補登入、換主機、改架構。

## 改完必跑（固定驗證指令）

全套測試只有一份清單：`deploy/run_tests.sh`，只能在 `deploy/gate_run.sh` 開的隔離沙箱裡跑（itccra-gate 身分、測試庫 itccra_gate、假狀態目錄，不碰正式資料）。新增測試檔只改這一份。

    python tests/run_svc_test.py

- 在內部主機的暫存目錄跑同一套閘門（與部署閘門共用一把鎖，不動正式站）。推 `review/*` 分支時 GitHub Actions 也會用 `tests/ci_run.sh` 跑同一份清單。
- 成功判準：輸出末段有「全套測試通過」、閘門紀錄末行「閘門結束 … rc=0」，而且**沒有**行首（允許前置空白）為「⚠️ CI 略過」的標記行（那只允許出現在 GitHub Actions；判讀器 deploy/gate_verdict.sh 只擋這種標記行，其他訊息提到這四個字不算）。送審附這段輸出與 CI run 編號。
- 語法檢查已含在全套裡：lib／site／deploy／tests 任何一個 PHP 檔 `php -l` 不過就算失敗。

## 出事時

- **分級**：一級＝服務停擺、申請資料或同工資料外洩、部署閘門被繞過 → 當班回滾止血、立刻報資訊主任、事後一頁檢討；二級＝某功能壞或明顯變慢 → 當天開票寫影響範圍與暫時做法；三級＝版面文字 → 一般開發票。
- **誰停部署**：驗證指令不過，實作者不送審；檢查人未通過不併 main。併 main 後主機的 `it-ccra-deploy.timer` 約 2 分鐘內自動拉新版，先在沙箱跑全套，**不過就不換版、留舊版**並推戰情室（見 `deploy/deploy.sh`）。改到 `deploy/deploy.sh` 本身時，自動部署跑的是舊版，要再手動執行一次 `deploy.sh --force`。
- **回滾**：`git revert` 出事的 commit 推 main，讓同一條閘門部署舊行為；不要在主機上直接改檔。資料庫結構改動不會自動倒回，優先另寫反向 SQL。**從每日備份還原是最後手段**：`deploy/itccra-backup.cron` 每天 02:17 `pg_dump`，還原會蓋掉當天 02:17 之後寫入的申請、報修、操作紀錄。還原前須資訊主任同意（說明會遺失哪段時間）、先另存當下的 `pg_dump`，並在主機操作紀錄寫明遺失時段。
- **回滾後先查**：`journalctl -t it-ccra-deploy` 最後一筆是 `deployed <回滾後的 commit>`、閘門紀錄末行「閘門結束 … rc=0」、首頁與 /ops/ 回 200、php-fpm／nginx 錯誤記錄沒有新錯誤。
- **先寫重現測試再修**：線上出 bug，先在 `tests/` 寫一題會重現錯誤、目前會失敗的測試並 commit，再修到通過，並把它加進 `deploy/run_tests.sh`。這題留著累積成回歸題庫。修 bug 不靠刪測試、放寬斷言或跳過。

## Agent skills

### Issue tracker

Issues live in this repo's GitHub Issues (ccra-tw/it.ccra.tw), via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Default five-role vocabulary (needs-triage, needs-info, ready-for-agent, ready-for-human, wontfix). See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `GLOSSARY.md` + `docs/adr/` at the repo root, created lazily. See `docs/agents/domain.md`.

## 資訊部近況

首頁「資訊部近況」區塊（最新 5 則）與 /news/（全部，依月份分組）都讀 `site/news/news.json`，不必改程式。

- 發布：在 review 分支改 `site/news/news.json`，照一般流程送審、併 main 部署。
- 格式：`{"items": [{"date": "YYYY-MM-DD", "title": "…", "body": "…"}, …]}`；只有這三個欄位、都是字串。頁面依日期新到舊排，同一天照檔案順序。
- **本 repo 公開、首頁全體同工都看得到，內容要能公開**：不寫 IP、主機名稱、內部網段、尚未修補的漏洞細節、受助者或捐贈者姓名與個資。
- `tests/news_test.php` 會檢查格式（部署閘門與 GitHub Actions 都會跑）。
