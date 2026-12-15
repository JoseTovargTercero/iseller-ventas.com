<?php
header('Content-Type: application/json; charset=utf-8');

// Inicialización
include 'la-carta.php';
$cart = new Cart;

require_once('configuracion.php');
require_once('session.php');
require("_tasas_cambio.php");
require_once("_resumen_mensual.php");
require_once("_canal.php");
require_once("_clientes.php");
require_once("_creditos.php");
require_once("_gastos_reglas.php");
require_once("_stock_pendiente.php");


$query = "SELECT * FROM configuracion WHERE bss_id = $bss_id";
$search = $conexion->query($query);
if ($search->num_rows > 0) {
    while ($rowT = $search->fetch_assoc()) {
        $registro_clientes = $rowT['registro_clientes'];
    }
}




$desscontado = '';

$id_sucursal = $_SESSION["sucursal"];
$bss_id = $_SESSION["bss_id"];

// La tabla-candado de clientes se prepara fuera de la transacción de venta,
// porque el DDL hace commit implícito.
cl_asegurar_tabla($conexion);

// Obtener configuración del sistema

// Funciones auxiliares
function diaSemana($fecha)
{
    return date('N', strtotime($fecha));
}

function semanaAno($fecha)
{
    return date('W', strtotime($fecha));
}

// Validar acción
if (isset($_REQUEST['action']) && !empty($_REQUEST['action'])) {
    $action = $_REQUEST['action'];

    switch ($action) {
        case 'enviarPedidos':
            procesarCarritos();
            break;

        case 'logErrorVenta':
            logErrorVenta();
            break;
        case 'verificarExistenciaPedido':
            verificarExistenciaPedido();
            break;

        default:
            echo json_encode(['status' => false, 'data' => 'No se ha especificado una acción']);
    }
} else {
    echo json_encode(['status' => false, 'data' => 'No se ha especificado una acción']);
}

// -----------------------------------------------------------
// FUNCIONES
// -----------------------------------------------------------

function verificarExistenciaPedido()
{
    global $conexion;
    header('Content-Type: application/json; charset=utf-8');

    // Recibimos el ID único que viene desde IndexedDB
    $pedido_id = $_REQUEST['pedido_id'] ?? '';

    if (empty($pedido_id)) {
        echo json_encode(['existe' => false, 'error' => 'ID de pedido no proporcionado']);
        exit;
    }

    $stmt = $conexion->prepare("SELECT COUNT(*) AS total FROM orden WHERE id_pedido = ?");

    if ($stmt) {
        $stmt->bind_param("s", $pedido_id);
        $stmt->execute();
        $resultado = $stmt->get_result()->fetch_assoc();

        // Si el conteo es mayor a 0, significa que el pedido ya está seguro en la BD
        if ($resultado && $resultado['total'] > 0) {
            echo json_encode(['existe' => true]);
        } else {
            echo json_encode(['existe' => false]);
        }
        $stmt->close();
    } else {
        echo json_encode(['existe' => false, 'error' => $conexion->error]);
    }
    exit;
}


function logErrorVenta()
{
    global $conexion;
    $pedido = $_REQUEST['pedido'] ?? '';
    $errorMsg = $_REQUEST['error'] ?? '';
    $bss_id = $_SESSION["bss_id"];
    $sucursal_id = $_SESSION["sucursal"];


    $stmt = $conexion->prepare("INSERT INTO errores_ventas (venta, error_msg, bss_id, sucursal_id) VALUES (?, ?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param("ssii", $pedido, $errorMsg, $bss_id, $sucursal_id);
        $stmt->execute();
        echo json_encode(['status' => true]);
    } else {
        echo json_encode(['status' => false, 'error' => $conexion->error]);
    }
}

