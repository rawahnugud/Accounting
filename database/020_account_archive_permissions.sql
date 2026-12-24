CREATE TABLE archived_parties (
    party_id INTEGER PRIMARY KEY REFERENCES parties(id),
    actor_id INTEGER NOT NULL REFERENCES users(id),
    reason TEXT NOT NULL,
    archived_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TRIGGER archived_party_no_entries BEFORE INSERT ON entries
WHEN EXISTS (SELECT 1 FROM archived_parties a JOIN parties p ON p.id=a.party_id
    WHERE NEW.account IN (p.kind||':'||p.id,'advance:'||p.id))
BEGIN
    SELECT RAISE(ABORT,'Archived account cannot receive entries.');
END;
CREATE TABLE staff_permissions (
    user_id INTEGER NOT NULL,
    branch_id INTEGER NOT NULL,
    permissions TEXT NOT NULL,
    PRIMARY KEY(user_id,branch_id),
    FOREIGN KEY(user_id,branch_id) REFERENCES branch_staff(user_id,branch_id) ON DELETE CASCADE
);
