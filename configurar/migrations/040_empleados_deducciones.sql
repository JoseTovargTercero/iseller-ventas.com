-- ============================================================
-- 040: Empleados separado de Gastos + módulo Deducciones
-- ============================================================

-- 1. Deducciones semanales de nómina (monto en USD)
CREATE TABLE IF NOT EXISTS `deducciones` (
  `id`           INT(11)       NOT NULL AUTO_INCREMENT,
  `bss_id`       INT(11)       NOT NULL,
  `id_sucursal`  INT(11)       NOT NULL,
  `empleado_id`  INT(11)       NOT NULL,
  `tipo`         ENUM('FALTA','CREDITO') NOT NULL,
  `monto`        DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Monto en USD',
  `concepto`     VARCHAR(255)  DEFAULT NULL,
  `semana`       VARCHAR(10)   NOT NULL COMMENT 'Fecha del domingo que inicia el período domingo-sábado',
  `fecha`        DATE          NOT NULL,
  `usuario_id`   INT(11)       NOT NULL,
  `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ded_bss_semana` (`bss_id`, `semana`, `empleado_id`),
  KEY `idx_empleado` (`empleado_id`),
  KEY `idx_ded_sucursal` (`bss_id`, `id_sucursal`, `semana`),
  CONSTRAINT `fk_ded_empleado`
    FOREIGN KEY (`empleado_id`) REFERENCES `empleados` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Mover Empleados fuera de la categoría Gastos
UPDATE `menu`
   SET categoria = 'Empleados'
 WHERE dir = 'empleados.php'
   AND (categoria IS NULL OR categoria <> 'Empleados');

-- 3. Nuevo módulo Deducciones en la categoría Empleados
INSERT INTO `menu` (`categoria`, `nombre`, `dir`, `icono`, `admin`)
SELECT 'Empleados', 'Deducciones', 'deducciones.php', 'remove-circle-outline', 0
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `menu` m WHERE m.dir = 'deducciones.php'
);

-- Verificación:
-- DESCRIBE deducciones;
-- SELECT id, categoria, nombre, dir FROM menu WHERE dir IN ('empleados.php', 'deducciones.php');
