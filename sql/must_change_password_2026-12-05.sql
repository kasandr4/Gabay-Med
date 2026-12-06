-- sql/must_change_password_2026-12-05.sql
-- Forced password change at first login (User Management, 2026-12-05).
--
-- users.must_change_password = 1 means the account was given a temporary
-- password by an admin (Add User or Reset Password in
-- admin/user-management-actions.php). After signing in, such a user is sent
-- to change-password.php and can't open any other page until they set their
-- own password (includes/auth_guard.php); saving it clears the flag.

ALTER TABLE users
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = signed in with an admin-issued temporary password; must set a new one first'
        AFTER password;

INSERT IGNORE INTO schema_migrations (migration_name) VALUES ('must_change_password_2026-12-05.sql');
