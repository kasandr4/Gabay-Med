-- sql/account_closure_2026-12-06.sql
-- A patient can ask for their account to be closed (patient/profile.php,
-- "Close my account"); an admin approves or rejects it in User Management
-- ("Closure requests" view). Approving ARCHIVES the login (users.archived_at),
-- the same as the Archive button - nothing is deleted, and the medical
-- records stay (DOH retention).
-- One pending request per patient is enforced in code (includes/account_closure.php)
-- and by the generated pending_lock column + unique key below.
-- Safe to run more than once.

CREATE TABLE IF NOT EXISTS account_closure_requests (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    reason        ENUM('not_needed', 'moved_away', 'privacy', 'other') NOT NULL,
    note          VARCHAR(500) NULL DEFAULT NULL,
    status        ENUM('pending', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending',
    requested_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by   INT NULL DEFAULT NULL,
    reviewed_at   DATETIME NULL DEFAULT NULL,
    review_note   VARCHAR(500) NULL DEFAULT NULL,
    -- 1 while pending, NULL otherwise: the unique key allows only one pending request per user.
    pending_lock  TINYINT GENERATED ALWAYS AS (CASE WHEN status = 'pending' THEN 1 ELSE NULL END) STORED,
    UNIQUE KEY uq_closure_one_pending (user_id, pending_lock),
    KEY idx_closure_status (status, requested_at),
    CONSTRAINT fk_closure_user FOREIGN KEY (user_id) REFERENCES users (user_id),
    CONSTRAINT fk_closure_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
