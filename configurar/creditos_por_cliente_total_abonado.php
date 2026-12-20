<?php

require_once 'configuracion.php';
require_once 'session.php';
require_once '_tasas_cambio.php';
require("_calculadrora_precios.php");

$calculadora = new CalculadoraPrecios($pesoDolar, $peso_bolivar, $dolarBolivar, $bolivar_peso, $bcv, $data_monedas, $conexion, (int) $bss_id);
//header('Content-Type: application/json; charset=utf-8');

// Validar cliente (por cédula si está disponible; si no, por nombre)
$cliente = trim((string) ($_POST['cliente'] ?? ''));
$cedula = trim((string) ($_POST['cedula'] ?? ''));
if ($cliente === '' && $cedula === '') {
    http_response_code(401);
    echo json_encode(['error' => 'No autorizado']);
    exit;
}

// Decodificar arreglo de abonos si existe
//$abonos = [];


$abonos = [];
$nombresAbonos = [];
if ($cliente !== '') $nombresAbonos[$cliente] = true;

// Los abonos se guardan por nombre. Si el cliente tiene créditos con variantes
// de nombre bajo la misma cédula, se incluyen todos para no ocultar abonos.
if ($cedula !== '') {
    $stmtNombres = $conexion->prepare("SELECT DISTINCT TRIM(negocio) AS negocio FROM creditos WHERE TRIM(COALESCE(cedula, '')) = ? AND bss_id = ? AND TRIM(COALESCE(negocio, '')) <> ''");
    if ($stmtNombres) {
        $stmtNombres->bind_param('si', $cedula, $bss_id);
        $stmtNombres->execute();
        $resNombres = $stmtNombres->get_result();
        while ($rowNombre = $resNombres->fetch_assoc()) {
            $nombreCredito = trim((string) ($rowNombre['negocio'] ?? ''));
            if ($nombreCredito !== '') $nombresAbonos[$nombreCredito] = true;
        }
        $stmtNombres->close();
    }
}

if ($nombresAbonos) {
    $listaNombres = array_keys($nombresAbonos);
    $marcadores = implode(',', array_fill(0, count($listaNombres), '?'));
    $stmt = $conexion->prepare("SELECT * FROM abonos WHERE bss_id = ? AND cliente IN ($marcadores) ORDER BY id ASC");
    if ($stmt) {
        $tipos = 'i' . str_repeat('s', count($listaNombres));
        $parametros = array_merge([$bss_id], $listaNombres);
        $stmt->bind_param($tipos, ...$parametros);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $abonos[] = [
                "id"  => $row["id"],
                "monto"  => $row["monto"],
                "moneda" => $row["moneda"],
                "fecha"  => $row["fecha"]
            ];
        }

        $stmt->close();
    }
}



/*if (!empty($_POST['abonos'])) {
    $json = $_POST['abonos'];
    $abonos = json_decode($json, true);
    if (!is_array($abonos)) $abonos = [];
}
*/






/*

echo 'Recibe 1$ y es Venezolano';
print_r($calculadora->convertirMonto(1, 'usd', 'v'));
echo "<br>";
echo 'Recibe 1$ y es Colombiano';
print_r($calculadora->convertirMonto(1, 'usd', 'c'));
echo "<br>";
echo 'Recibe 125 bs y es Venezolano';
print_r($calculadora->convertirMonto(125, 'bs', 'v'));
echo "<br>";
echo 'Recibe 125 bs y es Colombiano';
print_r($calculadora->convertirMonto(125, 'bs', 'c'));
echo "<br>";
echo 'Recibe 4000 pesos y es Venezolano';
print_r($calculadora->convertirMonto(4000, 'cop', 'v'));
echo "<br>";
echo 'Recibe 4000 pesos y es Colombiano';
print_r($calculadora->convertirMonto(4000, 'cop', 'c'));
echo "<br>";
*/




