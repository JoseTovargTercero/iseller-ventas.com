-- ============================================================
-- Migración 044: Observación opcional en las compras
-- Base de datos: iseller
-- Fecha: 2026-12-17
-- ============================================================
-- Guarda una nota libre (no obligatoria) por línea de compra. Se
-- muestra debajo del producto en el listado de compras.
--
-- La aplicación también agrega esta columna automáticamente desde
-- configurar/_stock_previo.php si la migración no se ejecutó.
-- ============================================================

SET @existe := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'compras' AND COLUMN_NAME = 'observacion'
);
SET @sql := IF(@existe = 0,
  'ALTER TABLE `compras` ADD COLUMN `observacion` TEXT NULL AFTER `cantidad`',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Verificación
-- ============================================================
-- SHOW COLUMNS FROM compras LIKE 'observacion';
-- ============================================================
