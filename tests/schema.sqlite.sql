-- SQLite mirror of schema.sql, used ONLY by the automated test suite (tests/run.php).
-- tests/run.php checks that every table and column here matches schema.sql.
PRAGMA foreign_keys = ON;

CREATE TABLE customers (
  customer_id INTEGER PRIMARY KEY AUTOINCREMENT,
  customer_name VARCHAR(150) NOT NULL,
  phone VARCHAR(30) DEFAULT NULL,
  email VARCHAR(150) DEFAULT NULL,
  address TEXT DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE users (
  user_id INTEGER PRIMARY KEY AUTOINCREMENT,
  full_name VARCHAR(120) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role TEXT NOT NULL DEFAULT 'admin' CHECK (role IN ('owner','admin','plumber','customer')),
  phone VARCHAR(30) DEFAULT NULL,
  customer_id INTEGER DEFAULT NULL REFERENCES customers(customer_id) ON DELETE SET NULL,
  is_active INTEGER NOT NULL DEFAULT 1,
  session_version INTEGER NOT NULL DEFAULT 1,
  recovery_hash VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE jobs (
  job_id INTEGER PRIMARY KEY AUTOINCREMENT,
  customer_id INTEGER NOT NULL REFERENCES customers(customer_id),
  created_by INTEGER NOT NULL REFERENCES users(user_id),
  job_reference VARCHAR(30) NOT NULL UNIQUE,
  source_channel TEXT NOT NULL DEFAULT 'Other' CHECK (source_channel IN ('Phone call','WhatsApp','Customer portal','Other')),
  service_type VARCHAR(60) DEFAULT NULL,
  urgency TEXT NOT NULL DEFAULT 'Normal' CHECK (urgency IN ('Normal','Urgent','Emergency')),
  description TEXT NOT NULL,
  job_address TEXT DEFAULT NULL,
  scheduled_date DATE DEFAULT NULL,
  status TEXT NOT NULL DEFAULT 'Pending' CHECK (status IN ('Pending','In Progress','Completed','Cancelled')),
  notes TEXT DEFAULT NULL,
  assigned_to INTEGER DEFAULT NULL REFERENCES users(user_id) ON DELETE SET NULL,
  assigned_at INTEGER DEFAULT NULL,
  location_lat DECIMAL(9,6) DEFAULT NULL,
  location_lng DECIMAL(9,6) DEFAULT NULL,
  location_at INTEGER DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE quotations (
  quotation_id INTEGER PRIMARY KEY AUTOINCREMENT,
  customer_id INTEGER NOT NULL REFERENCES customers(customer_id),
  job_id INTEGER DEFAULT NULL REFERENCES jobs(job_id) ON DELETE SET NULL,
  quotation_number VARCHAR(40) NOT NULL UNIQUE,
  issue_date DATE NOT NULL,
  valid_until DATE DEFAULT NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  status TEXT NOT NULL DEFAULT 'Draft' CHECK (status IN ('Draft','Sent','Accepted','Rejected','Expired','Converted')),
  notes TEXT DEFAULT NULL,
  created_by INTEGER NOT NULL REFERENCES users(user_id),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE quotation_items (
  item_id INTEGER PRIMARY KEY AUTOINCREMENT,
  quotation_id INTEGER NOT NULL REFERENCES quotations(quotation_id) ON DELETE CASCADE,
  description VARCHAR(255) NOT NULL,
  quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(12,2) NOT NULL DEFAULT 0
);

CREATE TABLE invoices (
  invoice_id INTEGER PRIMARY KEY AUTOINCREMENT,
  customer_id INTEGER NOT NULL REFERENCES customers(customer_id),
  job_id INTEGER DEFAULT NULL REFERENCES jobs(job_id) ON DELETE SET NULL,
  quotation_id INTEGER DEFAULT NULL REFERENCES quotations(quotation_id) ON DELETE SET NULL,
  invoice_number VARCHAR(40) NOT NULL UNIQUE,
  issue_date DATE NOT NULL,
  due_date DATE DEFAULT NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
  balance_due DECIMAL(12,2) NOT NULL DEFAULT 0,
  status TEXT NOT NULL DEFAULT 'Issued' CHECK (status IN ('Draft','Issued','Partially Paid','Paid','Overdue','Cancelled')),
  notes TEXT DEFAULT NULL,
  created_by INTEGER NOT NULL REFERENCES users(user_id),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE invoice_items (
  item_id INTEGER PRIMARY KEY AUTOINCREMENT,
  invoice_id INTEGER NOT NULL REFERENCES invoices(invoice_id) ON DELETE CASCADE,
  description VARCHAR(255) NOT NULL,
  quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(12,2) NOT NULL DEFAULT 0
);

CREATE TABLE payments (
  payment_id INTEGER PRIMARY KEY AUTOINCREMENT,
  invoice_id INTEGER NOT NULL REFERENCES invoices(invoice_id),
  recorded_by INTEGER NOT NULL REFERENCES users(user_id),
  amount DECIMAL(12,2) NOT NULL,
  payment_date DATE NOT NULL,
  payment_method TEXT NOT NULL DEFAULT 'EFT' CHECK (payment_method IN ('EFT','Cash','Card','Other')),
  reference VARCHAR(100) DEFAULT NULL,
  proof_file VARCHAR(255) DEFAULT NULL,
  proof_mime VARCHAR(50) DEFAULT NULL,
  proof_name VARCHAR(120) DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE job_messages (
  message_id INTEGER PRIMARY KEY AUTOINCREMENT,
  job_id INTEGER NOT NULL REFERENCES jobs(job_id) ON DELETE CASCADE,
  sender_id INTEGER DEFAULT NULL REFERENCES users(user_id) ON DELETE SET NULL,
  kind TEXT NOT NULL DEFAULT 'text' CHECK (kind IN ('text','location','system')),
  body TEXT DEFAULT NULL,
  latitude DECIMAL(9,6) DEFAULT NULL,
  longitude DECIMAL(9,6) DEFAULT NULL,
  accuracy_m INTEGER DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_messages_job ON job_messages(job_id, message_id);

CREATE TABLE job_message_reads (
  job_id INTEGER NOT NULL REFERENCES jobs(job_id) ON DELETE CASCADE,
  user_id INTEGER NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
  last_read_id BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (job_id, user_id)
);

CREATE TABLE payment_submissions (
  submission_id INTEGER PRIMARY KEY AUTOINCREMENT,
  invoice_id INTEGER NOT NULL REFERENCES invoices(invoice_id),
  customer_id INTEGER NOT NULL REFERENCES customers(customer_id),
  submitted_by INTEGER NOT NULL REFERENCES users(user_id),
  amount DECIMAL(12,2) NOT NULL,
  payment_date DATE NOT NULL,
  payment_method TEXT NOT NULL DEFAULT 'EFT' CHECK (payment_method IN ('EFT','Cash','Card','Other')),
  reference VARCHAR(100) DEFAULT NULL,
  proof_file VARCHAR(255) NOT NULL,
  proof_mime VARCHAR(50) DEFAULT NULL,
  proof_name VARCHAR(120) DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  status TEXT NOT NULL DEFAULT 'Pending' CHECK (status IN ('Pending','Approved','Rejected')),
  review_note VARCHAR(255) DEFAULT NULL,
  reviewed_by INTEGER DEFAULT NULL REFERENCES users(user_id) ON DELETE SET NULL,
  reviewed_at INTEGER DEFAULT NULL,
  payment_id INTEGER DEFAULT NULL REFERENCES payments(payment_id) ON DELETE SET NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE quote_requests (
  request_id INTEGER PRIMARY KEY AUTOINCREMENT,
  customer_id INTEGER NOT NULL REFERENCES customers(customer_id),
  submitted_by INTEGER NOT NULL REFERENCES users(user_id),
  service_type VARCHAR(60) NOT NULL,
  description TEXT NOT NULL,
  job_address TEXT DEFAULT NULL,
  preferred_date DATE DEFAULT NULL,
  status TEXT NOT NULL DEFAULT 'New' CHECK (status IN ('New','Quoted','Declined')),
  office_note VARCHAR(255) DEFAULT NULL,
  quotation_id INTEGER DEFAULT NULL REFERENCES quotations(quotation_id) ON DELETE SET NULL,
  handled_by INTEGER DEFAULT NULL REFERENCES users(user_id) ON DELETE SET NULL,
  handled_at INTEGER DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE documents (
  document_id INTEGER PRIMARY KEY AUTOINCREMENT,
  customer_id INTEGER NOT NULL REFERENCES customers(customer_id),
  job_id INTEGER DEFAULT NULL REFERENCES jobs(job_id) ON DELETE SET NULL,
  document_type TEXT NOT NULL CHECK (document_type IN ('Quotation','Invoice')),
  document_reference VARCHAR(40) NOT NULL,
  file_path VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  created_by INTEGER NOT NULL REFERENCES users(user_id),
  UNIQUE (document_type, document_reference)
);

CREATE TABLE audit_logs (
  log_id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER DEFAULT NULL REFERENCES users(user_id) ON DELETE SET NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(50) DEFAULT NULL,
  entity_id INTEGER DEFAULT NULL,
  details TEXT DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE business_settings (
  setting_id INTEGER PRIMARY KEY AUTOINCREMENT,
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
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE ref_counters (
  counter_key VARCHAR(80) PRIMARY KEY,
  counter_value INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE login_attempts (
  attempt_id INTEGER PRIMARY KEY AUTOINCREMENT,
  throttle_key CHAR(64) NOT NULL,
  attempted_at INTEGER NOT NULL
);
CREATE INDEX idx_throttle ON login_attempts(throttle_key, attempted_at);

CREATE TABLE password_resets (
  reset_id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at INTEGER NOT NULL,
  used_at INTEGER DEFAULT NULL,
  created_by INTEGER DEFAULT NULL REFERENCES users(user_id) ON DELETE SET NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE system_status (
  name VARCHAR(50) PRIMARY KEY,
  value TEXT DEFAULT NULL,
  updated_at INTEGER NOT NULL DEFAULT 0
);

INSERT INTO business_settings (setting_id) VALUES (1);
