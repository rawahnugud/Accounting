-- How customers pay (bank, account number, mobile wallet), printed on invoices and statements. Empty until an administrator fills it in.
ALTER TABLE company_profiles ADD COLUMN payment TEXT NOT NULL DEFAULT '';