function procesarCarritos()
{
    global $conexion;

    // DDL fuera de la transacción de venta: el ALTER TABLE hace commit implícito.
    credito_asegurar_columnas($conexion);
    sp_preparar_venta($conexion, (int) ($_SESSION['bss_id'] ?? 0));

    $pedidos = $_REQUEST['pedidos'];
    // recorre pedidos, cada pedido es un carrito. que posee un 'metodoPago', despacho (puede se placeOrder o placeOrderCredito), y un array de productos
    $pedidos = json_decode($pedidos, true);
    if (empty($pedidos)) {
        echo json_encode(['status' => false, 'data' => 'No hay pedidos para procesar']);
        return;
    }

    $errores = [];
    $ordenIds = [];

    // Inicializar array de órdenes procesadas en sesión si no existe
    if (!isset($_SESSION['processed_orders'])) {
        $_SESSION['processed_orders'] = [];
    }

    foreach ($pedidos as $pedido) {
        $idPedido = $pedido['id'];

        // Verificar si el pedido ya fue procesado
        if (in_array($idPedido, $_SESSION['processed_orders'])) {
            // Ya fue procesado, se ignora pero no se reporta como error para que el cliente limpie la cola
            continue;
        }

        $metodoPago = str_replace('option', '', $pedido['metodoPago']);

        $valorFinalBs = $pedido['valorFinalBs'];
        $valorFinalCop = $pedido['valorFinalCop'];
        $despacho = $pedido['despacho'];
        $productos = $pedido['productos'];
        $idPedido = $pedido['id'];
        $cliente = $pedido['datosCliente'] ?? []; // Cliente puede ser un array vacío si no se proporciona información
        $pagosFraccionados = $pedido['pagosFraccionados'] ?? null; // Desglose del pago fraccionado (tipoPago 8)
        $fechaVentaPedido = $pedido['fechaVenta'] ?? null; // Fecha real de la venta (también si se sincroniza offline después)
        $gastoEventual = $pedido['gastoEventual'] ?? null; // Gasto eventual solicitado al descontar productos

        if (empty($productos)) {
            $errores[] = "El pedido con método de pago '$metodoPago' no tiene productos.";
            continue;
        }

        // Crear un nuevo carrito
        $cart = new Cart;

        // Agregar productos al carrito
        foreach ($productos as $producto) {
            agregarAlCarrito($cart, $producto);
        }

        // Procesar la orden según el método de pago
        $tipoVeta = ($despacho == '2' ? 'credito' : 'contado'); // Credito/contado

        $respuesta = procesarOrden(
            $conexion,
            $cart,
            $tipoVeta,
            $despacho,
            $metodoPago,
            $valorFinalBs,
            $valorFinalCop,
            $cliente,
            $idPedido,
            $pagosFraccionados,
            $fechaVentaPedido,
            $gastoEventual
        );
        if (!$respuesta['status']) {
            $errores[$idPedido] = $respuesta['data'];
        } else {
            // Marcar como procesado exitosamente
            $_SESSION['processed_orders'][] = $idPedido;
            if (!empty($respuesta['order_id'])) {
                $ordenIds[] = $respuesta['order_id'];
            }

            // Limitar el tamaño del historial para ahorrar memoria (últimos 50)
            if (count($_SESSION['processed_orders']) > 50) {
                array_shift($_SESSION['processed_orders']);
            }
        }

        $cart->destroy();
    }
    if (empty($errores)) {
        echo json_encode(['status' => true, 'data' => 'Venta guardada correctamente.', 'ids' => $ordenIds]);
    } else {
        echo json_encode(['status' => false, 'data' => $errores]);
    }
}



function agregarAlCarrito($cart, $producto)
{
    $mayor = $producto['mayor'] == 'undefined' ? '0' : ($producto['mayor'] ?? 0);

    $itemData = [
        'id' => $producto['id'],
        'name' => $producto['name'],
        'price_C' => $producto['price_C'],
        'price_C_Bs' => $producto['price_C_Bs'],
        'price_C_Cop' => $producto['price_C_Cop'],
        'price' => floatval($producto['price']),
        'pricePeso' => floatval($producto['pricePeso']),
        'priceBolivar' => floatval($producto['priceBolivar']),
        'qty' => $producto['qty'],
        'mayor' => $mayor,
        'cantidadPaca' => $producto['cantidadPaca']
    ];

    $cart->insert($itemData);
}


