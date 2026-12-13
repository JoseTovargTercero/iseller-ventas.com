<?php
/**
 * API — Stock actual de la sucursal  →  GET /api/pos_stock.php
 *
 * Refresco barato para la caja: manda solo id + existencia de la sucursal,
 * sin productos, clientes ni tasas. La app lo pide cada pocos segundos para
 * ver lo que vendieron las otras cajas.
 *
 * Incluye las tres formas de existencia que usa el POS:
 *  - normal: la fila de stock del producto;
 *  - al mayor: las unidades del producto base enlazado (stock.id_stock);
 *  - combo: los armables según sus hijos (mínimo de stock / cantidad).
 */

require_once __DIR__ . '/_pos_comun.php';

exigirMetodo('GET');
exigirApiKey();
limitar('stock', 60, 60);

$sesion = exigirSesion($conexion);
$bssId = (int) $sesion['bss_id'];
$sucursalId = (int) ($sesion['sucursal_id'] ?? 0);

if ($sucursalId <= 0) {
    salir(409, ['ok' => false, 'error' => 'La sesión no tiene sucursal']);
}

$stock = [];
$sql = "SELECT s.id_producto, s.stock
          FROM stock s
          INNER JOIN productos p ON p.id = s.id_producto
         WHERE s.id_sucursal = ? AND s.bss_id = ?
           AND p.activo = 0
           AND p.es_combo = 0
           AND COALESCE(p.mayor, '0') <> '1'
           AND COALESCE(p.modo_control, 'NORMAL') <> 'CANAL'
           AND (p.id_producto_relacionado IS NULL OR p.id_producto_relacionado = 0)
        UNION ALL
        SELECT s.id_producto, COALESCE(sb.stock, 0)
          FROM stock s
          INNER JOIN productos p ON p.id = s.id_producto
          LEFT JOIN stock sb ON sb.id = s.id_stock AND sb.id_sucursal = s.id_sucursal AND sb.bss_id = s.bss_id
         WHERE s.id_sucursal = ? AND s.bss_id = ?
           AND p.activo = 0
           AND p.mayor = '1'
        UNION ALL
        SELECT ci.combo_producto_id, MIN(FLOOR(COALESCE(sc.stock, 0) / ci.cantidad))
          FROM combo_items ci
          INNER JOIN productos pc ON pc.id = ci.combo_producto_id AND pc.activo = 0
          LEFT JOIN stock sc ON sc.id_producto = ci.producto_id AND sc.id_sucursal = ? AND sc.bss_id = ?
         WHERE ci.bss_id = ? AND ci.cantidad > 0
         GROUP BY ci.combo_producto_id";
$stmt = $conexion->prepare($sql);
if (!$stmt) {
    salir(500, ['ok' => false, 'error' => 'Error interno']);
}
$stmt->bind_param('iiiiiii', $sucursalId, $bssId, $sucursalId, $bssId, $sucursalId, $bssId, $bssId);
$stmt->execute();
$res = $stmt->get_result();
while ($fila = $res->fetch_assoc()) {
    $stock[] = [
        'id' => (int) $fila['id_producto'],
        'stock' => (float) $fila['stock'],
    ];
}
$stmt->close();

salir(200, [
    'ok' => true,
    'version' => hash('sha256', json_encode($stock)),
    'servidor_en' => servidorEn(),
    'stock' => $stock,
]);
