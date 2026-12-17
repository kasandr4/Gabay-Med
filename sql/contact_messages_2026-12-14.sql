-- sql/contact_messages_2026-12-14.sql
-- "Send a message" on the landing page (index.php#contact): questions from
-- people who don't have an account. Saved by contact-message.php, read and
-- answered by the admin on admin/messages.php (includes/contact_messages.php).
--
--   ref_no      MSG-YYYY-NNNN, shown to the sender (includes/doc_numbers.php)
--   phone       optional, saved as +639XXXXXXXXX
--   status      new -> read (opened by an admin) -> replied (answered by
--               email) -> closed. A closed message can't be replied to.
--   ip_hash     HMAC-SHA256 of the sender's IP (never the IP itself); used
--               only for the "3 messages an hour" limit
--   admin_note  internal note, never shown to the sender
--
-- Safe to run twice (IF NOT EXISTS). Nothing else is changed.

CREATE TABLE IF NOT EXISTS `contact_messages` (
  `id`          INT(11)      NOT NULL AUTO_INCREMENT,
  `ref_no`      VARCHAR(20)  NOT NULL,
  `first_name`  VARCHAR(60)  NOT NULL,
  `last_name`   VARCHAR(60)  NOT NULL,
  `email`       VARCHAR(255) NOT NULL,
  `phone`       VARCHAR(20)  DEFAULT NULL,
  `topic`       VARCHAR(60)  NOT NULL,
  `message`     TEXT         NOT NULL,
  `status`      ENUM('new','read','replied','closed') NOT NULL DEFAULT 'new',
  `ip_hash`     CHAR(64)     NOT NULL,
  `user_agent`  VARCHAR(255) DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `read_at`     DATETIME     DEFAULT NULL,
  `replied_at`  DATETIME     DEFAULT NULL,
  `replied_by`  INT(11)      DEFAULT NULL,
  `admin_note`  TEXT         DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contact_ref_no` (`ref_no`),
  KEY `idx_contact_status` (`status`, `created_at`),
  KEY `idx_contact_created` (`created_at`),
  KEY `idx_contact_ip` (`ip_hash`, `created_at`),
  KEY `idx_contact_email` (`email`, `created_at`),
  KEY `fk_contact_replied_by` (`replied_by`),
  CONSTRAINT `fk_contact_replied_by` FOREIGN KEY (`replied_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
