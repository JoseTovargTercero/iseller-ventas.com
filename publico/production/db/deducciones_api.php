<?php
/**
 * API del módulo Deducciones.
 *
 * Registra faltas o créditos por consumo de empleados para la semana en curso.
 * El cron de gastos recurrentes descuenta el total al pagar la nómina y luego
 * elimina estos registros.
 */
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', '0');

require_once __DIR__ . '/../../../configurar/configuracion.php';
require_once __DIR__ . '/../../../configurar/session.php';
require_once __DIR__ . '/../../../configurar/_deducciones.php';

header('Content-Type: application/json; charset=utf-8');

function ded_api_respuesta(array $data, int $codigo = 200): void
{
    http_response_code($codigo);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function ded_api_permiso(): bool
{
    if ((int) ($_SESSION['nivel'] ?? 0) === 1) {
        return true;
    }

    if (!empty($_SESSION['permisos']) && is_array($_SESSION['permisos'])) {
        foreach ($_SESSION['permisos'] as $item) {
            if ($item === 'deducciones.php') {
                return true;
            }
            if (is_array($item) && in_array('deducciones.php', $item, true)) {
                return true;
            }
        }
    }

    return false;
}

if (!isset($_SESSION['validate']) || $_SESSION['validate'] !== 'ok' || empty($_SESSION['bss_id']) || empty($_SESSION['id'])) {
    ded_api_respuesta(['ok' => false, 'message' => 'Sesión no válida.'], 401);
}

$bssId = (int) $_SESSION['bss_id'];
$nivel = (int) ($_SESSION['nivel'] ?? 2);
$usuarioId = (int) $_SESSION['id'];

if ($nivel === 2 && !ded_api_permiso()) {
    $stmtPermiso = $conexion->prepare(
        "SELECT up.id
           FROM users_permisos up
           INNER JOIN menu m ON m.id = up.id_item_menu
          WHERE up.id_user = ? AND m.dir = 'deducciones.php'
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
        ded_api_respuesta(['ok' => false, 'message' => 'No tienes permisos para este módulo.'], 403);
    }
}

$sucursal = $nivel === 2
    ? (int) ($_SESSION['sucursal'] ?? 0)
    : (int) ($_REQUEST['sucursal'] ?? 0);

if ($nivel === 2 && $sucursal <= 0) {
    ded_api_respuesta(['ok' => false, 'message' => 'La sesión no tiene una sucursal asignada.'], 403);
}

if ($sucursal > 0) {
    $stmtSuc = $conexion->prepare("SELECT id FROM sucursales WHERE id = ? AND bss_id = ? LIMIT 1");
    if (!$stmtSuc) {
        ded_api_respuesta(['ok' => false, 'message' => 'No se pudo validar la sucursal.'], 500);
    }
    $stmtSuc->bind_param('ii', $sucursal, $bssId);
    $stmtSuc->execute();
    $existeSuc = $stmtSuc->get_result()->num_rows > 0;
    $stmtSuc->close();
    if (!$existeSuc) {
        ded_api_respuesta(['ok' => false, 'message' => 'La sucursal no pertenece a este negocio.'], 403);
    }
}

if (!ded_asegurar_tabla($conexion)) {
    ded_api_respuesta(['ok' => false, 'message' => 'No se pudo preparar la tabla de deducciones.'], 500);
}

$accion = trim((string) ($_REQUEST['accion'] ?? 'listar'));

/* ── Listado de la semana en curso ───────────────────────────────────── */
if ($accion === '' || $accion === 'listar') {
    $semana = ded_semana_actual();

    $where = "d.bss_id = ? AND d.semana = ?";
    $tipos = 'is';
    $params = [$bssId, $semana];
    if ($sucursal > 0) {
        $where .= " AND d.id_sucursal = ?";
        $tipos .= 'i';
        $params[] = $sucursal;
    }

    $sql = "
        SELECT d.id, d.empleado_id, d.id_sucursal, d.tipo, d.monto, d.concepto,
               d.semana, d.fecha, d.created_at,
               e.nombre AS empleado, e.rol, e.tipo_pago,
               COALESCE(s.nombre, 'Sin sucursal') AS sucursal
          FROM deducciones d
          INNER JOIN empleados e ON e.id = d.empleado_id AND e.bss_id = d.bss_id
          LEFT JOIN sucursales s ON s.id = d.id_sucursal AND s.bss_id = d.bss_id
         WHERE $where
         ORDER BY e.nombre ASC, d.created_at DESC
    ";
    $stmt = $conexion->prepare($sql);
    if (!$stmt) {
        ded_api_respuesta(['ok' => false, 'message' => 'No se pudieron consultar las deducciones.'], 500);
    }
    $stmt->bind_param($tipos, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();

    $filas = [];
    $total = 0.0;
    $empleadosAfectados = [];
    while ($row = $res->fetch_assoc()) {
        $monto = round((float) $row['monto'], 2);
        $total += $monto;
        $empleadosAfectados[(int) $row['empleado_id']] = true;

        $filas[] = [
            'id' => (int) $row['id'],
            'empleado_id' => (int) $row['empleado_id'],
            'empleado' => (string) $row['empleado'],
            'rol' => (string) $row['rol'],
            'tipo_pago' => (string) $row['tipo_pago'],
            'sucursal_id' => (int) $row['id_sucursal'],
            'sucursal' => (string) $row['sucursal'],
            'tipo' => (string) $row['tipo'],
            'monto' => $monto,
            'concepto' => (string) ($row['concepto'] ?? ''),
            'semana' => (string) $row['semana'],
            'fecha' => (string) $row['fecha'],
            'creado' => date('d/m/Y H:i', strtotime((string) $row['created_at'])),
        ];
    }
    $stmt->close();

    // Empleados disponibles para el formulario, según la sucursal consultada.
    $whereEmp = "e.bss_id = ? AND e.activo = 1";
    $tiposEmp = 'i';
    $paramsEmp = [$bssId];
    if ($sucursal > 0) {
        $whereEmp .= " AND e.id_sucursal = ?";
        $tiposEmp .= 'i';
        $paramsEmp[] = $sucursal;
    }

    $stmtEmp = $conexion->prepare(
        "SELECT e.id, e.nombre, e.rol, e.tipo_pago, e.monto_pago, e.moneda,
                e.id_sucursal, COALESCE(s.nombre, 'Sin sucursal') AS sucursal
           FROM empleados e
           LEFT JOIN sucursales s ON s.id = e.id_sucursal AND s.bss_id = e.bss_id
          WHERE $whereEmp
          ORDER BY e.nombre ASC"
    );
    $empleados = [];
    if ($stmtEmp) {
        $stmtEmp->bind_param($tiposEmp, ...$paramsEmp);
        $stmtEmp->execute();
        $resEmp = $stmtEmp->get_result();
        while ($row = $resEmp->fetch_assoc()) {
            $empleados[] = [
                'id' => (int) $row['id'],
                'nombre' => (string) $row['nombre'],
                'rol' => (string) $row['rol'],
                'tipo_pago' => (string) $row['tipo_pago'],
                'monto_pago' => (float) $row['monto_pago'],
                'moneda' => (string) $row['moneda'],
                'sucursal_id' => (int) $row['id_sucursal'],
                'sucursal' => (string) $row['sucursal'],
            ];
        }
        $stmtEmp->close();
    }

    ded_api_respuesta([
        'ok' => true,
        'semana' => $semana,
        'data' => $filas,
        'empleados' => $empleados,
        'totales' => [
            'monto' => round($total, 2),
            'registros' => count($filas),
            'empleados' => count($empleadosAfectados),
        ],
    ]);
}

/* ── Registrar deducción ─────────────────────────────────────────────── */
if ($accion === 'crear') {
    $empleadoId = (int) ($_POST['empleado_id'] ?? 0);
    $tipo = strtoupper(trim((string) ($_POST['tipo'] ?? '')));
    $monto = round((float) ($_POST['monto'] ?? 0), 2);
    $concepto = trim(strip_tags((string) ($_POST['concepto'] ?? '')));

    if ($empleadoId <= 0) {
        ded_api_respuesta(['ok' => false, 'message' => 'Seleccione un empleado.'], 400);
    }
    if (!in_array($tipo, ['FALTA', 'CREDITO'], true)) {
        ded_api_respuesta(['ok' => false, 'message' => 'Seleccione el tipo de deducción.'], 400);
    }
    if ($monto <= 0) {
        ded_api_respuesta(['ok' => false, 'message' => 'El monto debe ser mayor que cero.'], 400);
    }
    if (mb_strlen($concepto, 'UTF-8') > 255) {
        ded_api_respuesta(['ok' => false, 'message' => 'El concepto no puede superar 255 caracteres.'], 400);
    }

    $stmtEmp = $conexion->prepare(
        "SELECT id, nombre, id_sucursal, recurrente_id
           FROM empleados
          WHERE id = ? AND bss_id = ? AND activo = 1
          LIMIT 1"
    );
    if (!$stmtEmp) {
        ded_api_respuesta(['ok' => false, 'message' => 'No se pudo validar el empleado.'], 500);
    }
    $stmtEmp->bind_param('ii', $empleadoId, $bssId);
    $stmtEmp->execute();
    $empleado = $stmtEmp->get_result()->fetch_assoc();
    $stmtEmp->close();

    if (!$empleado) {
        ded_api_respuesta(['ok' => false, 'message' => 'El empleado no existe o está inactivo.'], 404);
    }

    $sucursalEmpleado = (int) $empleado['id_sucursal'];
    if ($nivel === 2 && $sucursalEmpleado !== $sucursal) {
        ded_api_respuesta(['ok' => false, 'message' => 'No puede registrar deducciones de otra sucursal.'], 403);
    }

    $semana = ded_semana_actual();
    $fecha = date('Y-m-d');
    $recurrenteId = (int) ($empleado['recurrente_id'] ?? 0);

    // No permitir deducciones después de que la nómina de la semana ya se pagó.
    if ($recurrenteId > 0) {
        $stmtPago = $conexion->prepare(
            "SELECT id FROM gastos
              WHERE bss_id = ? AND recurrente_id = ? AND semana = ? AND estado = 'ACTIVO'
              LIMIT 1"
        );
        if ($stmtPago) {
            $stmtPago->bind_param('iis', $bssId, $recurrenteId, $semana);
            $stmtPago->execute();
            $yaPagada = $stmtPago->get_result()->num_rows > 0;
            $stmtPago->close();
            if ($yaPagada) {
                ded_api_respuesta([
                    'ok' => false,
                    'message' => 'La nómina de esta semana ya fue pagada. No se pueden registrar deducciones.'
                ], 409);
            }
        }
    }

    $stmt = $conexion->prepare(
        "INSERT INTO deducciones
            (bss_id, id_sucursal, empleado_id, tipo, monto, concepto, semana, fecha, usuario_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        ded_api_respuesta(['ok' => false, 'message' => 'No se pudo registrar la deducción.'], 500);
    }
    $stmt->bind_param(
        'iiisdsssi',
        $bssId,
        $sucursalEmpleado,
        $empleadoId,
        $tipo,
        $monto,
        $concepto,
        $semana,
        $fecha,
        $usuarioId
    );
    $ok = $stmt->execute();
    $nuevoId = (int) $stmt->insert_id;
    $stmt->close();

    if (!$ok) {
        ded_api_respuesta(['ok' => false, 'message' => 'No se pudo registrar la deducción.'], 500);
    }

    ded_api_respuesta([
        'ok' => true,
        'message' => 'Deducción registrada para la semana en curso.',
        'id' => $nuevoId,
    ]);
}

/* ── Eliminar deducción ──────────────────────────────────────────────── */
if ($accion === 'eliminar') {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        ded_api_respuesta(['ok' => false, 'message' => 'Deducción no válida.'], 400);
    }

    $where = "id = ? AND bss_id = ? AND semana = ?";
    $tipos = 'iis';
    $params = [$id, $bssId, ded_semana_actual()];
    if ($nivel === 2) {
        $where .= " AND id_sucursal = ?";
        $tipos .= 'i';
        $params[] = $sucursal;
    }

    $stmt = $conexion->prepare("DELETE FROM deducciones WHERE $where");
    if (!$stmt) {
        ded_api_respuesta(['ok' => false, 'message' => 'No se pudo eliminar la deducción.'], 500);
    }
    $stmt->bind_param($tipos, ...$params);
    $stmt->execute();
    $afectados = (int) $stmt->affected_rows;
    $stmt->close();

    if ($afectados < 1) {
        ded_api_respuesta(['ok' => false, 'message' => 'La deducción no existe o ya fue aplicada.'], 404);
    }

    ded_api_respuesta(['ok' => true, 'message' => 'Deducción eliminada.']);
}

ded_api_respuesta(['ok' => false, 'message' => 'Acción no válida.'], 400);
