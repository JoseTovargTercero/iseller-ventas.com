-- ============================================================
-- 041: Semana de deducciones domingo-sábado
-- Convierte registros creados con el formato anterior Y-W a la
-- fecha del domingo que inicia el período de esa deducción.
-- ============================================================

UPDATE `deducciones`
   SET `semana` = DATE_FORMAT(
       DATE_SUB(`fecha`, INTERVAL ((WEEKDAY(`fecha`) + 1) % 7) DAY),
       '%Y-%m-%d'
   )
 WHERE `semana` NOT REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$';

-- Verificación:
-- SELECT id, empleado_id, fecha, semana FROM deducciones ORDER BY id DESC LIMIT 20;
