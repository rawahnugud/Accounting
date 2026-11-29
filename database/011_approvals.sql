-- Sales staff edits, deletes and entries above this reporting-currency amount wait for an administrator. Zero means only edits and deletes wait.
CREATE TABLE IF NOT EXISTS approval_limits (
 company_id INTEGER PRIMARY KEY REFERENCES companies, limit_minor INTEGER NOT NULL CHECK(limit_minor>=0)
);
