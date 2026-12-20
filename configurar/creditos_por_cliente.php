<?php
require_once 'configuracion.php';
require_once 'session.php';
require_once '_tasas_cambio.php';
require("_calculadrora_precios.php");
require_once '_creditos.php';
$calculadora = new CalculadoraPrecios($pesoDolar, $peso_bolivar, $dolarBolivar, $bolivar_peso, $bcv, $data_monedas, $conexion, (int) $bss_id);
credito_asegurar_columnas($conexion);


header('Content-Type: application/json; charset=utf-8');

$cliente = trim((string) ($_POST['cliente'] ?? ''));
$cedula = trim((string) ($_POST['cedula'] ?? ''));
if ($cliente === '' && $cedula === '') {
    http_response_code(401);
    echo json_encode(['error' => 'No autorizado']);
    exit;
}

/* ─────────────────────────────────────  FUNCIONES  ───────────────────────────────────── */
function datosProductos($producto)
{
    global $conexion, $pesoDolar, $peso_bolivar, $dolarBolivar, $calculadora;

    $sql = "SELECT * FROM productos WHERE id = ? AND activo = 0 LIMIT 1";
    $stmt = $conexion->prepare($sql);
    $stmt->bind_param('i', $producto);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return null;
    }
    $precios = $calculadora->calcularPrecios($row);


    $cantidadUnidad     = $row['cantidad_unidades'];
    $origen             = $row['origen'];
    $precioDolarCompra  = $row['precio_compra'] / $cantidadUnidad;
    $precioDolarVenta   = round($precioDolarCompra * (1 + $row['porcentaje'] / 100), 2);
    $precioPesoVenta    = formatPesoVista($precioDolarVenta * $pesoDolar);

    $precioBsVenta = $origen === 'c'
        ? ($precioPesoVenta / $peso_bolivar) / 1000
        : $precioDolarVenta * $dolarBolivar;

    $nombre = strtoupper(preg_replace('/[^A-Za-z0-9\s]/', '', $row['nombre']));

    return [
        'id'                   => (int)$row['id'],
        'stock'                => (int)$row['stock'],
        'nombre'               => $nombre,
        'precio_dolar_visible' => (float)$precios['precio_venta_dolar'],
        'precio_peso_visible'  => (float)$precios['precio_venta_peso'],
        'precio_bs_visible'    => (float)$precios['precio_venta_bs'],
        'codigo'               => $row['codigo'],
        'origen'               => $row['origen'],
    ];
}

function getProductos($orderId)
{
    global $conexion;
    $stmt = $conexion->prepare(
        "SELECT product_id, quantity, precio_venta_dolar, precio_venta_bs, precio_venta_cop
           FROM orden_articulos
          WHERE order_id = ?"
    );
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $res = $stmt->get_result();

    $productos = [];
    while ($row = $res->fetch_assoc()) {
        $datos = datosProductos($row['product_id']);
        if (empty($datos)) continue;

        // Precio realmente cobrado en la venta: conserva precios especiales y las
        // tasas de cambio del momento en que se vendió. Si el artículo es viejo y
        // no tiene precio guardado, se usa el precio del catálogo como respaldo.
        $usd = (float) $row['precio_venta_dolar'];
        if ($usd > 0) {
            $bs  = (float) $row['precio_venta_bs'];
            $cop = (float) $row['precio_venta_cop'];
            $datos['precio_dolar_visible'] = $usd;
            if ($bs > 0)  $datos['precio_bs_visible']  = $bs;
            if ($cop > 0) $datos['precio_peso_visible'] = $cop;
        }

        $productos[] = [
            'id'       => (int)$row['product_id'],
            'cantidad' => (float)$row['quantity'],
            'datos'    => $datos,
        ];
    }
    $stmt->close();
    return $productos;
}
/* ─────────────────────────────────────  QUERY PRINCIPAL  ───────────────────────────────────── */
$sql = "SELECT creditos.tipoCompra,
               creditos.id            AS id_credito,
               creditos.order_id,
               creditos.sucursal_id,
               S.nombre               AS sucursal,
               U.nombre               AS usuario,
               orden.created,
               orden.total_price,
               creditos.total_price as total_inicial_dolares,
               creditos.total_price_bs as total_inicial_bs,
               creditos.total_price_cop as total_inicial_cop,
               creditos.seguimiento_estricto,
               creditos.fecha_limite
          FROM creditos
     LEFT JOIN orden ON orden.id = creditos.order_id
     LEFT JOIN sucursales AS S
            ON S.id = COALESCE(NULLIF(creditos.sucursal_id, 0), orden.id_sucursal)
     LEFT JOIN usuarios AS U ON U.id = orden.usuario
         WHERE creditos.estado = '2' AND creditos.bss_id = ?
           AND " . ($cedula !== '' ? "TRIM(creditos.cedula) = ?" : "creditos.negocio = ?") . "
      ORDER BY creditos.negocio DESC";

