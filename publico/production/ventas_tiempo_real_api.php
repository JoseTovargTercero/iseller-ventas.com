<?php

/**
 * Endpoint JSON del módulo "Ventas en tiempo real".
 *
 * Devuelve las últimas ventas registradas (10, 15, 20 o 25) del negocio,
 * con sus productos, valor y nombre del cliente. El nivel 1 puede ver todas
 * las sucursales o filtrar por una; el nivel 2 solo ve su sucursal asignada.
 *
 * GET: limite=10|15|20|25, sucursal=<id opcional>
 *      firma=<md5> y espera=<0..15> para long polling (la petición espera
 *      hasta que cambie la firma o venza el tiempo indicado).
 */
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', '0');

require_once __DIR__ . '/../../configurar/configuracion.php';
require_once __DIR__ . '/../../configurar/session.php';
require_once __DIR__ . '/../../configurar/_ventas_tiempo_real.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

function vtr_responder(array $payload, int $codigo = 200): void
{
    http_response_code($codigo);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

/**
 * Firma estable del estado visible de las últimas ventas.
 * Permite detectar cambios (nueva venta, cambio de estado o edición) sin
 * volver a construir toda la respuesta en cada comprobación.
 */
function vtr_firma_desde_filas(array $filas, int $limite): string
{
    $partes = ['L' . $limite];
    foreach ($filas as $fila) {
        $partes[] = (int) ($fila['id'] ?? 0)
            . ':' . (int) ($fila['status'] ?? 0)
            . ':' . trim((string) ($fila['total_price'] ?? ''))
            . ':' . trim((string) ($fila['cliente'] ?? ''));
    }
    return md5(implode('|', $partes));
}

function vtr_firma_actual($conexion, int $bssId, int $sucursalId, int $limite): string
{
    $sql = "SELECT id, status, total_price, cliente
            FROM orden
            WHERE bss_id = ? AND status IN (1, 2, 4)";
    $tipos = 'i';
    $params = [$bssId];
    if ($sucursalId > 0) {
        $sql .= " AND id_sucursal = ?";
        $tipos .= 'i';
        $params[] = $sucursalId;
    }
    $sql .= " ORDER BY id DESC LIMIT ?";
    $tipos .= 'i';
    $params[] = $limite;

    $stmt = $conexion->prepare($sql);
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param($tipos, ...$params);
    if (!$stmt->execute()) {
        $stmt->close();
        return '';
    }
    $res = $stmt->get_result();
    $filas = [];
    while ($fila = $res->fetch_assoc()) {
        $filas[] = $fila;
    }
    $stmt->close();
    return vtr_firma_desde_filas($filas, $limite);
}

$nivel = (int) ($_SESSION['nivel'] ?? 0);
$bssId = (int) ($_SESSION['bss_id'] ?? 0);
$usuarioId = (int) ($_SESSION['id'] ?? 0);
$sucursalSesion = (int) ($_SESSION['sucursal'] ?? 0);
$permisos = $_SESSION['permisos'] ?? [];

// La consulta es de solo lectura: liberar la sesión de inmediato para no
// bloquear al POS ni a otras pestañas del mismo usuario durante el polling.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if ($bssId <= 0) {
    vtr_responder(['ok' => false, 'error' => 'Sesión no válida.'], 401);
}
if ($nivel !== 1 && $nivel !== 2) {
    vtr_responder(['ok' => false, 'error' => 'No autorizado.'], 403);
}
if ($nivel === 2 && !vtr_tiene_permiso($conexion, $usuarioId, $permisos)) {
    vtr_responder(['ok' => false, 'error' => 'No tiene permisos para ver este módulo.'], 403);
}
if ($nivel === 2 && $sucursalSesion <= 0) {
    vtr_responder(['ok' => false, 'error' => 'Selecciona una sucursal para continuar.'], 400);
}

$limite = (int) ($_GET['limite'] ?? 10);
if (!in_array($limite, [10, 15, 20, 25], true)) {
    $limite = 10;
}

$sucursalId = $nivel === 2 ? $sucursalSesion : max(0, (int) ($_GET['sucursal'] ?? 0));

