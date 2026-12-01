-- Extiende el registro diario de horas extra para admitir horas pactadas
-- con valor por hora acordado. Ejecutar en instalaciones con la tabla existente.
ALTER TABLE overtime_entries
  ADD COLUMN agreed_overtime_hours DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER overtime_100_hours,
  ADD COLUMN agreed_overtime_hour_value DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER agreed_overtime_hours;
