<?php
/**
 * Informe de auditoría — carne de res por sucursal.
 *
 * Uso web:
 *   - Con sesión del panel/POS iniciada: abrir la URL del script.
 *   - Sin sesión: agregar INFORME_CLAVE=<clave> al .env del hosting y abrir
 *     la URL con ?clave=<clave>. También sirve para el enlace CSV.
 *
 * Uso CLI:
 *   php informe_auditoria_carne.php --desde="2026-12-07 15:18" --hasta="2026-12-12 23:59" \
 *       --sucursal_nombre="Loreanny Hernandez 1" --stock_inicial=0 > informe.html
 *
 * El informe toma como "carne de res" los productos de la categoría 21 y sus
 * productos hijos (id_producto_relacionado), más cualquier producto cuyo nombre
 * sea carne de res / carne molida / res en canal.
 */

$ES_CLI = PHP_SAPI === 'cli';

// Clave de respaldo si no puedes editar el .env del hosting.
// Déjala vacía para exigir sesión del panel o la clave del .env.
$CLAVE_ACCESO_FIJA = '';

/*
 * El archivo funciona en la estructura del proyecto (publico/production/) y
 * también si se sube a otra carpeta del hosting: busca configuracion.php hacia
 * arriba y en la raíz del sitio. Así no hay que editar rutas al desplegarlo.
 */
$configCandidatos = [
    __DIR__ . '/../../configurar/configuracion.php',
    __DIR__ . '/../configurar/configuracion.php',
    __DIR__ . '/configurar/configuracion.php',
    dirname(__DIR__, 3) . '/configurar/configuracion.php',
];
if (!empty($_SERVER['DOCUMENT_ROOT'])) {
    $configCandidatos[] = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\') . '/configurar/configuracion.php';
}
$configEncontrada = '';
foreach ($configCandidatos as $candidato) {
    if (is_file($candidato)) {
        $configEncontrada = $candidato;
        break;
    }
}
if ($configEncontrada === '') {
    http_response_code(500);
    exit('No se encontró configurar/configuracion.php. Sube este archivo dentro de publico/production/ del proyecto o ajusta la ruta en el script.');
}

require_once $configEncontrada;

$claveEsperada = $CLAVE_ACCESO_FIJA !== ''
    ? $CLAVE_ACCESO_FIJA
    : trim((string) ($_ENV['INFORME_CLAVE'] ?? (getenv('INFORME_CLAVE') ?: '')));
$claveRecibida = trim((string) ($_GET['clave'] ?? ''));
$accesoPorClave = ($claveEsperada !== '' && $claveRecibida !== '' && hash_equals($claveEsperada, $claveRecibida));

if (!$ES_CLI && !$accesoPorClave) {
    if ($claveRecibida !== '') {
        http_response_code(403);
        exit('Clave incorrecta.');
    }
    require_once dirname($configEncontrada) . '/session.php';
}

mysqli_report(MYSQLI_REPORT_OFF);

$ARGV_CLI = [];
if ($ES_CLI && isset($argv)) {
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--([^=]+)=(.*)$/', $arg, $m)) {
            $ARGV_CLI[$m[1]] = $m[2];
        } elseif (preg_match('/^--([^=]+)$/', $arg, $m)) {
            $ARGV_CLI[$m[1]] = '1';
        }
    }
}

function par(string $clave, string $def = ''): string
{
    global $ARGV_CLI;
    if (isset($_GET[$clave]) && trim((string) $_GET[$clave]) !== '') {
        return trim((string) $_GET[$clave]);
    }
    if (isset($ARGV_CLI[$clave]) && trim((string) $ARGV_CLI[$clave]) !== '') {
        return trim((string) $ARGV_CLI[$clave]);
    }
    return $def;
}

function fecha_normal(string $valor, string $def): string
{
    $valor = trim(str_replace('T', ' ', $valor));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $formato) {
        $fecha = DateTime::createFromFormat('!' . $formato, $valor);
        if ($fecha && $fecha->format($formato) === $valor) {
            if ($formato === 'Y-m-d H:i') {
                return $valor . ':00';
            }
            if ($formato === 'Y-m-d') {
                return $valor . ' 00:00:00';
            }
            return $valor;
        }
    }
    return $def;
}

function q(mysqli $conexion, string $sql, string $tipos = '', array $params = []): array
{
    $stmt = $conexion->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('SQL: ' . $conexion->error);
    }
    if ($tipos !== '') {
        $stmt->bind_param($tipos, ...$params);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('SQL: ' . $error);
    }
    $res = $stmt->get_result();
    $filas = [];
    if ($res) {
        while ($fila = $res->fetch_assoc()) {
            $filas[] = $fila;
        }
    }
    $stmt->close();
    return $filas;
}

