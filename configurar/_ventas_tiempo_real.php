<?php

/**
 * Módulo "Ventas en tiempo real".
 *
 * Agrega la entrada de menú dentro de la categoría existente de ventas.
 * Se ejecuta también desde includes/menu.php para que el módulo quede
 * disponible sin depender de que la migración se haya corrido a mano.
 */
function vtr_asegurar_menu($conexion): bool
{
    static $listo = null;
    if ($listo !== null) {
        return $listo;
    }

    $categoria = '';
    // Se toma la categoría real del módulo de ventas para no duplicar
    // secciones si la instalación usa "ventas", "Ventas" u otro nombre.
    foreach (['ventas.php', 'listaVentas.php', 'listaVentas_semana.php', 'listaVentas_mes.php'] as $dir) {
        $stmt = $conexion->prepare(
            "SELECT categoria FROM menu
              WHERE dir = ? AND categoria IS NOT NULL AND categoria <> ''
              ORDER BY id ASC
              LIMIT 1"
        );
        if (!$stmt) {
            continue;
        }
        $stmt->bind_param('s', $dir);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($fila && trim((string) $fila['categoria']) !== '') {
            $categoria = (string) $fila['categoria'];
            break;
        }
    }
    if ($categoria === '') {
        $categoria = 'ventas';
    }

    $stmt = $conexion->prepare(
        "INSERT INTO menu (categoria, nombre, dir, icono, admin)
         SELECT ?, 'Ventas en tiempo real', 'ventas_tiempo_real.php', 'pulse-outline', 0
         FROM DUAL
         WHERE NOT EXISTS (SELECT 1 FROM menu WHERE dir = 'ventas_tiempo_real.php')"
    );
    if (!$stmt) {
        return $listo = false;
    }
    $stmt->bind_param('s', $categoria);
    $ok = $stmt->execute();
    $stmt->close();

    return $listo = (bool) $ok;
}

/**
 * Indica si la lista de permisos de la sesión incluye el módulo.
 * El login guarda permisos como [id_menu => dir] y algunos permisos
 * internos como valores sueltos dentro del mismo arreglo.
 */
function vtr_permiso_en_sesion($permisos): bool
{
    if (!is_array($permisos)) {
        return false;
    }
    foreach ($permisos as $item) {
        if ($item === 'ventas_tiempo_real.php') {
            return true;
        }
        if (is_array($item) && in_array('ventas_tiempo_real.php', $item, true)) {
            return true;
        }
    }
    return false;
}

/**
 * Permiso efectivo para ver el módulo. Si el permiso se otorgó después del
 * login, la sesión todavía no lo trae; se consulta la base de datos como
 * respaldo, igual que en los demás módulos recientes.
 */
function vtr_tiene_permiso($conexion, int $usuarioId, $permisos = null, bool $usarRespaldo = true): bool
{
    if (vtr_permiso_en_sesion($permisos)) {
        return true;
    }
    if (!$usarRespaldo || $usuarioId <= 0) {
        return false;
    }
    $stmt = $conexion->prepare(
        "SELECT up.id
           FROM users_permisos up
           INNER JOIN menu m ON m.id = up.id_item_menu
          WHERE up.id_user = ? AND m.dir = 'ventas_tiempo_real.php'
          LIMIT 1"
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $usuarioId);
    $stmt->execute();
    $tiene = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $tiene;
}