$stmt = $conexion->prepare($sql);
if ($cedula !== '') {
    $stmt->bind_param('is', $bss_id, $cedula);
} else {
    $stmt->bind_param('si', $cliente, $bss_id);
}
$stmt->execute();
$res = $stmt->get_result();

$payload = [
    'ordenes'         => [],
    'totales_global'  => [
        'usd' => 0,
        'cop' => 0,
        'bs' => 0,
        'total_inicial_dolares' => 0,
        'total_inicial_cop' => 0,
        'total_inicial_bs' => 0,
        'sucursales' => [],
        'usuarios' => []
    ],
];

while ($row = $res->fetch_assoc()) {
    $sucursalNombre = trim((string) ($row['sucursal'] ?? ''));
    if ($sucursalNombre === '') {
        $sucursalNombre = 'Sin sucursal';
    }
    if (!in_array($sucursalNombre, $payload['totales_global']['sucursales'], true)) {
        $payload['totales_global']['sucursales'][] = $sucursalNombre;
    }

    $usuarioNombre = trim((string) ($row['usuario'] ?? ''));
    if ($usuarioNombre === '') {
        $usuarioNombre = 'Sin usuario';
    }
    if (!in_array($usuarioNombre, $payload['totales_global']['usuarios'], true)) {
        $payload['totales_global']['usuarios'][] = $usuarioNombre;
    }

    $totales = ['usd' => 0, 'cop' => 0, 'bs' => 0];
    $productos = getProductos($row['order_id']);

    foreach ($productos as $p) {
        $totales['usd'] += $p['datos']['precio_dolar_visible'] * $p['cantidad'];
        $totales['cop'] += $p['datos']['precio_peso_visible']  * $p['cantidad'];
        $totales['bs']  += $p['datos']['precio_bs_visible']    * $p['cantidad'];
    }

    $payload['totales_global']['usd'] += $totales['usd'];
    $payload['totales_global']['cop'] += $totales['cop'];
    $payload['totales_global']['bs']  += $totales['bs'];
    $payload['totales_global']['total_inicial_dolares'] += $row['total_inicial_dolares'];
    $payload['totales_global']['total_inicial_cop'] += $row['total_inicial_cop'];
    $payload['totales_global']['total_inicial_bs'] += $row['total_inicial_bs'];
    

    $payload['ordenes'][] = [
        'id'          => $row['order_id'],
        'id_credito'  => $row['id_credito'],
        'tipoCompra'  => $row['tipoCompra'],
        'fecha'       => $row['created'],
        'sucursal'    => $sucursalNombre,
        'sucursal_id' => (int) ($row['sucursal_id'] ?? 0),
        'usuario'     => $usuarioNombre,
        'total'       => (float)$row['total_price'],
        'totales'     => $totales,
        'productos'   => $productos,
        'seguimiento_estricto' => (int) ($row['seguimiento_estricto'] ?? 0),
        'fecha_limite' => $row['fecha_limite'] ?: '',
        'totales_iniciales' => [
            'usd' => $row['total_inicial_dolares'],
            'cop' => $row['total_inicial_cop'],
            'bs'  => $row['total_inicial_bs'],
        ]
    ];
}

$stmt->close();

sort($payload['totales_global']['sucursales'], SORT_NATURAL | SORT_FLAG_CASE);
sort($payload['totales_global']['usuarios'], SORT_NATURAL | SORT_FLAG_CASE);

echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK);
