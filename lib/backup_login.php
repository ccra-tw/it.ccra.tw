<?php
// 資訊站備用登入（M365 中斷時改從 it-backup 入口以私人信箱一次性 PIN 登入；Planner 票 osIGAYoL，規格 SPEC v0.4、計畫 PLAN v0.4 第 1 項）。
// 本檔目前只有資料表（PLAN 第 1 項）。登記頁、站內身分、同步、通知、緊急停用各在後續項目加，各自送審。
//
// 資料在 itccra 的 backup_login schema（itdb('backup_login')；命令列測試加 ITCCRA_TEST_DB=1 時是 backup_login_test，同一份 DDL）。
//   reg            生效中的登記（一個協會帳號一列）
//   pending        待確認的新信箱（一個協會帳號最多一筆；確認碼只存 HMAC）
//   email_claim    信箱占用：生效中與待確認都要先占這張表，主鍵讓同一信箱跨 reg／pending 只會有一個人
//   audit          稽核（誰、何時、從哪條路、做了什麼、原因）；保存 1 年
//   notify_event／notify_delivery  通知事件與各收件目的地的送達結果（同一事件對每個目的地各自重試）
//
// 約定（後續項目都靠這些，資料表層先擋住）：
//   ・信箱、協會帳號一律存小寫且不含頭尾空白（CHECK）——否則 A@x 與 a@x 會被當成兩個信箱，email_claim 的唯一性就破了。
//   ・信箱、協會帳號只收 ASCII 可見字元（0x21～0x7E）、剛好一個 @、長度 ≤ 254（CHECK）。btrim() 預設只去一般空格，
//     Tab、換行、其他控制字元、全形空白都要另外擋：寫入端先過 backup_login_clean_address()，資料表 CHECK 是最後一道。
//     （大沈 12/24 審查：控制字元進了信箱欄位，寄通知時就是標頭注入的入口。）
//   ・一個帳號同時最多一筆 active 占用、一筆 pending 占用（UNIQUE (upn, kind)）。
//   ・pending 占用一定有到期時間、active 占用一定沒有（CHECK）。
//   ・錯碼次數 0～5（CHECK；確認時以條件式 UPDATE attempts < 5 計次）。
// 不存：手機號碼、確認碼原文、JWT 原文、通知內文（通知內容由寄送時依事件重組，信箱只在 reg／pending／email_claim 出現）。
require_once __DIR__ . '/db.php';

const BACKUP_LOGIN_SCHEMA = 'backup_login';

/**
 * 寫入前驗信箱／協會帳號格式，回傳正規化後的值（小寫）；不合格回 null。
 * 只去掉頭尾的一般空格（使用者複製貼上常帶）；Tab、CR、LF、NUL 等控制字元、全形空白、任何非 ASCII 字元
 * 不論在哪個位置一律拒收，不默默修掉——修掉等於替輸入背書，而這些字元出現本身就是異常。
 * 規則與資料表 CHECK 相同：0x21～0x7E、剛好一個 @、兩邊非空、網域含「.」且不在頭尾、總長 ≤ 254。
 * PLAN 第 2 項起所有寫入 reg／pending／email_claim 的路徑都要先過這支（或 backup_login_require_address()）。
 */
function backup_login_clean_address(string $raw): ?string {
    $v = trim($raw, ' ');
    if ($v === '' || strlen($v) > 254) return null;
    if (!preg_match('/\A[\x21-\x7e]+\z/', $v)) return null;          // 控制字元、空白（含 Tab／換行）、非 ASCII 都在這裡被擋
    if (substr_count($v, '@') !== 1) return null;
    [$local, $domain] = explode('@', $v);
    if ($local === '' || $domain === '') return null;
    if (strpos($domain, '.') === false || $domain[0] === '.' || substr($domain, -1) === '.' || str_contains($domain, '..')) return null;
    return strtolower($v);
}

/** 同上，不合格丟 InvalidArgumentException（訊息不含輸入原文，避免把控制字元帶進日誌）。 */
function backup_login_require_address(string $raw): string {
    $v = backup_login_clean_address($raw);
    if ($v === null) throw new InvalidArgumentException('信箱格式不符');
    return $v;
}

/** 取資料庫連線；本行程第一次取用時跑一次 migration。 */
function backup_login_db(): PDO {
    static $ready = false;
    $d = itdb(BACKUP_LOGIN_SCHEMA);
    if (!$ready) { backup_login_migrate($d); $ready = true; }
    return $d;
}

/**
 * 建表（可重跑：全部 IF NOT EXISTS，已存在的表與資料不動）。
 * 整段包在一個交易裡並取 advisory lock：兩個請求同時第一次開站時，PostgreSQL 的 CREATE TABLE IF NOT EXISTS
 * 會在系統目錄撞唯一鍵而報錯；加鎖讓第二個人等第一個建完再跑（DDL 在 PostgreSQL 可在交易內回滾，建一半失敗不會留半套）。
 * 日後加欄位照 repo 慣例在後面補 ALTER TABLE ... ADD COLUMN IF NOT EXISTS，不改既有 CREATE。
 */
