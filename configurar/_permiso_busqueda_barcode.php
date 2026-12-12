<?php

/**
 * Permiso "Buscar productos con código de barras".
 *
 * Los usuarios estándar lo tienen por defecto. El administrador puede quitarlo
 * desde el módulo de permisos; cuando no lo tienen, el buscador del POS solo
 * muestra productos cuyo código de barras no sea real (rellenos como "0").
 *
 * La fila del permiso vive en `menu` con `dir = ''`, igual que el permiso de
 * venta al mayor, para que no aparezca como opción de menú.
 */

const PBC_PERMISO_NOMBRE = 'Buscar productos con código de barras';

/**
 * Devuelve el id del permiso. Si no existe y $crear es true, lo crea.
 * Cuando se crea por primera vez y $asignarPorDefecto es true, se concede a
 * todos los usuarios estándar existentes.
 */
function pbc_permiso_id($conexion, bool $crear = false, bool $asignarPorDefecto = false): int
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }

    $nombre = PBC_PERMISO_NOMBRE;
    $stmt = $conexion->prepare("SELECT id FROM menu WHERE nombre = ? ORDER BY id ASC LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $nombre);
        $stmt->execute();
        $res = $stmt->get_result();
        $fila = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        if ($fila) {
            return $id = (int) $fila['id'];
        }
    }

    if (!$crear) {
        return 0;
    }

    $categoria = 'ventas';
    $dir = '';
    $icono = 'barcode-outline';
    $admin = 0;

    // Idempotente ante dos peticiones simultáneas.
    $stmtIns = $conexion->prepare(
        "INSERT INTO menu (categoria, nombre, dir, icono, admin)
         SELECT ?, ?, ?, ?, ? FROM DUAL
          WHERE NOT EXISTS (SELECT 1 FROM menu WHERE nombre = ?)"
    );
    if (!$stmtIns) {
        return 0;
    }
    $stmtIns->bind_param('ssssis', $categoria, $nombre, $dir, $icono, $admin, $nombre);
    $stmtIns->execute();
    $stmtIns->close();

    $stmt = $conexion->prepare("SELECT id FROM menu WHERE nombre = ? ORDER BY id ASC LIMIT 1");
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('s', $nombre);
    $stmt->execute();
    $res = $stmt->get_result();
    $fila = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$fila) {
        return 0;
    }

    $id = (int) $fila['id'];
    if ($asignarPorDefecto) {
        pbc_asignar_por_defecto($conexion, $id);
    }

    return $id;
}

/** Concede el permiso a todos los usuarios estándar que aún no lo tengan. */
function pbc_asignar_por_defecto($conexion, int $permisoId): void
{
    if ($permisoId <= 0) {
        return;
    }

    $stmt = $conexion->prepare(
        "INSERT INTO users_permisos (id_user, id_item_menu)
         SELECT u.id, ?
           FROM usuarios u
           LEFT JOIN users_permisos up
             ON up.id_user = u.id AND up.id_item_menu = ?
          WHERE u.nivel <> 1 AND up.id_user IS NULL"
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('ii', $permisoId, $permisoId);
    $stmt->execute();
    $stmt->close();
}

/** Concede el permiso a un usuario concreto si todavía no lo tiene. */
function pbc_asignar_a_usuario($conexion, int $usuarioId, int $permisoId): void
{
    if ($usuarioId <= 0 || $permisoId <= 0) {
        return;
    }

    $stmt = $conexion->prepare(
        "INSERT INTO users_permisos (id_user, id_item_menu)
         SELECT u.id, ?
           FROM usuarios u
           LEFT JOIN users_permisos up
             ON up.id_user = u.id AND up.id_item_menu = ?
          WHERE u.id = ? AND up.id_user IS NULL"
    );
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('iii', $permisoId, $permisoId, $usuarioId);
    $stmt->execute();
    $stmt->close();
}

/** Indica si el usuario tiene concedido el permiso. */
function pbc_usuario_tiene_permiso($conexion, int $usuarioId, int $permisoId): bool
{
    if ($usuarioId <= 0 || $permisoId <= 0) {
        return false;
    }

    $stmt = $conexion->prepare("SELECT 1 FROM users_permisos WHERE id_user = ? AND id_item_menu = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ii', $usuarioId, $permisoId);
    $stmt->execute();
    $res = $stmt->get_result();
    $tiene = $res ? (bool) $res->fetch_assoc() : false;
    $stmt->close();

    return $tiene;
}

/**
 * Determina si un código de barras es real y no un relleno del campo.
 *
 * Se considera real si, ya recortado, tiene al menos 6 caracteres, contiene
 * al menos un dígito y no es el mismo carácter repetido (000000, 111111, etc.).
 * Los códigos que no cumplen (0, 123, "SIN CODIGO", ...) se tratan como falsos
 * y esos productos siguen disponibles para la búsqueda manual.
 */
function pbc_codigo_barras_real($codigo): bool
{
    $codigo = trim((string) $codigo);
    if ($codigo === '' || strlen($codigo) < 6) {
        return false;
    }
    if (!preg_match('/\d/', $codigo)) {
        return false;
    }
    if (preg_match('/^(.)\1*$/s', $codigo)) {
        return false;
    }

    return true;
}
