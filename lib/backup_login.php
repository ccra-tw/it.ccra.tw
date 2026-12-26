<?php
// 資訊站備用登入（M365 中斷時改從 it-backup 入口以私人信箱一次性 PIN 登入；Planner 票 osIGAYoL，規格 SPEC v0.4、計畫 PLAN v0.4 第 1 項）。
// PLAN 第 1 項（資料表）＋第 2 項的資料層（申請／重寄、確認）。登記頁畫面、站內身分、同步、通知、緊急停用各在後續項目加，各自送審。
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
        // 〔12/26 大沈審查〕確認碼寄送紀錄：伺服器端按帳號限制寄送頻率（60 秒一次、每小時 5 次）。只留最近 1 小時，不存信箱與碼。
        $d->exec('CREATE TABLE IF NOT EXISTS code_send (
            id   BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
            upn  TEXT NOT NULL,
            ts   TIMESTAMPTZ NOT NULL DEFAULT now())');
        $d->exec('CREATE INDEX IF NOT EXISTS code_send_upn_ts ON code_send (upn, ts)');
        $d->commit();
    } catch (Throwable $e) {
        if ($d->inTransaction()) $d->rollBack();
        throw $e;
    }
}

// ───────── PLAN 第 2 項：登記（申請／重寄、確認）的資料層 ─────────
// 只做資料庫交易與確認碼，不寄信、不輸出畫面：呼叫端（登記頁）拿到 code 後自己寄，寄信失敗不影響這裡已寫入的 pending
// （同本人同址再按一次就是重寄，會換新碼）。所有時間都用資料庫的 now()，交易內 now() 固定，pending 與 email_claim 的期限因此一定相同。
// 回傳一律是陣列：['ok'=>true, ...] 或 ['ok'=>false, 'reason'=>…]；reason 只給程式判斷，畫面文字由登記頁對照。
//   in_use       信箱已被別人占用（生效或待確認），或並行申請時被搶先
//   same         申請的信箱就是自己目前生效的那一個
//   not_allowed  帳號狀態是暫停或離職（登記頁不給改，請洽資訊部）
//   no_pending   沒有待確認的申請（或已確認、已被重寄換掉的舊申請已不存在）
//   expired      確認碼過期
//   locked       錯碼已達 5 次，要重新申請（重寄）
//   wrong        確認碼不符（附 left＝剩餘次數）
//   bad_code     確認碼不是 6 位數字（不計次）
//   too_soon     寄送太頻繁（同帳號 60 秒一次、每小時 5 次）；附 retry_after＝何時可再寄（ISO 時間）
//
// 〔12/26 大沈審查〕與停權（暫停／離職，PLAN 第 4、7 項）的並行：兩支都以 SELECT … FROM reg … FOR UPDATE 鎖住本人的狀態列，
// 不靠停權端也取 lock_upn 的 advisory lock——任何人 UPDATE／DELETE 那一列都要等本交易結束，所以「讀完是 active、別人先停權提交、
// 這裡仍改信箱」不會發生。reg 還沒有這個人時沒有列可鎖：確認端寫 reg 一律帶 status = 'active' 條件、新增用 ON CONFLICT (upn) DO NOTHING，
// 寫不進去就整筆回滾回 not_allowed。

const BACKUP_LOGIN_CODE_TTL_MIN = 10;   // SPEC：「10 分鐘內輸入確認碼」
const BACKUP_LOGIN_MAX_ATTEMPTS = 5;    // SPEC：輸錯累計 5 次作廢
const BACKUP_LOGIN_SEND_GAP_SEC = 60;   // 同帳號兩次寄送至少間隔 60 秒（大沈 12/26）
const BACKUP_LOGIN_SEND_PER_HOUR = 5;   // 同帳號一小時內最多寄 5 次（大沈 12/26）

/** 確認碼雜湊：HMAC-SHA256(伺服器密鑰, upn ‖ 信箱 ‖ 碼)。分隔用 LF——兩個欄位都過了 clean_address，不可能含 LF。 */
function backup_login_code_hash(string $secret, string $upn, string $email, string $code): string {
    if (strlen($secret) < 32) throw new InvalidArgumentException('確認碼密鑰太短');
    return hash_hmac('sha256', $upn . "\n" . $email . "\n" . $code, $secret);
}

