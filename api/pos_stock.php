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
require_once __DIR__ . '/../configurar/_stock_pendiente.php';

exigirMetodo('GET');
exigirApiKey();
limitar('stock', 60, 60);

$sesion = exigirSesion($conexion);
$bssId = (int) $sesion['bss_id'];
$sucursalId = (int) ($sesion['sucursal_id'] ?? 0);

if ($sucursalId <= 0) {
    salir(409, ['ok' => false, 'error' => 'La sesión no tiene sucursal']);
}

// Antes de informar existencias, aplica el stock pendiente del negocio.
sp_sincronizar($conexion, $bssId, null, $sucursalId);

/*
 * Mismo criterio de existencia que pos_catalogo.php y ventas.php:
 *  - combo: mínimo armable según sus hijos;
 *  - canal (producto o corte con padre CANAL): kg restantes del lote abierto;
 *  - al mayor: stock del producto base enlazado por id_stock;
 *  - detalle/variación: stock propio del producto.
 * Así el refresco incluye también los cortes/variaciones y los productos CANAL,
 * que antes quedaban fuera por los filtros de los UNION.
 */
$stock = [];
$sql = "SELECT p.id AS id_producto,
               CASE
                   WHEN COALESCE(p.es_combo, 0) = 1 AND c.stock_disponible IS NOT NULL THEN c.stock_disponible
                   WHEN COALESCE(pp.modo_control, 'NORMAL') = 'CANAL'
                     OR COALESCE(p.modo_control, 'NORMAL') = 'CANAL' THEN
                       CASE WHEN p.mayor = '1'
                            THEN FLOOR(COALESCE(IF(COALESCE(pp.modo_control, 'NORMAL') = 'CANAL',
                                                       l.kg_restante, lself.kg_restante), 0)
                                       / GREATEST(1, COALESCE(p.cantidad_unidades, 1)))
                            ELSE COALESCE(IF(COALESCE(pp.modo_control, 'NORMAL') = 'CANAL',
                                             l.kg_restante, lself.kg_restante), 0)
                       END
                   WHEN p.mayor = '1' THEN COALESCE(sb.stock, 0)
                   ELSE COALESCE(s.stock, 0)
               END AS stock
          FROM productos p
    INNER JOIN stock s ON s.id_producto = p.id AND s.id_sucursal = ? AND s.bss_id = ?
     LEFT JOIN stock sb ON sb.id = s.id_stock AND sb.id_sucursal = s.id_sucursal AND sb.bss_id = s.bss_id
     LEFT JOIN productos pp ON pp.id = p.id_producto_relacionado AND pp.mayor = 0
     LEFT JOIN lotes l ON l.padre_id = pp.id AND l.id_sucursal = s.id_sucursal
                      AND l.bss_id = s.bss_id AND l.estado = 'ABIERTO'
     LEFT JOIN lotes lself ON lself.padre_id = p.id AND lself.id_sucursal = s.id_sucursal
                          AND lself.bss_id = s.bss_id AND lself.estado = 'ABIERTO'
     LEFT JOIN (
           SELECT ci.combo_producto_id,
                  MIN(FLOOR(COALESCE(sc.stock, 0) / ci.cantidad)) AS stock_disponible
             FROM combo_items ci
       INNER JOIN productos pc ON pc.id = ci.combo_producto_id AND pc.activo = 0
        LEFT JOIN stock sc ON sc.id_producto = ci.producto_id AND sc.id_sucursal = ? AND sc.bss_id = ?
            WHERE ci.bss_id = ? AND ci.cantidad > 0
            GROUP BY ci.combo_producto_id
     ) c ON c.combo_producto_id = p.id
         WHERE p.activo = 0
           AND s.id_sucursal = ?
           AND s.bss_id = ?";
$stmt = $conexion->prepare($sql);
if (!$stmt) {
    salir(500, ['ok' => false, 'error' => 'Error interno']);
}
$stmt->bind_param('iiiiiii', $sucursalId, $bssId, $sucursalId, $bssId, $bssId, $sucursalId, $bssId);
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
