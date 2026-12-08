-- 移除 receipt_review_rename_seed.sql 建的審查用假資料（只動 receipt_web、只刪進貨單號 REVIEW-FAKE-RENAME 那一批）。
-- 執行：sudo -u postgres psql -d itccra -v ON_ERROR_STOP=1 -f tests/fixtures/receipt_review_rename_cleanup.sql
BEGIN;
SET LOCAL search_path TO receipt_web;
DO $$ BEGIN IF current_schema() IS DISTINCT FROM 'receipt_web' THEN RAISE EXCEPTION '只能對 receipt_web 執行'; END IF; END $$;
DELETE FROM audit WHERE batch_id IN (SELECT id FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME');
DELETE FROM print_log WHERE batch_id IN (SELECT id FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME');
DELETE FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME';   -- 明細、收據、品項、PDF 暫存一起刪（ON DELETE CASCADE）
SELECT count(*) AS remaining FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME';
COMMIT;