function e($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function nf($valor, int $decimales = 2): string
{
    return number_format((float) $valor, $decimales, ',', '.');
}

function kg($valor): string
{
    return number_format((float) $valor, 3, ',', '.');
}

function usd($valor, int $decimales = 2): string
{
    return '$' . number_format((float) $valor, $decimales, ',', '.');
}

function es_nombre_carne(string $nombre): bool
{
    $n = mb_strtolower(trim($nombre), 'UTF-8');
    if (strpos($n, 'pollo') !== false) {
        return false;
    }
    return strpos($n, 'carne de res') !== false
        || strpos($n, 'carne molida') !== false
        || strpos($n, 'res en canal') !== false;
}

function tipo_pago(int $tipo): string
{
    $tipos = [
        0 => 'No especificado',
        1 => 'Punto',
        2 => 'Pago Móvil',
        3 => 'Transferencia',
        4 => 'Efectivo (Bs)',
        5 => 'Dólares',
        6 => 'Pesos',
        7 => 'BioPago',
        8 => 'Fraccionado',
    ];
    return $tipos[$tipo] ?? 'Otro (' . $tipo . ')';
}

function tipo_venta(int $status): string
{
    $tipos = [1 => 'Contado', 2 => 'Crédito', 4 => 'Al mayor'];
    return $tipos[$status] ?? 'Otro (' . $status . ')';
}

function tabla(array $cabeceras, array $filas, ?array $totales = null, array $num = []): string
{
    $html = '<div class="tw"><table><thead><tr>';
    foreach ($cabeceras as $i => $cabecera) {
        $clase = in_array($i, $num, true) ? ' class="num"' : '';
        $html .= '<th' . $clase . '>' . $cabecera . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    if (!$filas) {
        $html .= '<tr><td colspan="' . count($cabeceras) . '" class="vacio">Sin registros en el período.</td></tr>';
    }
    foreach ($filas as $fila) {
        $html .= '<tr>';
        foreach (array_values($fila) as $i => $celda) {
            $clase = in_array($i, $num, true) ? ' class="num"' : '';
            $html .= '<td' . $clase . '>' . $celda . '</td>';
        }
        $html .= '</tr>';
    }
    if ($totales) {
        $html .= '<tr class="total">';
        foreach (array_values($totales) as $i => $celda) {
            $clase = in_array($i, $num, true) ? ' class="num"' : '';
            $html .= '<td' . $clase . '>' . $celda . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

$DESDE_DEF = '2026-12-07 15:18:00';
$desde = fecha_normal(par('desde', $DESDE_DEF), $DESDE_DEF);
$hasta = fecha_normal(par('hasta', date('Y-m-d H:i:s')), date('Y-m-d H:i:s'));
if ($desde > $hasta) {
    $tmp = $desde;
    $desde = $hasta;
    $hasta = $tmp;
}

$stockInicial = (float) str_replace(',', '.', par('stock_inicial', '0'));

$bssId = (int) ($_SESSION['bss_id'] ?? 0);
if ($bssId <= 0) {
    $bssId = (int) par('bss', '0');
}

$error = '';
$negocio = null;
$sucursal = null;
$sucursales = [];
$productosNegocio = [];
$idsCarne = [];

try {
    if ($bssId <= 0) {
        $fila = q($conexion, "SELECT id FROM negocio WHERE slug LIKE 'loreanny%' OR nombre LIKE '%loreanny%' ORDER BY id ASC LIMIT 1");
        $bssId = (int) ($fila[0]['id'] ?? 0);
    }
    if ($bssId <= 0) {
        $fila = q($conexion, "SELECT bss_id FROM sucursales WHERE nombre LIKE '%Loreanny Hernandez 1%' ORDER BY id ASC LIMIT 1");
        $bssId = (int) ($fila[0]['bss_id'] ?? 0);
    }
    if ($bssId <= 0) {
        throw new RuntimeException('No se pudo determinar el negocio. Indica --bss=<id>.');
    }

    $fila = q($conexion, "SELECT id, nombre, nombre_visible, slug FROM negocio WHERE id = ? LIMIT 1", 'i', [$bssId]);
    $negocio = $fila[0] ?? null;
    if (!$negocio) {
        throw new RuntimeException('El negocio no existe.');
    }

    $sucursales = q($conexion, "SELECT id, nombre, principal FROM sucursales WHERE bss_id = ? ORDER BY principal DESC, nombre ASC", 'i', [$bssId]);

    $nivel = (int) ($_SESSION['nivel'] ?? 0);
    $sucursalId = 0;

    if (!$ES_CLI && $nivel === 2) {
        $sucursalId = (int) ($_SESSION['sucursal'] ?? 0);
    } else {
        $sucParam = par('sucursal', '');
        if ($sucParam !== '' && ctype_digit($sucParam)) {
            $sucursalId = (int) $sucParam;
        } else {
            $nombreBuscado = $sucParam !== '' ? $sucParam : par('sucursal_nombre', 'Loreanny Hernandez 1');
            $filaSuc = q(
                $conexion,
                "SELECT id, nombre FROM sucursales WHERE bss_id = ? AND nombre LIKE ? ORDER BY (nombre = ?) DESC, principal DESC, id ASC LIMIT 1",
                'iss',
                [$bssId, '%' . $nombreBuscado . '%', $nombreBuscado]
            );
            $sucursalId = (int) ($filaSuc[0]['id'] ?? 0);
        }
    }

    $sucursal = null;
    foreach ($sucursales as $suc) {
        if ((int) $suc['id'] === $sucursalId) {
            $sucursal = $suc;
            break;
        }
    }
    if (!$sucursal) {
        throw new RuntimeException('No se encontró la sucursal solicitada en este negocio.');
    }

    $productosNegocio = q(
        $conexion,
        "SELECT id, nombre, unidad, categoria, id_producto_relacionado, id_producto_respaldo, precio_compra
         FROM productos WHERE bss_id = ? ORDER BY nombre ASC",
        'i',
        [$bssId]
    );

    $mapaProductos = [];
    foreach ($productosNegocio as $prod) {
        $mapaProductos[(int) $prod['id']] = $prod;
    }

    $selector = par('productos', '');
    if ($selector !== '') {
        foreach (explode(',', $selector) as $parte) {
            $id = (int) trim($parte);
            if ($id > 0 && isset($mapaProductos[$id])) {
                $idsCarne[$id] = true;
            }
        }
    } else {
        foreach ($productosNegocio as $prod) {
            $nombreProd = mb_strtolower((string) $prod['nombre'], 'UTF-8');
            if (((int) $prod['categoria'] === 21 && strpos($nombreProd, 'pollo') === false)
                || es_nombre_carne((string) $prod['nombre'])) {
                $idsCarne[(int) $prod['id']] = true;
            }
        }
        // Productos hijos (variaciones / presentaciones) de lo ya seleccionado.
        for ($profundidad = 0; $profundidad < 5; $profundidad++) {
            $agregado = false;
            foreach ($productosNegocio as $prod) {
                $relacionado = (int) ($prod['id_producto_relacionado'] ?? 0);
                $id = (int) $prod['id'];
                if ($relacionado > 0 && isset($idsCarne[$relacionado]) && !isset($idsCarne[$id])) {
                    $idsCarne[$id] = true;
                    $agregado = true;
                }
            }
            if (!$agregado) {
                break;
            }
        }
    }

    $idsCarne = array_keys($idsCarne);
    sort($idsCarne);
} catch (Throwable $ex) {
    $error = $ex->getMessage();
}

$in = $idsCarne ? implode(',', array_map('intval', $idsCarne)) : '0';
$sucursalId = (int) ($sucursal['id'] ?? 0);
$bssId = (int) $bssId;

$detalle = [];
$filasDetalle = [];
$totDia = [];
$totUsuario = [];
$totProducto = [];
$total = [
    'kg' => 0.0, 'tickets' => 0, 'usd' => 0.0, 'bs' => 0.0, 'cop' => 0.0,
    'costo' => 0.0, 'utilidad' => 0.0, 'credito_usd' => 0.0, 'contado_usd' => 0.0,
];
$ordenesConCarne = [];
$creditosCarne = [];
$productosConVenta = [];

$negocioDia = [];
$negocioUsuario = [];
$creditos = [];
$abonos = [];
$stockActual = [];
$movAsignaciones = [];
$movAjustes = [];
$movTraslados = [];
$comprasCarne = [];
$anulaciones = [];
$diagnostico = ['ultima_venta' => '', 'estados' => [], 'huerfanas' => []];

try {
    $detalle = q(
        $conexion,
        "SELECT
            o.id AS orden_id,
            o.id_pedido,
            o.created,
            o.status,
            o.tipoPago,
            o.cliente,
            o.usuario,
            COALESCE(NULLIF(u.nombre, ''), CONCAT('Usuario #', o.usuario)) AS usuario_nombre,
            oa.product_id,
            COALESCE(NULLIF(p.nombre, ''), CONCAT('Producto eliminado #', oa.product_id)) AS producto,
            COALESCE(p.unidad, '') AS unidad,
            COALESCE(p.categoria, 0) AS categoria,
            oa.quantity AS cantidad,
            CAST(COALESCE(oa.precio, 0) AS DECIMAL(18,4)) AS costo_unit,
            CAST(COALESCE(oa.precio_venta_dolar, 0) AS DECIMAL(18,4)) AS precio_usd,
            CAST(COALESCE(oa.precio_venta_bs, 0) AS DECIMAL(18,4)) AS precio_bs,
            CAST(COALESCE(oa.precio_venta_cop, 0) AS DECIMAL(18,4)) AS precio_cop,
            CAST(COALESCE(NULLIF(o.descontado, ''), 0) AS DECIMAL(6,2)) AS desc_pct,
            cr.estado AS credito_estado,
            cr.negocio AS credito_cliente,
            cr.cedula AS credito_cedula,
            cr.fecha_limite AS credito_limite,
            CAST(COALESCE(cr.total_price, 0) AS DECIMAL(18,2)) AS credito_usd
         FROM orden_articulos oa
         INNER JOIN orden o ON o.id = oa.order_id AND o.bss_id = oa.bss_id
         LEFT JOIN productos p ON p.id = oa.product_id AND p.bss_id = oa.bss_id
         LEFT JOIN usuarios u ON u.id = o.usuario AND u.bss_id = o.bss_id
         LEFT JOIN (
             SELECT order_id,
                    MAX(estado) AS estado,
                    MAX(negocio) AS negocio,
                    MAX(cedula) AS cedula,
                    MAX(fecha_limite) AS fecha_limite,
                    MAX(CAST(COALESCE(total_price, 0) AS DECIMAL(18,2))) AS total_price
             FROM creditos
             GROUP BY order_id
         ) cr ON cr.order_id = o.id
         WHERE o.bss_id = ?
           AND o.id_sucursal = ?
           AND o.created >= ?
           AND o.created <= ?
           AND o.status IN (1, 2, 4)
           AND oa.product_id IN ($in)
         ORDER BY o.created ASC, oa.id ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $filasDetalle = [];
    foreach ($detalle as $fila) {
        $cantidad = (float) $fila['cantidad'];
        $desc = ((int) $fila['status'] === 4) ? max(0.0, 1 - ((float) $fila['desc_pct'] / 100)) : 1.0;
        $usdLinea = $cantidad * (float) $fila['precio_usd'] * $desc;
        $bsLinea = $cantidad * (float) $fila['precio_bs'] * $desc;
        $copLinea = $cantidad * (float) $fila['precio_cop'] * $desc;
        $costoLinea = $cantidad * (float) $fila['costo_unit'];
        $dia = substr((string) $fila['created'], 0, 10);
        $usuarioKey = (int) $fila['usuario'];
        $productoKey = (int) $fila['product_id'];
        $ordenId = (int) $fila['orden_id'];
        $esCredito = ((int) $fila['status'] === 2);

        $filasDetalle[] = $fila + [
            'cantidad' => $cantidad,
            'descuento_factor' => $desc,
            'usd' => $usdLinea,
            'bs' => $bsLinea,
            'cop' => $copLinea,
            'costo' => $costoLinea,
            'utilidad' => $usdLinea - $costoLinea,
            'dia' => $dia,
            'es_credito' => $esCredito,
        ];

        $total['kg'] += $cantidad;
        $total['usd'] += $usdLinea;
        $total['bs'] += $bsLinea;
        $total['cop'] += $copLinea;
        $total['costo'] += $costoLinea;
        $total['utilidad'] += $usdLinea - $costoLinea;
        if ($esCredito) {
            $total['credito_usd'] += $usdLinea;
        } else {
            $total['contado_usd'] += $usdLinea;
        }

        if (!isset($totDia[$dia])) {
            $totDia[$dia] = ['kg' => 0.0, 'usd' => 0.0, 'bs' => 0.0, 'costo' => 0.0, 'credito' => 0.0, 'tickets' => []];
        }
        $totDia[$dia]['kg'] += $cantidad;
        $totDia[$dia]['usd'] += $usdLinea;
        $totDia[$dia]['bs'] += $bsLinea;
        $totDia[$dia]['costo'] += $costoLinea;
        if ($esCredito) {
            $totDia[$dia]['credito'] += $usdLinea;
        }
        $totDia[$dia]['tickets'][$ordenId] = true;

        if (!isset($totUsuario[$usuarioKey])) {
            $totUsuario[$usuarioKey] = [
                'nombre' => (string) $fila['usuario_nombre'],
                'kg' => 0.0, 'usd' => 0.0, 'bs' => 0.0, 'costo' => 0.0,
                'credito' => 0.0, 'tickets' => [],
            ];
        }
        $totUsuario[$usuarioKey]['kg'] += $cantidad;
        $totUsuario[$usuarioKey]['usd'] += $usdLinea;
        $totUsuario[$usuarioKey]['bs'] += $bsLinea;
        $totUsuario[$usuarioKey]['costo'] += $costoLinea;
        if ($esCredito) {
            $totUsuario[$usuarioKey]['credito'] += $usdLinea;
        }
        $totUsuario[$usuarioKey]['tickets'][$ordenId] = true;

        if (!isset($totProducto[$productoKey])) {
            $totProducto[$productoKey] = [
                'nombre' => (string) $fila['producto'],
                'unidad' => (string) $fila['unidad'],
                'kg' => 0.0, 'usd' => 0.0, 'bs' => 0.0, 'costo' => 0.0, 'tickets' => [],
            ];
        }
        $totProducto[$productoKey]['kg'] += $cantidad;
        $totProducto[$productoKey]['usd'] += $usdLinea;
        $totProducto[$productoKey]['bs'] += $bsLinea;
        $totProducto[$productoKey]['costo'] += $costoLinea;
        $totProducto[$productoKey]['tickets'][$ordenId] = true;

        $ordenesConCarne[$ordenId] = true;

        if ($esCredito) {
            if (!isset($creditosCarne[$ordenId])) {
                $creditosCarne[$ordenId] = [
                    'orden_id' => $ordenId,
                    'created' => (string) $fila['created'],
                    'usuario' => (string) $fila['usuario_nombre'],
                    'cliente' => (string) ($fila['credito_cliente'] ?: $fila['cliente']),
                    'cedula' => (string) $fila['credito_cedula'],
                    'estado' => (int) ($fila['credito_estado'] ?? 0),
                    'limite' => (string) ($fila['credito_limite'] ?? ''),
                    'credito_usd' => (float) $fila['credito_usd'],
                    'kg' => 0.0,
                    'usd' => 0.0,
                ];
            }
            $creditosCarne[$ordenId]['kg'] += $cantidad;
            $creditosCarne[$ordenId]['usd'] += $usdLinea;
        }
    }

    $total['tickets'] = count($ordenesConCarne);

    // Ventas totales de la sucursal (todos los productos) por día y por usuario.
    $negocioDia = q(
        $conexion,
        "SELECT DATE(o.created) AS fecha,
                COUNT(DISTINCT o.id) AS tickets,
                COALESCE(SUM(oa.quantity * CAST(COALESCE(oa.precio_venta_dolar, 0) AS DECIMAL(18,4))
                    * CASE WHEN o.status = 4
                        THEN GREATEST(0, 1 - CAST(COALESCE(NULLIF(o.descontado, ''), 0) AS DECIMAL(6,2)) / 100)
                        ELSE 1 END), 0) AS usd,
                COALESCE(SUM(CASE WHEN o.status = 2 THEN
                    oa.quantity * CAST(COALESCE(oa.precio_venta_dolar, 0) AS DECIMAL(18,4))
                    ELSE 0 END), 0) AS credito_usd
         FROM orden o
         INNER JOIN orden_articulos oa ON oa.order_id = o.id AND oa.bss_id = o.bss_id
         WHERE o.bss_id = ? AND o.id_sucursal = ? AND o.created >= ? AND o.created <= ?
           AND o.status IN (1, 2, 4)
         GROUP BY DATE(o.created)
         ORDER BY fecha ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $negocioUsuario = q(
        $conexion,
        "SELECT o.usuario,
                MAX(COALESCE(NULLIF(u.nombre, ''), CONCAT('Usuario #', o.usuario))) AS nombre,
                COUNT(DISTINCT o.id) AS tickets,
                COALESCE(SUM(oa.quantity * CAST(COALESCE(oa.precio_venta_dolar, 0) AS DECIMAL(18,4))
                    * CASE WHEN o.status = 4
                        THEN GREATEST(0, 1 - CAST(COALESCE(NULLIF(o.descontado, ''), 0) AS DECIMAL(6,2)) / 100)
                        ELSE 1 END), 0) AS usd,
                COALESCE(SUM(CASE WHEN o.status = 2 THEN
                    oa.quantity * CAST(COALESCE(oa.precio_venta_dolar, 0) AS DECIMAL(18,4))
                    ELSE 0 END), 0) AS credito_usd
         FROM orden o
         INNER JOIN orden_articulos oa ON oa.order_id = o.id AND oa.bss_id = o.bss_id
         LEFT JOIN usuarios u ON u.id = o.usuario AND u.bss_id = o.bss_id
         WHERE o.bss_id = ? AND o.id_sucursal = ? AND o.created >= ? AND o.created <= ?
           AND o.status IN (1, 2, 4)
         GROUP BY o.usuario
         ORDER BY usd DESC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    // Créditos del período (todos; se marca cuáles incluyen carne).
    $creditos = q(
        $conexion,
        "SELECT o.id AS orden_id,
                o.created,
                o.usuario,
                COALESCE(NULLIF(u.nombre, ''), CONCAT('Usuario #', o.usuario)) AS usuario_nombre,
                cr.id AS credito_id,
                cr.negocio AS cliente,
                cr.cedula,
                cr.estado,
                cr.fecha_limite,
                cr.seguimiento_estricto,
                CAST(COALESCE(cr.total_price, 0) AS DECIMAL(18,2)) AS usd,
                CAST(COALESCE(cr.total_price_bs, 0) AS DECIMAL(18,2)) AS bs
         FROM creditos cr
         INNER JOIN orden o ON o.id = cr.order_id AND o.bss_id = cr.bss_id
         LEFT JOIN usuarios u ON u.id = o.usuario AND u.bss_id = o.bss_id
         WHERE cr.bss_id = ? AND cr.sucursal_id = ? AND o.created >= ? AND o.created <= ?
         ORDER BY o.created ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $abonos = q(
        $conexion,
        "SELECT id, cliente, moneda, monto, fecha
         FROM abonos
         WHERE bss_id = ? AND sucursal_id = ? AND fecha >= ? AND fecha <= ?
         ORDER BY fecha ASC, id ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $stockActual = q(
        $conexion,
        "SELECT s.id_producto,
                COALESCE(NULLIF(p.nombre, ''), CONCAT('Producto #', s.id_producto)) AS nombre,
                COALESCE(p.unidad, '') AS unidad,
                CAST(COALESCE(s.stock, 0) AS DECIMAL(18,4)) AS stock
         FROM stock s
         LEFT JOIN productos p ON p.id = s.id_producto AND p.bss_id = s.bss_id
         WHERE s.bss_id = ? AND s.id_sucursal = ? AND s.id_producto IN ($in)
         ORDER BY p.nombre ASC",
        'ii',
        [$bssId, $sucursalId]
    );

    $movAsignaciones = q(
        $conexion,
        "SELECT a.id, a.numero_documento, a.fecha, a.sucursal_origen, a.sucursal_destino,
                d.producto_id, d.producto_nombre,
                CAST(d.cantidad AS DECIMAL(18,4)) AS cantidad,
                CAST(d.costo_unitario AS DECIMAL(18,4)) AS costo_unitario,
                CAST(d.subtotal AS DECIMAL(18,2)) AS subtotal
         FROM asignaciones_sucursales a
         INNER JOIN asignaciones_sucursales_detalles d ON d.asignacion_id = a.id
         WHERE a.bss_id = ? AND a.estado = 'APLICADO'
           AND a.fecha >= ? AND a.fecha <= ?
           AND (a.sucursal_origen = ? OR a.sucursal_destino = ?)
         ORDER BY a.fecha ASC, a.id ASC",
        'issii',
        [$bssId, substr($desde, 0, 10), substr($hasta, 0, 10), $sucursalId, $sucursalId]
    );

    $movAjustes = q(
        $conexion,
        "SELECT id, producto_id, producto_nombre, tipo, direccion, motivo, razon,
                CAST(cantidad AS DECIMAL(18,4)) AS cantidad,
                CAST(costo_unitario AS DECIMAL(18,4)) AS costo_unitario,
                CAST(monto_usd AS DECIMAL(18,2)) AS monto_usd,
                fecha, usuario_nombre
         FROM stock_ajustes
         WHERE bss_id = ? AND id_sucursal = ? AND estado = 'ACTIVO'
           AND fecha >= ? AND fecha <= ?
         ORDER BY fecha ASC, id ASC",
        'iiss',
        [$bssId, $sucursalId, substr($desde, 0, 10), substr($hasta, 0, 10)]
    );

    $movTraslados = [];
    $tieneCreatedAtTraslados = false;
    $resColTraslados = @$conexion->query("SHOW COLUMNS FROM stock_traslados LIKE 'created_at'");
    if ($resColTraslados && $resColTraslados->num_rows > 0) {
        $tieneCreatedAtTraslados = true;
    }
    if ($resColTraslados) {
        $resColTraslados->free();
    }

    if ($tieneCreatedAtTraslados) {
        $movTraslados = q(
            $conexion,
            "SELECT id, id_producto, producto_nombre,
                    CAST(cantidad AS DECIMAL(18,4)) AS cantidad,
                    sucursal_origen, sucursal_destino, usuario_nombre, created_at
             FROM stock_traslados
             WHERE bss_id = ? AND created_at >= ? AND created_at <= ?
               AND (sucursal_origen = ? OR sucursal_destino = ?)
             ORDER BY created_at ASC, id ASC",
            'iissi',
            [$bssId, $desde, $hasta, $sucursalId, $sucursalId]
        );
    }

    // La columna created_at puede no existir en instalaciones antiguas de
    // compras. Se usa la fecha registrada (fecha) o el día guardado (dia).
    $tieneCreatedAtCompras = false;
    $resColCompras = @$conexion->query("SHOW COLUMNS FROM compras LIKE 'created_at'");
    if ($resColCompras && $resColCompras->num_rows > 0) {
        $tieneCreatedAtCompras = true;
    }
    if ($resColCompras) {
        $resColCompras->free();
    }

    $fechaCompraExpr = "COALESCE(STR_TO_DATE(c.fecha, '%d-%m-%Y %h:%i %p'), CONCAT(c.dia, ' 00:00:00'))";
    if ($tieneCreatedAtCompras) {
        $fechaCompraExpr = "COALESCE(STR_TO_DATE(c.fecha, '%d-%m-%Y %h:%i %p'), c.created_at, CONCAT(c.dia, ' 00:00:00'))";
    }

    $comprasPeriodo = q(
        $conexion,
        "SELECT c.id, c.producto, c.cod, c.cantidad, c.precio,
                $fechaCompraExpr AS created_at
         FROM compras c
         WHERE c.bss_id = ? AND c.id_sucursal = ?
           AND $fechaCompraExpr >= ? AND $fechaCompraExpr <= ?
         ORDER BY $fechaCompraExpr ASC, c.id ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $anulaciones = q(
        $conexion,
        "SELECT o.id, o.created, o.usuario,
                COALESCE(NULLIF(u.nombre, ''), CONCAT('Usuario #', o.usuario)) AS usuario_nombre,
                o.deshacer_solicitado_por, o.deshacer_solicitado_en,
                CAST(COALESCE(o.total_price, 0) AS DECIMAL(18,2)) AS usd
         FROM orden o
         LEFT JOIN usuarios u ON u.id = o.usuario AND u.bss_id = o.bss_id
         WHERE o.bss_id = ? AND o.id_sucursal = ? AND o.created >= ? AND o.created <= ?
           AND o.deshacer_pendiente = 1
         ORDER BY o.created ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $filaUlt = q($conexion, "SELECT MAX(created) AS ultima FROM orden WHERE bss_id = ? AND id_sucursal = ?", 'ii', [$bssId, $sucursalId]);
    $diagnostico['ultima_venta'] = (string) ($filaUlt[0]['ultima'] ?? '');

    $diagnostico['estados'] = q(
        $conexion,
        "SELECT status, COUNT(*) AS total FROM orden
         WHERE bss_id = ? AND id_sucursal = ? AND created >= ? AND created <= ?
         GROUP BY status ORDER BY status ASC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    $diagnostico['huerfanas'] = q(
        $conexion,
        "SELECT oa.product_id, COUNT(*) AS lineas,
                COALESCE(SUM(oa.quantity), 0) AS cantidad,
                COALESCE(SUM(oa.quantity * CAST(COALESCE(oa.precio_venta_dolar, 0) AS DECIMAL(18,4))), 0) AS usd
         FROM orden_articulos oa
         INNER JOIN orden o ON o.id = oa.order_id AND o.bss_id = oa.bss_id
         LEFT JOIN productos p ON p.id = oa.product_id AND p.bss_id = oa.bss_id
         WHERE o.bss_id = ? AND o.id_sucursal = ? AND o.created >= ? AND o.created <= ?
           AND o.status IN (1, 2, 4) AND p.id IS NULL
         GROUP BY oa.product_id
         ORDER BY usd DESC",
        'iiss',
        [$bssId, $sucursalId, $desde, $hasta]
    );

    // Filtra movimientos por producto de carne (id o nombre histórico).
    $esCarneMov = static function (array $fila) use ($idsCarne): bool {
        return in_array((int) ($fila['producto_id'] ?? $fila['id_producto'] ?? 0), $idsCarne, true)
            || es_nombre_carne((string) ($fila['producto_nombre'] ?? $fila['producto'] ?? ''));
    };

    $movAsignaciones = array_values(array_filter($movAsignaciones, $esCarneMov));
    $movAjustes = array_values(array_filter($movAjustes, $esCarneMov));
    $movTraslados = array_values(array_filter($movTraslados, $esCarneMov));
    $comprasCarne = array_values(array_filter($comprasPeriodo, static function (array $fila): bool {
        return es_nombre_carne((string) ($fila['producto'] ?? ''));
    }));
} catch (Throwable $ex) {
    $error = $error ?: $ex->getMessage();
}

/* ── Conciliación de inventario ─────────────────────────────────────────── */

$stockTotal = 0.0;
foreach ($stockActual as $fila) {
    $stockTotal += (float) $fila['stock'];
}

$entradasInv = ['compras' => 0.0, 'ajustes' => 0.0, 'traslados' => 0.0, 'asignaciones' => 0.0];
$salidasInv = ['ajustes' => 0.0, 'traslados' => 0.0, 'asignaciones' => 0.0];

foreach ($movAjustes as $fila) {
    if (($fila['direccion'] ?? '') === 'ENTRADA') {
        $entradasInv['ajustes'] += (float) $fila['cantidad'];
    } else {
        $salidasInv['ajustes'] += (float) $fila['cantidad'];
    }
}

foreach ($movTraslados as $fila) {
    $origen = (int) $fila['sucursal_origen'];
    $destino = (int) $fila['sucursal_destino'];
    if ($origen === $sucursalId && $destino !== $sucursalId) {
        $salidasInv['traslados'] += (float) $fila['cantidad'];
    } elseif ($destino === $sucursalId && $origen !== $sucursalId) {
        $entradasInv['traslados'] += (float) $fila['cantidad'];
    }
}

foreach ($movAsignaciones as $fila) {
    $origen = (int) $fila['sucursal_origen'];
    $destino = (int) $fila['sucursal_destino'];
    if ($origen === $sucursalId && $destino !== $sucursalId) {
        $salidasInv['asignaciones'] += (float) $fila['cantidad'];
    } elseif ($destino === $sucursalId && $origen !== $sucursalId) {
        $entradasInv['asignaciones'] += (float) $fila['cantidad'];
    }
}

foreach ($comprasCarne as $fila) {
    $entradasInv['compras'] += (float) $fila['cantidad'];
}

$totalEntradas = $stockInicial + array_sum($entradasInv);
$totalSalidas = $total['kg'] + array_sum($salidasInv);
$stockEsperado = $totalEntradas - $totalSalidas;
$faltante = $stockEsperado - $stockTotal;
$hayBaseInventario = ($stockInicial > 0.0001) || (array_sum($entradasInv) > 0.0001);
$costoPromedio = $total['kg'] > 0 ? $total['costo'] / $total['kg'] : 0.0;
$valorFaltante = $faltante * $costoPromedio;

$creditosPendientesUsd = 0.0;
$creditosPagadosUsd = 0.0;
foreach ($creditos as $fila) {
    if ((int) $fila['estado'] === 1) {
        $creditosPagadosUsd += (float) $fila['usd'];
    } else {
        $creditosPendientesUsd += (float) $fila['usd'];
    }
}

$abonosTotales = ['BS' => 0.0, 'USD' => 0.0, 'COP' => 0.0];
foreach ($abonos as $fila) {
    $moneda = strtoupper(trim((string) $fila['moneda']));
    if (!isset($abonosTotales[$moneda])) {
        $abonosTotales[$moneda] = 0.0;
    }
    $abonosTotales[$moneda] += (float) $fila['monto'];
}

/* ── Exportación CSV ────────────────────────────────────────────────────── */

if (par('export', '') === 'csv') {
    if ($error !== '') {
        if (!$ES_CLI) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="error_auditoria.csv"');
        }
        echo "\xEF\xBB\xBF" . "Error;detalle\n\"Error\";\"" . str_replace('"', '""', $error) . "\"\n";
        exit;
    }
    if (!$ES_CLI) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="auditoria_carne_' . $sucursalId . '_' . date('Ymd_His') . '.csv"');
        header('Cache-Control: max-age=0');
    }
    $salida = fopen('php://output', 'w');
    fwrite($salida, "\xEF\xBB\xBF");
    fputcsv($salida, [
        'Fecha', 'Orden', 'ID pedido', 'Cliente', 'Cédula', 'Usuario',
        'Producto', 'Unidad', 'Cantidad', 'Costo unitario USD',
        'Precio USD', 'Total USD', 'Precio Bs', 'Total Bs',
        'Tipo de venta', 'Forma de pago', 'Descuento %', 'Estado crédito',
    ], ';');
    foreach ($filasDetalle as $fila) {
        fputcsv($salida, [
            $fila['created'],
            $fila['orden_id'],
            $fila['id_pedido'],
            $fila['es_credito'] ? ($fila['credito_cliente'] ?: $fila['cliente']) : $fila['cliente'],
            $fila['credito_cedula'],
            $fila['usuario_nombre'],
            $fila['producto'],
            $fila['unidad'],
            number_format($fila['cantidad'], 4, '.', ''),
            number_format($fila['costo_unit'], 4, '.', ''),
            number_format($fila['precio_usd'], 4, '.', ''),
            number_format($fila['usd'], 2, '.', ''),
            number_format($fila['precio_bs'], 4, '.', ''),
            number_format($fila['bs'], 2, '.', ''),
            tipo_venta((int) $fila['status']),
            tipo_pago((int) $fila['tipoPago']),
            number_format($fila['descuento_factor'] < 1 ? (1 - $fila['descuento_factor']) * 100 : 0, 2, '.', ''),
            (int) $fila['status'] === 2 ? ((int) $fila['credito_estado'] === 1 ? 'Pagado' : 'Pendiente') : '',
        ], ';');
    }
    fputcsv($salida, [
        'TOTAL', '', '', '', '', '', '', '',
        number_format($total['kg'], 4, '.', ''), '',
        '', number_format($total['usd'], 2, '.', ''),
        '', number_format($total['bs'], 2, '.', ''),
        '', '', '', '',
    ], ';');
    fclose($salida);
    exit;
}

/* ── Datos de la vista ──────────────────────────────────────────────────── */

$nombreNegocio = (string) ($negocio['nombre_visible'] ?? $negocio['nombre'] ?? '');
$nombreSucursal = (string) ($sucursal['nombre'] ?? '');
$urlScript = basename(__FILE__);
$qs = [
    'desde' => $desde,
    'hasta' => $hasta,
    'sucursal' => $sucursalId,
    'stock_inicial' => $stockInicial,
    'export' => 'csv',
];
if ($claveRecibida !== '') {
    $qs['clave'] = $claveRecibida;
}
if (par('bss', '') !== '') {
    $qs['bss'] = par('bss', '');
}
$urlCsv = $urlScript . '?' . http_build_query($qs);

$dias = [];
foreach (array_unique(array_merge(array_keys($totDia), array_column($negocioDia, 'fecha'))) as $dia) {
    $dias[] = (string) $dia;
}
sort($dias);

$negocioDiaMap = [];
foreach ($negocioDia as $fila) {
    $negocioDiaMap[(string) $fila['fecha']] = $fila;
}
$negocioUsuarioMap = [];
foreach ($negocioUsuario as $fila) {
    $negocioUsuarioMap[(int) $fila['usuario']] = $fila;
}

$huerfanasTotal = 0.0;
foreach ($diagnostico['huerfanas'] as $fila) {
    $huerfanasTotal += (float) $fila['usd'];
}

// Los huesos están en la misma categoría; se informan aparte para no inflar la carne.
$kgSinHuesos = 0.0;
foreach ($filasDetalle as $fila) {
    if (strpos(mb_strtolower((string) $fila['producto']), 'hueso') === false) {
        $kgSinHuesos += (float) $fila['cantidad'];
    }
}

?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Auditoría carne de res — <?= e($nombreSucursal) ?></title>
<style>
    :root { --verde: #1a7f4b; --rojo: #b91c1c; --tinta: #111827; --gris: #6b7280; --linea: #e5e7eb; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #f3f4f6; color: var(--tinta); font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; font-size: 13px; }
    .wrap { max-width: 1240px; margin: 0 auto; padding: 18px 16px 48px; }
    .top { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
    .top h1 { font-size: 20px; margin: 0; }
    .top .sub { color: var(--gris); font-size: 12px; margin-top: 3px; }
    .btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--linea); background: #fff; color: var(--tinta); text-decoration: none; border-radius: 8px; padding: 8px 12px; font-weight: 600; font-size: 12px; }
    .btn.primary { background: var(--verde); border-color: var(--verde); color: #fff; }
    .card { background: #fff; border: 1px solid var(--linea); border-radius: 12px; padding: 16px; margin-bottom: 14px; }
    .card h2 { font-size: 14px; margin: 0 0 12px; display: flex; align-items: center; gap: 8px; }
    .card h2 small { font-weight: 400; color: var(--gris); font-size: 11px; }
    .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; }
    .kpi { border: 1px solid var(--linea); border-radius: 10px; padding: 10px 12px; background: #fafafa; }
    .kpi span { display: block; font-size: 10px; text-transform: uppercase; letter-spacing: .06em; color: var(--gris); font-weight: 700; }
    .kpi strong { display: block; font-size: 20px; margin-top: 3px; }
    .kpi small { color: var(--gris); font-size: 11px; }
    .alerta { border-radius: 10px; padding: 12px 14px; margin-bottom: 10px; border: 1px solid; }
    .alerta.rojo { background: #fef2f2; border-color: #fecaca; color: #7f1d1d; }
    .alerta.ambar { background: #fffbeb; border-color: #fde68a; color: #78350f; }
    .alerta.verde { background: #f0fdf4; border-color: #bbf7d0; color: #14532d; }
    .alerta.info { background: #eff6ff; border-color: #bfdbfe; color: #1e3a8a; }
    .alerta strong { display: block; margin-bottom: 2px; }
    .tw { overflow-x: auto; border: 1px solid var(--linea); border-radius: 8px; }
    table { width: 100%; border-collapse: collapse; min-width: 640px; }
    th, td { padding: 7px 9px; border-bottom: 1px solid #f0f1f3; text-align: left; white-space: nowrap; }
    th { background: #f9fafb; font-size: 10px; text-transform: uppercase; letter-spacing: .05em; color: var(--gris); }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    tbody tr:hover td { background: #f9fafb; }
    tr.total td { background: #f0fdf4; font-weight: 700; border-top: 2px solid #bbf7d0; }
    td.vacio { text-align: center; color: var(--gris); padding: 18px; }
    .form { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; }
    .form label { display: block; font-size: 10px; text-transform: uppercase; letter-spacing: .05em; color: var(--gris); font-weight: 700; margin-bottom: 4px; }
    .form input, .form select { border: 1px solid #d1d5db; border-radius: 8px; padding: 8px 10px; font-size: 13px; background: #fff; }
    .nota { font-size: 11px; color: var(--gris); line-height: 1.55; }
    .nota b { color: var(--tinta); }
    .badge { display: inline-block; padding: 1px 7px; border-radius: 99px; font-size: 10px; font-weight: 700; }
    .badge.pend { background: #fef3c7; color: #92400e; }
    .badge.pag { background: #dcfce7; color: #166534; }
    .badge.cr { background: #dbeafe; color: #1e40af; }
    details summary { cursor: pointer; color: var(--verde); font-weight: 600; font-size: 12px; }
    @media print {
        body { background: #fff; font-size: 10px; }
        .wrap { max-width: none; padding: 0; }
        .no-print { display: none !important; }
        .card { border: 0; padding: 4px 0; margin: 0 0 10px; page-break-inside: avoid; }
        .tw { overflow: visible; border: 0; }
        table { min-width: 0; }
        th, td { padding: 4px 5px; }
        .kpi { padding: 6px 8px; }
        .kpi strong { font-size: 14px; }
    }
</style>
</head>
<body>
<div class="wrap">

<?php if ($error): ?>
    <div class="card">
        <h1>Informe de auditoría — carne de res</h1>
        <div class="alerta rojo"><strong>No se pudo generar el informe</strong><?= e($error) ?></div>
        <p class="nota">Sucursales disponibles:
            <?php foreach ($sucursales as $suc): ?>
                <br>· <?= e($suc['nombre']) ?> (id <?= (int) $suc['id'] ?>)
            <?php endforeach; ?>
        </p>
    </div>
</div>
</body>
</html>
<?php exit; endif; ?>

<div class="top">
    <div>
        <h1>Auditoría de carne de res</h1>
        <div class="sub">
            <?= e($nombreNegocio) ?> · <?= e($nombreSucursal) ?> · del
            <?= e(date('d/m/Y h:i A', strtotime($desde))) ?> al <?= e(date('d/m/Y h:i A', strtotime($hasta))) ?>
        </div>
    </div>
    <div class="no-print">
        <a class="btn" href="index.php">Volver al POS</a>
        <a class="btn primary" href="<?= e($urlCsv) ?>">Descargar detalle (CSV)</a>
        <button class="btn" type="button" onclick="window.print()">Imprimir / PDF</button>
    </div>
</div>

<?php if (!$ES_CLI): ?>
<div class="card no-print">
    <h2>Parámetros del informe</h2>
    <form class="form" method="get" action="<?= e($urlScript) ?>">
        <?php if ($claveRecibida !== ''): ?>
            <input type="hidden" name="clave" value="<?= e($claveRecibida) ?>">
        <?php endif; ?>
        <?php if (par('bss', '') !== ''): ?>
            <input type="hidden" name="bss" value="<?= e(par('bss', '')) ?>">
        <?php endif; ?>
        <div>
            <label for="f-sucursal">Sucursal</label>
            <select id="f-sucursal" name="sucursal">
                <?php foreach ($sucursales as $suc): ?>
                    <option value="<?= (int) $suc['id'] ?>" <?= (int) $suc['id'] === $sucursalId ? 'selected' : '' ?>>
                        <?= e($suc['nombre']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="f-desde">Desde</label>
            <input id="f-desde" type="datetime-local" name="desde" value="<?= e(date('Y-m-d\TH:i', strtotime($desde))) ?>">
        </div>
        <div>
            <label for="f-hasta">Hasta</label>
            <input id="f-hasta" type="datetime-local" name="hasta" value="<?= e(date('Y-m-d\TH:i', strtotime($hasta))) ?>">
        </div>
        <div>
            <label for="f-stock">Stock inicial (kg)</label>
            <input id="f-stock" type="number" step="0.001" name="stock_inicial" value="<?= e($stockInicial) ?>" title="Conteo físico de carne al momento indicado en Desde">
        </div>
        <div><button class="btn primary" type="submit">Generar informe</button></div>
    </form>
</div>
<?php endif; ?>

<?php
$alertas = [];

if ($total['tickets'] === 0) {
    $alertas[] = ['ambar', 'No hay ventas de carne en el período',
        'No se encontraron líneas vendidas de los ' . count($idsCarne) . ' productos de carne seleccionados. '
        . 'Última venta registrada en esta sucursal: '
        . ($diagnostico['ultima_venta'] ? e(date('d/m/Y h:i A', strtotime($diagnostico['ultima_venta']))) : 'sin ventas')
        . '. Verifica que estés apuntando a la base de datos correcta.'];
}

if (!$hayBaseInventario) {
    $alertas[] = ['info', 'Faltante no calculable con los datos del período',
        'No hay stock inicial ni entradas registradas (compras, asignaciones o traslados) dentro del rango. '
        . 'El stock actual es ' . kg($stockTotal) . ' kg. Indica el stock inicial en el formulario '
        . 'o amplía el rango para incluir las entradas y así calcular el faltante.'];
} elseif ($faltante > 0.05) {
    $alertas[] = ['rojo', 'Faltante de inventario: ' . kg($faltante) . ' kg',
        'Con stock inicial ' . kg($stockInicial) . ' kg, el stock esperado era ' . kg($stockEsperado)
        . ' kg y el stock actual registrado es ' . kg($stockTotal) . ' kg. '
        . 'Valor estimado del faltante al costo promedio: ' . usd($valorFaltante) . '.'];
} elseif ($faltante < -0.05) {
    $alertas[] = ['verde', 'Sobrante de inventario: ' . kg(abs($faltante)) . ' kg',
        'El stock actual registrado supera en ' . kg(abs($faltante)) . ' kg al esperado. '
        . 'Puede deberse a un stock inicial distinto de cero o a movimientos no registrados.'];
} else {
    $alertas[] = ['verde', 'Inventario conciliado',
        'Con los movimientos registrados y el stock inicial indicado no hay diferencia de inventario.'];
}

if ($huerfanasTotal > 0) {
    $alertas[] = ['ambar', 'Ventas con producto eliminado',
        'Hay ' . count($diagnostico['huerfanas']) . ' producto(s) que ya no existen en el catálogo y suman '
        . usd($huerfanasTotal) . '. Esas líneas no se pueden clasificar como carne; revisa el detalle al final.'];
}

if ($anulaciones) {
    $alertas[] = ['ambar', count($anulaciones) . ' venta(s) con anulación pendiente',
        'Órdenes marcadas con "deshacer pendiente" en el período. Revisa quién las solicitó en la sección de anulaciones.'];
}

if ($creditosPendientesUsd > 0) {
    $alertas[] = ['info', 'Crédito pendiente por cobrar: ' . usd($creditosPendientesUsd),
        'Los abonos registrados en el período suman ' . usd($abonosTotales['USD'] ?? 0)
        . ' y Bs ' . nf($abonosTotales['BS'] ?? 0) . '. El detalle está más abajo.'];
}
?>

<div class="card">
    <h2>Resumen del período</h2>
    <?php foreach ($alertas as $alerta): ?>
        <div class="alerta <?= e($alerta[0]) ?>"><strong><?= e($alerta[1]) ?></strong><?= e($alerta[2]) ?></div>
    <?php endforeach; ?>

    <div class="kpis">
        <div class="kpi"><span>Carne vendida</span><strong><?= kg($total['kg']) ?> kg</strong><small><?= (int) $total['tickets'] ?> tickets · sin huesos <?= kg($kgSinHuesos) ?> kg</small></div>
        <div class="kpi"><span>Dinero generado (USD)</span><strong><?= usd($total['usd']) ?></strong><small>Contado <?= usd($total['contado_usd']) ?> · Crédito <?= usd($total['credito_usd']) ?></small></div>
        <div class="kpi"><span>Dinero generado (Bs)</span><strong><?= nf($total['bs']) ?> Bs</strong><small>Referencia al precio de venta</small></div>
        <div class="kpi"><span>Costo de la carne</span><strong><?= usd($total['costo']) ?></strong><small>Utilidad <?= usd($total['utilidad']) ?></small></div>
        <div class="kpi"><span>Stock actual</span><strong><?= kg($stockTotal) ?> kg</strong><small><?= count($stockActual) ?> productos con fila de stock</small></div>
        <div class="kpi"><span>Faltante no justificado</span><strong style="color:<?= !$hayBaseInventario ? 'var(--gris)' : ($faltante > 0.05 ? 'var(--rojo)' : 'var(--verde)') ?>"><?= $hayBaseInventario ? kg($faltante) . ' kg' : 'N/D' ?></strong><small><?= $hayBaseInventario ? usd($valorFaltante) . ' al costo promedio' : 'Falta stock inicial o entradas' ?></small></div>
    </div>
</div>

<div class="card">
    <h2>Conciliación de inventario <small>ventas + movimientos + stock actual</small></h2>
    <div class="tw"><table>
        <thead><tr><th>Concepto</th><th class="num">Kg</th><th>Origen del dato</th></tr></thead>
        <tbody>
            <tr><td>Stock inicial declarado</td><td class="num"><?= kg($stockInicial) ?></td><td class="nota">Parámetro del informe (por defecto 0)</td></tr>
            <tr><td>Compras identificadas</td><td class="num"><?= kg($entradasInv['compras']) ?></td><td class="nota">Tabla compras, coincidencia por nombre de producto</td></tr>
            <tr><td>Asignaciones recibidas</td><td class="num"><?= kg($entradasInv['asignaciones']) ?></td><td class="nota">Asignaciones aplicadas con destino esta sucursal</td></tr>
            <tr><td>Traslados recibidos</td><td class="num"><?= kg($entradasInv['traslados']) ?></td><td class="nota">stock_traslados con destino esta sucursal</td></tr>
            <tr><td>Ajustes de entrada</td><td class="num"><?= kg($entradasInv['ajustes']) ?></td><td class="nota">stock_ajustes con dirección ENTRADA</td></tr>
            <tr class="total"><td>Total entradas</td><td class="num"><?= kg($totalEntradas) ?></td><td class="nota">Incluye el stock inicial</td></tr>
            <tr><td>Ventas de carne</td><td class="num"><?= kg($total['kg']) ?></td><td class="nota">Órdenes válidas del período</td></tr>
            <tr><td>Asignaciones enviadas</td><td class="num"><?= kg($salidasInv['asignaciones']) ?></td><td class="nota">Asignaciones aplicadas con origen esta sucursal</td></tr>
            <tr><td>Traslados enviados</td><td class="num"><?= kg($salidasInv['traslados']) ?></td><td class="nota">stock_traslados con origen esta sucursal</td></tr>
            <tr><td>Mermas y ajustes de salida</td><td class="num"><?= kg($salidasInv['ajustes']) ?></td><td class="nota">stock_ajustes con dirección SALIDA</td></tr>
            <tr class="total"><td>Total salidas</td><td class="num"><?= kg($totalSalidas) ?></td><td class="nota">Ventas + movimientos de salida</td></tr>
            <tr><td>Stock esperado</td><td class="num"><?= kg($stockEsperado) ?></td><td class="nota">Entradas − salidas</td></tr>
            <tr><td>Stock actual registrado</td><td class="num"><?= kg($stockTotal) ?></td><td class="nota">Tabla stock de esta sucursal</td></tr>
            <tr class="total"><td>Diferencia (faltante si es positiva)</td><td class="num" style="color:<?= !$hayBaseInventario ? 'var(--gris)' : ($faltante > 0.05 ? 'var(--rojo)' : 'var(--verde)') ?>"><?= $hayBaseInventario ? kg($faltante) : 'N/D' ?></td><td class="nota"><?= $hayBaseInventario ? 'Stock esperado − stock actual' : 'Falta stock inicial o entradas en el período' ?></td></tr>
        </tbody>
    </table></div>
    <p class="nota" style="margin:10px 0 0">
        <b>Fórmula:</b> stock esperado = stock inicial + compras + asignaciones recibidas + traslados recibidos + ajustes de entrada − ventas − asignaciones enviadas − traslados enviados − mermas. El faltante es lo que falta para cuadrar contra el stock actual.
        Las compras se identifican por el nombre escrito en la compra (la tabla no guarda el id del producto) y las asignaciones/traslados por id o nombre histórico.
    </p>
</div>

<div class="card">
    <h2>Ventas de carne por día</h2>
    <?php
    $filas = [];
    foreach ($dias as $dia) {
        $d = $totDia[$dia] ?? ['kg' => 0, 'usd' => 0, 'bs' => 0, 'costo' => 0, 'credito' => 0, 'tickets' => []];
        $n = $negocioDiaMap[$dia] ?? ['usd' => 0, 'tickets' => 0, 'credito_usd' => 0];
        $filas[] = [
            e(date('d/m/Y', strtotime($dia))),
            (int) count($d['tickets']),
            kg($d['kg']),
            usd($d['usd']),
            nf($d['bs']) . ' Bs',
            usd($d['credito']),
            usd($d['usd'] - $d['costo']),
            usd($n['usd']),
            (int) $n['tickets'],
        ];
    }
    echo tabla(
        ['Fecha', 'Tickets carne', 'Kg carne', 'USD carne', 'Bs carne', 'USD a crédito', 'Utilidad USD', 'USD total sucursal', 'Tickets sucursal'],
        $filas,
        ['TOTAL', (int) $total['tickets'], kg($total['kg']), usd($total['usd']), nf($total['bs']) . ' Bs', usd($total['credito_usd']), usd($total['utilidad']), usd(array_sum(array_column($negocioDia, 'usd'))), array_sum(array_column($negocioDia, 'tickets'))],
        [1, 2, 3, 4, 5, 6, 7, 8]
    );
    ?>
</div>

<div class="card">
    <h2>Ventas de carne por usuario</h2>
    <?php
    $filas = [];
    uasort($totUsuario, static function ($a, $b) {
        return $b['kg'] <=> $a['kg'];
    });
    foreach ($totUsuario as $usuarioKey => $d) {
        $n = $negocioUsuarioMap[$usuarioKey] ?? ['usd' => 0, 'tickets' => 0, 'credito_usd' => 0];
        $filas[] = [
            e($d['nombre']),
            (int) count($d['tickets']),
            kg($d['kg']),
            usd($d['usd']),
            ($total['kg'] > 0 ? nf($d['kg'] / $total['kg'] * 100, 1) : '0,0') . ' %',
            usd($d['credito']),
            usd($d['usd'] - $d['costo']),
            usd($n['usd']),
            (int) $n['tickets'],
        ];
    }
    echo tabla(
        ['Usuario', 'Tickets carne', 'Kg carne', 'USD carne', '% del total', 'USD a crédito', 'Utilidad USD', 'USD total sucursal', 'Tickets sucursal'],
        $filas,
        ['TOTAL', (int) $total['tickets'], kg($total['kg']), usd($total['usd']), '100 %', usd($total['credito_usd']), usd($total['utilidad']), usd(array_sum(array_column($negocioUsuario, 'usd'))), array_sum(array_column($negocioUsuario, 'tickets'))],
        [1, 2, 3, 4, 5, 6, 7, 8]
    );
    ?>
    <p class="nota" style="margin:8px 0 0">El total de la sucursal incluye todos los productos, no solo carne. Sirve para comparar la participación de cada cajero.</p>
</div>

<div class="card">
    <h2>Ventas de carne por producto</h2>
    <?php
    $filas = [];
    uasort($totProducto, static function ($a, $b) {
        return $b['kg'] <=> $a['kg'];
    });
    foreach ($totProducto as $productoKey => $d) {
        $margen = $d['usd'] > 0 ? ($d['usd'] - $d['costo']) / $d['usd'] * 100 : 0;
        $filas[] = [
            e($d['nombre']) . ' <span class="nota">#' . (int) $productoKey . '</span>',
            e($d['unidad'] ?: '—'),
            kg($d['kg']),
            (int) count($d['tickets']),
            usd($d['usd']),
            nf($d['bs']) . ' Bs',
            usd($d['costo']),
            usd($d['usd'] - $d['costo']),
            nf($margen, 1) . ' %',
        ];
    }
    echo tabla(
        ['Producto', 'Unidad', 'Cantidad / kg', 'Tickets', 'USD', 'Bs', 'Costo USD', 'Utilidad USD', 'Margen'],
        $filas,
        ['TOTAL', '', kg($total['kg']), (int) $total['tickets'], usd($total['usd']), nf($total['bs']) . ' Bs', usd($total['costo']), usd($total['utilidad']), ''],
        [2, 3, 4, 5, 6, 7, 8]
    );
    ?>
    <details style="margin-top:10px">
        <summary>Productos incluidos en la auditoría (<?= count($idsCarne) ?>)</summary>
        <p class="nota">
            <?php
            $nombres = [];
            foreach ($idsCarne as $id) {
                $nombres[] = e($mapaProductos[$id]['nombre'] ?? ('#' . $id)) . ' (#' . (int) $id . ')';
            }
            echo implode(' · ', $nombres);
            ?>
        </p>
        <p class="nota">Criterio: categoría 21 "Carne de res" + productos hijos enlazados + nombres "carne de res", "carne molida" o "res en canal".</p>
    </details>
</div>

<div class="card">
    <h2>Créditos del período <small><?= count($creditos) ?> crédito(s)</small></h2>
    <?php
    $filas = [];
    foreach ($creditos as $fila) {
        $abonado = isset($creditosCarne[(int) $fila['orden_id']]);
        $filas[] = [
            e(date('d/m/Y', strtotime((string) $fila['created']))),
            '#' . (int) $fila['orden_id'],
            e($fila['cliente'] ?: '—'),
            e($fila['cedula'] ?: '—'),
            e($fila['usuario_nombre']),
            $abonado ? 'Sí' : 'No',
            usd($fila['usd']),
            nf($fila['bs']) . ' Bs',
            (int) $fila['estado'] === 1 ? '<span class="badge pag">Pagado</span>' : '<span class="badge pend">Pendiente</span>',
            e($fila['fecha_limite'] ?: '—'),
        ];
    }
    echo tabla(
        ['Fecha', 'Orden', 'Cliente', 'Cédula', 'Usuario', '¿Incluye carne?', 'USD crédito', 'Bs crédito', 'Estado', 'Límite'],
        $filas,
        ['TOTAL', '', '', '', '', '', usd(array_sum(array_column($creditos, 'usd'))), nf(array_sum(array_column($creditos, 'bs'))) . ' Bs', 'Pendiente ' . usd($creditosPendientesUsd), ''],
        [6, 7]
    );
    ?>
    <h2 style="margin-top:18px">Abonos registrados <small>pagos de créditos</small></h2>
    <?php
    $filas = [];
    foreach ($abonos as $fila) {
        $filas[] = [
            e(date('d/m/Y h:i A', strtotime((string) $fila['fecha']))),
            e($fila['cliente'] ?: '—'),
            e(strtoupper((string) $fila['moneda'])),
            nf((float) $fila['monto']),
        ];
    }
    echo tabla(
        ['Fecha', 'Cliente', 'Moneda', 'Monto'],
        $filas,
        ['TOTAL', '', '', 'Bs ' . nf($abonosTotales['BS'] ?? 0) . ' · USD ' . nf($abonosTotales['USD'] ?? 0) . ' · COP ' . nf($abonosTotales['COP'] ?? 0)],
        [3]
    );
    ?>
</div>

<div class="card">
    <h2>Detalle de ventas de carne <small><?= count($filasDetalle) ?> línea(s)</small></h2>
    <?php
    $limite = 3000;
    $filas = [];
    foreach (array_slice($filasDetalle, 0, $limite) as $fila) {
        $cliente = $fila['es_credito'] ? ($fila['credito_cliente'] ?: $fila['cliente']) : $fila['cliente'];
        $filas[] = [
            e(date('d/m/Y h:i A', strtotime((string) $fila['created']))),
            '#' . (int) $fila['orden_id'],
            e($cliente ?: '—') . ($fila['credito_cedula'] ? ' / ' . e($fila['credito_cedula']) : ''),
            e($fila['usuario_nombre']),
            e($fila['producto']),
            e(tipo_venta((int) $fila['status'])) . ' · ' . e(tipo_pago((int) $fila['tipoPago'])),
            kg($fila['cantidad']),
            usd($fila['precio_usd']),
            usd($fila['usd']),
            nf($fila['bs']) . ' Bs',
        ];
    }
    echo tabla(
        ['Fecha', 'Orden', 'Cliente / cédula', 'Usuario', 'Producto', 'Tipo · pago', 'Cantidad / kg', 'Precio USD', 'Total USD', 'Total Bs'],
        $filas,
        ['TOTAL', '', '', '', '', '', kg($total['kg']), '', usd($total['usd']), nf($total['bs']) . ' Bs'],
        [6, 7, 8, 9]
    );
    if (count($filasDetalle) > $limite) {
        echo '<p class="nota">Se muestran las primeras ' . $limite . ' líneas. El CSV incluye todas.</p>';
    }
    ?>
</div>

<div class="card">
    <h2>Movimientos de inventario de carne <small>asignaciones, ajustes, traslados y compras</small></h2>
    <?php
    $filas = [];
    foreach ($movAsignaciones as $fila) {
        $entrada = (int) $fila['sucursal_destino'] === $sucursalId;
        $filas[] = [
            e(date('d/m/Y', strtotime((string) $fila['fecha']))),
            'Asignación ' . e($fila['numero_documento'] ?: ('#' . $fila['id'])),
            e($fila['producto_nombre']),
            kg($fila['cantidad']),
            ($entrada ? 'Entrada' : 'Salida') . ' (' . (int) $fila['sucursal_origen'] . '→' . (int) $fila['sucursal_destino'] . ')',
            usd($fila['subtotal']),
        ];
    }
    foreach ($movAjustes as $fila) {
        $filas[] = [
            e(date('d/m/Y', strtotime((string) $fila['fecha']))),
            'Ajuste ' . e($fila['tipo'] . ' · ' . $fila['motivo']),
            e($fila['producto_nombre']),
            kg($fila['cantidad']),
            e($fila['direccion']) . ' · ' . e($fila['razon']),
            usd($fila['monto_usd']),
        ];
    }
    foreach ($movTraslados as $fila) {
        $entrada = (int) $fila['sucursal_destino'] === $sucursalId;
        $filas[] = [
            e(date('d/m/Y h:i A', strtotime((string) $fila['created_at']))),
            'Traslado #' . (int) $fila['id'],
            e($fila['producto_nombre']),
            kg($fila['cantidad']),
            ($entrada ? 'Entrada' : 'Salida') . ' (' . (int) $fila['sucursal_origen'] . '→' . (int) $fila['sucursal_destino'] . ')',
            '',
        ];
    }
    foreach ($comprasCarne as $fila) {
        $filas[] = [
            e(date('d/m/Y h:i A', strtotime((string) $fila['created_at']))),
            'Compra #' . (int) $fila['id'] . ($fila['cod'] ? ' · ' . e($fila['cod']) : ''),
            e($fila['producto']),
            kg((float) $fila['cantidad']),
            'Entrada por compra',
            usd((float) $fila['cantidad'] * (float) $fila['precio']),
        ];
    }
    echo tabla(
        ['Fecha', 'Documento', 'Producto', 'Cantidad / kg', 'Movimiento', 'Valor USD'],
        $filas,
        null,
        [3, 5]
    );
    ?>
</div>

<?php if ($anulaciones): ?>
<div class="card">
    <h2>Anulaciones pendientes</h2>
    <?php
    $filas = [];
    foreach ($anulaciones as $fila) {
        $filas[] = [
            e(date('d/m/Y h:i A', strtotime((string) $fila['created']))),
            '#' . (int) $fila['id'],
            e($fila['usuario_nombre']),
            $fila['deshacer_solicitado_por'] ? 'Usuario #' . (int) $fila['deshacer_solicitado_por'] : '—',
            $fila['deshacer_solicitado_en'] ? e(date('d/m/Y h:i A', strtotime((string) $fila['deshacer_solicitado_en']))) : '—',
            usd($fila['usd']),
        ];
    }
    echo tabla(['Fecha', 'Orden', 'Cajero', 'Solicitada por', 'Fecha solicitud', 'Total USD'], $filas, null, [5]);
    ?>
</div>
<?php endif; ?>

<div class="card">
    <h2>Diagnóstico de datos</h2>
    <p class="nota">
        <b>Última venta de la sucursal:</b>
        <?= $diagnostico['ultima_venta'] ? e(date('d/m/Y h:i A', strtotime($diagnostico['ultima_venta']))) : 'sin ventas' ?><br>
        <b>Órdenes por estado en el período:</b>
        <?php if (!$diagnostico['estados']): ?>
            ninguna
        <?php else: ?>
            <?php foreach ($diagnostico['estados'] as $fila): ?>
                estado <?= (int) $fila['status'] ?> (<?= e(tipo_venta((int) $fila['status'])) ?>): <?= (int) $fila['total'] ?> ·
            <?php endforeach; ?>
        <?php endif; ?>
    </p>
    <?php if ($diagnostico['huerfanas']): ?>
        <p class="nota"><b>Líneas con producto eliminado del catálogo</b> (no se pueden clasificar como carne):</p>
        <?php
        $filas = [];
        foreach ($diagnostico['huerfanas'] as $fila) {
            $filas[] = ['#' . (int) $fila['product_id'], (int) $fila['lineas'], kg($fila['cantidad']), usd($fila['usd'])];
        }
        echo tabla(['ID producto', 'Líneas', 'Cantidad', 'USD'], $filas, null, [1, 2, 3]);
        ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Notas y criterios del informe</h2>
    <p class="nota">
        <b>Alcance:</b> <?= e($nombreSucursal) ?>, ventas de carne de res (categoría 21, hijos y nombres equivalentes).<br>
        <b>Estados incluidos:</b> 1 contado, 2 crédito, 4 al mayor. En las ventas al mayor se aplica el descuento guardado en la orden.<br>
        <b>Cantidades:</b> se usa la cantidad registrada en cada línea de venta. En carnicería el POS guarda allí los kilos pesados aunque el producto esté marcado como UND; revisa la columna "Unidad" del detalle por producto.<br>
        <b>Dinero:</b> USD según precio de venta de la línea; Bs según el precio en bolívares guardado. El costo sale de la columna "precio" del artículo.<br>
        <b>Créditos:</b> se listan los créditos del período y los abonos registrados. Un crédito pagado tiene estado 1; pendiente, estado 2.<br>
        <b>Stock inicial:</b> debe ser el conteo físico de carne al momento exacto indicado en "Desde". Si se deja en 0 y el período no tiene entradas, el faltante se muestra como N/D para no dar una cifra falsa.<br>
        <b>Stock actual:</b> es el stock que tiene hoy la sucursal. Para auditar un período ya cerrado hay que usar el stock final de ese día, no el actual.<br>
        <b>Zona horaria:</b> <?= e(date_default_timezone_get()) ?>. Las asignaciones y los ajustes se registran por fecha, no por hora; las compras y traslados sí usan fecha y hora.<br>
        <b>Limitaciones:</b> una venta anulada se borra de la base y no aparece aquí; solo quedan las marcadas con anulación pendiente. Las compras no guardan id de producto y se identifican por nombre.
    </p>
</div>

<p class="nota" style="text-align:center">Generado el <?= e(date('d/m/Y h:i A')) ?> · <?= e($nombreNegocio) ?> · <?= e($nombreSucursal) ?></p>
</div>
</body>
</html>
