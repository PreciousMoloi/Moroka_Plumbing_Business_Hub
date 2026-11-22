-- Upgrade an existing version 1 database to version 2.
-- Back up the database first (phpMyAdmin > Export), then import this file once.
-- Not needed for a fresh install: schema.sql already contains everything.

ALTER TABLE users
  ADD COLUMN session_version INT NOT NULL DEFAULT 1 AFTER is_active,
  ADD COLUMN recovery_hash VARCHAR(255) DEFAULT NULL AFTER session_version;

ALTER TABLE payments
  ADD COLUMN proof_mime VARCHAR(50) DEFAULT NULL AFTER proof_file,
  ADD COLUMN proof_name VARCHAR(120) DEFAULT NULL AFTER proof_mime;

ALTER TABLE business_settings
  ALTER COLUMN contact_phone SET DEFAULT '000 000 0000',
  ALTER COLUMN bank_name SET DEFAULT 'Example Bank',
  ALTER COLUMN account_number SET DEFAULT '0000000000';

CREATE TABLE IF NOT EXISTS ref_counters (
  counter_key VARCHAR(80) PRIMARY KEY,
  counter_value INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  attempt_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  throttle_key CHAR(64) NOT NULL,
  attempted_at INT NOT NULL,
  INDEX idx_throttle(throttle_key, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_resets (
  reset_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at INT NOT NULL,
  used_at INT DEFAULT NULL,
  created_by INT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE,
  FOREIGN KEY(created_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS system_status (
  name VARCHAR(50) PRIMARY KEY,
  value TEXT DEFAULT NULL,
  updated_at INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Mark invoices that are already past their due date.
UPDATE invoices SET status='Overdue'
WHERE status IN ('Issued','Partially Paid') AND due_date IS NOT NULL AND due_date < CURDATE() AND balance_due > 0;
