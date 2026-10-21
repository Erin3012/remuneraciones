CREATE TABLE medical_leaves (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id BIGINT UNSIGNED NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  days_count SMALLINT UNSIGNED NOT NULL,
  end_date DATE NOT NULL,
  folio VARCHAR(100) NULL,
  attachment_key CHAR(64) NULL,
  attachment_name VARCHAR(255) NULL,
  attachment_mime VARCHAR(80) NULL,
  attachment_size INT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_medical_leaves_company_dates (company_id,start_date,end_date),
  KEY idx_medical_leaves_employee_dates (employee_id,start_date,end_date),
  UNIQUE KEY uq_medical_leave_attachment_key (attachment_key),
  FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE medical_leave_reconciliations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id BIGINT UNSIGNED NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  period CHAR(7) NOT NULL,
  legacy_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  mode ENUM('replace','supplement') NOT NULL,
  chosen_by BIGINT UNSIGNED NULL,
  chosen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_medical_leave_reconciliation (company_id,employee_id,period),
  FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  FOREIGN KEY (chosen_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
