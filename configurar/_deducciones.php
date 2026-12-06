<?php

/**
 * Deducciones de nómina.
 *
 * Se registran faltas o créditos por consumo de un empleado. Pertenecen a la
 * semana en curso y el cron de gastos recurrentes las descuenta al registrar
 * el pago de la nómina; después de aplicarlas se eliminan.
 */

function ded_asegurar_tabla($conexion): bool
{
    static $listo = null;
    if ($listo !== null) {
        return $listo;
    }

    $sql = "CREATE TABLE IF NOT EXISTS `deducciones` (
        `id`           INT(11)       NOT NULL AUTO_INCREMENT,
        `bss_id`       INT(11)       NOT NULL,
        `id_sucursal`  INT(11)       NOT NULL,
        `empleado_id`  INT(11)       NOT NULL,
        `tipo`         ENUM('FALTA','CREDITO') NOT NULL,
        `monto`        DECIMAL(15,2) NOT NULL DEFAULT 0.00 COMMENT 'Monto en USD',
        `concepto`     VARCHAR(255)  DEFAULT NULL,
        `semana`       VARCHAR(10)   NOT NULL COMMENT 'Y-W de la semana en curso',
        `fecha`        DATE          NOT NULL,
        `usuario_id`   INT(11)       NOT NULL,
        `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_ded_bss_semana` (`bss_id`, `semana`, `empleado_id`),
        KEY `idx_ded_empleado` (`empleado_id`),
        KEY `idx_ded_sucursal` (`bss_id`, `id_sucursal`, `semana`),
        CONSTRAINT `fk_ded_empleado`
            FOREIGN KEY (`empleado_id`) REFERENCES `empleados` (`id`)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    @$conexion->query($sql);

    $res = $conexion->query("SHOW TABLES LIKE 'deducciones'");
    $ok = $res && $res->num_rows > 0;
    if ($res) {
        $res->free();
    }

    return $listo = $ok;
}

/** Separa Empleados de Gastos y agrega el módulo Deducciones al menú. */
function ded_asegurar_menu($conexion): bool
{
    static $listo = null;
    if ($listo !== null) {
        return $listo;
    }

    // Los permisos se guardan por id de menú: mover la fila no los altera.
    $conexion->query(
        "UPDATE `menu`
            SET categoria = 'Empleados'
          WHERE dir = 'empleados.php'
            AND (categoria IS NULL OR categoria <> 'Empleados')"
    );

    $stmt = $conexion->prepare(
        "INSERT INTO `menu` (`categoria`, `nombre`, `dir`, `icono`, `admin`)
         SELECT 'Empleados', 'Deducciones', 'deducciones.php', 'remove-circle-outline', 0
         FROM DUAL
         WHERE NOT EXISTS (SELECT 1 FROM `menu` WHERE dir = 'deducciones.php')"
    );
    if (!$stmt) {
        return $listo = false;
    }
    $ok = $stmt->execute();
    $stmt->close();

    return $listo = (bool) $ok;
}

/** Semana usada por el cron y por el módulo (misma convención que gastos). */
function ded_semana_actual(): string
{
    return date('Y-W');
}

/**
 * Total de deducciones pendientes de un empleado en una semana.
 * El monto se guarda en USD.
 */
function ded_total_semana($conexion, int $bssId, int $empleadoId, string $semana): array
{
    $total = 0.0;
    $registros = 0;

    $stmt = $conexion->prepare(
        "SELECT COALESCE(SUM(monto), 0) AS total, COUNT(*) AS registros
           FROM deducciones
          WHERE bss_id = ? AND empleado_id = ? AND semana = ?"
    );
    if ($stmt) {
        $stmt->bind_param('iis', $bssId, $empleadoId, $semana);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($fila) {
            $total = round((float) $fila['total'], 2);
            $registros = (int) $fila['registros'];
        }
    }

    return ['total' => $total, 'registros' => $registros];
}

/** Elimina las deducciones ya aplicadas a la nómina de esa semana. */
function ded_eliminar_semana($conexion, int $bssId, int $empleadoId, string $semana): int
{
    $stmt = $conexion->prepare(
        "DELETE FROM deducciones
          WHERE bss_id = ? AND empleado_id = ? AND semana = ?"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('iis', $bssId, $empleadoId, $semana);
    $stmt->execute();
    $afectados = (int) $stmt->affected_rows;
    $stmt->close();
    return $afectados;
}

/**
 * Ajusta el monto del pago de nómina con las deducciones de la semana.
 * Devuelve los montos netos y la observación para el gasto generado.
 */
function ded_aplicar_a_nomina(
    $conexion,
    int $bssId,
    int $empleadoId,
    string $semana,
    string $moneda,
    float $montoEstimado,
    float $montoUsd,
    float $tasa,
    ?string $observacion
): array {
    $resultado = [
        'monto_est' => $montoEstimado,
        'monto_usd' => $montoUsd,
        'observacion' => (string) ($observacion ?? ''),
        'deduccion' => 0.0,
        'registros' => 0,
    ];

    if ($bssId <= 0 || $empleadoId <= 0) {
        return $resultado;
    }

    $resumen = ded_total_semana($conexion, $bssId, $empleadoId, $semana);
    $deduccion = (float) ($resumen['total'] ?? 0);
    if ($deduccion <= 0) {
        return $resultado;
    }

    // Las deducciones se registran en USD. Si la nómina está en otra moneda,
    // se convierte usando la tasa del gasto recurrente.
    $descuentoMoneda = $moneda === 'USD' ? $deduccion : $deduccion * $tasa;

    $resultado['monto_est'] = max(0, round($montoEstimado - $descuentoMoneda, 2));
    $resultado['monto_usd'] = max(0, round($montoUsd - $deduccion, 2));
    $resultado['deduccion'] = round($deduccion, 2);
    $resultado['registros'] = (int) ($resumen['registros'] ?? 0);

    $nota = 'Deducción aplicada: $' . number_format($deduccion, 2, '.', '');
    $actual = trim((string) ($observacion ?? ''));
    $resultado['observacion'] = $actual === '' ? $nota : $actual . ' · ' . $nota;

    return $resultado;
}
