-- An explicit owner chooses the second login. No access is granted by a name guess or by the administrator role alone.
CREATE TABLE profit_share_access (
 singleton INTEGER PRIMARY KEY CHECK(singleton=1),
 owner_id INTEGER NOT NULL REFERENCES users,
 delegate_id INTEGER REFERENCES users,
 CHECK(delegate_id IS NULL OR delegate_id<>owner_id)
);
CREATE TABLE profit_share_closes (
 id INTEGER PRIMARY KEY,
 branch_id INTEGER NOT NULL REFERENCES branches,
 account TEXT NOT NULL,
 account_name TEXT NOT NULL,
 month TEXT NOT NULL,
 currency TEXT NOT NULL REFERENCES currencies,
 sales_minor INTEGER NOT NULL,
 cost_minor INTEGER NOT NULL,
 commission_minor INTEGER NOT NULL,
 profit_minor INTEGER NOT NULL,
 basis TEXT NOT NULL CHECK(basis IN ('profit','commission')),
 distributable_minor INTEGER NOT NULL,
 retained_minor INTEGER NOT NULL,
 snapshot TEXT NOT NULL,
 created_by INTEGER NOT NULL REFERENCES users,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE profit_share_sources (
 close_id INTEGER NOT NULL REFERENCES profit_share_closes,
 document_id INTEGER NOT NULL REFERENCES documents,
 PRIMARY KEY(close_id,document_id)
);
CREATE TABLE profit_share_allocations (
 close_id INTEGER NOT NULL REFERENCES profit_share_closes,
 recipient TEXT NOT NULL,
 recipient_name TEXT NOT NULL,
 basis_points INTEGER NOT NULL CHECK(basis_points>0 AND basis_points<=10000),
 base_minor INTEGER NOT NULL CHECK(base_minor>=0),
 native_minor INTEGER NOT NULL CHECK(native_minor>=0),
 currency TEXT NOT NULL REFERENCES currencies,
 obligation_id INTEGER UNIQUE REFERENCES documents,
 PRIMARY KEY(close_id,recipient)
);
CREATE TRIGGER profit_share_closes_no_update BEFORE UPDATE ON profit_share_closes BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_closes_no_delete BEFORE DELETE ON profit_share_closes BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_sources_no_update BEFORE UPDATE ON profit_share_sources BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_sources_no_delete BEFORE DELETE ON profit_share_sources BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_allocations_no_update BEFORE UPDATE ON profit_share_allocations BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_allocations_no_delete BEFORE DELETE ON profit_share_allocations BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;

CREATE INDEX profit_share_closes_scope ON profit_share_closes(branch_id,account,month);
CREATE INDEX profit_share_sources_document ON profit_share_sources(document_id);
CREATE TABLE profit_share_cancellations (
 close_id INTEGER PRIMARY KEY REFERENCES profit_share_closes,
 reversed_documents TEXT NOT NULL,
 reason TEXT NOT NULL,
 created_by INTEGER NOT NULL REFERENCES users,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TRIGGER profit_share_cancellations_no_update BEFORE UPDATE ON profit_share_cancellations BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
CREATE TRIGGER profit_share_cancellations_no_delete BEFORE DELETE ON profit_share_cancellations BEGIN SELECT RAISE(ABORT,'Historical entry is immutable'); END;
