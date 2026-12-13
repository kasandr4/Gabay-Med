-- sql/sms_settings_2026-12-06.sql
-- SMS on/off switch for iProg SMS (admin -> System Settings -> SMS).
--
-- system_settings rows in their own category 'sms'. They're managed only by
-- the SMS tab (admin/system-settings-sms-actions.php), never by the generic
-- number form - includes/system_settings.php leaves category 'sms' out of
-- get_all_settings_grouped() and update_settings().
--   sms_enabled        '0' / '1'  - default OFF, so no credits are used
--                                   until the admin turns SMS on
--   sms_api_token_enc  encrypted iProg API token (AES-256-GCM, key from
--                      APP_KEY in .env); '' = none saved
--   sms_credits_cache  'balance|unix time' of the last credits check, so the
--                      page asks iProg at most every 5 minutes
--
-- sms_log: one row per code/test message - sent, failed, or 'test' (SMS was
-- off, nothing sent, no credit used). Only the last 4 digits of the number
-- are kept.

INSERT IGNORE INTO system_settings (setting_key, setting_value, value_type, label, description, category, min_value, max_value)
VALUES
    ('sms_enabled', '0', 'int', 'Send OTP codes by SMS',
     'When on, sign-up and Forgot Password codes are also sent by text message through iProg SMS (1 credit each). When off, nothing is sent by SMS.',
     'sms', 0, 1),
    ('sms_api_token_enc', '', 'string', 'iProg SMS API token (encrypted)',
     'Saved encrypted; never shown again.', 'sms', NULL, NULL),
    ('sms_credits_cache', '', 'string', 'iProg SMS credits (cached)',
     'Last credits check, refreshed at most every 5 minutes.', 'sms', NULL, NULL);

CREATE TABLE IF NOT EXISTS sms_log (
    sms_id      INT AUTO_INCREMENT PRIMARY KEY,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    purpose     VARCHAR(30) NOT NULL COMMENT 'signup, password_reset, test',
    phone_tail  CHAR(4) NOT NULL DEFAULT '' COMMENT 'last 4 digits only',
    status      ENUM('sent', 'failed', 'test') NOT NULL,
    provider_ref VARCHAR(64) DEFAULT NULL COMMENT 'iProg message_id',
    error       VARCHAR(255) DEFAULT NULL,
    user_id     INT DEFAULT NULL COMMENT 'account the message was for, if any',
    sent_by     INT DEFAULT NULL COMMENT 'admin who sent a test message',
    KEY idx_sms_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO schema_migrations (migration_name) VALUES ('sms_settings_2026-12-06.sql');
