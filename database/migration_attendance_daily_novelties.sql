-- Run once after migration_employee_shifts.sql.
-- Daily attendance remains sparse: these columns store only explicit overtime novelties.
ALTER TABLE attendance_records
  ADD COLUMN overtime_50_hours DECIMAL(6,2) NOT NULL DEFAULT 0 AFTER recognized_hours,
  ADD COLUMN overtime_100_hours DECIMAL(6,2) NOT NULL DEFAULT 0 AFTER overtime_50_hours;