function datosProductos($producto)
{
    global $conexion, $pesoDolar, $peso_bolivar, $dolarBolivar, $calculadora;

    $sql = "SELECT * FROM productos WHERE id = ? AND activo = 0 LIMIT 1";
    $stmt = $conexion->prepare($sql);
    $stmt->bind_param('i', $producto);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) return null;

    $precios = $calculadora->calcularPrecios($row);

    $cantidadUnidad = $row['cantidad_unidades'];
    $origen = $row['origen'];
    $precioDolarCompra = $row['precio_compra'] / $cantidadUnidad;
    $precioDolarVenta = round($precioDolarCompra * (1 + $row['porcentaje'] / 100), 2);
    $precioPesoVenta = formatPesoVista($precioDolarVenta * $pesoDolar);

    $precioBsVenta = $origen === 'c'
        ? ($precioPesoVenta / $peso_bolivar) / 1000
        : $precioDolarVenta * $dolarBolivar;

    $nombre = strtoupper(preg_replace('/[^A-Za-z0-9\s]/', '', $row['nombre']));

    return [
        'id' => (int)$row['id'],
        'stock' => (int)$row['stock'],
        'nombre' => $nombre,
        'precio_dolar_visible' => (float)$precios['precio_venta_dolar'],
        'precio_peso_visible' => (float)$precios['precio_venta_peso'],
        'precio_bs_visible' => (float)$precios['precio_venta_bs'],
        'codigo' => $row['codigo'],
        'origen' => $row['origen'],
    ];
}

function getProductos($orderId)
{
    global $conexion;
    $stmt = $conexion->prepare("SELECT product_id, quantity, precio_venta_dolar, precio_venta_bs, precio_venta_cop FROM orden_articulos WHERE order_id = ?");
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $res = $stmt->get_result();

    $productos = [];
    while ($row = $res->fetch_assoc()) {
        $datos = datosProductos($row['product_id']);
        if (empty($datos)) continue;

        // Precio realmente cobrado en la venta: conserva precios especiales y las
        // tasas del momento. Si el artículo no tiene precio guardado, se usa el
        // precio del catálogo como respaldo.
        $usd = (float) $row['precio_venta_dolar'];
        if ($usd > 0) {
            $bs  = (float) $row['precio_venta_bs'];
            $cop = (float) $row['precio_venta_cop'];
            $datos['precio_dolar_visible'] = $usd;
            if ($bs > 0)  $datos['precio_bs_visible']  = $bs;
            if ($cop > 0) $datos['precio_peso_visible'] = $cop;
        }

        $datos['cantidad'] = (float)$row['quantity']; // Agregar cantidad al array de datos

        $productos[] = [
            'id' => (int)$row['product_id'],
            'cantidad' => (float)$row['quantity'],
            'datos' => $datos,
        ];
    }
    $stmt->close();
    return $productos;
}

function aplicarAbonos($productos, $abonos)
{
    global $calculadora;

    $aliasMonedas = [
        'DOLARES'   => 'usd',
        'PESOS'     => 'cop',
        'BOLIVARES' => 'bs',
        'USD'       => 'usd',
        'COP'       => 'cop',
        'BS'        => 'bs',
    ];

    // Convertimos abonos a arreglo por moneda
    $abonosDisponibles = ['usd' => 0, 'cop' => 0, 'bs' => 0];
    foreach ($abonos as $abono) {
        $moneda = strtoupper(trim($abono['moneda'] ?? ''));
        $clave = $aliasMonedas[$moneda] ?? null;
        if ($clave && isset($abono['monto']) && is_numeric($abono['monto'])) {
            $abonosDisponibles[$clave] += (float)$abono['monto'];
        }
    }

    $restantes = ['usd' => 0, 'cop' => 0, 'bs' => 0];

    // Aplicar abonos a cada producto
    foreach ($productos as &$producto) {

        $monedas = ['usd', 'cop', 'bs'];
        $pagadoTotal = false;

        foreach ($monedas as $moneda) {
            $clave = 'total_' . $moneda;
            if (!isset($producto[$clave]) || $producto[$clave] <= 0) continue; // SI LA MONEDA NO EXISTE O ES CERO, SALTAR

            $valorProducto = $producto[$clave]; // ya incluye la cantidad
            $abonoDisponible = $abonosDisponibles[$moneda];

            if ($abonoDisponible >= $valorProducto) {
                // Cubierto totalmente en esta moneda → poner todos los montos en 0
                $abonosDisponibles[$moneda] -= $valorProducto;
                // Actualiza el abono con el valor restante despues de cubrir el valor del producto

                foreach ($monedas as $m) {
                    $producto['total_' . $m] = 0;
                }

                $pagadoTotal = true;
                break; // Salimos del foreach monedas
            } elseif ($abonoDisponible > 0) {
                // Aplicar abono parcial

                $montos = $calculadora->convertirMonto($abonoDisponible, $moneda, $producto['origen'], $producto);

                /*   echo "<pre>";
                print_r($montos);
                echo "</pre>";
*/

                foreach ($montos as $m => $monto) {
                    // Las conversiones se redondean por moneda; sin el max() un abono
                    // completo deja céntimos negativos en el producto.
                    $producto['total_' . $m] = max(0, $producto['total_' . $m] - $monto);
                }

                $abonosDisponibles[$moneda] = 0;

                //  




            }
        }

        // Si no fue pagado totalmente, sumamos la deuda restante
        if (!$pagadoTotal) {
            foreach ($monedas as $moneda) {
                $restantes[$moneda] += $producto['total_' . $moneda];
            }
        }
    }

    unset($producto); // buena práctica

    // Si en dólares ya no queda deuda, lo que sobre en Bs/Cop son residuos de
    // redondeo de las conversiones: se muestran en cero, no como deuda pendiente.
    if (round($restantes['usd'], 2) <= 0) {
        $restantes = ['usd' => 0, 'cop' => 0, 'bs' => 0];
        foreach ($productos as &$producto) {
            $producto['total_usd'] = $producto['total_cop'] = $producto['total_bs'] = 0;
        }
        unset($producto);
    }

    return [$productos, $restantes];
}

