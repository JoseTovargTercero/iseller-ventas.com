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
        `semana`       VARCHAR(10)   NOT NULL COMMENT 'Fecha del domingo que inicia el período domingo-sábado',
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

    // Normaliza registros antiguos: la semana ahora se guarda como la fecha
    // del domingo que inicia el período domingo-sábado, no como "Y-W".
    if ($ok) {
        @$conexion->query(
            "UPDATE `deducciones`
                SET semana = DATE_FORMAT(
                    DATE_SUB(fecha, INTERVAL ((WEEKDAY(fecha) + 1) % 7) DAY),
                    '%Y-%m-%d'
                )
              WHERE semana NOT REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'"
        );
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

/**
 * Domingo que inicia el período de deducciones (domingo a sábado).
 * El domingo pertenece a la semana que empieza ese mismo día.
 */
function ded_inicio_semana(?string $fecha = null): string
{
    $ts = $fecha !== null && $fecha !== ''
        ? strtotime($fecha . ' 12:00:00')
        : time();
    if (!$ts) {
        $ts = time();
    }

    $diaSemana = (int) date('w', $ts); // 0 = domingo
    $inicio = strtotime('-' . $diaSemana . ' days', strtotime(date('Y-m-d 00:00:00', $ts)));

    return date('Y-m-d', $inicio);
}

/** Inicio de la semana de deducciones en curso. */
function ded_semana_actual(): string
{
    return ded_inicio_semana();
}

/**
 * Total de deducciones pendientes de un empleado.
 * Si se indica $hastaFecha, solo considera las registradas hasta esa fecha.
 * El monto se guarda en USD.
 */
function ded_total_pendiente($conexion, int $bssId, int $empleadoId, ?string $hastaFecha = null): array
{
    $total = 0.0;
    $registros = 0;

    $sql = "SELECT COALESCE(SUM(monto), 0) AS total, COUNT(*) AS registros
              FROM deducciones
             WHERE bss_id = ? AND empleado_id = ?";
    $tipos = 'ii';
    $params = [$bssId, $empleadoId];

    if ($hastaFecha !== null && $hastaFecha !== '') {
        $sql .= " AND fecha <= ?";
        $tipos .= 's';
        $params[] = $hastaFecha;
    }

    $stmt = $conexion->prepare($sql);
    if ($stmt) {
        $stmt->bind_param($tipos, ...$params);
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

/**
 * Elimina las deducciones ya aplicadas al pago de nómina.
 * Con $hastaFecha solo borra las registradas hasta esa fecha.
 */
function ded_eliminar_pendientes($conexion, int $bssId, int $empleadoId, ?string $hastaFecha = null): int
{
    $sql = "DELETE FROM deducciones WHERE bss_id = ? AND empleado_id = ?";
    $tipos = 'ii';
    $params = [$bssId, $empleadoId];

    if ($hastaFecha !== null && $hastaFecha !== '') {
        $sql .= " AND fecha <= ?";
        $tipos .= 's';
        $params[] = $hastaFecha;
    }

    $stmt = $conexion->prepare($sql);
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param($tipos, ...$params);
    $stmt->execute();
    $afectados = (int) $stmt->affected_rows;
    $stmt->close();
    return $afectados;
}

/**
 * Ajusta el monto del pago de nómina con las deducciones pendientes.
 *
 * Se aplican todas las deducciones registradas hasta la fecha de pago. Así,
 * una deducción registrada después de un pago queda pendiente para el próximo
 * día de pago configurado para el empleado/sucursal.
 */
function ded_aplicar_a_nomina(
    $conexion,
    int $bssId,
    int $empleadoId,
    string $fechaPago,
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

    $resumen = ded_total_pendiente($conexion, $bssId, $empleadoId, $fechaPago);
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
