<?php
include 'configuracion.php';
require_once('session.php');
if (!isset($_SESSION["nivel"])) {
    exit;
}

require_once('_stock_previo.php');
// Instalaciones existentes: crea la columna de observación si aún no existe.
$comprasPreparadas = sp_asegurar_compras($conexion);
$campoObservacion = $comprasPreparadas ? 'c.observacion' : 'NULL';

$bssId = (int) $bss_id;
$nivel = (int) ($_SESSION['nivel'] ?? 0);

// Filtros (GET): sucursal, producto y usuario.
$filtroSucursal = isset($_GET['sucursal']) ? (int) $_GET['sucursal'] : 0;
if ($nivel === 2) {
    // Un usuario de sucursal solo puede ver su propia sucursal.
    $filtroSucursal = (int) ($_SESSION['sucursal'] ?? 0);
}
$filtroProducto = trim((string) ($_GET['producto'] ?? ''));
$filtroUsuario  = trim((string) ($_GET['usuario'] ?? ''));

$sql = "SELECT c.id, c.fecha, c.producto, c.cantidad, {$campoObservacion} AS observacion, c.`user`, c.id_sucursal,
               COALESCE(s.nombre, CONCAT('Sucursal #', c.id_sucursal)) AS sucursal_nombre
        FROM compras c
        LEFT JOIN sucursales s ON s.id = c.id_sucursal AND s.bss_id = c.bss_id
        WHERE c.bss_id = ? AND c.factura_id IS NULL";

$tipos = 'i';
$parametros = [$bssId];

if ($filtroSucursal > 0) {
    $sql .= " AND c.id_sucursal = ?";
    $tipos .= 'i';
    $parametros[] = $filtroSucursal;
}

if ($filtroProducto !== '') {
    $sql .= " AND c.producto LIKE ?";
    $tipos .= 's';
    $parametros[] = '%' . $filtroProducto . '%';
}

if ($filtroUsuario !== '') {
    $sql .= " AND c.`user` = ?";
    $tipos .= 's';
    $parametros[] = $filtroUsuario;
}

$sql .= " ORDER BY c.id DESC LIMIT 150";

$stmt = $conexion->prepare($sql);
if (!$stmt) {
    echo '<tr><td colspan="6" class="text-center text-muted">No se pudo cargar el listado de compras.</td></tr>';
    exit;
}

$bindArgs = [$tipos];
foreach ($parametros as $indice => $valor) {
    $bindArgs[] = &$parametros[$indice];
}
call_user_func_array([$stmt, 'bind_param'], $bindArgs);
$stmt->execute();
$query6 = $stmt->get_result();

if ($query6 && $query6->num_rows > 0) {
    $tabla6 = '';
    $contador = 1;

    while ($row6 = $query6->fetch_assoc()) {
        $id = (int) $row6["id"];
        $fecha = htmlspecialchars((string) $row6["fecha"]);
        $producto = htmlspecialchars((string) $row6["producto"]);
        $cantidad = htmlspecialchars((string) $row6["cantidad"]);
        $observacion = trim((string) ($row6["observacion"] ?? ''));
        $observacionHtml = ($observacion !== '')
            ? '<br><small class="text-muted">' . nl2br(htmlspecialchars($observacion), false) . '</small>'
            : '';
        $usuario = trim((string) ($row6["user"] ?? ''));
        $usuario = $usuario !== '' ? htmlspecialchars($usuario) : '<span class="text-muted">Sin usuario</span>';
        $sucursalNombre = trim((string) ($row6["sucursal_nombre"] ?? ''));
        $sucursalNombre = $sucursalNombre !== '' ? htmlspecialchars($sucursalNombre) : '<span class="text-muted">Sin sucursal</span>';

        $deshacer = ($contador <= 10)
            ? "<a class='btn btn-sm btn-danger' href='../../configurar/vaciarFactura.php?idDeshacer={$id}&origen=simple'>Deshacer</a>"
            : '';

        $tabla6 .= <<<HTML
                <tr class="even pointer">
                    <td>{$producto}{$observacionHtml}</td>
                    <td>{$cantidad}</td>
                    <td>{$usuario}</td>
                    <td>{$sucursalNombre}</td>
                    <td>{$fecha}</td>
                    <td class="a-right a-right">{$deshacer}</td>
                </tr>
                HTML;

        $contador++;
    }

    echo $tabla6;
} else {
    echo '<tr><td colspan="6" class="text-center text-muted">Sin compras registradas con los filtros seleccionados.</td></tr>';
}
$stmt->close();
?>
