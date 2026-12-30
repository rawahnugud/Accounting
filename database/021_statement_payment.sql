-- The ordinary payment field is also printed on invoices. Keep additional statement instructions separate.
ALTER TABLE company_profiles ADD COLUMN statement_payment TEXT NOT NULL DEFAULT '';
