<?php
require_once("../../configurar/configuracion.php");
require_once('../../configurar/session.php');

$bss_id      = (int) $_SESSION['bss_id'];
$id_sucursal = (int) $_SESSION['sucursal'];
$nivel       = (int) $_SESSION['nivel'];

if ($nivel == 1 && isset($_POST['id_sucursal'])) {
    $id_sucursal = (int) $_POST['id_sucursal'];
}

if (!$bss_id) {
    echo 'Sesión no válida';
    exit;
}

if ($nivel != 1 && $id_sucursal <= 0) {
    echo '<div style="text-align:center;padding:40px 0;color:var(--dash-text-muted);font-size:13px;">No hay una sucursal asignada a su usuario</div>';
    exit;
}

$semana = trim($_POST['semana'] ?? '');

$fecha_desde   = trim($_POST['fecha_desde'] ?? '');
$fecha_hasta   = trim($_POST['fecha_hasta'] ?? '');
$categoria_id  = intval($_POST['categoria_id'] ?? 0);
$tipo          = trim($_POST['tipo'] ?? '');
$frecuencia    = trim($_POST['frecuencia'] ?? '');
$estado        = trim($_POST['estado'] ?? '');

$bss_id_esc   = $conexion->real_escape_string($bss_id);
$sucursal_esc = $conexion->real_escape_string($id_sucursal);

$where = "g.bss_id = $bss_id_esc";

if ($id_sucursal > 0) {
    $where .= " AND g.id_sucursal = $sucursal_esc";
}

if (!empty($fecha_desde) && !empty($fecha_hasta)) {
    $fd = $conexion->real_escape_string($fecha_desde);
    $fh = $conexion->real_escape_string($fecha_hasta);
    $where .= " AND g.fecha BETWEEN '$fd' AND '$fh'";
} elseif (!empty($semana)) {
    $semana_esc = $conexion->real_escape_string($semana);
    $where .= " AND g.semana = '$semana_esc'";
}

if ($categoria_id > 0) {
    $cat_esc = $conexion->real_escape_string($categoria_id);
    $where .= " AND g.categoria_id = $cat_esc";
}

if (!empty($tipo) && in_array($tipo, ['FIJO', 'VARIABLE'])) {
    $tipo_esc = $conexion->real_escape_string($tipo);
    $where .= " AND g.tipo = '$tipo_esc'";
}

if (!empty($frecuencia) && in_array($frecuencia, ['UNICO','DIARIO','SEMANAL','QUINCENAL','MENSUAL'])) {
    $frec_esc = $conexion->real_escape_string($frecuencia);
    $where .= " AND g.frecuencia = '$frec_esc'";
}

if (!empty($estado) && in_array($estado, ['ACTIVO', 'ANULADO'])) {
    $est_esc = $conexion->real_escape_string($estado);
    $where .= " AND g.estado = '$est_esc'";
}

// ── Paginación ──────────────────────────────────────────────────────
$page = max(1, (int) ($_POST['page'] ?? 1));
$per_page = (int) ($_POST['per_page'] ?? 10);
if ($per_page < 1 || $per_page > 100) {
    $per_page = 10;
}
$offset = ($page - 1) * $per_page;

$selectCampos = "g.id, g.codigo, g.fecha, g.concepto, g.tipo, g.frecuencia,
                 g.moneda, g.monto, g.monto_usd, g.estado, g.observacion,
                 gc.nombre AS categoria_nombre, u.nombre AS usuario_nombre";
$fromJoin = "FROM gastos g
             LEFT JOIN gastos_categorias gc ON g.categoria_id = gc.id
             LEFT JOIN usuarios u ON g.usuario_id = u.id";
// Los gastos de Personal se muestran agrupados en una sola fila.
$noPersonal = "NOT (LOWER(TRIM(COALESCE(gc.nombre, ''))) = 'personal')";

// Total de gastos normales (sin el grupo Personal) para calcular páginas.
$sqlCount = "SELECT COUNT(*) AS total $fromJoin WHERE $where AND $noPersonal";
$resCount = $conexion->query($sqlCount);
if (!$resCount) {
    echo 'Error al consultar gastos';
    exit;
}
$totalOtras = (int) $resCount->fetch_assoc()['total'];
$totalPages = max(1, (int) ceil($totalOtras / $per_page));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $per_page;
}

// Gastos de Personal (se consultan completos para el resumen agrupado).
$personal = [];
$sqlPersonal = "SELECT $selectCampos $fromJoin
                WHERE $where AND LOWER(TRIM(COALESCE(gc.nombre, ''))) = 'personal'
                ORDER BY g.fecha DESC, g.id DESC";
