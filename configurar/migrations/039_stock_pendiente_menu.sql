-- ============================================================
-- 039: Entrada de menú "Stock pendiente"
-- Muestra, por sucursal, los productos con existencia negativa
-- (unidades pendientes) y permite llevarlos a 0.
-- ============================================================

INSERT INTO `menu` (`categoria`, `nombre`, `dir`, `icono`, `admin`)
SELECT COALESCE(
         (SELECT m.categoria FROM `menu` m
           WHERE m.dir = 'valor_stock.php' LIMIT 1),
         'stock'
       ),
       'Stock pendiente', 'stock_pendiente.php', 'alert-circle-outline', 0
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `menu` m2 WHERE m2.dir = 'stock_pendiente.php'
);

-- Verificación:
-- SELECT id, categoria, nombre, dir FROM menu WHERE dir = 'stock_pendiente.php';
