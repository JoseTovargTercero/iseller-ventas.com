-- ============================================================
-- 046: Índice para las consultas de ventas en tiempo real
-- Las lecturas filtran por bss_id (y opcionalmente id_sucursal) y
-- ordenan por id DESC tomando las últimas ventas. Sin este índice,
-- en tablas `orden` grandes la consulta puede recorrer muchas filas
-- (y el long polling la repite mientras espera una venta nueva).
-- ============================================================

SET @existe := (
  SELECT COUNT(*)
    FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'orden'
     AND INDEX_NAME = 'idx_orden_bss_id'
);

SET @sql := IF(
  @existe = 0,
  'ALTER TABLE `orden` ADD INDEX `idx_orden_bss_id` (`bss_id`, `id`)',
  'DO 0'
);

PREPARE stmt_vtr_indice FROM @sql;
EXECUTE stmt_vtr_indice;
DEALLOCATE PREPARE stmt_vtr_indice;

-- Verificación:
-- SHOW INDEX FROM orden WHERE Key_name = 'idx_orden_bss_id';
