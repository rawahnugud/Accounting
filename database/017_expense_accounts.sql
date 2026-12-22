CREATE TABLE expense_accounts (
    branch_id INTEGER NOT NULL REFERENCES branches(id),
    code TEXT NOT NULL,
    name TEXT NOT NULL,
    currency TEXT NOT NULL REFERENCES currencies(code),
    PRIMARY KEY(branch_id,code),
    UNIQUE(branch_id,name,currency)
);
