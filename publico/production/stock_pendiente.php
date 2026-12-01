<?php
require_once('includes/requires.php');
require_once('../../configurar/_stock_pendiente.php');

$tipo_u = (int) ($_SESSION['nivel'] ?? 0);
$bss_id = (int) ($_SESSION['bss_id'] ?? 0);

if ($tipo_u !== 1 && $tipo_u !== 2) {
    header('Location: ../../index.php');
    exit;
}

// Permiso explícito para empleados, igual que los demás módulos de inventario.
if ($tipo_u === 2) {
    $tienePermiso = false;
    foreach (($_SESSION['permisos'] ?? []) as $item) {
        if ($item === 'stock_pendiente.php') {
            $tienePermiso = true;
            break;
        }
        if (is_array($item) && in_array('stock_pendiente.php', $item, true)) {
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
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <title>Stock pendiente | iSeller POS</title>
    <?php require_once('includes/headers.php'); ?>
    <link rel="stylesheet" href="theme.css">
    <style>
        .right_col {
            background: var(--dash-bg);
            min-height: 100vh;
            padding: 24px 28px !important;
        }

        .sp-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 22px;
        }

        .sp-header h3 {
            font-size: 20px;
            font-weight: 700;
            color: var(--dash-text);
            margin: 0;
            letter-spacing: -.3px;
        }

        .sp-header p {
            color: var(--dash-text-muted);
            margin: 4px 0 0;
            font-size: 13px;
            max-width: 760px;
        }

        .sp-filters {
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

        .sp-field {
            display: flex;
            flex-direction: column;
            gap: 4px;
            min-width: 220px;
        }

        .sp-field label {
            color: var(--dash-text-muted);
            font-size: 11px;
            font-weight: 600;
            letter-spacing: .4px;
            text-transform: uppercase;
        }

        .sp-select {
            height: 36px;
            padding: 8px 12px;
            border: 1px solid var(--dash-border);
            border-radius: 8px;
            background: var(--dash-bg);
            color: var(--dash-text);
            font-size: 13px;
        }

        .sp-select:focus {
            outline: none;
            border-color: var(--dash-mint);
            box-shadow: 0 0 0 2px rgba(45, 212, 160, .12);
        }

        .sp-sucursal-fija {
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

        .sp-btn {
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

        .sp-btn:hover:not(:disabled) {
            border-color: var(--dash-mint);
            color: var(--dash-mint);
        }

        .sp-btn-primary {
            border-color: rgba(45, 212, 160, .35);
            background: rgba(45, 212, 160, .1);
            color: var(--dash-mint);
        }

        .sp-btn-danger {
            border-color: rgba(239, 90, 111, .35);
            background: rgba(239, 90, 111, .1);
            color: #ef5a6f;
        }

        .sp-btn-danger:hover:not(:disabled) {
            border-color: #ef5a6f;
            color: #ff8b9b;
        }

        .sp-btn:disabled {
            opacity: .4;
            cursor: not-allowed;
        }

        .sp-kpis {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-bottom: 20px;
        }

        .sp-kpi {
            padding: 18px 20px;
            border: 1px solid var(--dash-border);
            border-radius: 14px;
            background: var(--dash-card);
        }

        .sp-kpi span {
            display: block;
            color: var(--dash-text-muted);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .4px;
            text-transform: uppercase;
        }

        .sp-kpi strong {
            display: block;
            margin-top: 6px;
            color: var(--dash-text);
            font-size: 25px;
            line-height: 1.1;
        }

        .sp-kpi small {
            display: block;
            margin-top: 5px;
            color: var(--dash-text-muted);
            font-size: 11px;
        }

        .sp-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        .sp-table thead th {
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

        .sp-table tbody td {
            padding: 12px 14px;
            color: var(--dash-text);
            border-bottom: 1px solid rgba(46, 53, 62, .5);
            vertical-align: middle;
        }

        .sp-table tbody tr:last-child td {
            border-bottom: none;
        }

        .sp-table tbody tr:hover {
            background: rgba(45, 212, 160, .03);
        }

        .sp-num {
            text-align: right;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .sp-prod {
            font-weight: 600;
            color: var(--dash-text);
        }

        .sp-sub {
            margin-top: 2px;
            color: var(--dash-text-muted);
            font-size: 11px;
        }

        .sp-badge {
            display: inline-block;
            margin-left: 6px;
            padding: 1px 6px;
            border-radius: 20px;
            background: rgba(167, 139, 250, .14);
            color: #a78bfa;
            font-size: 10px;
            font-weight: 700;
            vertical-align: middle;
        }

        .sp-pend {
            color: #f5b45b;
            font-weight: 700;
        }

        .sp-neg {
            color: #ef5a6f;
            font-weight: 700;
        }

        .sp-empty {
            padding: 40px 16px !important;
            text-align: center;
            color: var(--dash-text-muted) !important;
        }

        .sp-loader {
            display: inline-block;
            width: 14px;
            height: 14px;
            border: 2px solid rgba(255, 255, 255, .2);
            border-top-color: var(--dash-mint);
            border-radius: 50%;
            animation: spSpin .7s linear infinite;
            vertical-align: -2px;
            margin-right: 6px;
        }

        @keyframes spSpin {
            to { transform: rotate(360deg); }
        }

        @media (max-width: 900px) {
            .sp-kpis {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 640px) {
            .right_col {
                padding: 14px 12px !important;
            }

            .sp-field {
                flex: 1 1 100%;
            }

            .sp-filters .sp-btn {
                flex: 1 1 auto;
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
                <div class="sp-header">
                    <div>
                        <h3>Stock pendiente</h3>
                        <p>
                            Productos con existencia negativa por ventas sin stock. Al llevarlos a 0 se elimina el faltante
                            y el stock efectivo queda en 0, sin modificar la existencia física.
                        </p>
                    </div>
                </div>

                <div class="sp-filters">
                    <?php if ($tipo_u === 1): ?>
                        <div class="sp-field">
                            <label for="spSucursal">Sucursal</label>
                            <select id="spSucursal" class="sp-select">
                                <option value="0">Todas las sucursales</option>
                                <?php foreach ($sucursales as $suc): ?>
                                    <option value="<?= (int) $suc['id'] ?>">
                                        <?= htmlspecialchars($suc['nombre'], ENT_QUOTES, 'UTF-8') ?><?= (int) $suc['principal'] === 1 ? ' (Principal)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php else: ?>
                        <div class="sp-field">
                            <label>Sucursal</label>
                            <span class="sp-sucursal-fija"><?= htmlspecialchars($sucursalNombre, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                    <?php endif; ?>

                    <button type="button" class="sp-btn sp-btn-primary" id="spBtnRefresh">
                        <ion-icon name="refresh-outline"></ion-icon>
                        Actualizar
                    </button>

                    <button type="button" class="sp-btn sp-btn-danger" id="spBtnLimpiarTodos" disabled>
                        <ion-icon name="trash-outline"></ion-icon>
                        Llevar todos a 0
                    </button>
                </div>

                <div class="sp-kpis">
                    <div class="sp-kpi">
                        <span>Productos con pendiente</span>
                        <strong id="spKpiProductos">0</strong>
                        <small>Registros por producto y sucursal</small>
                    </div>
                    <div class="sp-kpi">
                        <span>Unidades pendientes</span>
                        <strong id="spKpiUnidades">0</strong>
                        <small>Unidades vendidas sin existencia</small>
                    </div>
                    <div class="sp-kpi">
                        <span>Sucursales afectadas</span>
                        <strong id="spKpiSucursales">0</strong>
                        <small>Con al menos un producto pendiente</small>
                    </div>
                </div>

                <div class="dash-panel">
                    <div class="panel-header">
                        <h6>
                            <ion-icon name="alert-circle-outline" style="margin-right:8px;font-size:16px;color:var(--dash-mint);"></ion-icon>
                            Productos con stock negativo
                        </h6>
                        <span id="spBadgeTotal" style="font-size:11px;color:var(--dash-text-muted);">0 registros</span>
                    </div>
                    <div class="panel-body p-0" style="overflow-x:auto;">
                        <table class="sp-table">
                            <thead>
                                <tr>
                                    <th>Sucursal</th>
                                    <th>Producto</th>
                                    <th>Código</th>
                                    <th class="sp-num">Stock físico</th>
                                    <th class="sp-num">Pendiente</th>
                                    <th class="sp-num">Stock efectivo</th>
                                    <th>Actualizado</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="spTbody">
                                <tr>
                                    <td colspan="8" class="sp-empty">Cargando…</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const SP_API = 'db/stock_pendiente_api.php';
        const SP_ES_ADMIN = <?= $tipo_u === 1 ? 'true' : 'false' ?>;
        const SP_SUCURSAL_FIJA = <?= (int) $sucursalFija ?>;
        let spFilas = [];

        const spEsc = (valor) => String(valor ?? '').replace(/[&<>"']/g, (c) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[c]));

        const spFmt = (valor) => (Number(valor) || 0).toLocaleString('es-VE', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 4
        });

        function spSucursalActual() {
            if (!SP_ES_ADMIN) return String(SP_SUCURSAL_FIJA || 0);
            return document.getElementById('spSucursal')?.value || '0';
        }

        function spNotificar(tipo, mensaje) {
            if (window.Alerta && typeof Alerta.toast === 'function') {
                Alerta.toast(tipo, mensaje);
            } else {
                Swal.fire({
                    icon: tipo,
                    title: mensaje,
                    timer: 2200,
                    showConfirmButton: false
                });
            }
        }

        function spRender(filas, totales) {
            spFilas = Array.isArray(filas) ? filas : [];
            const tbody = document.getElementById('spTbody');
            const badge = document.getElementById('spBadgeTotal');
            const btnTodos = document.getElementById('spBtnLimpiarTodos');

            document.getElementById('spKpiProductos').textContent = Number(totales?.productos || 0).toLocaleString('es-VE');
            document.getElementById('spKpiUnidades').textContent = spFmt(totales?.unidades || 0);
            document.getElementById('spKpiSucursales').textContent = Number(totales?.sucursales || 0).toLocaleString('es-VE');
            badge.textContent = spFilas.length + (spFilas.length === 1 ? ' registro' : ' registros');
            if (btnTodos) btnTodos.disabled = spFilas.length === 0;

            if (!spFilas.length) {
                tbody.innerHTML = '<tr><td colspan="8" class="sp-empty">No hay productos con stock pendiente.</td></tr>';
                return;
            }

            tbody.innerHTML = spFilas.map((fila) => `
                <tr>
                    <td>${spEsc(fila.sucursal)}</td>
                    <td>
                        <div class="sp-prod">${spEsc(fila.producto)}${fila.mayor ? ' <span class="sp-badge">Mayor</span>' : ''}</div>
                        ${fila.codigo ? `<div class="sp-sub">Código: ${spEsc(fila.codigo)}</div>` : ''}
                    </td>
                    <td>${spEsc(fila.codigo || '—')}</td>
                    <td class="sp-num">${spFmt(fila.stock_fisico)}</td>
                    <td class="sp-num sp-pend">${spFmt(fila.pendiente)}</td>
                    <td class="sp-num sp-neg">${spFmt(fila.stock_efectivo)}</td>
                    <td>${spEsc(fila.actualizado || '—')}</td>
                    <td style="text-align:right;">
                        <button type="button" class="sp-btn sp-btn-danger btn-sp-limpiar" data-id="${fila.id}">
                            Llevar a 0
                        </button>
                    </td>
                </tr>
            `).join('');
        }

        async function spCargar() {
            const tbody = document.getElementById('spTbody');
            const btnTodos = document.getElementById('spBtnLimpiarTodos');
            if (btnTodos) btnTodos.disabled = true;
            tbody.innerHTML = '<tr><td colspan="8" class="sp-empty"><span class="sp-loader"></span>Cargando…</td></tr>';

            const params = new URLSearchParams({ accion: 'listar' });
            const sucursal = spSucursalActual();
            if (sucursal && sucursal !== '0') params.set('sucursal', sucursal);

            try {
                const respuesta = await fetch(SP_API + '?' + params.toString(), { cache: 'no-store' });
                const data = await respuesta.json();
                if (!data.ok) {
                    throw new Error(data.message || 'No se pudo consultar el stock pendiente.');
                }
                spRender(data.data, data.totales);
            } catch (error) {
                tbody.innerHTML = `<tr><td colspan="8" class="sp-empty">${spEsc(error.message || 'Error de conexión.')}</td></tr>`;
                spRender([], { productos: 0, unidades: 0, sucursales: 0 });
            }
        }

        async function spLimpiar(datos) {
            const body = new URLSearchParams(datos);
            const respuesta = await fetch(SP_API, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body
            });
            const data = await respuesta.json();
            if (!data.ok) {
                throw new Error(data.message || 'No se pudo actualizar el stock pendiente.');
            }
            spNotificar('success', data.message || 'Stock pendiente actualizado.');
            await spCargar();
        }

        document.getElementById('spBtnRefresh')?.addEventListener('click', spCargar);
        document.getElementById('spSucursal')?.addEventListener('change', spCargar);

        document.getElementById('spBtnLimpiarTodos')?.addEventListener('click', () => {
            if (!spFilas.length) return;
            const sucursal = spSucursalActual();
            const alcance = sucursal && sucursal !== '0'
                ? 'los productos de la sucursal seleccionada'
                : 'todos los productos de todas las sucursales';

            Swal.fire({
                title: '¿Llevar todo a 0?',
                html: `Se pondrá en 0 el stock pendiente de <b>${alcance}</b>. La existencia física no se modifica.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, llevar a 0',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#ef5a6f'
            }).then(async (resultado) => {
                if (!resultado.isConfirmed) return;
                try {
                    const datos = { accion: 'limpiar', todos: '1' };
                    if (sucursal && sucursal !== '0') datos.sucursal = sucursal;
                    await spLimpiar(datos);
                } catch (error) {
                    spNotificar('error', error.message || 'No se pudo actualizar el stock pendiente.');
                }
            });
        });

        document.addEventListener('click', (event) => {
            const boton = event.target.closest('.btn-sp-limpiar');
            if (!boton) return;

            const id = boton.dataset.id;
            const fila = spFilas.find((item) => String(item.id) === String(id));
            if (!fila) return;

            Swal.fire({
                title: '¿Llevar a 0?',
                html: `Se pondrá en 0 el stock pendiente de <b>${spEsc(fila.producto)}</b> en <b>${spEsc(fila.sucursal)}</b>. La existencia física no se modifica.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, llevar a 0',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#ef5a6f'
            }).then(async (resultado) => {
                if (!resultado.isConfirmed) return;
                try {
                    const datos = { accion: 'limpiar', id: id };
                    const sucursal = spSucursalActual();
                    if (sucursal && sucursal !== '0') datos.sucursal = sucursal;
                    await spLimpiar(datos);
                } catch (error) {
                    spNotificar('error', error.message || 'No se pudo actualizar el stock pendiente.');
                }
            });
        });

        document.addEventListener('DOMContentLoaded', spCargar);
    </script>
</body>

</html>
