CREATE TABLE customer_statement_links (
 token TEXT PRIMARY KEY,
 branch_id INTEGER NOT NULL REFERENCES branches(id),
 customer_id INTEGER NOT NULL REFERENCES parties(id) ON DELETE CASCADE,
 currency TEXT NOT NULL, start_day TEXT NOT NULL, end_day TEXT NOT NULL,
 reference TEXT NOT NULL, name_hash TEXT NOT NULL,
 attempts INTEGER NOT NULL DEFAULT 0, retry_at INTEGER NOT NULL DEFAULT 0,
 UNIQUE(branch_id,customer_id,reference,name_hash)
);
