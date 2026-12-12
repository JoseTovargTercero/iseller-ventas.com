<?php
/**
 * API — Stock actual de la sucursal  →  GET /api/pos_stock.php
 *
 * Refresco barato para la caja: manda solo id + existencia de la sucursal,
 * sin productos, clientes ni tasas. La app lo pide cada pocos segundos para
 * ver lo que vendieron las otras cajas.
 *
 * No incluye combos ni productos por canal: su existencia se calcula en
 * pos_catalogo.php (armables / kg) y se refresca con el catálogo completo.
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
           AND COALESCE(p.modo_control, 'NORMAL') <> 'CANAL'
           AND (p.id_producto_relacionado IS NULL OR p.id_producto_relacionado = 0)";
$stmt = $conexion->prepare($sql);
if (!$stmt) {
    salir(500, ['ok' => false, 'error' => 'Error interno']);
}
$stmt->bind_param('ii', $sucursalId, $bssId);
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
