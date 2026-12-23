-- Existing accrual closes and their immutable snapshots remain unchanged.
ALTER TABLE profit_share_closes ADD COLUMN policy TEXT NOT NULL DEFAULT 'booked' CHECK(policy IN ('booked','settled'));
ALTER TABLE profit_share_closes ADD COLUMN fx_minor INTEGER NOT NULL DEFAULT 0;
ALTER TABLE matches ADD COLUMN matched_day TEXT;
CREATE TABLE profit_share_dependencies (
 close_id INTEGER NOT NULL REFERENCES profit_share_closes,
 document_id INTEGER NOT NULL REFERENCES documents,
 PRIMARY KEY(close_id,document_id)
);
CREATE INDEX profit_share_dependencies_document ON profit_share_dependencies(document_id);
CREATE TRIGGER profit_share_dependencies_no_update BEFORE UPDATE ON profit_share_dependencies BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_dependencies_no_delete BEFORE DELETE ON profit_share_dependencies BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
