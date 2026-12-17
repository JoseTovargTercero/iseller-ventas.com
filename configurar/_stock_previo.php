<?php

/**
 * Utilidades para guardar la existencia previa (antes de mover el stock) en
 * los documentos de inventario: compras (con y sin factura), traslados y
 * detalles de asignaciones entre sucursales.
 *
 * Las columnas se agregan automaticamente en el primer uso para que las
 * instalaciones existentes funcionen aun sin ejecutar la migracion 043.
 */

function sp_columna_existe($conexion, string $tabla, string $columna): bool
{
    $tabla = preg_replace('/[^a-zA-Z0-9_]/', '', $tabla);
    $columna = preg_replace('/[^a-zA-Z0-9_]/', '', $columna);
    if ($tabla === '' || $columna === '') {
        return false;
    }

    $res = @$conexion->query("SHOW COLUMNS FROM `{$tabla}` LIKE '{$columna}'");
    if ($res && $res->num_rows > 0) {
        $res->free();
        return true;
    }
    if ($res) {
        $res->free();
    }
    return false;
}

function sp_agregar_columna_si_falta($conexion, string $tabla, string $columna, string $definicion): bool
{
    $tabla = preg_replace('/[^a-zA-Z0-9_]/', '', $tabla);
    $columna = preg_replace('/[^a-zA-Z0-9_]/', '', $columna);
    if ($tabla === '' || $columna === '') {
        return false;
    }

    if (sp_columna_existe($conexion, $tabla, $columna)) {
        return true;
    }

    @$conexion->query("ALTER TABLE `{$tabla}` ADD COLUMN `{$columna}` {$definicion}");

    // Otra peticion pudo agregarla al mismo tiempo.
    return sp_columna_existe($conexion, $tabla, $columna);
}

function sp_asegurar_columnas($conexion, string $tabla, array $columnas): bool
{
    foreach ($columnas as $columna => $definicion) {
        if (!sp_agregar_columna_si_falta($conexion, $tabla, (string) $columna, (string) $definicion)) {
            return false;
        }
    }
    return true;
}

/**
 * Columnas de stock previo y observacion en las lineas de compra
 * (con o sin factura).
 */
function sp_asegurar_compras($conexion): bool
{
    static $listo = null;
    if ($listo !== null) {
        return $listo;
    }

    return $listo = sp_asegurar_columnas($conexion, 'compras', [
        'stock_anterior' => 'DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `cantidad`',
        'stock_nuevo'    => 'DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `stock_anterior`',
        'observacion'    => 'TEXT NULL AFTER `cantidad`',
    ]);
}

/**
 * Columnas de stock previo de origen y destino en cada traslado.
 * La tabla stock_traslados debe existir (ver _stock_traslados.php).
 */
function sp_asegurar_stock_traslados($conexion): bool
{
    static $listo = null;
    if ($listo !== null) {
        return $listo;
    }

    return $listo = sp_asegurar_columnas($conexion, 'stock_traslados', [
        'stock_origen_anterior'  => 'DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `sucursal_destino`',
        'stock_origen_nuevo'     => 'DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `stock_origen_anterior`',
        'stock_destino_anterior' => 'DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `stock_origen_nuevo`',
        'stock_destino_nuevo'    => 'DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `stock_destino_anterior`',
    ]);
}

/**
 * Columnas de stock previo de origen y destino en el detalle de asignaciones.
 * La tabla asignaciones_sucursales_detalles debe existir (migracion 016).
 */
function sp_asegurar_asignaciones_detalles($conexion): bool
{
    static $listo = null;
    if ($listo !== null) {
        return $listo;
    }

    return $listo = sp_asegurar_columnas($conexion, 'asignaciones_sucursales_detalles', [
        'stock_origen_anterior'  => 'DECIMAL(15,4) NULL DEFAULT NULL AFTER `subtotal`',
        'stock_origen_nuevo'     => 'DECIMAL(15,4) NULL DEFAULT NULL AFTER `stock_origen_anterior`',
        'stock_destino_anterior' => 'DECIMAL(15,4) NULL DEFAULT NULL AFTER `stock_origen_nuevo`',
        'stock_destino_nuevo'    => 'DECIMAL(15,4) NULL DEFAULT NULL AFTER `stock_destino_anterior`',
    ]);
}