function backup_login_migrate(PDO $d): void {
    $d->beginTransaction();
    try {
        $d->query("SELECT pg_advisory_xact_lock(hashtext('itccra.backup_login.migrate'))");
        $d->exec('CREATE TABLE IF NOT EXISTS reg (
            upn            TEXT PRIMARY KEY CHECK (upn = lower(btrim(upn)) AND upn ~ \'^[\x21-\x3f\x41-\x7e]+@[\x21-\x3f\x41-\x7e]+$\' AND length(upn) <= 254),
            private_email  TEXT NOT NULL UNIQUE CHECK (private_email = lower(btrim(private_email)) AND private_email LIKE \'%_@_%\' AND private_email ~ \'^[\x21-\x3f\x41-\x7e]+@[\x21-\x3f\x41-\x7e]+$\' AND length(private_email) <= 254),
            version        INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
            synced_version INTEGER NOT NULL DEFAULT 0 CHECK (synced_version >= 0 AND synced_version <= version),
            synced_at      TIMESTAMPTZ,
            status         TEXT NOT NULL DEFAULT \'active\' CHECK (status IN (\'active\', \'paused\', \'left\')),
            created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
            confirmed_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
            updated_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
            m365_ok_at     TIMESTAMPTZ,
            m365_ever_ok   BOOLEAN NOT NULL DEFAULT false,
            left_at        TIMESTAMPTZ,
            CHECK ((status = \'left\') = (left_at IS NOT NULL)),
            CHECK (m365_ever_ok = (m365_ok_at IS NOT NULL)))');
        $d->exec('CREATE TABLE IF NOT EXISTS pending (
            upn        TEXT PRIMARY KEY CHECK (upn = lower(btrim(upn)) AND upn ~ \'^[\x21-\x3f\x41-\x7e]+@[\x21-\x3f\x41-\x7e]+$\' AND length(upn) <= 254),
            new_email  TEXT NOT NULL UNIQUE CHECK (new_email = lower(btrim(new_email)) AND new_email LIKE \'%_@_%\' AND new_email ~ \'^[\x21-\x3f\x41-\x7e]+@[\x21-\x3f\x41-\x7e]+$\' AND length(new_email) <= 254),
            code_hash  TEXT NOT NULL CHECK (code_hash ~ \'^[0-9a-f]{64}$\'),
            expires    TIMESTAMPTZ NOT NULL,
            attempts   INTEGER NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 5),
            issued_at  TIMESTAMPTZ NOT NULL DEFAULT now())');
        $d->exec('CREATE TABLE IF NOT EXISTS email_claim (
            email    TEXT PRIMARY KEY CHECK (email = lower(btrim(email)) AND email LIKE \'%_@_%\' AND email ~ \'^[\x21-\x3f\x41-\x7e]+@[\x21-\x3f\x41-\x7e]+$\' AND length(email) <= 254),
            upn      TEXT NOT NULL CHECK (upn = lower(btrim(upn)) AND upn ~ \'^[\x21-\x3f\x41-\x7e]+@[\x21-\x3f\x41-\x7e]+$\' AND length(upn) <= 254),
            kind     TEXT NOT NULL CHECK (kind IN (\'active\', \'pending\')),
            expires  TIMESTAMPTZ,
            CHECK ((kind = \'pending\') = (expires IS NOT NULL)),
            UNIQUE (upn, kind))');
        $d->exec('CREATE TABLE IF NOT EXISTS audit (
            id      BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
            ts      TIMESTAMPTZ NOT NULL DEFAULT now(),
            actor   TEXT NOT NULL CHECK (actor <> \'\'),
            via     TEXT NOT NULL CHECK (via IN (\'main\', \'backup\', \'cli\')),
            action  TEXT NOT NULL CHECK (action <> \'\'),
            upn     TEXT,
            reason  TEXT NOT NULL DEFAULT \'\')');
        $d->exec('CREATE TABLE IF NOT EXISTS notify_event (
            event_id   UUID PRIMARY KEY DEFAULT gen_random_uuid(),
            kind       TEXT NOT NULL CHECK (kind <> \'\'),
            upn        TEXT NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT now())');
        $d->exec('CREATE TABLE IF NOT EXISTS notify_delivery (
            event_id        UUID NOT NULL REFERENCES notify_event(event_id) ON DELETE CASCADE,
            destination     TEXT NOT NULL CHECK (destination <> \'\'),
            status          TEXT NOT NULL DEFAULT \'pending\' CHECK (status IN (\'pending\', \'delivered\')),
            attempts        INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
            next_try        TIMESTAMPTZ NOT NULL DEFAULT now(),
            delivered_at    TIMESTAMPTZ,
            overdue_alerted BOOLEAN NOT NULL DEFAULT false,
            PRIMARY KEY (event_id, destination),
            CHECK ((status = \'delivered\') = (delivered_at IS NOT NULL)))');
        // 後續項目會用到的查詢：清理（到期 pending／離職滿 30 天／audit 滿 1 年）、寄送工作挑待送
        $d->exec('CREATE INDEX IF NOT EXISTS pending_expires ON pending (expires)');
        $d->exec('CREATE INDEX IF NOT EXISTS email_claim_pending_expires ON email_claim (expires) WHERE kind = \'pending\'');
        $d->exec('CREATE INDEX IF NOT EXISTS reg_left_at ON reg (left_at) WHERE status = \'left\'');
        $d->exec('CREATE INDEX IF NOT EXISTS audit_ts ON audit (ts)');
        $d->exec('CREATE INDEX IF NOT EXISTS notify_delivery_due ON notify_delivery (next_try) WHERE status = \'pending\'');
        $d->commit();
    } catch (Throwable $e) {
        if ($d->inTransaction()) $d->rollBack();
        throw $e;
    }
}
