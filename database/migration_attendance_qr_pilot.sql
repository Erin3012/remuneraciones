-- Registros aislados para el prototipo QR. No se relacionan con nómina.
CREATE TABLE attendance_qr_pilot_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attendance_qr_pilot_token_hash (token_hash),
  KEY idx_attendance_qr_pilot_company_date (company_id,work_date,revoked_at),
  CONSTRAINT fk_attendance_qr_pilot_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_qr_pilot_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE attendance_qr_pilot_marks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  session_id BIGINT UNSIGNED NOT NULL,
  company_id BIGINT UNSIGNED NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  mark_type ENUM('entry','exit') NOT NULL,
  marked_at DATETIME NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attendance_qr_pilot_mark (employee_id,work_date,mark_type),
  KEY idx_attendance_qr_pilot_marks_company_date (company_id,work_date),
  CONSTRAINT fk_attendance_qr_pilot_mark_session FOREIGN KEY (session_id) REFERENCES attendance_qr_pilot_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_qr_pilot_mark_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_qr_pilot_mark_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
