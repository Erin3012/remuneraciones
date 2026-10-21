-- Run once after the attendance redesign migration.
ALTER TABLE employees
  ADD COLUMN shift_type ENUM('fixed','variable') NOT NULL DEFAULT 'fixed' AFTER status,
  ADD COLUMN shift_effective_from DATE NULL AFTER shift_type;

UPDATE employees SET shift_effective_from=CURDATE() WHERE shift_effective_from IS NULL;

ALTER TABLE attendance_records
  MODIFY COLUMN status ENUM('present','absent','medical_leave','permission','vacation','other','compensatory_rest') NOT NULL DEFAULT 'present',
  ADD COLUMN recognized_hours DECIMAL(6,2) NULL AFTER is_exception;

CREATE TABLE employee_shift_assignments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  company_id BIGINT UNSIGNED NOT NULL,
  employee_id BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  shift_kind ENUM('variable','night') NOT NULL DEFAULT 'variable',
  start_at DATETIME NOT NULL,
  end_at DATETIME NOT NULL,
  break_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  compensatory_rest_date DATE NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_employee_shift_start_date (employee_id,work_date),
  KEY idx_employee_shift_company_date (company_id,work_date),
  KEY idx_employee_shift_compensatory_date (company_id,compensatory_rest_date),
  CONSTRAINT fk_employee_shift_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
  CONSTRAINT fk_employee_shift_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
  CONSTRAINT fk_employee_shift_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
