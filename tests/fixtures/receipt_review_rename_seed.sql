-- 審查用假資料：物資捐贈收據「一鍵更新品名」（12/07 第七項）在 /receipt-review/ 試用。
-- 只寫 receipt_web（/receipt-review/、/receipt-test/ 共用的測試資料），全部是虛構資料。可重複執行（先刪掉上一次建的再重建）。
-- 前提：先開過一次 /receipt-review/（讓 receipt_web 已有 batch_item.receipt_name／alias 欄位）。
-- 執行：sudo -u postgres psql -d itccra -v ON_ERROR_STOP=1 -f tests/fixtures/receipt_review_rename_seed.sql
-- 移除：sudo -u postgres psql -d itccra -v ON_ERROR_STOP=1 -f tests/fixtures/receipt_review_rename_cleanup.sql
--
-- 建立一個未配號的食字軌草稿批次（進貨單號 REVIEW-FAKE-RENAME、供應商與經手人「審查用假資料」）：
--   進貨明細  假進貨米5kg：收據品名「愛心白米」，別名「平台白米組（審查用假資料）」
--             假進貨油1L ：收據品名「愛心食用油」，別名「平台食用油組（審查用假資料）」
--   收據 1（審查假資料甲）：兩個品項，品名都是別名 → 都會換
--   收據 2（審查假資料乙）：兩個品項，一個是進貨品名、一個是別名 → 都會換
--   收據 3（審查假資料丙）：單一品項（別名）→ 會換
-- 按「一鍵更新品名」後應看到「已一次更新 3 列的品名」，稽核（audit.action = 'bulk_rename'）內容應為：
--   一鍵更新品名，共 3 列（5 個品項）：假進貨米5kg → 愛心白米 ×1；平台白米組（審查用假資料） → 愛心白米 ×1；平台食用油組（審查用假資料） → 愛心食用油 ×3
BEGIN;
SET LOCAL search_path TO receipt_web;
DO $$ BEGIN
  IF current_schema() IS DISTINCT FROM 'receipt_web' THEN RAISE EXCEPTION '只能對 receipt_web 執行'; END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'receipt_web' AND table_name = 'batch_item' AND column_name = 'alias') THEN
    RAISE EXCEPTION 'receipt_web 還沒有 batch_item.alias 欄位：請先用瀏覽器開一次 /receipt-review/ 再執行';
  END IF;
END $$;

-- 先清掉上一次建的（含稽核、列印紀錄）
DELETE FROM audit WHERE batch_id IN (SELECT id FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME');
DELETE FROM print_log WHERE batch_id IN (SELECT id FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME');
DELETE FROM batch WHERE po_no = 'REVIEW-FAKE-RENAME';   -- 明細、收據、品項、PDF 暫存都會一起刪（ON DELETE CASCADE）

INSERT INTO batch (source, track, po_no, in_date, supplier_name, handler, remark, created_by)
VALUES ('個人', '食', 'REVIEW-FAKE-RENAME', DATE '2026-12-08', '審查用假資料', '審查用假資料', NULL, 'review-seed');

INSERT INTO batch_item (batch_id, code, name, qty, unit, receipt_name, alias)
SELECT b.id, v.code, v.name, v.qty, v.unit, v.rname, v.alias
FROM batch b, (VALUES
  ('FAKE-01', '假進貨米5kg', 4, '包', '愛心白米',   '平台白米組（審查用假資料）'),
  ('FAKE-02', '假進貨油1L',  4, '瓶', '愛心食用油', '平台食用油組（審查用假資料）')
) AS v(code, name, qty, unit, rname, alias)
WHERE b.po_no = 'REVIEW-FAKE-RENAME';

-- 收據（不寄、沒有真實地址）；多品項收據的 donation.product／qty 是第一項（與系統存檔方式相同）
INSERT INTO donation (batch_id, row_no, name, zip, city, address, product, qty, send, check_note, updated_by)
SELECT b.id, v.row_no, v.name, '100', '臺北市中正區', '假資料路' || v.row_no || '號', v.product, v.qty, false, '審查用假資料', 'review-seed'
FROM batch b, (VALUES
  (1, '審查假資料甲', '平台白米組（審查用假資料）', 1),
  (2, '審查假資料乙', '假進貨米5kg', 1),
  (3, '審查假資料丙', '平台食用油組（審查用假資料）', 2)
) AS v(row_no, name, product, qty)
WHERE b.po_no = 'REVIEW-FAKE-RENAME';

INSERT INTO donation_item (donation_id, product, qty, sort)
SELECT dn.id, v.product, v.qty, v.sort
FROM donation dn JOIN batch b ON b.id = dn.batch_id, (VALUES
  (1, '平台白米組（審查用假資料）', 1, 0),
  (1, '平台食用油組（審查用假資料）', 2, 1),
  (2, '假進貨米5kg', 1, 0),
  (2, '平台食用油組（審查用假資料）', 1, 1)
) AS v(row_no, product, qty, sort)
WHERE b.po_no = 'REVIEW-FAKE-RENAME' AND dn.row_no = v.row_no;

SELECT b.id AS batch_id, count(DISTINCT dn.id) AS receipts, count(di.id) AS item_rows
FROM batch b JOIN donation dn ON dn.batch_id = b.id LEFT JOIN donation_item di ON di.donation_id = dn.id
WHERE b.po_no = 'REVIEW-FAKE-RENAME' GROUP BY b.id;
COMMIT;
