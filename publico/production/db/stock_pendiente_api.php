<?php
/**
 * API del módulo Stock pendiente.
 *
 * Lista las unidades pendientes (ventas sin existencia) por sucursal y
 * permite llevarlas a 0 sin modificar la existencia física.
 */
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', '0');

require_once __DIR__ . '/../../../configurar/configuracion.php';
require_once __DIR__ . '/../../../configurar/session.php';
require_once __DIR__ . '/../../../configurar/_stock_pendiente.php';

header('Content-Type: application/json; charset=utf-8');

function sp_api_respuesta(array $data, int $codigo = 200): void
{
    http_response_code($codigo);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function sp_api_permiso(): bool
{
    if ((int) ($_SESSION['nivel'] ?? 0) === 1) {
        return true;
    }

    if (!empty($_SESSION['permisos']) && is_array($_SESSION['permisos'])) {
        foreach ($_SESSION['permisos'] as $item) {
            if ($item === 'stock_pendiente.php') {
                return true;
            }
            if (is_array($item) && in_array('stock_pendiente.php', $item, true)) {
                return true;
            }
        }
    }

    return false;
}

if (!isset($_SESSION['validate']) || $_SESSION['validate'] !== 'ok' || empty($_SESSION['bss_id']) || empty($_SESSION['id'])) {
    sp_api_respuesta(['ok' => false, 'message' => 'Sesión no válida.'], 401);
}

$bssId = (int) $_SESSION['bss_id'];
$nivel = (int) ($_SESSION['nivel'] ?? 2);
$usuarioId = (int) $_SESSION['id'];

if ($nivel === 2 && !sp_api_permiso()) {
    global $conexion;
    $stmtPermiso = $conexion->prepare(
        "SELECT up.id
           FROM users_permisos up
           INNER JOIN menu m ON m.id = up.id_item_menu
          WHERE up.id_user = ? AND m.dir = 'stock_pendiente.php'
          LIMIT 1"
    );
    $tiene = false;
    if ($stmtPermiso) {
        $stmtPermiso->bind_param('i', $usuarioId);
        $stmtPermiso->execute();
        $tiene = $stmtPermiso->get_result()->num_rows > 0;
        $stmtPermiso->close();
    }
    if (!$tiene) {
        sp_api_respuesta(['ok' => false, 'message' => 'No tienes permisos para este módulo.'], 403);
    }
}

$accion = trim((string) ($_REQUEST['accion'] ?? 'listar'));
$sucursal = $nivel === 2
    ? (int) ($_SESSION['sucursal'] ?? 0)
    : (int) ($_REQUEST['sucursal'] ?? 0);

if ($nivel === 2 && $sucursal <= 0) {
    sp_api_respuesta(['ok' => false, 'message' => 'La sesión no tiene una sucursal asignada.'], 403);
}

if ($sucursal > 0) {
    $stmtSuc = $conexion->prepare("SELECT id FROM sucursales WHERE id = ? AND bss_id = ? LIMIT 1");
    if (!$stmtSuc) {
        sp_api_respuesta(['ok' => false, 'message' => 'No se pudo validar la sucursal.'], 500);
    }
    $stmtSuc->bind_param('ii', $sucursal, $bssId);
    $stmtSuc->execute();
    $existeSuc = $stmtSuc->get_result()->num_rows > 0;
    $stmtSuc->close();
    if (!$existeSuc) {
        sp_api_respuesta(['ok' => false, 'message' => 'La sucursal no pertenece a este negocio.'], 403);
    }
}

if (!sp_asegurar_tabla($conexion)) {
    sp_api_respuesta(['ok' => false, 'message' => 'No se pudo preparar la tabla de stock pendiente.'], 500);
}

/* ── Listado ─────────────────────────────────────────────────────────── */
if ($accion === '' || $accion === 'listar') {
    // Aplica los pendientes contra la existencia actual antes de listar.
    sp_sincronizar($conexion, $bssId, null, $sucursal > 0 ? $sucursal : null);

    $where = "sp.bss_id = ? AND sp.cantidad > 0.0001";
    $tipos = 'i';
    $params = [$bssId];
    if ($sucursal > 0) {
        $where .= " AND sp.id_sucursal = ?";
        $tipos .= 'i';
        $params[] = $sucursal;
    }

    $sql = "
        SELECT sp.id, sp.id_producto, sp.id_sucursal, sp.cantidad,
               sp.created_at, sp.updated_at,
               COALESCE(prod.nombre, prod_stock.nombre, CONCAT('Producto #', sp.id_producto)) AS producto,
               COALESCE(prod.codigo_barras, prod_stock.codigo_barras, '') AS codigo,
               COALESCE(prod.mayor, prod_stock.mayor, '0') AS mayor,
               COALESCE(prod.cantidad_unidades, prod_stock.cantidad_unidades, 0) AS cantidad_unidades,
               COALESCE(suc.nombre, 'Sin sucursal') AS sucursal,
               COALESCE(st.stock, 0) AS stock_fisico,
               (COALESCE(st.stock, 0) - sp.cantidad) AS stock_efectivo
          FROM stock_pendiente sp
          LEFT JOIN productos prod
                 ON prod.id = sp.id_producto AND prod.bss_id = sp.bss_id
          LEFT JOIN stock stx
                 ON stx.id = sp.id_producto AND stx.bss_id = sp.bss_id AND prod.id IS NULL
          LEFT JOIN productos prod_stock
                 ON prod_stock.id = stx.id_producto AND prod_stock.bss_id = sp.bss_id
          LEFT JOIN sucursales suc
                 ON suc.id = sp.id_sucursal AND suc.bss_id = sp.bss_id
          LEFT JOIN stock st
                 ON st.id_producto = COALESCE(prod.id, prod_stock.id)
                AND st.id_sucursal = sp.id_sucursal
                AND st.bss_id = sp.bss_id
         WHERE $where
         ORDER BY suc.nombre ASC, producto ASC
    ";

    $stmt = $conexion->prepare($sql);
    if (!$stmt) {
        sp_api_respuesta(['ok' => false, 'message' => 'No se pudo consultar el stock pendiente.'], 500);
    }
    $stmt->bind_param($tipos, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();

    $filas = [];
    $totalUnidades = 0.0;
    $sucursalesAfectadas = [];
    while ($row = $res->fetch_assoc()) {
        $cantidad = (float) $row['cantidad'];
        $stockFisico = (float) $row['stock_fisico'];
        $sucursalId = (int) $row['id_sucursal'];
        $totalUnidades += $cantidad;
        $sucursalesAfectadas[$sucursalId] = true;

        $actualizado = (string) ($row['updated_at'] ?: $row['created_at'] ?: '');
        $filas[] = [
            'id' => (int) $row['id'],
            'producto_id' => (int) $row['id_producto'],
            'producto' => (string) $row['producto'],
            'codigo' => (string) $row['codigo'],
            'sucursal_id' => $sucursalId,
            'sucursal' => (string) $row['sucursal'],
            'stock_fisico' => round($stockFisico, 4),
            'pendiente' => round($cantidad, 4),
            'stock_efectivo' => round($stockFisico - $cantidad, 4),
            'mayor' => (string) $row['mayor'] === '1',
            'cantidad_unidades' => (float) $row['cantidad_unidades'],
            'actualizado' => $actualizado !== '' ? date('d/m/Y H:i', strtotime($actualizado)) : '',
        ];
    }
    $stmt->close();

    sp_api_respuesta([
        'ok' => true,
        'data' => $filas,
        'totales' => [
            'productos' => count($filas),
            'unidades' => round($totalUnidades, 4),
            'sucursales' => count($sucursalesAfectadas),
        ],
    ]);
}

/* ── Llevar a 0 ──────────────────────────────────────────────────────── */
if ($accion === 'limpiar') {
    $todos = (int) ($_REQUEST['todos'] ?? 0) === 1;
    $id = (int) ($_REQUEST['id'] ?? 0);

    if (!$todos && $id <= 0) {
        sp_api_respuesta(['ok' => false, 'message' => 'No se indicó el registro a limpiar.'], 400);
    }

    $where = "bss_id = ? AND cantidad > 0.0001";
    $tipos = 'i';
    $params = [$bssId];

    if ($sucursal > 0) {
        $where .= " AND id_sucursal = ?";
        $tipos .= 'i';
        $params[] = $sucursal;
    }
    if (!$todos) {
        $where .= " AND id = ?";
        $tipos .= 'i';
        $params[] = $id;
    }

    $stmt = $conexion->prepare("DELETE FROM stock_pendiente WHERE $where");
    if (!$stmt) {
        sp_api_respuesta(['ok' => false, 'message' => 'No se pudo actualizar el stock pendiente.'], 500);
    }
    $stmt->bind_param($tipos, ...$params);
    $ok = $stmt->execute();
    $afectados = (int) $stmt->affected_rows;
    $stmt->close();

    if (!$ok) {
        sp_api_respuesta(['ok' => false, 'message' => 'No se pudo actualizar el stock pendiente.'], 500);
    }

    $mensaje = $todos
        ? ($afectados === 1 ? 'Se llevó 1 pendiente a 0.' : 'Se llevaron ' . $afectados . ' pendientes a 0.')
        : 'El stock pendiente se llevó a 0.';

    sp_api_respuesta([
        'ok' => true,
        'message' => $mensaje,
        'afectados' => $afectados,
    ]);
}

sp_api_respuesta(['ok' => false, 'message' => 'Acción no válida.'], 400);
