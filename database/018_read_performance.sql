-- Branch-scoped recent documents and linked settlement lookups.
CREATE INDEX IF NOT EXISTS documents_branch_recent ON documents(branch_id,reversal_of,id DESC);
CREATE INDEX IF NOT EXISTS documents_branch_kind_day ON documents(branch_id,kind,day);
CREATE INDEX IF NOT EXISTS treasury_branch_posted ON treasury_transfers(branch_id,posted_at);
