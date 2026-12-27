-- ============================================================
-- 045: Entrada de menú "Ventas en tiempo real"
-- Muestra las últimas ventas registradas por las cajas y se
-- actualiza automáticamente. Se agrega a la categoría existente
-- del módulo de ventas para no crear una sección duplicada.
-- ============================================================

INSERT INTO `menu` (`categoria`, `nombre`, `dir`, `icono`, `admin`)
SELECT COALESCE(
         (SELECT m.categoria FROM `menu` m
           WHERE m.dir IN ('ventas.php', 'listaVentas.php', 'listaVentas_semana.php', 'listaVentas_mes.php')
             AND m.categoria IS NOT NULL AND m.categoria <> ''
           ORDER BY (m.dir = 'ventas.php') DESC, m.id ASC
           LIMIT 1),
         'ventas'
       ),
       'Ventas en tiempo real', 'ventas_tiempo_real.php', 'pulse-outline', 0
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `menu` m2 WHERE m2.dir = 'ventas_tiempo_real.php'
);

-- Verificación:
-- SELECT id, categoria, nombre, dir FROM menu WHERE dir = 'ventas_tiempo_real.php';
-- ============================================================
