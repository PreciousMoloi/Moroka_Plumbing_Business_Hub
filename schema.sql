-- Moroka Plumbing Business Hub - MySQL / MariaDB schema (version 2)
-- Import into an empty database. To upgrade a version 1 database, use upgrade_v1_to_v2.sql instead.

CREATE TABLE IF NOT EXISTS users (
  user_id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('owner','admin') NOT NULL DEFAULT 'admin',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  session_version INT NOT NULL DEFAULT 1,
  recovery_hash VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customers (
  customer_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_name VARCHAR(150) NOT NULL,
  phone VARCHAR(30) DEFAULT NULL,
  email VARCHAR(150) DEFAULT NULL,
  address TEXT DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_customer_name(customer_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS jobs (
  job_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  created_by INT NOT NULL,
  job_reference VARCHAR(30) NOT NULL UNIQUE,
  source_channel ENUM('Phone call','WhatsApp','Other') NOT NULL DEFAULT 'Other',
  description TEXT NOT NULL,
  job_address TEXT DEFAULT NULL,
  scheduled_date DATE DEFAULT NULL,
  status ENUM('Pending','In Progress','Completed','Cancelled') NOT NULL DEFAULT 'Pending',
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_jobs_customer FOREIGN KEY(customer_id) REFERENCES customers(customer_id),
  CONSTRAINT fk_jobs_user FOREIGN KEY(created_by) REFERENCES users(user_id),
  INDEX idx_job_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotations (
  quotation_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  job_id INT DEFAULT NULL,
  quotation_number VARCHAR(40) NOT NULL UNIQUE,
  issue_date DATE NOT NULL,
  valid_until DATE DEFAULT NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('Draft','Sent','Accepted','Rejected','Expired','Converted') NOT NULL DEFAULT 'Draft',
  notes TEXT DEFAULT NULL,
  created_by INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(customer_id) REFERENCES customers(customer_id),
  FOREIGN KEY(job_id) REFERENCES jobs(job_id) ON DELETE SET NULL,
  FOREIGN KEY(created_by) REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS quotation_items (
  item_id INT AUTO_INCREMENT PRIMARY KEY,
  quotation_id INT NOT NULL,
  description VARCHAR(255) NOT NULL,
  quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
  FOREIGN KEY(quotation_id) REFERENCES quotations(quotation_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoices (
  invoice_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  job_id INT DEFAULT NULL,
  quotation_id INT DEFAULT NULL,
  invoice_number VARCHAR(40) NOT NULL UNIQUE,
  issue_date DATE NOT NULL,
  due_date DATE DEFAULT NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  balance_due DECIMAL(12,2) NOT NULL DEFAULT 0,
  status ENUM('Draft','Issued','Partially Paid','Paid','Overdue','Cancelled') NOT NULL DEFAULT 'Issued',
  notes TEXT DEFAULT NULL,
  created_by INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(customer_id) REFERENCES customers(customer_id),
  FOREIGN KEY(job_id) REFERENCES jobs(job_id) ON DELETE SET NULL,
  FOREIGN KEY(quotation_id) REFERENCES quotations(quotation_id) ON DELETE SET NULL,
  FOREIGN KEY(created_by) REFERENCES users(user_id),
  INDEX idx_invoice_due(due_date),
  INDEX idx_invoice_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invoice_items (
  item_id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  description VARCHAR(255) NOT NULL,
  quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
  FOREIGN KEY(invoice_id) REFERENCES invoices(invoice_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payments (
  payment_id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  recorded_by INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_date DATE NOT NULL,
  payment_method ENUM('EFT','Cash','Card','Other') NOT NULL DEFAULT 'EFT',
  reference VARCHAR(100) DEFAULT NULL,
  proof_file VARCHAR(255) DEFAULT NULL,
  proof_mime VARCHAR(50) DEFAULT NULL,
  proof_name VARCHAR(120) DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(invoice_id) REFERENCES invoices(invoice_id),
  FOREIGN KEY(recorded_by) REFERENCES users(user_id),
  INDEX idx_payment_date(payment_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS documents (
  document_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  job_id INT DEFAULT NULL,
  document_type ENUM('Quotation','Invoice') NOT NULL,
  document_reference VARCHAR(40) NOT NULL,
  file_path VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  created_by INT NOT NULL,
  FOREIGN KEY(customer_id) REFERENCES customers(customer_id),
  FOREIGN KEY(job_id) REFERENCES jobs(job_id) ON DELETE SET NULL,
  FOREIGN KEY(created_by) REFERENCES users(user_id),
  UNIQUE KEY uq_document_ref(document_type,document_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_logs (
  log_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT DEFAULT NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(50) DEFAULT NULL,
  entity_id INT DEFAULT NULL,
  details TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Placeholder contact and banking details only. The owner enters the real ones in Business settings.
CREATE TABLE IF NOT EXISTS business_settings (
  setting_id INT AUTO_INCREMENT PRIMARY KEY,
  business_name VARCHAR(150) NOT NULL DEFAULT 'Moroka Plumbing',
  tagline VARCHAR(180) DEFAULT 'Professional Plumbing Services',
  contact_phone VARCHAR(40) DEFAULT '000 000 0000',
  business_email VARCHAR(150) DEFAULT '',
  business_address TEXT DEFAULT NULL,
  bank_name VARCHAR(80) DEFAULT 'Example Bank',
  account_name VARCHAR(120) DEFAULT 'Moroka Plumbing',
  account_number VARCHAR(60) DEFAULT '0000000000',
  payment_terms VARCHAR(255) DEFAULT 'Payment due upon receipt. Please use the invoice number as the payment reference.',
  footer_text VARCHAR(255) DEFAULT 'Thank you for choosing Moroka Plumbing.',
  quotation_prefix VARCHAR(12) DEFAULT 'MP-Q',
  invoice_prefix VARCHAR(12) DEFAULT 'MP',
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Atomic reference-number counters (one row per table + prefix + year).
CREATE TABLE IF NOT EXISTS ref_counters (
  counter_key VARCHAR(80) PRIMARY KEY,
  counter_value INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Failed sign-in / recovery attempts, used for rate limiting. Keys are SHA-256 hashes.
CREATE TABLE IF NOT EXISTS login_attempts (
  attempt_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  throttle_key CHAR(64) NOT NULL,
  attempted_at INT NOT NULL,
  INDEX idx_throttle(throttle_key, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One-time password reset links created by an owner. Only a SHA-256 hash of the token is stored.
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

-- Backup and restore-test status.
CREATE TABLE IF NOT EXISTS system_status (
  name VARCHAR(50) PRIMARY KEY,
  value TEXT DEFAULT NULL,
  updated_at INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO business_settings (setting_id) VALUES (1) ON DUPLICATE KEY UPDATE setting_id=setting_id;
