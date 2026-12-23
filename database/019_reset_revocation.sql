-- Invalidate outstanding password recovery links on any password change (including cPanel/admin resets).
CREATE TRIGGER IF NOT EXISTS users_revoke_password_reset AFTER UPDATE OF password ON users
WHEN NEW.password<>OLD.password
BEGIN
    DELETE FROM password_reset_tokens WHERE email=OLD.email OR email=NEW.email;
END;
-- Shared IP throttle requires no additional service or package.
CREATE TABLE IF NOT EXISTS password_reset_attempts (
    ip_hash TEXT NOT NULL,
    window_id INTEGER NOT NULL,
    attempts INTEGER NOT NULL CHECK(attempts BETWEEN 1 AND 10),
    PRIMARY KEY(ip_hash,window_id)
);
CREATE INDEX IF NOT EXISTS password_reset_attempts_window ON password_reset_attempts(window_id);