$resPersonal = $conexion->query($sqlPersonal);
if ($resPersonal) {
    while ($fila = $resPersonal->fetch_assoc()) {
        $personal[] = $fila;
    }
}

// Gastos normales de la página actual.
$otras = [];
$sqlOtras = "SELECT $selectCampos $fromJoin
             WHERE $where AND $noPersonal
             ORDER BY g.fecha DESC, g.id DESC
             LIMIT $per_page OFFSET $offset";
$resOtras = $conexion->query($sqlOtras);
if (!$resOtras) {
    echo 'Error al consultar gastos';
    exit;
}
while ($fila = $resOtras->fetch_assoc()) {
    $otras[] = $fila;
}

if (count($personal) === 0 && $totalOtras === 0) {
    echo '<div style="text-align:center;padding:40px 0;color:var(--dash-text-muted);font-size:13px;">No se encontraron gastos para los filtros aplicados</div>';
    exit;
}

$tipo_labels = ['FIJO' => 'Fijo', 'VARIABLE' => 'Variable'];

$personal_total   = 0.0;
$personal_activos = 0;
$personal_detalle = [];
foreach ($personal as $fila) {
    if ($fila['estado'] === 'ACTIVO') {
        $personal_total += (float)$fila['monto_usd'];
        $personal_activos++;
    }
    $personal_detalle[] = [
        'id' => (int)$fila['id'],
        'codigo' => $fila['codigo'],
        'fecha' => $fila['fecha'],
        'concepto' => $fila['concepto'],
        'monto' => number_format($fila['monto_usd'], 2, ',', '.'),
        'estado' => $fila['estado'],
        'observacion' => $fila['observacion'] ?? ''
    ];
}

echo '<table id="tabla-gastos" class="table table-striped table-bordered" style="width:100%">
<thead>
<tr class="headings">
<th style="padding:10px !important; width:3%">#</th>
<th style="padding:10px !important; width:7%">Código</th>
<th style="padding:10px !important; width:7%">Fecha</th>
<th style="padding:10px !important; width:15%">Concepto</th>
<th style="padding:10px !important; width:10%">Categoría</th>
<th style="padding:10px !important; width:6%">Tipo</th>
<th style="padding:10px !important; width:8%">Frecuencia</th>
<th style="padding:10px !important; width:8%">Monto</th>
<th style="padding:10px !important; width:6%">Estado</th>
<th style="padding:10px !important; width:6%">Acciones</th>
</tr>
</thead>
<tbody>';

$count = 0;

