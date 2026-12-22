-- Classifications describe the balances on one reporting date, not posting rules.
-- Keep each review immutable; a later review supersedes it without removing evidence.
CREATE TABLE account_maturity_reviews (
 id INTEGER PRIMARY KEY,
 branch_id INTEGER NOT NULL REFERENCES branches,
 account TEXT NOT NULL,
 currency TEXT NOT NULL REFERENCES currencies(code),
 day TEXT NOT NULL,
 native_balance INTEGER NOT NULL,
 base_balance INTEGER NOT NULL,
 line_count INTEGER NOT NULL,
 noncurrent_minor INTEGER NOT NULL CHECK(noncurrent_minor>=0),
 reason TEXT NOT NULL,
 user_id INTEGER NOT NULL REFERENCES users,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX maturity_review_lookup ON account_maturity_reviews(branch_id,day,account,currency,id);
CREATE TRIGGER maturity_no_update BEFORE UPDATE ON account_maturity_reviews BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER maturity_no_delete BEFORE DELETE ON account_maturity_reviews BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;

CREATE TABLE fixed_assets (
 id INTEGER PRIMARY KEY,
 branch_id INTEGER NOT NULL REFERENCES branches,
 name TEXT NOT NULL,
 UNIQUE(branch_id,name)
);
