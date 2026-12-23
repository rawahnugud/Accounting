-- Invalidate outstanding password recovery links on any password change (including cPanel/admin resets).
CREATE TRIGGER IF NOT EXISTS users_revoke_password_reset AFTER UPDATE OF password ON users
WHEN NEW.password<>OLD.password
BEGIN
    DELETE FROM password_reset_tokens WHERE email=OLD.email OR email=NEW.email;
END;