// El resumen de Personal se muestra en la primera página.
if ($page === 1 && count($personal) > 0) {
    $personal_json = htmlspecialchars(json_encode($personal_detalle, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
    echo '<tr data-personal=\'' . $personal_json . '\' style="background:rgba(91,156,245,.05);">'
        . '<td>—</td>'
        . '<td><span style="font-size:11px;font-weight:700;color:#5b9cf5;">GRUPO</span></td>'
        . '<td>—</td>'
        . '<td><strong>Pagos de Personal</strong> <span style="color:var(--dash-text-muted);font-size:12px;">(' . count($personal) . ')</span></td>'
        . '<td>Personal</td>'
        . '<td>—</td>'
        . '<td>—</td>'
        . '<td style="text-align:right;"><strong>$ ' . number_format($personal_total, 2, ',', '.') . '</strong></td>'
        . '<td><span class="badge-activo">' . $personal_activos . ' activos</span></td>'
        . '<td style="text-align:center;"><button type="button" class="btn-action" onclick="verDetallePersonal(this)" title="Ver detalle de Personal">'
        . '<ion-icon name="list-outline" style="font-size:15px;"></ion-icon></button></td>'
        . '</tr>';
}

foreach ($otras as $fila) {
    $count++;
    $numero = $offset + $count;
    $monto_formateado = number_format($fila['monto'], 2, ',', '.');

    $badge_tipo = $fila['tipo'] === 'FIJO'
        ? '<span class="label label-primary">Fijo</span>'
        : '<span class="label label-warning">Variable</span>';

    if ($fila['estado'] === 'ANULADO') {
        $badge_estado = '<span class="badge-anulado">Anulado</span>';
        $acciones = '<span title="Gasto anulado" style="color:rgba(136,146,160,.4);cursor:default;font-size:11px;">Anulado</span>';
    } else {
        $badge_estado = '<span class="badge-activo">Activo</span>';
        $acciones = '<button type="button" class="btn-action" onclick="verDetalle(this)" title="Ver detalle">'
                   . '<ion-icon name="eye-outline" style="font-size:15px;"></ion-icon></button>'
                   . '<button type="button" class="btn-action btn-danger" onclick="anularGasto(' . $fila['id'] . ', \'' . addslashes($fila['codigo']) . '\')" title="Anular gasto">'
                   . '<ion-icon name="ban-outline" style="font-size:15px;"></ion-icon></button>';
    }

    $detalle_json = htmlspecialchars(json_encode([
        'codigo' => $fila['codigo'],
        'fecha' => $fila['fecha'],
        'concepto' => $fila['concepto'],
        'categoria' => $fila['categoria_nombre'] ?? '—',
        'tipo' => $tipo_labels[$fila['tipo']] ?? $fila['tipo'],
        'frecuencia' => $fila['frecuencia'],
        'simbolo' => '$',
        'monto' => $monto_formateado,
        'monto_usd' => $monto_formateado,
        'estado' => $fila['estado'],
        'observacion' => $fila['observacion'] ?? '',
        'usuario' => $fila['usuario_nombre'] ?? '—'
    ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');

    echo '<tr data-detalle=\'' . $detalle_json . '\'>'
        . '<td>' . $numero . '</td>'
        . '<td><strong>' . htmlspecialchars($fila['codigo']) . '</strong></td>'
        . '<td>' . htmlspecialchars($fila['fecha']) . '</td>'
        . '<td>' . htmlspecialchars($fila['concepto']) . '</td>'
        . '<td>' . htmlspecialchars($fila['categoria_nombre'] ?? '—') . '</td>'
        . '<td>' . $badge_tipo . '</td>'
        . '<td>' . htmlspecialchars($fila['frecuencia']) . '</td>'
        . '<td style="text-align:right;"><strong>$ ' . $monto_formateado . '</strong></td>'
        . '<td>' . $badge_estado . '</td>'
        . '<td style="text-align:center;">' . $acciones . '</td>'
        . '</tr>';
}

echo '</tbody></table>';

// ── Controles de paginación ─────────────────────────────────────────
echo '<div class="gastos-paginacion">';
echo '<div class="gastos-paginacion-info">';
if ($totalOtras > 0) {
    $desde = $offset + 1;
    $hasta = min($offset + $per_page, $totalOtras);
    $sufijoPersonal = ($page === 1 && count($personal) > 0) ? ' (+ grupo Personal)' : '';
    echo 'Mostrando ' . $desde . '–' . $hasta . ' de ' . $totalOtras . ' gasto' . ($totalOtras === 1 ? '' : 's') . $sufijoPersonal;
} elseif (count($personal) > 0) {
    echo 'Grupo Personal: ' . count($personal) . ' registro' . (count($personal) === 1 ? '' : 's');
} else {
    echo 'Sin gastos';
}
echo '</div>';

if ($totalPages > 1) {
    echo '<div class="gastos-paginacion-botones">';
    echo '<button type="button" class="gp-btn" onclick="cambiarPaginaGastos(' . ($page - 1) . ')" ' . ($page <= 1 ? 'disabled' : '') . ' aria-label="Anterior">‹</button>';

    $inicio = max(1, $page - 2);
    $fin = min($totalPages, $page + 2);

    if ($inicio > 1) {
        echo '<button type="button" class="gp-btn" onclick="cambiarPaginaGastos(1)">1</button>';
        if ($inicio > 2) {
            echo '<span class="gp-ellipsis">…</span>';
        }
    }

    for ($p = $inicio; $p <= $fin; $p++) {
        $activo = ($p === $page) ? ' active' : '';
        echo '<button type="button" class="gp-btn' . $activo . '" onclick="cambiarPaginaGastos(' . $p . ')">' . $p . '</button>';
    }

    if ($fin < $totalPages) {
        if ($fin < $totalPages - 1) {
            echo '<span class="gp-ellipsis">…</span>';
        }
        echo '<button type="button" class="gp-btn" onclick="cambiarPaginaGastos(' . $totalPages . ')">' . $totalPages . '</button>';
    }

    echo '<button type="button" class="gp-btn" onclick="cambiarPaginaGastos(' . ($page + 1) . ')" ' . ($page >= $totalPages ? 'disabled' : '') . ' aria-label="Siguiente">›</button>';
    echo '</div>';
}
echo '</div>';
