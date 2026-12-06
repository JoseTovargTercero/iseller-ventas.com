<?php
require_once('includes/requires.php');
require_once('../../configurar/_deducciones.php');

$tipo_u = (int) ($_SESSION['nivel'] ?? 0);
$bss_id = (int) ($_SESSION['bss_id'] ?? 0);

if ($tipo_u !== 1 && $tipo_u !== 2) {
    header('Location: ../../index.php');
    exit;
}

if ($tipo_u === 2) {
    $tienePermiso = false;
    foreach (($_SESSION['permisos'] ?? []) as $item) {
        if ($item === 'deducciones.php') {
            $tienePermiso = true;
            break;
        }
        if (is_array($item) && in_array('deducciones.php', $item, true)) {
            $tienePermiso = true;
            break;
        }
    }
    if (!$tienePermiso) {
        header('Location: index.php');
        exit;
    }
}

$topnav = topnav();

$sucursales = [];
if ($tipo_u === 1) {
    $stmtSuc = mysqli_prepare($conexion, "SELECT id, nombre, principal FROM sucursales WHERE bss_id = ? ORDER BY principal DESC, nombre ASC");
    if ($stmtSuc) {
        $stmtSuc->bind_param('i', $bss_id);
        $stmtSuc->execute();
        $resSuc = $stmtSuc->get_result();
        while ($rowSuc = $resSuc->fetch_assoc()) {
            $sucursales[] = $rowSuc;
        }
        $stmtSuc->close();
    }
} else {
    $sucursalFija = (int) ($_SESSION['sucursal'] ?? 0);
    $stmtSuc = mysqli_prepare($conexion, "SELECT id, nombre, principal FROM sucursales WHERE id = ? AND bss_id = ? LIMIT 1");
    if ($stmtSuc) {
        $stmtSuc->bind_param('ii', $sucursalFija, $bss_id);
        $stmtSuc->execute();
        $resSuc = $stmtSuc->get_result();
        if ($rowSuc = $resSuc->fetch_assoc()) {
            $sucursales[] = $rowSuc;
        }
        $stmtSuc->close();
    }
}