/** 同一帳號的登記動作逐一進行（交易層 advisory lock，交易結束自動釋放）。 */
function backup_login_lock_upn(PDO $d, string $upn): void {
    $d->prepare("SELECT pg_advisory_xact_lock(hashtext('itccra.backup_login.upn:' || ?))")->execute([$upn]);
}

/**
 * 同帳號下一次可寄確認碼的時間（以資料庫 now() 為準）：最近一次＋60 秒，以及一小時內已滿 5 次時「倒數第 5 次＋1 小時」，取較晚者。
 * 回 ['at'=>ISO 時間或 null（從沒寄過）, 'wait'=>是否還沒到]。時間無條件進位到整秒，照畫面上的時間重試一定過得了。
 * 呼叫端要已持有本人的 lock_upn（同帳號逐一進行，計數才不會被並行繞過）。
 */
function backup_login_send_next(PDO $d, string $upn): array {
    $st = $d->prepare("WITH w AS (SELECT ts FROM code_send WHERE upn = ? AND ts > now() - interval '1 hour'),
        g AS (SELECT greatest((SELECT max(ts) FROM w) + (?::int) * interval '1 second',
                              (SELECT ts FROM w ORDER BY ts DESC OFFSET ?::int LIMIT 1) + interval '1 hour') AS t)
        SELECT to_char(date_trunc('second', t + interval '999 milliseconds'), 'YYYY-MM-DD\"T\"HH24:MI:SSOF') AS at, coalesce(t > now(), false) AS wait FROM g");
    $st->execute([$upn, BACKUP_LOGIN_SEND_GAP_SEC, BACKUP_LOGIN_SEND_PER_HOUR - 1]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return ['at' => $r['at'], 'wait' => (bool)$r['wait']];
}

/** 稽核一筆（不寫信箱、確認碼）。 */
function backup_login_audit(PDO $d, string $actor, string $via, string $action, ?string $upn, string $reason = ''): void {
    $d->prepare('INSERT INTO audit (actor, via, action, upn, reason) VALUES (?, ?, ?, ?, ?)')->execute([$actor, $via, $action, $upn, $reason]);
}

/**
 * 申請或重寄確認碼（PLAN 第 2 項，單一交易）。$upn 由呼叫端從主入口已驗過的身分取得，不可取自表單。
 * 順序：鎖本人（advisory lock＋reg 狀態列 FOR UPDATE）→ 擋暫停／離職 → 清掉已到期的待確認 → 鎖住目標信箱的占用列（FOR UPDATE）→
 *   本人生效中＝same；別人＝in_use（這兩種沒有寄碼，不受頻率限制）→ 寄送頻率（60 秒一次、每小時 5 次）未到＝too_soon →
 *   沒有占用：釋放本人另一個信箱的待確認，再 INSERT 占用 ON CONFLICT DO NOTHING（沒插入＝並行被搶先，拒絕）；
 *   本人的待確認（同本人同址）＝重寄：不新增占用，只換碼、attempts 歸 0、兩邊期限一起重設，舊碼即作廢。
 * 成功回 ['ok'=>true, 'code'=>六位數字, 'resent'=>bool, 'expires'=>ISO 時間, 'retry_after'=>ISO 時間]；
 *   retry_after＝下一次最早可再寄的時間，寄信失敗時畫面據此提示「何時可重試」。code 只給呼叫端寄信用，不可寫日誌。
 */
function backup_login_request_code(PDO $d, string $upnRaw, string $emailRaw, string $secret, string $via = 'main'): array {
    $upn = backup_login_require_address($upnRaw);
    $email = backup_login_require_address($emailRaw);
    $code = sprintf('%06d', random_int(0, 999999));
    $hash = backup_login_code_hash($secret, $upn, $email, $code);
    $ttl = BACKUP_LOGIN_CODE_TTL_MIN . ' minutes';
    $d->beginTransaction();
    try {
        backup_login_lock_upn($d, $upn);
        $st = $d->prepare('SELECT status FROM reg WHERE upn = ? FOR UPDATE'); $st->execute([$upn]);
        $status = $st->fetchColumn();
        if ($status !== false && $status !== 'active') { $d->rollBack(); return ['ok' => false, 'reason' => 'not_allowed']; }
        // 已到期的待確認一律清掉（不分是誰的），信箱才放得出來
        $d->exec('DELETE FROM pending WHERE expires <= now()');
        $d->exec("DELETE FROM email_claim WHERE kind = 'pending' AND expires <= now()");
        $st = $d->prepare('SELECT upn, kind FROM email_claim WHERE email = ? FOR UPDATE'); $st->execute([$email]);
        $claim = $st->fetch(PDO::FETCH_ASSOC);
        $resent = $claim !== false && $claim['upn'] === $upn && $claim['kind'] === 'pending';
        if ($claim !== false && !$resent) { $d->rollBack(); return ['ok' => false, 'reason' => $claim['upn'] === $upn ? 'same' : 'in_use']; }
        $next = backup_login_send_next($d, $upn);
        if ($next['wait']) { $d->rollBack(); return ['ok' => false, 'reason' => 'too_soon', 'retry_after' => $next['at']]; }
        if ($claim === false) {
            // 本人原本有另一個信箱的待確認 → 覆蓋：先釋放舊的占用與待確認
            $d->prepare("DELETE FROM email_claim WHERE upn = ? AND kind = 'pending'")->execute([$upn]);
            $d->prepare('DELETE FROM pending WHERE upn = ?')->execute([$upn]);
            $ins = $d->prepare("INSERT INTO email_claim (email, upn, kind, expires) VALUES (?, ?, 'pending', now() + ?::interval) ON CONFLICT DO NOTHING RETURNING email");
            $ins->execute([$email, $upn, $ttl]);
            if ($ins->fetchColumn() === false) { $d->rollBack(); return ['ok' => false, 'reason' => 'in_use']; }
            $d->prepare('INSERT INTO pending (upn, new_email, code_hash, expires, attempts, issued_at) VALUES (?, ?, ?, now() + ?::interval, 0, now())')
              ->execute([$upn, $email, $hash, $ttl]);
        } else {   // 同本人同址＝重寄
            $up = $d->prepare('UPDATE pending SET code_hash = ?, attempts = 0, expires = now() + ?::interval, issued_at = now() WHERE upn = ? AND new_email = ?');
            $up->execute([$hash, $ttl, $upn, $email]);
            if ($up->rowCount() !== 1) throw new RuntimeException('占用與待確認不一致');   // 兩表應同生同滅；不一致就整筆回滾，不硬補
            $d->prepare("UPDATE email_claim SET expires = now() + ?::interval WHERE email = ? AND upn = ? AND kind = 'pending'")->execute([$ttl, $email, $upn]);
        }
        $d->prepare('INSERT INTO code_send (upn) VALUES (?)')->execute([$upn]);
        $d->exec("DELETE FROM code_send WHERE ts <= now() - interval '1 hour'");
        backup_login_audit($d, $upn, $via, $resent ? 'resend_code' : 'request_code', $upn);
        $exp = (string)$d->query("SELECT to_char(now() + interval '" . BACKUP_LOGIN_CODE_TTL_MIN . " minutes', 'YYYY-MM-DD\"T\"HH24:MI:SSOF')")->fetchColumn();
        $after = backup_login_send_next($d, $upn)['at'];
        $d->commit();
        return ['ok' => true, 'code' => $code, 'resent' => $resent, 'expires' => $exp, 'retry_after' => $after];
    } catch (Throwable $e) {
        if ($d->inTransaction()) $d->rollBack();
        throw $e;
    }
}

/**
 * 回填確認碼（PLAN 第 2 項，單一交易）。
 * 先條件式 UPDATE attempts+1（attempts < 5 且未到期）——並行送 N 次也只會累計到 5；再比對 HMAC（綁本人＋待確認的信箱）。
 * 相符：刪 pending → 釋放舊信箱的 active 占用 → 新信箱占用轉 active → reg 寫新信箱、version+1（沒有就新建 version 1）。
 * 舊信箱的釋放必須在新信箱轉 active 之前（UNIQUE (upn, kind)），任何一步失敗整筆回滾、舊信箱照舊生效。
 * synced_version 不動：要等同步把新版送到 Cloudflare 後才能用新信箱登入（PLAN 第 3／4 項）。
 */
function backup_login_confirm(PDO $d, string $upnRaw, string $codeRaw, string $secret, string $via = 'main'): array {
    $upn = backup_login_require_address($upnRaw);
    $code = trim($codeRaw, ' ');
    if (!preg_match('/\A[0-9]{6}\z/', $code)) return ['ok' => false, 'reason' => 'bad_code'];
    $d->beginTransaction();
    try {
        backup_login_lock_upn($d, $upn);
        $st = $d->prepare('SELECT status FROM reg WHERE upn = ? FOR UPDATE'); $st->execute([$upn]);   // 鎖狀態列到交易結束：停權端不必共用 advisory lock
        $status = $st->fetchColumn();
        if ($status !== false && $status !== 'active') { $d->rollBack(); return ['ok' => false, 'reason' => 'not_allowed']; }   // 申請後才被暫停／離職
        $st = $d->prepare('UPDATE pending SET attempts = attempts + 1 WHERE upn = ? AND attempts < ? AND expires > now() RETURNING new_email, code_hash, attempts');
        $st->execute([$upn, BACKUP_LOGIN_MAX_ATTEMPTS]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if ($p === false) {
            $st = $d->prepare('SELECT attempts, expires <= now() AS gone FROM pending WHERE upn = ?'); $st->execute([$upn]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $d->rollBack();
            if ($row === false) return ['ok' => false, 'reason' => 'no_pending'];
            return ['ok' => false, 'reason' => $row['gone'] ? 'expired' : 'locked'];
        }
        if (!hash_equals($p['code_hash'], backup_login_code_hash($secret, $upn, $p['new_email'], $code))) {
            $left = BACKUP_LOGIN_MAX_ATTEMPTS - (int)$p['attempts'];
            backup_login_audit($d, $upn, $via, 'confirm_wrong', $upn, 'attempt ' . (int)$p['attempts']);
            $d->commit();   // 計次要留下
            return ['ok' => false, 'reason' => 'wrong', 'left' => $left];
        }
        $new = $p['new_email'];
        $d->prepare('DELETE FROM pending WHERE upn = ?')->execute([$upn]);
        $d->prepare("DELETE FROM email_claim WHERE upn = ? AND kind = 'active'")->execute([$upn]);
        $up = $d->prepare("UPDATE email_claim SET kind = 'active', expires = NULL WHERE email = ? AND upn = ? AND kind = 'pending'");
        $up->execute([$new, $upn]);
        if ($up->rowCount() !== 1) throw new RuntimeException('占用與待確認不一致');
        // 寫 reg 一律帶 status = 'active'：上面已鎖住狀態列，這是第二道；reg 原本沒有這個人時沒有列可鎖，
        // 期間若別的交易新增了（例如暫停中的）登記，INSERT 撞主鍵不寫入 → 整筆回滾（計次一併回滾），信箱不動。
        $st = $d->prepare("UPDATE reg SET private_email = ?, version = version + 1, confirmed_at = now(), updated_at = now() WHERE upn = ? AND status = 'active' RETURNING version");
        $st->execute([$new, $upn]);
        $ver = $st->fetchColumn();
        if ($ver === false) {
            $st = $d->prepare('INSERT INTO reg (upn, private_email) VALUES (?, ?) ON CONFLICT (upn) DO NOTHING RETURNING version');
            $st->execute([$upn, $new]);
            $ver = $st->fetchColumn();
            if ($ver === false) { $d->rollBack(); return ['ok' => false, 'reason' => 'not_allowed']; }
        }
        backup_login_audit($d, $upn, $via, 'confirm', $upn, 'version ' . (int)$ver);
        $d->commit();
        return ['ok' => true, 'version' => (int)$ver];
    } catch (Throwable $e) {
        if ($d->inTransaction()) $d->rollBack();
        throw $e;
    }
}