// Long polling: si el cliente envía la firma de lo que ya tiene y pide
// espera, la petición se mantiene abierta hasta que cambie el estado visible
// (nueva venta, cambio de estado...) o venza el tiempo máximo. Así la ventana
// recibe la venta en cuanto se registra, sin pedir cada pocos segundos.
$firmaCliente = trim((string) ($_GET['firma'] ?? ''));
if (preg_match('/^[a-f0-9]{32}$/', $firmaCliente) !== 1) {
    $firmaCliente = '';
}
$esperaSolicitada = max(0, min(15, (int) ($_GET['espera'] ?? 0)));

if ($firmaCliente !== '' && $esperaSolicitada > 0) {
    $firmaEnCurso = vtr_firma_actual($conexion, $bssId, $sucursalId, $limite);
    if ($firmaEnCurso !== '' && $firmaEnCurso === $firmaCliente) {
        set_time_limit($esperaSolicitada + 15);
        ignore_user_abort(false);
        $finEspera = microtime(true) + $esperaSolicitada;
        while (microtime(true) < $finEspera) {
            usleep(500000);
            $firmaEnCurso = vtr_firma_actual($conexion, $bssId, $sucursalId, $limite);
            if ($firmaEnCurso !== $firmaCliente) {
                break;
            }
        }
    }
}

/* ── Últimas ventas ───────────────────────────────────────────────────── */
$sql = "SELECT o.id, o.status, o.total_price, o.total_price_bs, o.total_price_cop,
               o.created, o.tipoPago, o.cliente, o.descontado, o.id_sucursal, o.usuario,
               s.nombre AS sucursal_nombre, u.nombre AS usuario_nombre
        FROM orden o
        LEFT JOIN sucursales s ON s.id = o.id_sucursal AND s.bss_id = o.bss_id
        LEFT JOIN usuarios u ON u.id = o.usuario
        WHERE o.bss_id = ? AND o.status IN (1, 2, 4)";
$tipos = 'i';
$params = [$bssId];

if ($sucursalId > 0) {
    $sql .= " AND o.id_sucursal = ?";
    $tipos .= 'i';
    $params[] = $sucursalId;
}
$sql .= " ORDER BY o.id DESC LIMIT ?";
$tipos .= 'i';
$params[] = $limite;

