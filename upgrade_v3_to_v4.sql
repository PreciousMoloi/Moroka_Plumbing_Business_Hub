-- Upgrade a version 3 database to version 4 (customer quotation requests).
-- Back up first (phpMyAdmin > Export), then import this file once.

-- Quotation requests sent by customers. They go to the office (owner/admin), never to plumbers.
CREATE TABLE IF NOT EXISTS quote_requests (
  request_id INT AUTO_INCREMENT PRIMARY KEY,
  customer_id INT NOT NULL,
  submitted_by INT NOT NULL,
  service_type VARCHAR(60) NOT NULL,
  description TEXT NOT NULL,
  job_address TEXT DEFAULT NULL,
  preferred_date DATE DEFAULT NULL,
  status ENUM('New','Quoted','Declined') NOT NULL DEFAULT 'New',
  office_note VARCHAR(255) DEFAULT NULL,
  quotation_id INT DEFAULT NULL,
  handled_by INT DEFAULT NULL,
  handled_at INT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(customer_id) REFERENCES customers(customer_id),
  FOREIGN KEY(submitted_by) REFERENCES users(user_id),
  FOREIGN KEY(quotation_id) REFERENCES quotations(quotation_id) ON DELETE SET NULL,
  FOREIGN KEY(handled_by) REFERENCES users(user_id) ON DELETE SET NULL,
  INDEX idx_quote_request_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