$sucursalFija = $tipo_u === 2 ? (int) ($_SESSION['sucursal'] ?? 0) : 0;
$sucursalNombre = $sucursales[0]['nombre'] ?? 'Sucursal asignada';
$semanaActual = ded_semana_actual();
$lunesSemana = date('d/m/Y', strtotime('monday this week'));
$domingoSemana = date('d/m/Y', strtotime('sunday this week'));
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <title>Deducciones | iSeller POS</title>
    <?php require_once('includes/headers.php'); ?>
    <link rel="stylesheet" href="theme.css">
    <style>
        .right_col {
            background: var(--dash-bg);
            min-height: 100vh;
            padding: 24px 28px !important;
        }

        .ded-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 22px;
        }

        .ded-header h3 {
            font-size: 20px;
            font-weight: 700;
            color: var(--dash-text);
            margin: 0;
            letter-spacing: -.3px;
        }

        .ded-header p {
            color: var(--dash-text-muted);
            margin: 4px 0 0;
            font-size: 13px;
            max-width: 780px;
        }

        .ded-week {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 12px;
            border-radius: 20px;
            border: 1px solid rgba(45, 212, 160, .25);
            background: rgba(45, 212, 160, .08);
            color: var(--dash-mint);
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .ded-filters {
            display: flex;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 12px;
            padding: 14px 16px;
            margin-bottom: 20px;
            background: var(--dash-card);
            border: 1px solid var(--dash-border);
            border-radius: 14px;
        }

        .ded-field {
            display: flex;
            flex-direction: column;
            gap: 4px;
            min-width: 200px;
        }

        .ded-field-wide {
            flex: 2 1 280px;
        }

        .ded-field label {
            color: var(--dash-text-muted);
            font-size: 11px;
            font-weight: 600;
            letter-spacing: .4px;
            text-transform: uppercase;
        }

        .ded-input {
            height: 36px;
            padding: 8px 12px;
            border: 1px solid var(--dash-border);
            border-radius: 8px;
            background: var(--dash-bg);
            color: var(--dash-text);
            font-size: 13px;
            width: 100%;
        }

        .ded-input:focus {
            outline: none;
            border-color: var(--dash-mint);
            box-shadow: 0 0 0 2px rgba(45, 212, 160, .12);
        }

        .ded-sucursal-fija {
            display: inline-flex;
            align-items: center;
            height: 36px;
            padding: 0 12px;
            border: 1px solid var(--dash-border);
            border-radius: 8px;
            color: var(--dash-text);
            background: var(--dash-bg);
            font-size: 13px;
        }

        .ded-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            height: 36px;
            padding: 0 16px;
            border: 1px solid var(--dash-border);
            border-radius: 8px;
            background: rgba(255, 255, 255, .04);
            color: var(--dash-text);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all .2s ease;
        }

        .ded-btn:hover:not(:disabled) {
            border-color: var(--dash-mint);
            color: var(--dash-mint);
        }

        .ded-btn-primary {
            border-color: rgba(45, 212, 160, .35);
            background: linear-gradient(135deg, #2dd4a0, #25b88a);
            color: #fff;
        }

        .ded-btn-primary:hover:not(:disabled) {
            color: #fff;
            box-shadow: 0 6px 18px rgba(45, 212, 160, .3);
        }

        .ded-btn-danger {
            border-color: rgba(239, 90, 111, .35);
            background: rgba(239, 90, 111, .1);
            color: #ef5a6f;
        }

        .ded-btn-danger:hover:not(:disabled) {
            border-color: #ef5a6f;
            color: #ff8b9b;
        }

        .ded-btn:disabled {
            opacity: .4;
            cursor: not-allowed;
        }

        .ded-kpis {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-bottom: 20px;
        }

        .ded-kpi {
            padding: 18px 20px;
            border: 1px solid var(--dash-border);
            border-radius: 14px;
            background: var(--dash-card);
        }

        .ded-kpi span {
            display: block;
            color: var(--dash-text-muted);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .4px;
            text-transform: uppercase;
        }

        .ded-kpi strong {
            display: block;
            margin-top: 6px;
            color: var(--dash-text);
            font-size: 25px;
            line-height: 1.1;
        }

        .ded-kpi small {
            display: block;
            margin-top: 5px;
            color: var(--dash-text-muted);
            font-size: 11px;
        }

        .ded-form {
            display: flex;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 12px;
        }

        .ded-form .ded-field {
            min-width: 180px;
        }

        .ded-form .ded-field-wide {
            flex: 2 1 280px;
        }

        .ded-form .ded-btn {
            height: 38px;
            padding: 0 20px;
        }

        .ded-help {
            margin: 12px 0 0;
            color: var(--dash-text-muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .ded-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        .ded-table thead th {
            padding: 11px 14px;
            text-align: left;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .05em;
            text-transform: uppercase;
            color: var(--dash-text-muted);
            border-bottom: 1px solid var(--dash-border);
            white-space: nowrap;
        }

        .ded-table tbody td {
            padding: 12px 14px;
            color: var(--dash-text);
            border-bottom: 1px solid rgba(46, 53, 62, .5);
            vertical-align: middle;
        }

        .ded-table tbody tr:last-child td {
            border-bottom: none;
        }

        .ded-table tbody tr:hover {
            background: rgba(45, 212, 160, .03);
        }

        .ded-num {
            text-align: right;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .ded-prod {
            font-weight: 600;
            color: var(--dash-text);
        }

        .ded-sub {
            margin-top: 2px;
            color: var(--dash-text-muted);
            font-size: 11px;
        }

        .ded-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .03em;
        }

        .ded-badge-falta {
            background: rgba(239, 90, 111, .14);
            color: #ef5a6f;
        }

        .ded-badge-credito {
            background: rgba(91, 156, 245, .14);
            color: #5b9cf5;
        }

        .ded-empty {
            padding: 40px 16px !important;
            text-align: center;
            color: var(--dash-text-muted) !important;
        }

        .ded-loader {
            display: inline-block;
            width: 14px;
            height: 14px;
            border: 2px solid rgba(255, 255, 255, .2);
            border-top-color: var(--dash-mint);
            border-radius: 50%;
            animation: dedSpin .7s linear infinite;
            vertical-align: -2px;
            margin-right: 6px;
        }

        @keyframes dedSpin {
            to { transform: rotate(360deg); }
        }

        @media (max-width: 900px) {
            .ded-kpis {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 640px) {
            .right_col {
                padding: 14px 12px !important;
            }

            .ded-field,
            .ded-form .ded-field {
                flex: 1 1 100%;
            }

            .ded-form .ded-btn {
                width: 100%;
            }
        }
    </style>
</head>

<body class="nav-md">
    <div class="container body">
        <div class="main_container">
            <?php echo $menu; ?>
            <?php echo $topnav; ?>

            <div class="right_col" role="main">
                <div class="ded-header">
                    <div>
                        <h3>Deducciones</h3>
                        <p>
                            Registra faltas o créditos por consumo de los empleados. Solamente se toman en cuenta para la
                            semana en curso; al pagarse la nómina, el cron descuenta el total y elimina estos registros.
                        </p>
                    </div>
                    <span class="ded-week">
                        <ion-icon name="calendar-outline"></ion-icon>
                        Semana <?= htmlspecialchars($semanaActual, ENT_QUOTES, 'UTF-8') ?>
                        · <?= htmlspecialchars($lunesSemana . ' al ' . $domingoSemana, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>

                <div class="ded-filters">
                    <?php if ($tipo_u === 1): ?>
                        <div class="ded-field">
                            <label for="dedSucursal">Sucursal</label>
                            <select id="dedSucursal" class="ded-input">
                                <option value="0">Todas las sucursales</option>
                                <?php foreach ($sucursales as $suc): ?>
                                    <option value="<?= (int) $suc['id'] ?>">
                                        <?= htmlspecialchars($suc['nombre'], ENT_QUOTES, 'UTF-8') ?><?= (int) $suc['principal'] === 1 ? ' (Principal)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php else: ?>
                        <div class="ded-field">
                            <label>Sucursal</label>
                            <span class="ded-sucursal-fija"><?= htmlspecialchars($sucursalNombre, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    <?php endif; ?>

                    <button type="button" class="ded-btn" id="dedBtnRefresh">
                        <ion-icon name="refresh-outline"></ion-icon>
                        Actualizar
                    </button>
                </div>

                <div class="ded-kpis">
                    <div class="ded-kpi">
                        <span>Total deducciones</span>
                        <strong id="dedKpiMonto">$0.00</strong>
                        <small>Monto de la semana en curso</small>
                    </div>
                    <div class="ded-kpi">
                        <span>Registros</span>
                        <strong id="dedKpiRegistros">0</strong>
                        <small>Faltas y créditos registrados</small>
                    </div>
                    <div class="ded-kpi">
                        <span>Empleados afectados</span>
                        <strong id="dedKpiEmpleados">0</strong>
                        <small>Con deducciones esta semana</small>
                    </div>
                </div>

                <div class="dash-panel" style="margin-bottom:20px;">
                    <div class="panel-header">
                        <h6>
                            <ion-icon name="remove-circle-outline" style="margin-right:8px;font-size:16px;color:var(--dash-mint);"></ion-icon>
                            Registrar deducción
                        </h6>
                    </div>
                    <div class="panel-body">
                        <form id="dedForm" class="ded-form" autocomplete="off">
                            <div class="ded-field">
                                <label for="dedEmpleado">Empleado</label>
                                <select id="dedEmpleado" class="ded-input" required>
                                    <option value="">Cargando…</option>
                                </select>
                            </div>
                            <div class="ded-field">
                                <label for="dedTipo">Tipo</label>
                                <select id="dedTipo" class="ded-input">
                                    <option value="FALTA">Falta</option>
                                    <option value="CREDITO">Crédito / consumo</option>
                                </select>
                            </div>
                            <div class="ded-field">
                                <label for="dedMonto">Monto (USD)</label>
                                <input type="number" id="dedMonto" class="ded-input" min="0.01" step="0.01" placeholder="0.00" required>
                            </div>
                            <div class="ded-field ded-field-wide">
                                <label for="dedConcepto">Concepto</label>
                                <input type="text" id="dedConcepto" class="ded-input" maxlength="255" placeholder="Ej: falta del martes, consumo, etc.">
                            </div>
                            <button type="submit" class="ded-btn ded-btn-primary" id="dedBtnGuardar">
                                <ion-icon name="add-outline"></ion-icon>
                                Registrar
                            </button>
                        </form>
                        <p class="ded-help">
                            Las deducciones se guardan en dólares y solo para la semana en curso. Si la nómina de esta semana
                            ya fue pagada, el sistema no permitirá registrar más deducciones.
                        </p>
                    </div>
                </div>

                <div class="dash-panel">
                    <div class="panel-header">
                        <h6>
                            <ion-icon name="list-outline" style="margin-right:8px;font-size:16px;color:var(--dash-mint);"></ion-icon>
                            Deducciones de la semana
                        </h6>
                        <span id="dedBadgeTotal" style="font-size:11px;color:var(--dash-text-muted);">0 registros</span>
                    </div>
                    <div class="panel-body p-0" style="overflow-x:auto;">
                        <table class="ded-table">
                            <thead>
                                <tr>
                                    <th>Empleado</th>
                                    <th>Sucursal</th>
                                    <th>Tipo</th>
                                    <th>Concepto</th>
                                    <th class="ded-num">Monto</th>
                                    <th>Fecha</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="dedTbody">
                                <tr>
                                    <td colspan="7" class="ded-empty">Cargando…</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const DED_API = 'db/deducciones_api.php';
        const DED_ES_ADMIN = <?= $tipo_u === 1 ? 'true' : 'false' ?>;
        const DED_SUCURSAL_FIJA = <?= (int) $sucursalFija ?>;
        let dedFilas = [];
        let dedEmpleados = [];

        const dedEsc = (valor) => String(valor ?? '').replace(/[&<>"']/g, (c) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[c]));

        const dedMoney = (valor) => '$' + (Number(valor) || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });

        function dedSucursalActual() {
            if (!DED_ES_ADMIN) return String(DED_SUCURSAL_FIJA || 0);
            return document.getElementById('dedSucursal')?.value || '0';
        }

        function dedNotificar(tipo, mensaje) {
            if (window.Alerta && typeof Alerta.toast === 'function') {
                Alerta.toast(tipo, mensaje);
            } else {
                Swal.fire({ icon: tipo, title: mensaje, timer: 2200, showConfirmButton: false });
            }
        }

        function dedRenderEmpleados(empleados) {
            dedEmpleados = Array.isArray(empleados) ? empleados : [];
            const select = document.getElementById('dedEmpleado');
            const btn = document.getElementById('dedBtnGuardar');
            if (!select) return;

            if (!dedEmpleados.length) {
                select.innerHTML = '<option value="">No hay empleados activos</option>';
                select.disabled = true;
                if (btn) btn.disabled = true;
                return;
            }

            select.disabled = false;
            if (btn) btn.disabled = false;
            select.innerHTML = '<option value="">Seleccione un empleado…</option>' + dedEmpleados.map((emp) => {
                const sucursal = DED_ES_ADMIN && (!dedSucursalActual() || dedSucursalActual() === '0')
                    ? ' · ' + emp.sucursal
                    : '';
                return `<option value="${emp.id}">${dedEsc(emp.nombre)} — ${dedEsc(emp.rol)}${dedEsc(sucursal)}</option>`;
            }).join('');
        }

        function dedRender(filas, totales) {
            dedFilas = Array.isArray(filas) ? filas : [];
            const tbody = document.getElementById('dedTbody');
            const badge = document.getElementById('dedBadgeTotal');

            document.getElementById('dedKpiMonto').textContent = dedMoney(totales?.monto || 0);
            document.getElementById('dedKpiRegistros').textContent = Number(totales?.registros || 0).toLocaleString('es-VE');
            document.getElementById('dedKpiEmpleados').textContent = Number(totales?.empleados || 0).toLocaleString('es-VE');
            badge.textContent = dedFilas.length + (dedFilas.length === 1 ? ' registro' : ' registros');

            if (!dedFilas.length) {
                tbody.innerHTML = '<tr><td colspan="7" class="ded-empty">No hay deducciones registradas para esta semana.</td></tr>';
                return;
            }

            tbody.innerHTML = dedFilas.map((fila) => {
                const esFalta = fila.tipo === 'FALTA';
                return `
                    <tr>
                        <td>
                            <div class="ded-prod">${dedEsc(fila.empleado)}</div>
                            <div class="ded-sub">${dedEsc(fila.rol)} · ${dedEsc(fila.tipo_pago)}</div>
                        </td>
                        <td>${dedEsc(fila.sucursal)}</td>
                        <td><span class="ded-badge ${esFalta ? 'ded-badge-falta' : 'ded-badge-credito'}">${esFalta ? 'Falta' : 'Crédito'}</span></td>
                        <td>${dedEsc(fila.concepto || '—')}</td>
                        <td class="ded-num">${dedMoney(fila.monto)}</td>
                        <td>${dedEsc(fila.fecha)}</td>
                        <td style="text-align:right;">
                            <button type="button" class="ded-btn ded-btn-danger btn-ded-eliminar" data-id="${fila.id}">
                                Eliminar
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');
        }

        async function dedCargar() {
            const tbody = document.getElementById('dedTbody');
            tbody.innerHTML = '<tr><td colspan="7" class="ded-empty"><span class="ded-loader"></span>Cargando…</td></tr>';

            const params = new URLSearchParams({ accion: 'listar' });
            const sucursal = dedSucursalActual();
            if (sucursal && sucursal !== '0') params.set('sucursal', sucursal);

            try {
                const respuesta = await fetch(DED_API + '?' + params.toString(), { cache: 'no-store' });
                const data = await respuesta.json();
                if (!data.ok) throw new Error(data.message || 'No se pudieron consultar las deducciones.');
                dedRender(data.data, data.totales || {});
                dedRenderEmpleados(data.empleados || []);
            } catch (error) {
                tbody.innerHTML = `<tr><td colspan="7" class="ded-empty">${dedEsc(error.message || 'Error de conexión.')}</td></tr>`;
                dedRender([], { monto: 0, registros: 0, empleados: 0 });
                dedRenderEmpleados([]);
            }
        }

        document.getElementById('dedBtnRefresh')?.addEventListener('click', dedCargar);
        document.getElementById('dedSucursal')?.addEventListener('change', dedCargar);

        document.getElementById('dedForm')?.addEventListener('submit', async function(event) {
            event.preventDefault();

            const empleadoId = document.getElementById('dedEmpleado').value;
            const tipo = document.getElementById('dedTipo').value;
            const monto = parseFloat(String(document.getElementById('dedMonto').value).replace(',', '.'));
            const concepto = document.getElementById('dedConcepto').value.trim();

            if (!empleadoId) {
                dedNotificar('error', 'Seleccione un empleado.');
                return;
            }
            if (!Number.isFinite(monto) || monto <= 0) {
                dedNotificar('error', 'Ingrese un monto mayor que cero.');
                return;
            }

            const body = new URLSearchParams({
                accion: 'crear',
                empleado_id: empleadoId,
                tipo: tipo,
                monto: monto.toFixed(2),
                concepto: concepto
            });

            try {
                const respuesta = await fetch(DED_API, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body
                });
                const data = await respuesta.json();
                if (!data.ok) throw new Error(data.message || 'No se pudo registrar la deducción.');

                document.getElementById('dedMonto').value = '';
                document.getElementById('dedConcepto').value = '';
                dedNotificar('success', data.message || 'Deducción registrada.');
                await dedCargar();
            } catch (error) {
                dedNotificar('error', error.message || 'No se pudo registrar la deducción.');
            }
        });

        document.addEventListener('click', (event) => {
            const boton = event.target.closest('.btn-ded-eliminar');
            if (!boton) return;

            const id = boton.dataset.id;
            const fila = dedFilas.find((item) => String(item.id) === String(id));
            if (!fila) return;

            Swal.fire({
                title: '¿Eliminar deducción?',
                html: `Se eliminará la deducción de <b>${dedEsc(fila.empleado)}</b> por <b>${dedMoney(fila.monto)}</b>.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, eliminar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#ef5a6f'
            }).then(async (resultado) => {
                if (!resultado.isConfirmed) return;
                try {
                    const respuesta = await fetch(DED_API, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: new URLSearchParams({ accion: 'eliminar', id: id })
                    });
                    const data = await respuesta.json();
                    if (!data.ok) throw new Error(data.message || 'No se pudo eliminar la deducción.');
                    dedNotificar('success', data.message || 'Deducción eliminada.');
                    await dedCargar();
                } catch (error) {
                    dedNotificar('error', error.message || 'No se pudo eliminar la deducción.');
                }
            });
        });

        document.addEventListener('DOMContentLoaded', dedCargar);
    </script>
</body>

</html>
