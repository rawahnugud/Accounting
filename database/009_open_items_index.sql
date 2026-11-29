-- Open items (the forms' and dashboard's unpaid list, and report aging) add up each item's payments.
-- Without an index on related_id SQLite read every entry of the party's account once per item, about 4 s a page at 14,000 documents.
-- CROSS JOIN keeps SQLite starting from the item's payment documents even before ANALYZE has run.
CREATE INDEX IF NOT EXISTS documents_related ON documents(related_id);
CREATE INDEX IF NOT EXISTS matches_debit ON matches(debit_doc,account);
CREATE INDEX IF NOT EXISTS matches_credit ON matches(credit_doc,account);
DROP VIEW open_items;
CREATE VIEW open_items AS
WITH items AS (
 SELECT d.branch_id,d.id,d.kind,d.day,d.due,d.reference,e.account,e.currency,e.native_minor AS original_minor,e.base_minor AS original_base
 FROM documents d JOIN entries e ON e.document_id=d.id
 WHERE (e.account LIKE 'customer:%' OR e.account LIKE 'supplier:%' OR e.account LIKE 'creditor:%' OR e.account LIKE 'employee:%')
 AND d.reversal_of IS NULL AND d.kind<>'allocation_fx'
 AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
 AND (d.related_id IS NULL OR d.kind IN ('reissue','refund'))
)
SELECT i.*, i.original_minor+COALESCE((SELECT SUM(p.native_minor) FROM documents s CROSS JOIN entries p ON s.id=p.document_id
 WHERE s.related_id=i.id AND s.kind IN ('receipt','supplier_payment','salary_payment','repayment','customer_refund','supplier_refund') AND p.account=i.account
 AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=s.id)),0)
 -COALESCE((SELECT SUM(m.amount_minor) FROM matches m WHERE m.debit_doc=i.id AND m.account=i.account),0)
 +COALESCE((SELECT SUM(m.amount_minor) FROM matches m WHERE m.credit_doc=i.id AND m.account=i.account),0) AS outstanding_minor
 FROM items i;
