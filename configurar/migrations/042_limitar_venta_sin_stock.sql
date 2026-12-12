-- ============================================================
-- 042: Bloquear ventas de productos sin existencia
-- Nueva configuración excluyente con stock_pendiente.
-- ============================================================

SET @columna_limitar_venta := (
  SELECT COUNT(*)
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'negocio'
     AND COLUMN_NAME = 'limitar_venta_sin_stock'
);

SET @sql_limitar_venta := IF(
  @columna_limitar_venta = 0,
  'ALTER TABLE `negocio` ADD COLUMN `limitar_venta_sin_stock` TINYINT(1) NOT NULL DEFAULT 0 AFTER `stock_pendiente`',
  'SELECT 1'
);

PREPARE stmt_limitar_venta FROM @sql_limitar_venta;
EXECUTE stmt_limitar_venta;
DEALLOCATE PREPARE stmt_limitar_venta;

-- Son excluyentes: si un negocio ya tenía stock pendiente, se mantiene ese modo.
UPDATE `negocio`
   SET `limitar_venta_sin_stock` = 0
 WHERE `stock_pendiente` = 1;

-- Verificación:
-- SHOW COLUMNS FROM negocio LIKE 'limitar_venta_sin_stock';
-- SELECT id, stock_pendiente, limitar_venta_sin_stock FROM negocio;