// ───── Obtener productos de créditos activos ─────
$sql = "SELECT creditos.order_id,
               creditos.sucursal_id,
               S.nombre AS sucursal,
               U.nombre AS usuario,
               creditos.total_price as total_inicial_dolares,
               creditos.total_price_bs as total_inicial_bs,
               creditos.total_price_cop as total_inicial_cop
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

$productosGlobales = [];
$sucursalesGlobales = [];
$usuariosGlobales = [];

while ($row = $res->fetch_assoc()) {
    $sucursalNombre = trim((string) ($row['sucursal'] ?? ''));
    if ($sucursalNombre === '') {
        $sucursalNombre = 'Sin sucursal';
    }
    if (!in_array($sucursalNombre, $sucursalesGlobales, true)) {
        $sucursalesGlobales[] = $sucursalNombre;
    }

    $usuarioNombre = trim((string) ($row['usuario'] ?? ''));
    if ($usuarioNombre === '') {
        $usuarioNombre = 'Sin usuario';
    }
    if (!in_array($usuarioNombre, $usuariosGlobales, true)) {
        $usuariosGlobales[] = $usuarioNombre;
    }

    $productos = getProductos($row['order_id']);

    // cuenta los registros en $productos
    if (count($productos) === 0) continue;



    foreach ($productos as $p) {
        $datos = $p['datos'];
        if (!isset($datos['precio_dolar_visible'])) continue;
        $cantidad = $p['cantidad'];

        $totalUSD = $datos['precio_dolar_visible'] * $cantidad;
        $totalCOP = $datos['precio_peso_visible'] * $cantidad;
        $totalBS  = $datos['precio_bs_visible'] * $cantidad;

        $productosGlobales[] = [
            'id' => $datos['id'],
            'codigo' => $datos['codigo'],
            'nombre' => $datos['nombre'],
            'origen' => $datos['origen'],
            'stock' => $datos['stock'],
            'sucursal' => $sucursalNombre,
            'usuario' => $usuarioNombre,
            'precio_dolar' => $datos['precio_dolar_visible'],
            'precio_peso'  => $datos['precio_peso_visible'],
            'precio_bs'    => $datos['precio_bs_visible'],
            'cantidad'     => $cantidad,
            'total_usd'    => $totalUSD,
            'total_cop'    => $totalCOP,
            'total_bs'     => $totalBS,
            'total_inicial_dolares' => $row['total_inicial_dolares'],
            'total_inicial_bs' => $row['total_inicial_bs'],
            'total_inicial_cop' => $row['total_inicial_cop'],
        ];
    }
}
$stmt->close();

usort($productosGlobales, function ($a, $b) {
    return strcmp($a['origen'], $b['origen']);
});

// Aplicar abonos si hay
[$productosAjustados, $deudaRestante] = aplicarAbonos($productosGlobales, $abonos);

//echo '<pre>';
// Respuesta final
sort($sucursalesGlobales, SORT_NATURAL | SORT_FLAG_CASE);
sort($usuariosGlobales, SORT_NATURAL | SORT_FLAG_CASE);
echo json_encode([
    'deuda_restante' => $deudaRestante,
    'productos'      => $productosAjustados,
    'abonos'         => $abonos, // Muestra los abonos aplicados
    'sucursales'     => $sucursalesGlobales,
    'usuarios'       => $usuariosGlobales,
], JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK | JSON_PRETTY_PRINT);
