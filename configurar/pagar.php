<?php
require_once("configuracion.php");
require_once("session.php");

// Aceptar JSON POST
$input = json_decode(file_get_contents("php://input"), true);

$id = $input['order_id'] ?? null;
$pagoTipo = $input['pagoTipo'] ?? 1;
$tipo = 1;
$precioPesoVenta = $input['precioPesoVenta'] ?? 0;
$precioBsVenta = $input['precioBsVenta'] ?? 0;

$precioPesoVenta = number_format($precioPesoVenta, '2', '.', '');
$precioBsVenta = number_format($precioBsVenta, '2', '.', '');


if (!$id || !$pagoTipo || !$tipo) {
    echo json_encode(["success" => false, "message" => "Faltan parámetros requeridos."]);
    exit();
}

$date1 = date('Y-m-d H:i:s');
$date2 = date('Y-m-d');
$date3 = date('Y-m');
$date4 = date('Y-W');
$date5 = date('Y');

try {

    // Consulta de tipo para ventas al mayor

    $stmt = mysqli_prepare($conexion, "SELECT * FROM `orden` WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            if ($row['tipoPago'] == 4) {
                $tipo = 4;
            }
        }
    }
    $stmt->close();

    // Consulta de tipo para ventas al mayor


    $conexion->begin_transaction();

    // Verificar existencia del crédito
    $stmt = $conexion->prepare("SELECT * FROM creditos WHERE order_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 0) {
        $conexion->rollback();
        echo json_encode(["success" => false, "message" => "Crédito no encontrado."]);
        exit();
    }
    // saca el nombre y la cédula del cliente
    $cliente = null;
    $cedulaCliente = '';
    while ($row = $result->fetch_assoc()) {
        $cliente = $row['negocio'];
        $cedulaCliente = trim((string) ($row['cedula'] ?? ''));
    }
    if ($cliente === null) {
        $conexion->rollback();
        echo json_encode(["success" => false, "message" => "Cliente no encontrado."]);
        # code...
    }

    $stmt->close();

    // Actualizar crédito
    $stmt = $conexion->prepare("UPDATE creditos SET estado = '1' WHERE order_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->close();

    // Actualizar orden
    // dia también se mueve a la fecha de pago: los reportes semanales agrupan
    // por esta columna y, si no se actualiza, la venta aparece en un día anterior.
    $diaPago = date('N');
    $stmt = $conexion->prepare("UPDATE orden 
        SET status = ?, created = ?, modified = ?, fecha = ?, semana = ?, ano = ?, 
            total_price_bs = ?, total_price_cop = ?, tipoPago = ?, dia = ?
        WHERE id = ?");
    $stmt->bind_param(
        "ssssssdssii",
        $tipo,
        $date1,
        $date2,
        $date3,
        $date4,
        $date5,
        $precioBsVenta,
        $precioPesoVenta,
        $pagoTipo,
        $diaPago,
        $id
    );
    $stmt->execute();
    $stmt->close();

    // Confirmar cambios
    $msg = "Crédito y orden actualizados correctamente.";






    if ($cedulaCliente !== '') {
        $stmt = $conexion->prepare("SELECT COUNT(*) AS pendientes FROM creditos WHERE TRIM(COALESCE(cedula, '')) = ? AND bss_id = ? AND estado != '1'");
        $stmt->bind_param("si", $cedulaCliente, $bss_id);
    } else {
        $stmt = $conexion->prepare("SELECT COUNT(*) AS pendientes FROM creditos WHERE negocio = ? AND bss_id = ? AND estado != '1'");
        $stmt->bind_param("si", $cliente, $bss_id);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rowPendientes = $result->fetch_assoc();
    $pendientes = (int) ($rowPendientes['pendientes'] ?? 0);
    $stmt->close();

    if ($pendientes === 0) {
        if ($cedulaCliente !== '') {
            // Los abonos se guardan por nombre; se eliminan los de todas las
            // variantes de nombre asociadas a la misma cédula.
            $nombresAbonos = [];
            $stmtN = $conexion->prepare("SELECT DISTINCT TRIM(negocio) AS negocio FROM creditos WHERE TRIM(COALESCE(cedula, '')) = ? AND bss_id = ? AND TRIM(COALESCE(negocio, '')) <> ''");
            if ($stmtN) {
                $stmtN->bind_param("si", $cedulaCliente, $bss_id);
                $stmtN->execute();
                $resN = $stmtN->get_result();
                while ($rowN = $resN->fetch_assoc()) {
                    $nombreN = trim((string) ($rowN['negocio'] ?? ''));
                    if ($nombreN !== '') $nombresAbonos[$nombreN] = true;
                }
                $stmtN->close();
            }
            if ($cliente !== null && trim((string) $cliente) !== '') {
                $nombresAbonos[trim((string) $cliente)] = true;
            }
            if ($nombresAbonos) {
                $listaNombres = array_keys($nombresAbonos);
                $marcadores = implode(',', array_fill(0, count($listaNombres), '?'));
                $stmtd = $conexion->prepare("DELETE FROM abonos WHERE bss_id = ? AND cliente IN ($marcadores)");
                if ($stmtd) {
                    $tipos = 'i' . str_repeat('s', count($listaNombres));
                    $parametros = array_merge([$bss_id], $listaNombres);
                    $stmtd->bind_param($tipos, ...$parametros);
                    $stmtd->execute();
                    $stmtd->close();
                }
            }
        } else {
            $stmtd = $conexion->prepare("DELETE FROM abonos WHERE cliente = ? AND bss_id = ?");
            $stmtd->bind_param("si", $cliente, $bss_id);
            $stmtd->execute();
            $stmtd->close();
        }
        $msg = "finalizado";
    }





    $conexion->commit();


    echo json_encode(["success" => true, "message" => "Crédito y orden actualizados correctamente."]);
} catch (Exception $e) {
    $conexion->rollback();
    echo json_encode(["success" => false, "message" => "Error al procesar la solicitud.", "error" => $e->getMessage()]);
}
