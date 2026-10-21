-- Ejecutar una vez en la base de datos de remuneraciones.
-- Sin filas configuradas, el sistema conserva el acceso actual a los módulos.
CREATE TABLE role_module_permissions (
  company_id BIGINT UNSIGNED NOT NULL,
  role ENUM('admin','operator') NOT NULL,
  module_key VARCHAR(40) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (company_id, role, module_key),
  CONSTRAINT fk_role_module_permissions_company
    FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