function es_venta_mayor($cart, $conexion = null, $bssId = 0)
{
    $ids = [];
    foreach ($cart->contents() as $item) {
        $id = (int) ($item['id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if ($ids && $conexion && $bssId > 0) {
        $in = implode(',', array_values($ids));
        $res = $conexion->query(
            "SELECT 1 FROM productos WHERE bss_id = " . (int) $bssId . " AND mayor = '1' AND id IN ($in) LIMIT 1"
        );
        if ($res) {
            return $res->num_rows > 0;
        }
    }
    // Sin datos de BD para verificar, no se asume venta al mayor.
    return false;
}

/* * Procesa la orden de compra, ya sea al contado o a crédito.
 * @param object $conexion Conexión a la base de datos.
 * @param object $cart Objeto del carrito de compras.
 * @param string $tipoVenta Tipo de venta ( 1 es venta normal. 2 es credito, 3 es descuento, 4 es venta al mayor ).
 * @param int $compraTipo Tipo de compra (1 para detal, 2 para mayor).
 * @param int $pagoTipo Tipo de pago (Punto, biopago, pesos, etc).
 * @param float $precioBs Precio en bolívares.
 * @param float $precioCop Precio en pesos colombianos.
 */

function procesarOrden($conexion, $cart, $tipo = 'contado', $tipoVenta = 1, $pagoTipo = 0, $precioBs = 0, $precioCop = 0, $cliente = ['nombre' => '', 'cedula' => '', 'telefono' => ''], $idPedido = null, $pagosFraccionados = null, $fechaVentaPedido = null, $gastoEventual = null)
{
    global $id_sucursal, $bss_id, $registro_clientes;
    $limitarVentaSinStock = sp_limitar_venta_sin_stock($conexion, (int) $bss_id);

    if ($cart->total_items() <= 0 || empty($_SESSION['id'])) {
        echo json_encode(['status' => false, 'data' => 'No hay productos en el carrito']);
        return;
    }

    $conexion->begin_transaction();

    try {
        // Se captura antes de reclasificar la venta al mayor: el gasto eventual
        // solo aplica a los descuentos de stock (despacho 3).
        $esDescuento = ((int) $tipoVenta === 3);
        // Datos base
        $precioCopRaw = (float) ($precioCop ?? 0);
        $precioCop = formatPeso($precioCopRaw);

        // Fecha real de la venta: el POS la envía; si es un pedido viejo de offline
        // sin ese campo, se recupera del timestamp con el que se generó su id.
        $tsVenta = false;
        if (is_string($fechaVentaPedido) && trim($fechaVentaPedido) !== '') {
            $tsVenta = strtotime($fechaVentaPedido);
        }
        if (($tsVenta === false || $tsVenta <= 0) && !empty($idPedido) && preg_match('/^(\d{10,13})/', (string) $idPedido, $mId)) {
            $tsVenta = strlen($mId[1]) > 10 ? (int) ($mId[1] / 1000) : (int) $mId[1];
        }
        if ($tsVenta === false || $tsVenta <= 0) {
            $tsVenta = time();
        }
        // Reloj del dispositivo adelantado: no permitir fechas de venta futuras.
        if ($tsVenta > time() + 86400) {
            $tsVenta = time();
        }
        $createdVenta = date('Y-m-d H:i:s', $tsVenta);
        $fechaVenta = date('Y-m-d', $tsVenta);
        $mes = date('Y-m', $tsVenta);
        $ano = date('Y', $tsVenta);
        $semana = date('o-W', $tsVenta);
        $dia = date('N', $tsVenta);

        $valorFinalVenta = $cart->total();
        $compraTipo = 1; // Detal por defecto
        if ($tipo == 'credito') {
            $tipoVenta = 2;
        }

        // verifica el $cart, si hay algun producto al mayor, el statuV pasa a ser 4
        if (es_venta_mayor($cart, $conexion, (int) $bss_id)) {
            $compraTipo = 4; // Venta al mayor
            if ($tipo == 'credito') {
                $pagoTipo = 4;
            } else {
                $tipoVenta = 4;
            }
        }

        // Pago fraccionado: normaliza y valida el desglose antes de tocar la BD.
        // La cobertura se mide contra los mismos totales que usa el POS: cada
        // moneda con su total completo vale por el 100% del carrito.
        $pf = [];
        if ((string) $pagoTipo === '8') {
            if (!is_array($pagosFraccionados)) {
                throw new Exception('Falta el desglose del pago fraccionado.');
            }
            $clavesFraccion = ['punto', 'pagoMovil', 'transferencia', 'bioPago', 'efectivo', 'dolares', 'pesos'];
            $sumaBs = 0;
            $sumaCop = 0;
            $sumaUsd = 0;
            foreach ($clavesFraccion as $clave) {
                $valor = $pagosFraccionados[$clave] ?? 0;
                if (!is_numeric($valor) || !is_finite((float) $valor) || (float) $valor < 0) {
                    throw new Exception("Monto inválido en el pago fraccionado ($clave).");
                }
                $pf[$clave] = (float) $valor;
            }
            $sumaBs = $pf['punto'] + $pf['pagoMovil'] + $pf['transferencia'] + $pf['bioPago'] + $pf['efectivo'];
            $sumaCop = $pf['pesos'];
            $sumaUsd = $pf['dolares'];
            if (($sumaBs + $sumaCop + $sumaUsd) <= 0) {
                throw new Exception('El pago fraccionado no tiene montos.');
            }

            $totalBs = (float) $precioBs;
            $totalCop = $precioCopRaw;
            $totalUsd = (float) $valorFinalVenta;
            $cobertura = 0;
            if ($totalBs > 0) $cobertura += $sumaBs / $totalBs;
            if ($totalCop > 0) $cobertura += $sumaCop / $totalCop;
            if ($totalUsd > 0) $cobertura += $sumaUsd / $totalUsd;

            if ((1 - $cobertura) * $totalUsd > 0.02) {
                throw new Exception('El pago fraccionado no cubre el total de la venta.');
            }
        }

        // Datos del cliente normalizados: la cédula identifica al cliente
        // dentro del negocio, así que se guarda sin espacios.
        $cedula = trim((string) ($cliente['cedula'] ?? ''));

        // Registra el cliente solo si no existe (misma cédula + negocio).
        if ($registro_clientes == 1 || $tipo === 'credito') {
            cl_registrar(
                $conexion,
                (int) $bss_id,
                (int) $id_sucursal,
                $cedula,
                trim((string) ($cliente['nombre'] ?? '')),
                trim((string) ($cliente['telefono'] ?? ''))
            );
        }

        // Idempotencia de sincronización: el id_pedido es único. Si el POS reintenta
        // un pedido offline que ya se guardó, se responde éxito sin duplicarlo.
        if (!empty($idPedido)) {
            $stmtDup = $conexion->prepare("SELECT id FROM orden WHERE id_pedido = ? LIMIT 1");
            if (!$stmtDup) {
                throw new Exception("Error al preparar la validación de duplicados: " . $conexion->error);
            }
            $stmtDup->bind_param("s", $idPedido);
            $stmtDup->execute();
            $duplicado = $stmtDup->get_result()->fetch_assoc();
            $stmtDup->close();
            if ($duplicado) {
                $conexion->rollback();
                $cart->destroy();
                return ['status' => true];
            }
        }

        // Registrar orden
        $stmt = $conexion->prepare("
        INSERT INTO orden (
            status, usuario, total_price, created, modified, fecha,
            semana, ano, total_price_bs, total_price_cop,  tipoPago,
            dia, id_sucursal, bss_id, id_pedido, cliente
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

        if (!$stmt) {
            throw new Exception("Error al preparar la consulta: " . $conexion->error);
        }

        $stmt->bind_param(
            "iissssssddsiiiss",
            $tipoVenta,
            $_SESSION['id'],
            $valorFinalVenta,
            $createdVenta,
            $fechaVenta,
            $mes,
            $semana,
            $ano,
            $precioBs,
            $precioCop,
            $pagoTipo,
            $dia,
            $id_sucursal,
            $bss_id,
            $idPedido,
            $cedula
        );

        if (!$stmt->execute()) {
            if ($conexion->errno == 1062) {
                // Ya se había sincronizado (id_pedido UNIQUE): se cierra sin duplicar.
                $stmt->close();
                $conexion->rollback();
                $cart->destroy();
                return ['status' => true];
            }
            $error = $stmt->error;
            $stmt->close();
            throw new Exception("Error al ejecutar la inserción en orden: " . $error);
        }

        $orderID = $stmt->insert_id;
        $stmt->close();

        if ($orderID <= 0) {
            throw new Exception("No se pudo obtener el ID de la orden insertada.");
        }


        // Guardar artículos


        // Preparar consulta de inserción para orden_articulos
        $insertStmt = $conexion->prepare(
            "INSERT INTO orden_articulos (
            order_id, product_id, quantity, precio, bolivar, peso,
            precio_venta_dolar, precio_venta_bs, precio_venta_cop, id_sucursal, bss_id
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        // Preparar consultas para stock
        // FOR UPDATE: bloquea la fila durante la transacción para que dos cajas
        // simultáneas no se pisen el descuento (antes leían y escribían valores absolutos).
        $stmtStock = $conexion->prepare(
            "SELECT s.stock, s.id_stock, p.mayor, p.cantidad_unidades
               FROM stock s
         INNER JOIN productos p ON p.id = s.id_producto AND p.bss_id = s.bss_id
              WHERE s.id_producto = ? AND s.id_sucursal = ? AND s.bss_id = ?
              LIMIT 1 FOR UPDATE"
        );
        if (!$stmtStock) {
            throw new Exception("No se pudo preparar la consulta de stock: " . $conexion->error);
        }
        // para obtener la cantidad actual
        $updateStmt = $conexion->prepare("UPDATE stock SET stock = ? WHERE id_producto = ? AND id_sucursal = ? AND bss_id = ?");
        $updateStmtMayor = $conexion->prepare("UPDATE stock SET stock = ? WHERE id = ? AND id_sucursal = ? AND bss_id = ?");
        // para actualizar la cantidad actual
        $stmtStockParaMayor = $conexion->prepare("SELECT stock FROM stock WHERE id = ? AND id_sucursal = ? AND bss_id = ? LIMIT 1 FOR UPDATE");
        // Consulta para productos que pertenecen a un combo
        $stmtComboItems = $conexion->prepare("SELECT producto_id, cantidad FROM combo_items WHERE combo_producto_id = ? AND bss_id = ?");


        foreach ($cart->contents() as $item) {

            // Ejecutar inserción del artículo de la orden
            $insertStmt->bind_param(
                "iiddddddddi",
                $orderID,
                $item['id'],
                $item['qty'],
                $item['price_C'],
                $item['price_C_Bs'],
                $item['price_C_Cop'],
                $item['price'],
                $item['priceBolivar'],
                $item['pricePeso'],
                $id_sucursal,
                $bss_id
            );
            // VALIDACIÓN AQUÍ:
            if (!$insertStmt->execute()) {
                throw new Exception("Error al insertar artículo de la orden: " . $insertStmt->error);
            }

            $consumo = canal_consumir(
                $conexion,
                (int) $item['id'],
                (int) $id_sucursal,
                (int) $bss_id,
                (float) $item['qty'],
                (int) $orderID,
                (int) ($_SESSION['id'] ?? 0)
            );
            if (!empty($consumo['error'])) {
                throw new Exception($consumo['error']);
            }
            if (($consumo['modo'] ?? 'NORMAL') === 'CANAL') {
                continue;
            }

            // Verificar si el producto vendido es un combo
            $esCombo = false;
            if ($stmtComboItems) {
                $idProdCombo = (int)$item['id'];
                $stmtComboItems->bind_param("ii", $idProdCombo, $bss_id);
                $stmtComboItems->execute();
                $resCombo = $stmtComboItems->get_result();
                if ($resCombo && $resCombo->num_rows > 0) {
                    $esCombo = true;
                    while ($hijo = $resCombo->fetch_assoc()) {
                        $idHijo = (int)$hijo['producto_id'];
                        $cantHijo = (float)$hijo['cantidad'] * (float)$item['qty'];

                        $consumoHijo = canal_consumir(
                            $conexion,
                            $idHijo,
                            (int) $id_sucursal,
                            (int) $bss_id,
                            $cantHijo,
                            (int) $orderID,
                            (int) ($_SESSION['id'] ?? 0)
                        );
                        if (!empty($consumoHijo['error'])) {
                            throw new Exception($consumoHijo['error']);
                        }
                        if (($consumoHijo['modo'] ?? 'NORMAL') === 'CANAL') {
                            continue;
                        }

                        $faltanteHijo = canal_consumir_variacion(
                            $conexion,
                            $idHijo,
                            (int) $id_sucursal,
                            (int) $bss_id,
                            $cantHijo
                        );
                        if ($faltanteHijo !== null) {
                            if ($limitarVentaSinStock && $faltanteHijo > 0) {
                                throw new Exception('No hay stock suficiente de «' . ($item['name'] ?? 'producto') . '» para completar la venta.');
                            }
                            if ($faltanteHijo > 0) {
                                $pendienteHijo = canal_producto_pendiente($conexion, (int) $idHijo, (int) $bss_id);
                                sp_registrar($conexion, (int) $bss_id, $pendienteHijo, (int) $id_sucursal, (float) $faltanteHijo);
                            }
                            continue;
                        }

                        $stmtStock->bind_param("iii", $idHijo, $id_sucursal, $bss_id);
                        if (!$stmtStock->execute()) {
                            throw new Exception("Error al consultar stock de producto del combo: " . $stmtStock->error);
                        }
                        $resStockHijo = $stmtStock->get_result()->fetch_assoc();
                        $stockActualHijo = (float) ($resStockHijo['stock'] ?? 0);
                        $faltanteStockHijo = max(0, $cantHijo - $stockActualHijo);
                        if ($limitarVentaSinStock && $faltanteStockHijo > 0) {
                            throw new Exception('No hay stock suficiente de «' . ($item['name'] ?? 'producto') . '» para completar la venta.');
                        }
                        $stockNuevoHijo = max(0, $stockActualHijo - $cantHijo);

                        $updateStmt->bind_param("siii", $stockNuevoHijo, $idHijo, $id_sucursal, $bss_id);
                        if (!$updateStmt->execute()) {
                            throw new Exception("Error al descontar stock de producto del combo: " . $updateStmt->error);
                        }
                        if ($faltanteStockHijo > 0) {
                            sp_registrar($conexion, (int) $bss_id, $idHijo, (int) $id_sucursal, $faltanteStockHijo);
                        }
                    }
                }
            }

            if ($esCombo) {
                continue;
            }

            // Datos reales del producto (mayor / cantidad por empaque) desde la BD,
            // no del carrito que envía el cliente. La fila queda bloqueada para la venta.
            $stmtStock->bind_param("iii", $item['id'], $id_sucursal, $bss_id);
            if (!$stmtStock->execute()) {
                throw new Exception("Error al consultar stock del producto: " . $stmtStock->error);
            }
            $filaStockItem = $stmtStock->get_result()->fetch_assoc();
            $esMayorItem = $filaStockItem && (string) ($filaStockItem['mayor'] ?? '0') === '1';

            if ($esMayorItem) {
                $id_stock = (int) ($filaStockItem['id_stock'] ?? 0);
                $unidadesMayor = (float) ($filaStockItem['cantidad_unidades'] ?? 0);
                if ($id_stock <= 0 || $unidadesMayor <= 0) {
                    throw new Exception('El producto al mayor «' . ($item['name'] ?? ('#' . $item['id'])) . '» no tiene cantidad por empaque o producto base asignado en esta sucursal.');
                }

                $stmtStockParaMayor->bind_param("iii", $id_stock, $id_sucursal, $bss_id);
                if (!$stmtStockParaMayor->execute()) {
                    throw new Exception("Error al consultar stock real mayor: " . $stmtStockParaMayor->error);
                }
                $result = $stmtStockParaMayor->get_result()->fetch_assoc();
                $stockActualMayor = (float) ($result['stock'] ?? 0);
                $descontarMayor = (float) $item['qty'] * $unidadesMayor;
                $faltanteMayor = max(0, $descontarMayor - $stockActualMayor);
                if ($limitarVentaSinStock && $faltanteMayor > 0) {
                    throw new Exception('No hay stock suficiente de «' . ($item['name'] ?? 'producto') . '» para completar la venta.');
                }
                $stock = max(0, $stockActualMayor - $descontarMayor);

                $updateStmtMayor->bind_param("diii", $stock, $id_stock, $id_sucursal, $bss_id);
                if (!$updateStmtMayor->execute()) {
                    throw new Exception("Error al actualizar stock de mayor: " . $updateStmtMayor->error);
                }
                if ($faltanteMayor > 0) {
                    sp_registrar($conexion, (int) $bss_id, (int) $id_stock, (int) $id_sucursal, $faltanteMayor);
                }
            } else {

                // Variación: descuenta propia, luego respaldo y por último el padre.
                $faltanteVariacion = canal_consumir_variacion(
                    $conexion,
                    (int) $item['id'],
                    (int) $id_sucursal,
                    (int) $bss_id,
                    (float) $item['qty']
                );

                if ($faltanteVariacion === null) {
                    // Actualizar stock (la fila ya se consultó y bloqueó arriba)
                    $stockActualDetal = (float) ($filaStockItem['stock'] ?? 0);
                    $faltanteDetal = max(0, (float) $item['qty'] - $stockActualDetal);
                    if ($limitarVentaSinStock && $faltanteDetal > 0) {
                        throw new Exception('No hay stock suficiente de «' . ($item['name'] ?? 'producto') . '» para completar la venta.');
                    }
                    $stock = max(0, $stockActualDetal - (float) $item['qty']);


                    $updateStmt->bind_param("diii", $stock, $item['id'], $id_sucursal, $bss_id);
                    if (!$updateStmt->execute()) {
                        throw new Exception("Error al actualizar stock detal: " . $updateStmt->error);
                    }
                    if ($faltanteDetal > 0) {
                        sp_registrar($conexion, (int) $bss_id, (int) $item['id'], (int) $id_sucursal, $faltanteDetal);
                    }
                } else if ($faltanteVariacion > 0) {
                    if ($limitarVentaSinStock) {
                        throw new Exception('No hay stock suficiente de «' . ($item['name'] ?? 'producto') . '» para completar la venta.');
                    }
                    // Lo que no se cubrió con propia/respaldo/padre queda pendiente
                    // del padre, que es la bolsa de stock que se repone.
                    $pendienteVar = canal_producto_pendiente($conexion, (int) $item['id'], (int) $bss_id);
                    sp_registrar($conexion, (int) $bss_id, $pendienteVar, (int) $id_sucursal, (float) $faltanteVariacion);
                }
            }
        }

        // Cerrar todas las sentencias
        $insertStmt->close();
        $stmtStock->close();
        $updateStmt->close();
        $updateStmtMayor->close();
        if ($stmtComboItems) {
            $stmtComboItems->close();
        }

        // Guardar artículos



        // Si es crédito, guardar info, cedula y telefono
        if ($tipo === 'credito') {
            $nombreC = $cliente['nombre'] ?? '';
            $cedulaC = $cliente['cedula'] ?? '';
            $seguimientoC = !empty($cliente['seguimiento_estricto']) ? 1 : 0;
            $fechaLimiteC = null;

            if ($seguimientoC === 1) {
                $fechaLimiteRaw = trim((string) ($cliente['fecha_limite'] ?? ''));
                $fechaLimiteObj = DateTime::createFromFormat('Y-m-d', $fechaLimiteRaw);

                if (!$fechaLimiteObj || $fechaLimiteObj->format('Y-m-d') !== $fechaLimiteRaw) {
                    throw new Exception('Indique una fecha límite válida para el crédito.');
                }

                $fechaLimiteC = $fechaLimiteRaw;
            }

            $stmtC = $conexion->prepare("
                INSERT INTO creditos (
                    order_id, total_price, total_price_bs, total_price_cop, negocio,
                    tipoCompra, bss_id, sucursal_id, cedula, seguimiento_estricto, fecha_limite
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtC->bind_param(
                "idsssiiisis",
                $orderID,
                $valorFinalVenta,
                $precioBs,
                $precioCop,
                $nombreC,
                $compraTipo,
                $bss_id,
                $id_sucursal,
                $cedulaC,
                $seguimientoC,
                $fechaLimiteC
            );
            $stmtC->execute();
            $stmtC->close();
        }

        // Si el pago es fraccionado, guardar el desglose por medio de pago
        if ($pagoTipo == '8' && !empty($pf)) {
            $fracPunto         = $pf['punto'];
            $fracPagoMovil     = $pf['pagoMovil'];
            $fracTransferencia = $pf['transferencia'];
            $fracBioPago       = $pf['bioPago'];
            $fracEfectivo      = $pf['efectivo'];
            $fracPesos         = $pf['pesos'];
            $fracDolares       = $pf['dolares'];

            $stmtFrac = $conexion->prepare("
                INSERT INTO fracciones (id_order, punto, pagoMovil, transferencia, bioPago, efectivo, pesos, dolares, id_sucursal, bss_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            if (!$stmtFrac) {
                throw new Exception("Error al preparar el desglose fraccionado: " . $conexion->error);
            }
            $stmtFrac->bind_param(
                "idddddddii",
                $orderID,
                $fracPunto,
                $fracPagoMovil,
                $fracTransferencia,
                $fracBioPago,
                $fracEfectivo,
                $fracPesos,
                $fracDolares,
                $id_sucursal,
                $bss_id
            );
            if (!$stmtFrac->execute()) {
                $errFrac = $stmtFrac->error;
                $stmtFrac->close();
                throw new Exception("Error al guardar el desglose fraccionado: " . $errFrac);
            }
            $stmtFrac->close();
        }

        // Gasto eventual del descuento: se registra dentro de la misma transacción
        // para que no exista un descuento sin su gasto ni un gasto sin descuento.
        if ($esDescuento && is_array($gastoEventual)) {
            registrar_gasto_eventual(
                $conexion,
                $gastoEventual,
                $valorFinalVenta,
                $fechaVenta,
                date('Y-W', strtotime($fechaVenta)),
                $mes,
                (int) $bss_id,
                (int) $id_sucursal,
                (int) ($_SESSION['id'] ?? 0),
                (int) $orderID
            );
        }

        $conexion->commit(); // Éxito
        resumen_mensual_invalidar($conexion, $bss_id, $id_sucursal, $mes);

        $cart->destroy();

        return ['status' => true, 'order_id' => $orderID];
        echo json_encode(['status' => true, 'data' => $msg, 'id' => $orderID]);
    } catch (Exception $e) {
        $conexion->rollback();
        return ['status' => false, 'data' => 'Error al procesar la orden: ' . $e->getMessage()];
    }
}

/**
 * Registra el valor de un descuento de productos como gasto eventual.
 * Debe ejecutarse dentro de la transacción de la orden.
 */
function registrar_gasto_eventual($conexion, array $gasto, $montoUsd, $fecha, $semana, $mes, $bssId, $idSucursal, $usuarioId, $orderID)
{
    $concepto = trim(strip_tags((string) ($gasto['concepto'] ?? '')));
    $monto = round((float) $montoUsd, 2);

    if ($concepto === '' || $monto <= 0 || $bssId <= 0 || $idSucursal <= 0) {
        return;
    }

    $concepto = function_exists('mb_substr')
        ? mb_substr($concepto, 0, 255, 'UTF-8')
        : substr($concepto, 0, 255);

    $observacion = trim(strip_tags((string) ($gasto['observacion'] ?? '')));
    $referencia = 'Descuento de productos · Orden #' . (int) $orderID;
    $observacion = $observacion !== '' ? ($referencia . '. ' . $observacion) : $referencia;

    // Categoría sugerida por el concepto (mismas reglas del módulo de gastos).
    $categoriaId = null;
    if (function_exists('gasto_sugerir') && function_exists('gasto_resolver_categoria')) {
        $sugerida = gasto_sugerir($concepto);
        if ($sugerida !== null) {
            $resuelta = gasto_resolver_categoria($conexion, (int) $bssId, $sugerida);
            if ($resuelta !== null) {
                $categoriaId = (int) $resuelta['id'];
            }
        }
    }

    // Código secuencial por negocio, igual que aggregarGasto.php.
    $numero = 1;
    $stmtCodigo = $conexion->prepare("SELECT codigo FROM gastos WHERE bss_id = ? ORDER BY id DESC LIMIT 1");
    if ($stmtCodigo) {
        $stmtCodigo->bind_param('i', $bssId);
        $stmtCodigo->execute();
        $filaCodigo = $stmtCodigo->get_result()->fetch_assoc();
        $stmtCodigo->close();
        if ($filaCodigo && !empty($filaCodigo['codigo'])) {
            $numero = (int) substr($filaCodigo['codigo'], 2) + 1;
        }
    }
    $codigo = 'G-' . str_pad((string) $numero, 6, '0', STR_PAD_LEFT);

    $tipo = 'VARIABLE';
    $frecuencia = 'UNICO';
    $moneda = 'USD';
    $tasaCambio = 1.0;

    if ($categoriaId !== null) {
        $stmt = $conexion->prepare(
            "INSERT INTO gastos
             (codigo, fecha, semana, mes, concepto, categoria_id, tipo, frecuencia,
              moneda, monto, tasa_cambio, monto_usd, observacion, usuario_id, id_sucursal, bss_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        if (!$stmt) {
            throw new Exception('No se pudo preparar el gasto eventual: ' . $conexion->error);
        }
        $stmt->bind_param(
            'sssssisssdddsiii',
            $codigo, $fecha, $semana, $mes, $concepto, $categoriaId, $tipo, $frecuencia,
            $moneda, $monto, $tasaCambio, $monto, $observacion, $usuarioId, $idSucursal, $bssId
        );
    } else {
        $stmt = $conexion->prepare(
            "INSERT INTO gastos
             (codigo, fecha, semana, mes, concepto, tipo, frecuencia,
              moneda, monto, tasa_cambio, monto_usd, observacion, usuario_id, id_sucursal, bss_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        if (!$stmt) {
            throw new Exception('No se pudo preparar el gasto eventual: ' . $conexion->error);
        }
        $stmt->bind_param(
            'ssssssssdddsiii',
            $codigo, $fecha, $semana, $mes, $concepto, $tipo, $frecuencia,
            $moneda, $monto, $tasaCambio, $monto, $observacion, $usuarioId, $idSucursal, $bssId
        );
    }

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('No se pudo registrar el gasto eventual: ' . $error);
    }
    $stmt->close();
}
