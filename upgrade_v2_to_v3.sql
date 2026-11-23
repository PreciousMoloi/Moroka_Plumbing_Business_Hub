-- Upgrade a version 2 database to version 3 (customer portal, plumbers, job chat, proof submissions).
-- Back up first (phpMyAdmin > Export), then import this file once.

ALTER TABLE users MODIFY role ENUM('owner','admin','plumber','customer') NOT NULL DEFAULT 'admin';
ALTER TABLE users ADD COLUMN phone VARCHAR(30) DEFAULT NULL AFTER role;
ALTER TABLE users ADD COLUMN customer_id INT DEFAULT NULL AFTER phone;
ALTER TABLE users ADD CONSTRAINT fk_users_customer FOREIGN KEY(customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL;
ALTER TABLE users ADD INDEX idx_users_role(role);

ALTER TABLE jobs MODIFY source_channel ENUM('Phone call','WhatsApp','Customer portal','Other') NOT NULL DEFAULT 'Other';
ALTER TABLE jobs ADD COLUMN service_type VARCHAR(60) DEFAULT NULL AFTER source_channel;
ALTER TABLE jobs ADD COLUMN urgency ENUM('Normal','Urgent','Emergency') NOT NULL DEFAULT 'Normal' AFTER service_type;
ALTER TABLE jobs ADD COLUMN assigned_to INT DEFAULT NULL AFTER notes;
ALTER TABLE jobs ADD COLUMN assigned_at INT DEFAULT NULL AFTER assigned_to;
ALTER TABLE jobs ADD COLUMN location_lat DECIMAL(9,6) DEFAULT NULL AFTER assigned_at;
ALTER TABLE jobs ADD COLUMN location_lng DECIMAL(9,6) DEFAULT NULL AFTER location_lat;
ALTER TABLE jobs ADD COLUMN location_at INT DEFAULT NULL AFTER location_lng;
ALTER TABLE jobs ADD CONSTRAINT fk_jobs_plumber FOREIGN KEY(assigned_to) REFERENCES users(user_id) ON DELETE SET NULL;
ALTER TABLE jobs ADD INDEX idx_job_assigned(assigned_to);

CREATE TABLE IF NOT EXISTS job_messages (
  message_id BIGINT AUTO_INCREMENT PRIMARY KEY,
  job_id INT NOT NULL,
  sender_id INT DEFAULT NULL,
  kind ENUM('text','location','system') NOT NULL DEFAULT 'text',
  body TEXT DEFAULT NULL,
  latitude DECIMAL(9,6) DEFAULT NULL,
  longitude DECIMAL(9,6) DEFAULT NULL,
  accuracy_m INT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(job_id) REFERENCES jobs(job_id) ON DELETE CASCADE,
  FOREIGN KEY(sender_id) REFERENCES users(user_id) ON DELETE SET NULL,
  INDEX idx_messages_job(job_id, message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS job_message_reads (
  job_id INT NOT NULL,
  user_id INT NOT NULL,
  last_read_id BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY(job_id, user_id),
  FOREIGN KEY(job_id) REFERENCES jobs(job_id) ON DELETE CASCADE,
  FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payment_submissions (
  submission_id INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  customer_id INT NOT NULL,
  submitted_by INT NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_date DATE NOT NULL,
  payment_method ENUM('EFT','Cash','Card','Other') NOT NULL DEFAULT 'EFT',
  reference VARCHAR(100) DEFAULT NULL,
  proof_file VARCHAR(255) NOT NULL,
  proof_mime VARCHAR(50) DEFAULT NULL,
  proof_name VARCHAR(120) DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  review_note VARCHAR(255) DEFAULT NULL,
  reviewed_by INT DEFAULT NULL,
  reviewed_at INT DEFAULT NULL,
  payment_id INT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(invoice_id) REFERENCES invoices(invoice_id),
  FOREIGN KEY(customer_id) REFERENCES customers(customer_id),
  FOREIGN KEY(submitted_by) REFERENCES users(user_id),
  FOREIGN KEY(reviewed_by) REFERENCES users(user_id) ON DELETE SET NULL,
  FOREIGN KEY(payment_id) REFERENCES payments(payment_id) ON DELETE SET NULL,
  INDEX idx_submission_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
