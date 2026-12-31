-- SQLite cannot remove the original inline UNIQUE constraint in place.
-- Keep every ledger ID and the archive guard. The runner checks all references before commit.
CREATE TABLE parties_by_currency (
 id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL REFERENCES branches,
 kind TEXT NOT NULL CHECK(kind IN ('customer','supplier','creditor','employee')),
 name TEXT NOT NULL, currency TEXT NOT NULL REFERENCES currencies(code), detail TEXT NOT NULL DEFAULT '',
 UNIQUE(branch_id,kind,name,currency)
);
INSERT INTO parties_by_currency(id,branch_id,kind,name,currency,detail)
 SELECT id,branch_id,kind,name,currency,detail FROM parties;
DROP TRIGGER archived_party_no_entries;
DROP TABLE parties;
ALTER TABLE parties_by_currency RENAME TO parties;
CREATE TRIGGER archived_party_no_entries BEFORE INSERT ON entries
WHEN EXISTS (SELECT 1 FROM archived_parties a JOIN parties p ON p.id=a.party_id
    WHERE NEW.account IN (p.kind||':'||p.id,'advance:'||p.id))
BEGIN
    SELECT RAISE(ABORT,'Archived account cannot receive entries.');
END;
