CREATE TABLE staff_sessions (
    token_hash TEXT PRIMARY KEY,
    email TEXT NOT NULL,
    last_seen INTEGER NOT NULL
);
CREATE INDEX staff_sessions_seen ON staff_sessions(last_seen);
CREATE TABLE security_log (
    id INTEGER PRIMARY KEY,
    at INTEGER NOT NULL,
    actor TEXT NOT NULL,
    event TEXT NOT NULL,
    subject TEXT NOT NULL DEFAULT ''
);
CREATE TABLE admin_factors (
    user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    secret TEXT NOT NULL,
    last_step INTEGER NOT NULL
);
CREATE TRIGGER expire_staff_sessions AFTER UPDATE OF password, email, is_admin ON users
WHEN OLD.password <> NEW.password OR OLD.email <> NEW.email OR OLD.is_admin <> NEW.is_admin
BEGIN
    DELETE FROM staff_sessions WHERE email=OLD.email;
    DELETE FROM password_reset_tokens WHERE email=OLD.email;
END;
CREATE TRIGGER remove_staff_sessions AFTER DELETE ON users
BEGIN
    DELETE FROM staff_sessions WHERE email=OLD.email;
    DELETE FROM password_reset_tokens WHERE email=OLD.email;
END;
