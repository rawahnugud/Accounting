-- One row per file loaded from the old system, so a whole import can be cancelled later by reversing its documents.
CREATE TABLE IF NOT EXISTS imports (
 id INTEGER PRIMARY KEY, branch_id INTEGER NOT NULL REFERENCES branches, user_id INTEGER NOT NULL REFERENCES users,
 name TEXT NOT NULL, documents TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, undone_by INTEGER REFERENCES users
);