$stmt = $conexion->prepare($sql);
if (!$stmt) {
    error_log('ventas_tiempo_real_api (orden): ' . $conexion->error);
    vtr_responder(['ok' => false, 'error' => 'No se pudieron cargar las ventas.'], 500);
}
$stmt->bind_param($tipos, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$ordenes = [];
while ($fila = $res->fetch_assoc()) {
    $ordenes[] = $fila;
}
$stmt->close();

$firmaNueva = vtr_firma_desde_filas($ordenes, $limite);
$sinCambios = $firmaCliente !== '' && $firmaNueva === $firmaCliente;

if (empty($ordenes)) {
    vtr_responder([
        'ok' => true,
        'limite' => $limite,
        'sucursal' => $sucursalId,
        'actualizado' => date('Y-m-d H:i:s'),
        'firma' => $firmaNueva,
        'sin_cambios' => $sinCambios,
        'ultima_id' => 0,
        'total' => 0,
        'total_usd' => 0.0,
        'ventas' => [],
    ]);
}

$ordenIds = [];
$clientesRaw = [];
foreach ($ordenes as $fila) {
    $ordenIds[] = (int) $fila['id'];
    $raw = trim((string) ($fila['cliente'] ?? ''));
    if ($raw !== '') {
        $clientesRaw[$raw] = true;
    }
}
$ordenIds = array_values(array_unique($ordenIds));

/* ── Productos de cada venta ──────────────────────────────────────────── */
$productosPorOrden = [];
$placeholders = implode(',', array_fill(0, count($ordenIds), '?'));
$sqlArt = "SELECT oa.order_id, oa.product_id, oa.quantity,
                  COALESCE(NULLIF(TRIM(p.nombre), ''), CONCAT('Producto #', COALESCE(oa.product_id, 0))) AS producto_nombre
           FROM orden_articulos oa
           LEFT JOIN productos p ON p.id = oa.product_id AND p.bss_id = ?
           WHERE oa.order_id IN ($placeholders)
           ORDER BY oa.order_id ASC, oa.id ASC";
$stmtArt = $conexion->prepare($sqlArt);
if ($stmtArt) {
    $tiposArt = 'i' . str_repeat('i', count($ordenIds));
    $paramsArt = array_merge([$bssId], $ordenIds);
    $stmtArt->bind_param($tiposArt, ...$paramsArt);
    $stmtArt->execute();
    $resArt = $stmtArt->get_result();
    while ($art = $resArt->fetch_assoc()) {
        $oid = (int) $art['order_id'];
        $productosPorOrden[$oid][] = [
            'id' => (int) $art['product_id'],
            'nombre' => (string) $art['producto_nombre'],
            'cantidad' => (float) $art['quantity'],
        ];
    }
    $stmtArt->close();
} else {
    error_log('ventas_tiempo_real_api (articulos): ' . $conexion->error);
}

/* ── Nombres de clientes ──────────────────────────────────────────────── */
// Misma prioridad que configurar/_nombres.php: base_nombres primero,
// luego clientes del negocio, y al final el valor guardado en orden.cliente.
$nombresClientes = [];
$nombresBase = [];
$valoresClientes = array_map('strval', array_keys($clientesRaw));
if (!empty($valoresClientes)) {
    $phCli = implode(',', array_fill(0, count($valoresClientes), '?'));

    $resTabla = @$conexion->query("SHOW TABLES LIKE 'base_nombres'");
    $tieneBaseNombres = $resTabla && $resTabla->num_rows > 0;
    if ($resTabla) {
        $resTabla->free();
    }
    if ($tieneBaseNombres) {
        $stmtBase = $conexion->prepare(
            "SELECT cedula, nombre FROM base_nombres
              WHERE cedula IN ($phCli)
              ORDER BY id DESC"
        );
        if ($stmtBase) {
            $tiposBase = str_repeat('s', count($valoresClientes));
            $stmtBase->bind_param($tiposBase, ...$valoresClientes);
            $stmtBase->execute();
            $resBase = $stmtBase->get_result();
            while ($cli = $resBase->fetch_assoc()) {
                $ced = trim((string) ($cli['cedula'] ?? ''));
                $nom = trim((string) ($cli['nombre'] ?? ''));
                $clave = 'c:' . $ced;
                if ($nom !== '' && !isset($nombresBase[$clave])) {
                    $nombresBase[$clave] = $nom;
                }
            }
            $stmtBase->close();
        }
    }

    $stmtCli = $conexion->prepare(
        "SELECT cedula, nombre FROM clientes
          WHERE bss_id = ? AND cedula IN ($phCli)
          ORDER BY id ASC"
    );
    if ($stmtCli) {
        $tiposCli = 'i' . str_repeat('s', count($valoresClientes));
        $paramsCli = array_merge([$bssId], $valoresClientes);
        $stmtCli->bind_param($tiposCli, ...$paramsCli);
        $stmtCli->execute();
        $resCli = $stmtCli->get_result();
        while ($cli = $resCli->fetch_assoc()) {
            $ced = trim((string) ($cli['cedula'] ?? ''));
            $nom = trim((string) ($cli['nombre'] ?? ''));
            $clave = 'c:' . $ced;
            if ($nom !== '' && empty($nombresClientes[$clave])) {
                $nombresClientes[$clave] = $nom;
            }
        }
        $stmtCli->close();
    }

    // base_nombres tiene prioridad sobre el registro del negocio.
    $nombresClientes = $nombresBase + $nombresClientes;
}

/* ── Armar respuesta ──────────────────────────────────────────────────── */
$tiposVenta = [
    1 => 'Al detal',
    2 => 'Crédito',
    4 => 'Al mayor',
];
$tiposPago = [
    1 => 'Punto',
    2 => 'Pago Móvil',
    3 => 'Transferencia',
    4 => 'BS Efectivo',
    5 => 'Dólares',
    6 => 'Pesos',
    7 => 'Biopago',
    8 => 'Fraccionado',
];

$hoy = date('Y-m-d');
$totalUsd = 0.0;
$ventas = [];

foreach ($ordenes as $fila) {
    $oid = (int) $fila['id'];
    $status = (int) ($fila['status'] ?? 0);
    $total = round((float) ($fila['total_price'] ?? 0), 2);
    $totalUsd += $total;

    $rawCliente = trim((string) ($fila['cliente'] ?? ''));
    $nombreResuelto = $rawCliente !== '' ? (string) ($nombresClientes['c:' . $rawCliente] ?? '') : '';
    $nombreCliente = $nombreResuelto;
    $cedulaCliente = '';
    $clienteRegistrado = $nombreResuelto !== '';

    if ($nombreCliente !== '') {
        $cedulaCliente = $rawCliente;
    } elseif ($rawCliente === '') {
        $nombreCliente = 'Cliente ocasional';
    } elseif (preg_match('/\d/', $rawCliente) === 1 && preg_match('/\s/', $rawCliente) === 0) {
        // Cédula sin registro en clientes: se muestra como cliente sin registrar.
        $nombreCliente = 'Cliente sin registrar';
        $cedulaCliente = $rawCliente;
    } else {
        // Registros antiguos donde orden.cliente guardó directamente el nombre.
        $nombreCliente = $rawCliente;
    }

    $creado = '';
    $hora = '';
    $fecha = '';
    $esHoy = false;
    $createdRaw = trim((string) ($fila['created'] ?? ''));
    if ($createdRaw !== '' && strpos($createdRaw, '0000-00-00') !== 0) {
        $ts = strtotime($createdRaw);
        if ($ts !== false) {
            $creado = date('Y-m-d H:i:s', $ts);
            $hora = date('H:i', $ts);
            $fecha = date('d/m/Y', $ts);
            $esHoy = date('Y-m-d', $ts) === $hoy;
        }
    }

    $pagoTipoId = (int) ($fila['tipoPago'] ?? 0);
    $pagoNombre = $tiposPago[$pagoTipoId] ?? ($status === 2 ? 'Crédito' : 'Sin especificar');

    $sucursalNombre = trim((string) ($fila['sucursal_nombre'] ?? ''));
    if ($sucursalNombre === '') {
        $sucursalNombre = 'Sucursal #' . (int) ($fila['id_sucursal'] ?? 0);
    }
    $usuarioNombre = trim((string) ($fila['usuario_nombre'] ?? ''));
    if ($usuarioNombre === '') {
        $usuarioNombre = 'Sin usuario';
    }

    $ventas[] = [
        'id' => $oid,
        'status' => $status,
        'tipo_venta' => $tiposVenta[$status] ?? 'Venta',
        'tipo_pago' => $pagoNombre,
        'total_usd' => $total,
        'total_bs' => round((float) ($fila['total_price_bs'] ?? 0), 2),
        'total_cop' => round((float) ($fila['total_price_cop'] ?? 0), 2),
        'descontado' => round((float) ($fila['descontado'] ?? 0), 2),
        'creado' => $creado,
        'hora' => $hora,
        'fecha' => $fecha,
        'es_hoy' => $esHoy,
        'cliente' => [
            'nombre' => $nombreCliente,
            'cedula' => $cedulaCliente,
            'registrado' => $clienteRegistrado,
        ],
        'productos' => $productosPorOrden[$oid] ?? [],
        'sucursal_id' => (int) ($fila['id_sucursal'] ?? 0),
        'sucursal' => $sucursalNombre,
        'usuario' => $usuarioNombre,
        'detalle_url' => 'detallesVenta.php?id=' . $oid,
    ];
}

vtr_responder([
    'ok' => true,
    'limite' => $limite,
    'sucursal' => $sucursalId,
    'actualizado' => date('Y-m-d H:i:s'),
    'firma' => $firmaNueva,
    'sin_cambios' => $sinCambios,
    'ultima_id' => (int) $ordenes[0]['id'],
    'total' => count($ventas),
    'total_usd' => round($totalUsd, 2),
    'ventas' => $ventas,
]);
