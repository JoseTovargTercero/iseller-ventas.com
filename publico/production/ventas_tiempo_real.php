<?php
require_once('includes/requires.php');
require_once('../../configurar/_ventas_tiempo_real.php');

$nivel = (int) ($_SESSION['nivel'] ?? 0);
if ($nivel !== 1 && $nivel !== 2) {
    header('Location: ../../index.php');
    exit;
}

$bssId = (int) ($_SESSION['bss_id'] ?? 0);
$usuarioId = (int) ($_SESSION['id'] ?? 0);
$sucursalSesion = (int) ($_SESSION['sucursal'] ?? 0);

// Los empleados solo ven el módulo si tienen el permiso asignado.
if ($nivel === 2 && !vtr_tiene_permiso($conexion, $usuarioId, $_SESSION['permisos'] ?? [])) {
    header('Location: index.php');
    exit;
}

if ($nivel === 2 && $sucursalSesion <= 0) {
    header('Location: seleccion_sucursal.php');
    exit;
}

$topnav = topnav();

// Sucursales visibles según el nivel del usuario.
$sucursales = [];
if ($nivel === 1) {
    $stmt = $conexion->prepare("SELECT id, nombre, principal FROM sucursales WHERE bss_id = ? ORDER BY principal DESC, nombre ASC");
    if ($stmt) {
        $stmt->bind_param('i', $bssId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($fila = $res->fetch_assoc()) {
            $sucursales[] = $fila;
        }
        $stmt->close();
    }
} else {
    $stmt = $conexion->prepare("SELECT id, nombre, principal FROM sucursales WHERE bss_id = ? AND id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('ii', $bssId, $sucursalSesion);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($fila = $res->fetch_assoc()) {
            $sucursales[] = $fila;
        }
        $stmt->close();
    }
}

$mostrarSelectorSucursal = $nivel === 1 && count($sucursales) > 1;
$sucursalUnicaNombre = (!$mostrarSelectorSucursal && count($sucursales) === 1) ? (string) $sucursales[0]['nombre'] : '';
$opcionesLimite = [10, 15, 20, 25];
$limiteInicial = 10;
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <title>Ventas en tiempo real | iSeller POS</title>
    <?php require_once('includes/headers.php'); ?>
    <link rel="stylesheet" href="theme.css">
    <style>
        .right_col {
            background: var(--dash-bg);
            min-height: 100vh;
            padding: 24px 28px !important;
        }

        .vtr-page {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .vtr-page .dash-panel {
            padding: 0;
        }

        .vtr-page .dash-panel .panel-header {
            padding: 16px 20px;
        }

        /* ── Barra superior: estado en vivo y controles ── */
        .dash-panel.vtr-toolbar-panel .panel-header.vtr-toolbar-head {
            align-items: center;
            gap: 14px;
        }

        .vtr-live {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 200px;
            flex: 0 1 auto;
        }

        .vtr-live-dot {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: var(--dash-text-muted);
            flex: 0 0 auto;
            transition: background .2s ease;
        }

        .vtr-live.is-live .vtr-live-dot {
            background: var(--dash-mint);
            animation: vtrPulse 1.8s ease-out infinite;
        }

        .vtr-live.is-paused .vtr-live-dot {
            background: var(--dash-warning);
        }

        .vtr-live.is-error .vtr-live-dot {
            background: var(--dash-danger);
            animation: vtrPulseError 1.8s ease-out infinite;
        }

        @keyframes vtrPulse {
            0% { box-shadow: 0 0 0 0 rgba(45, 212, 160, .5); }
            70% { box-shadow: 0 0 0 9px rgba(45, 212, 160, 0); }
            100% { box-shadow: 0 0 0 0 rgba(45, 212, 160, 0); }
        }

        @keyframes vtrPulseError {
            0% { box-shadow: 0 0 0 0 rgba(239, 90, 111, .5); }
            70% { box-shadow: 0 0 0 9px rgba(239, 90, 111, 0); }
            100% { box-shadow: 0 0 0 0 rgba(239, 90, 111, 0); }
        }

        .vtr-live-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--dash-text);
            line-height: 1.2;
            letter-spacing: .2px;
        }

        .vtr-live-sub {
            font-size: 11.5px;
            color: var(--dash-text-muted);
            margin-top: 2px;
        }

        .vtr-controls {
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
            margin-left: auto;
        }

        .vtr-control-group {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .vtr-control-label {
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: var(--dash-text-muted);
            font-weight: 600;
            margin: 0;
        }

        .vtr-seg {
            display: inline-flex;
            align-items: center;
            gap: 2px;
            padding: 3px;
            border: 1px solid var(--dash-border);
            border-radius: 10px;
            background: rgba(255, 255, 255, .03);
        }

        .vtr-seg-btn {
            border: 0;
            background: transparent;
            color: var(--dash-text-muted);
            font-size: 12.5px;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 7px;
            cursor: pointer;
            line-height: 1;
            font-variant-numeric: tabular-nums;
            transition: background .15s ease, color .15s ease, box-shadow .15s ease;
        }

        .vtr-seg-btn:hover {
            color: var(--dash-text);
        }

        .vtr-seg-btn.active {
            background: var(--dash-mint);
            color: #06281e;
            box-shadow: 0 2px 10px rgba(45, 212, 160, .25);
        }

        .vtr-select {
            appearance: none;
            -webkit-appearance: none;
            background-color: rgba(255, 255, 255, .04);
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%238892a0' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 10px center;
            border: 1px solid var(--dash-border);
            color: var(--dash-text);
            border-radius: 9px;
            padding: 7px 30px 7px 12px;
            font-size: 12.5px;
            font-weight: 500;
            cursor: pointer;
            max-width: 220px;
            transition: border-color .15s ease, box-shadow .15s ease;
        }

        .vtr-select:focus {
            border-color: var(--dash-mint);
            outline: none;
            box-shadow: 0 0 0 2px rgba(45, 212, 160, .12);
        }

        .vtr-select option {
            background: #181b22;
            color: var(--dash-text);
        }

        .vtr-branch-static {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 11px;
            border: 1px solid var(--dash-border);
            border-radius: 9px;
            background: rgba(255, 255, 255, .03);
            font-size: 12px;
            color: var(--dash-text-muted);
        }

        .vtr-branch-static ion-icon {
            font-size: 14px;
        }

        .vtr-refresh-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border: 1px solid var(--dash-border);
            background: rgba(255, 255, 255, .04);
            color: var(--dash-text);
            font-size: 12.5px;
            font-weight: 600;
            padding: 7px 13px;
            border-radius: 9px;
            cursor: pointer;
            line-height: 1;
            transition: border-color .15s ease, color .15s ease, background .15s ease;
        }

        .vtr-refresh-btn:hover:not(:disabled) {
            border-color: var(--dash-mint);
            color: var(--dash-mint);
            background: var(--dash-mint-glow);
        }

        .vtr-refresh-btn:disabled {
            opacity: .65;
            cursor: default;
        }

        .vtr-refresh-btn ion-icon {
            font-size: 15px;
        }

        .vtr-refresh-btn.is-loading ion-icon {
            animation: vtrSpin 1s linear infinite;
        }

        /* ── Resumen ── */
        .vtr-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
        }

        .vtr-stat {
            min-width: 0;
            padding: 14px 20px;
            border-right: 1px solid var(--dash-border);
        }

        .vtr-stat:last-child {
            border-right: none;
        }

        .vtr-stat-label {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 4px;
            font-size: 10.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .45px;
            color: var(--dash-text-muted);
        }

        .vtr-stat-label ion-icon {
            font-size: 13px;
        }

        .vtr-stat-value {
            font-size: 19px;
            font-weight: 700;
            color: var(--dash-text);
            line-height: 1.2;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .vtr-stat-value small {
            font-size: 12px;
            font-weight: 500;
            color: var(--dash-text-muted);
        }

        .vtr-stat--mint .vtr-stat-value {
            color: var(--dash-mint);
        }

        /* ── Lista de ventas ── */
        .vtr-list-panel .panel-header h6 {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .vtr-count-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 24px;
            height: 20px;
            padding: 0 7px;
            border-radius: 999px;
            background: var(--dash-mint-dim);
            color: var(--dash-mint);
            font-size: 11px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .vtr-list-hint {
            font-size: 11.5px;
            color: var(--dash-text-muted);
        }

        .vtr-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 16px;
        }

        .vtr-card {
            position: relative;
            display: flex;
            justify-content: space-between;
            gap: 18px;
            padding: 14px 16px 14px 18px;
            border: 1px solid var(--dash-border);
            border-radius: 12px;
            background: rgba(255, 255, 255, .022);
            transition: border-color .18s ease, background .18s ease;
            --vtr-accent: var(--dash-mint);
        }

        .vtr-card::before {
            content: '';
            position: absolute;
            left: 0;
            top: 12px;
            bottom: 12px;
            width: 3px;
            border-radius: 0 3px 3px 0;
            background: var(--vtr-accent);
            opacity: .85;
        }

        .vtr-card[data-status="2"] {
            --vtr-accent: var(--dash-warning);
        }

        .vtr-card[data-status="4"] {
            --vtr-accent: var(--dash-info);
        }

        .vtr-card:hover {
            border-color: rgba(45, 212, 160, .35);
            background: rgba(45, 212, 160, .035);
        }

        .vtr-card--nueva {
            animation: vtrNueva 2.8s ease-out;
        }

        @keyframes vtrNueva {
            0% {
                border-color: rgba(45, 212, 160, .95);
                background: rgba(45, 212, 160, .14);
                box-shadow: 0 0 0 0 rgba(45, 212, 160, .45);
                transform: translateY(-3px);
            }
            60% {
                border-color: rgba(45, 212, 160, .55);
                background: rgba(45, 212, 160, .08);
                box-shadow: 0 0 0 8px rgba(45, 212, 160, 0);
                transform: translateY(0);
            }
            100% {
                border-color: var(--dash-border);
                background: rgba(255, 255, 255, .022);
                box-shadow: 0 0 0 10px rgba(45, 212, 160, 0);
                transform: translateY(0);
            }
        }

        .vtr-card-main {
            flex: 1 1 auto;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .vtr-card-top {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .vtr-order-id {
            font-size: 13px;
            font-weight: 700;
            color: var(--dash-text);
            letter-spacing: .1px;
        }

        .vtr-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 8px;
            border: 1px solid transparent;
            border-radius: 999px;
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: .25px;
            text-transform: uppercase;
            line-height: 1.5;
            white-space: nowrap;
        }

        .vtr-badge--detal {
            background: rgba(45, 212, 160, .12);
            border-color: rgba(45, 212, 160, .3);
            color: #5fe3bb;
        }

        .vtr-badge--credito {
            background: rgba(245, 180, 91, .12);
            border-color: rgba(245, 180, 91, .32);
            color: var(--dash-warning);
        }

        .vtr-badge--mayor {
            background: rgba(91, 156, 245, .12);
            border-color: rgba(91, 156, 245, .32);
            color: #8ab9ff;
        }

        .vtr-badge--pago {
            background: rgba(255, 255, 255, .05);
            border-color: var(--dash-border);
            color: var(--dash-text-muted);
        }

        .vtr-card-meta {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-left: auto;
        }

        .vtr-branch,
        .vtr-time {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 11.5px;
            color: var(--dash-text-muted);
            white-space: nowrap;
        }

        .vtr-branch ion-icon,
        .vtr-time ion-icon {
            font-size: 13px;
        }

        .vtr-card-grid {
            display: flex;
            align-items: flex-start;
            gap: 16px;
            flex-wrap: wrap;
        }

        .vtr-customer {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 190px;
            flex: 0 1 auto;
        }

        .vtr-avatar {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 auto;
            background: var(--dash-mint-dim);
            color: var(--dash-mint);
            font-size: 13px;
            font-weight: 700;
            letter-spacing: .3px;
        }

        .vtr-customer-info {
            min-width: 0;
        }

        .vtr-customer-name {
            font-size: 13.5px;
            font-weight: 600;
            color: var(--dash-text);
            line-height: 1.25;
            word-break: break-word;
        }

        .vtr-customer-doc {
            font-size: 11px;
            color: var(--dash-text-muted);
            margin-top: 1px;
        }

        .vtr-products-wrap {
            flex: 1 1 280px;
            min-width: 0;
        }

        .vtr-products-label {
            margin-bottom: 5px;
            font-size: 10.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .45px;
            color: var(--dash-text-muted);
        }

        .vtr-products {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .vtr-chip {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            max-width: 100%;
            padding: 4px 9px;
            border: 1px solid rgba(255, 255, 255, .06);
            border-radius: 8px;
            background: rgba(255, 255, 255, .045);
            font-size: 12px;
            color: var(--dash-text);
            line-height: 1.3;
            word-break: break-word;
        }

        .vtr-chip-qty {
            color: var(--dash-mint);
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .vtr-chip--vacio {
            color: var(--dash-text-muted);
            font-style: italic;
        }

        .vtr-card-foot {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            padding-top: 8px;
            border-top: 1px dashed rgba(46, 53, 62, .7);
        }

        .vtr-meta {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 11.5px;
            color: var(--dash-text-muted);
        }

        .vtr-meta ion-icon {
            font-size: 13px;
        }

        .vtr-detail-link {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: 12px;
            font-weight: 600;
            color: var(--dash-mint);
            text-decoration: none;
            transition: opacity .15s ease;
        }

        .vtr-detail-link:hover {
            color: var(--dash-mint);
            text-decoration: none;
            opacity: .8;
        }

        .vtr-detail-link ion-icon {
            font-size: 13px;
        }

        .vtr-card-amount {
            flex: 0 0 auto;
            min-width: 140px;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            justify-content: center;
            gap: 2px;
            padding-left: 16px;
            border-left: 1px solid rgba(46, 53, 62, .65);
            text-align: right;
        }

        .vtr-amount-label {
            font-size: 10px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: var(--dash-text-muted);
        }

        .vtr-amount-usd {
            font-size: 21px;
            font-weight: 700;
            color: var(--dash-mint);
            line-height: 1.2;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .vtr-amount-alt {
            font-size: 11px;
            color: var(--dash-text-muted);
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        /* ── Estados vacío / carga ── */
        .vtr-state {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 46px 20px;
            text-align: center;
            color: var(--dash-text-muted);
        }

        .vtr-state ion-icon {
            font-size: 34px;
            opacity: .55;
        }

        .vtr-state strong {
            font-size: 14px;
            font-weight: 600;
            color: var(--dash-text);
        }

        .vtr-state span {
            max-width: 380px;
            font-size: 12.5px;
        }

        .vtr-spin {
            animation: vtrSpin 1s linear infinite;
        }

        @keyframes vtrSpin {
            to { transform: rotate(360deg); }
        }

        /* ── Avisos de nuevas ventas ── */
        .vtr-toasts {
            position: fixed;
            right: 22px;
            bottom: 22px;
            z-index: 99999;
            display: flex;
            flex-direction: column;
            gap: 8px;
            max-width: min(360px, calc(100vw - 32px));
            pointer-events: none;
        }

        .vtr-toast {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 11px 14px;
            border: 1px solid rgba(45, 212, 160, .45);
            border-radius: 12px;
            background: var(--dash-card, #181b22);
            color: var(--dash-text);
            font-size: 12.5px;
            line-height: 1.35;
            box-shadow: 0 12px 30px rgba(0, 0, 0, .4);
            animation: vtrToastIn .25s ease-out;
        }

        .vtr-toast ion-icon {
            flex: 0 0 auto;
            font-size: 18px;
            color: var(--dash-mint);
        }

        .vtr-toast.is-out {
            animation: vtrToastOut .25s ease-in forwards;
        }

        @keyframes vtrToastIn {
            from { opacity: 0; transform: translateY(10px) scale(.97); }
            to { opacity: 1; transform: none; }
        }

        @keyframes vtrToastOut {
            to { opacity: 0; transform: translateY(8px) scale(.97); }
        }

        @media (max-width: 991px) {
            .vtr-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .vtr-stat:nth-child(2) {
                border-right: none;
            }

            .vtr-stat:nth-child(1),
            .vtr-stat:nth-child(2) {
                border-bottom: 1px solid var(--dash-border);
            }
        }

        @media (max-width: 767px) {
            .right_col {
                padding: 16px 14px !important;
            }

            .vtr-controls {
                margin-left: 0;
                width: 100%;
            }

            .vtr-control-group {
                flex-wrap: wrap;
            }

            .vtr-select {
                max-width: 100%;
            }

            .vtr-card {
                flex-direction: column;
                gap: 12px;
            }

            .vtr-card-meta {
                margin-left: 0;
                width: 100%;
            }

            .vtr-card-amount {
                width: 100%;
                min-width: 0;
                flex-direction: row;
                flex-wrap: wrap;
                align-items: baseline;
                justify-content: flex-start;
                gap: 4px 10px;
                padding-left: 0;
                padding-top: 10px;
                border-left: none;
                border-top: 1px solid rgba(46, 53, 62, .65);
                text-align: left;
            }

            .vtr-amount-label {
                width: 100%;
            }

            .vtr-amount-usd {
                font-size: 19px;
            }
        }
    </style>
</head>

<body class="nav-md">
    <div class="container body">
        <div class="main_container">
            <?php echo $menu ?>
            <?php echo $topnav ?>

            <div class="right_col" role="main">
                <div class="vtr-page">
                    <div class="dash-panel vtr-toolbar-panel">
                        <div class="panel-header vtr-toolbar-head">
                            <div class="vtr-live is-live" id="vtr-live">
                                <span class="vtr-live-dot" aria-hidden="true"></span>
                                <div>
                                    <div class="vtr-live-title" id="vtr-live-title">En vivo</div>
                                    <div class="vtr-live-sub" id="vtr-live-sub">Conectando con las cajas…</div>
                                </div>
                            </div>

                            <div class="vtr-controls">
                                <div class="vtr-control-group">
                                    <span class="vtr-control-label" id="vtr-limite-label">Mostrar</span>
                                    <div class="vtr-seg" id="vtr-limite" role="group" aria-labelledby="vtr-limite-label">
                                        <?php foreach ($opcionesLimite as $opcion): ?>
                                            <button type="button"
                                                class="vtr-seg-btn<?= $opcion === $limiteInicial ? ' active' : '' ?>"
                                                data-limite="<?= (int) $opcion ?>"
                                                aria-pressed="<?= $opcion === $limiteInicial ? 'true' : 'false' ?>"><?= (int) $opcion ?></button>
                                        <?php endforeach; ?>
                                    </div>
                                </div>

                                <?php if ($mostrarSelectorSucursal): ?>
                                    <div class="vtr-control-group">
                                        <label class="vtr-control-label" for="vtr-sucursal">Sucursal</label>
                                        <select id="vtr-sucursal" class="vtr-select">
                                            <option value="">Todas las sucursales</option>
                                            <?php foreach ($sucursales as $suc): ?>
                                                <option value="<?= (int) $suc['id'] ?>"><?= htmlspecialchars((string) $suc['nombre']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php elseif ($sucursalUnicaNombre !== ''): ?>
                                    <span class="vtr-branch-static" title="Sucursal">
                                        <ion-icon name="storefront-outline"></ion-icon>
                                        <?= htmlspecialchars($sucursalUnicaNombre) ?>
                                    </span>
                                <?php endif; ?>

                                <button type="button" class="vtr-refresh-btn" id="vtr-refrescar" title="Actualizar ahora">
                                    <ion-icon name="refresh-outline"></ion-icon>
                                    <span>Actualizar</span>
                                </button>
                            </div>
                        </div>

                        <div class="panel-body p-0">
                            <div class="vtr-stats">
                                <div class="vtr-stat">
                                    <div class="vtr-stat-label">
                                        <ion-icon name="receipt-outline"></ion-icon>Mostrando
                                    </div>
                                    <div class="vtr-stat-value"><span id="vtr-stat-count">0</span> <small>de <span id="vtr-stat-limit"><?= (int) $limiteInicial ?></span> ventas</small></div>
                                </div>
                                <div class="vtr-stat vtr-stat--mint">
                                    <div class="vtr-stat-label">
                                        <ion-icon name="cash-outline"></ion-icon>Total mostrado
                                    </div>
                                    <div class="vtr-stat-value" id="vtr-stat-total">$ 0,00</div>
                                </div>
                                <div class="vtr-stat">
                                    <div class="vtr-stat-label">
                                        <ion-icon name="sparkles-outline"></ion-icon>Nuevas en esta sesión
                                    </div>
                                    <div class="vtr-stat-value" id="vtr-stat-nuevas">0</div>
                                </div>
                                <div class="vtr-stat">
                                    <div class="vtr-stat-label">
                                        <ion-icon name="time-outline"></ion-icon>Última actualización
                                    </div>
                                    <div class="vtr-stat-value" id="vtr-stat-actualizado">--:--:--</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="dash-panel vtr-list-panel">
                        <div class="panel-header">
                            <h6>
                                <ion-icon name="pulse-outline" style="font-size:16px;color:var(--dash-mint);"></ion-icon>
                                Últimas ventas
                                <span class="vtr-count-pill" id="vtr-count-pill">0</span>
                            </h6>
                            <span class="vtr-list-hint">De la más reciente a la más antigua</span>
                        </div>
                        <div class="panel-body p-0">
                            <div class="vtr-list" id="vtr-lista">
                                <div class="vtr-state">
                                    <ion-icon name="sync-outline" class="vtr-spin"></ion-icon>
                                    <strong>Cargando ventas…</strong>
                                    <span>Consultando las últimas ventas registradas.</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="vtr-toasts" id="vtr-toasts" aria-live="polite" aria-atomic="false"></div>

    <script src="../vendors/bootstrap/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../build/js/custom.js"></script>
    <script src="js/nombre_pagina.js"></script>
    <script>
        (function () {
            'use strict';

            const ESPERA_LONG_POLL = 15; // segundos que el servidor mantiene abierta la escucha
            const LIMITES_VALIDOS = [10, 15, 20, 25];
            const TIMEOUT_NORMAL_MS = 12000;
            const TIMEOUT_ESPERA_MS = (ESPERA_LONG_POLL + 10) * 1000;
            const REINTENTO_ERROR_MS = 3000;

            const listaEl = document.getElementById('vtr-lista');
            const liveEl = document.getElementById('vtr-live');
            const liveTitleEl = document.getElementById('vtr-live-title');
            const liveSubEl = document.getElementById('vtr-live-sub');
            const segEl = document.getElementById('vtr-limite');
            const sucursalEl = document.getElementById('vtr-sucursal');
            const refrescarBtn = document.getElementById('vtr-refrescar');
            const toastsEl = document.getElementById('vtr-toasts');
            const statCountEl = document.getElementById('vtr-stat-count');
            const statLimitEl = document.getElementById('vtr-stat-limit');
            const statTotalEl = document.getElementById('vtr-stat-total');
            const statNuevasEl = document.getElementById('vtr-stat-nuevas');
            const statActualizadoEl = document.getElementById('vtr-stat-actualizado');
            const countPillEl = document.getElementById('vtr-count-pill');

            let limite = 10;
            let firmaActual = '';
            let enCurso = false;
            let esperandoCambios = false;
            let inicializado = false;
            let reiniciarDeteccion = false;
            let idsVistos = new Set();
            let ultimoIdVisto = 0;
            let nuevasSesion = 0;
            let ultimoKey = '';
            let ultimaCargaOkMs = 0;
            let ultimoError = '';
            let controlador = null;
            let temporizador = null;

            const fmtNumero = function (valor, decimales) {
                const dec = typeof decimales === 'number' ? decimales : 2;
                const num = Number(valor);
                const seguro = Number.isFinite(num) ? num : 0;
                const negativo = seguro < 0;
                const partes = Math.abs(seguro).toFixed(dec).split('.');
                partes[0] = partes[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                return (negativo ? '-' : '') + partes.join(',');
            };

            const fmtCantidad = function (valor) {
                const num = Number(valor);
                if (!Number.isFinite(num)) return '0';
                const redondeado = Math.round(num * 1000) / 1000;
                let texto = redondeado.toFixed(3).replace(/\.?0+$/, '');
                if (texto === '' || texto === '-0') texto = '0';
                return texto.replace('.', ',');
            };

            const esc = function (valor) {
                return String(valor == null ? '' : valor)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            };

            const iniciales = function (nombre) {
                const texto = String(nombre || '').trim();
                if (!texto) return '?';
                const palabras = texto.split(/\s+/).filter(Boolean);
                const primera = palabras[0] ? palabras[0].charAt(0) : '';
                const segunda = palabras.length > 1 ? palabras[1].charAt(0) : '';
                return (primera + segunda).toUpperCase() || '?';
            };

            const fijarEstado = function (clase, titulo, subtitulo) {
                if (liveEl) {
                    liveEl.classList.remove('is-live', 'is-paused', 'is-error');
                    if (clase) liveEl.classList.add(clase);
                }
                if (liveTitleEl) liveTitleEl.textContent = titulo;
                if (liveSubEl) liveSubEl.textContent = subtitulo;
            };

            const actualizarTiempoEstado = function () {
                if (document.visibilityState === 'hidden') {
                    fijarEstado('is-paused', 'Pausado', 'La actualización se reanuda al volver a esta pestaña.');
                    return;
                }
                if (enCurso) {
                    if (esperandoCambios) {
                        fijarEstado('is-live', 'En vivo', 'Escuchando nuevas ventas…');
                    } else if (ultimaCargaOkMs) {
                        fijarEstado('is-live', 'En vivo', 'Actualizando…');
                    } else if (ultimoError) {
                        fijarEstado('is-error', 'Sin conexión', 'Reintentando conexión…');
                    } else {
                        fijarEstado('is-live', 'Conectando…', 'Consultando las últimas ventas.');
                    }
                    return;
                }
                if (ultimoError) {
                    fijarEstado('is-error', 'Sin conexión', ultimoError + ' Reintentando automáticamente…');
                    return;
                }
                const segundos = ultimaCargaOkMs ? Math.max(0, Math.floor((Date.now() - ultimaCargaOkMs) / 1000)) : null;
                let sub = 'Escuchando nuevas ventas…';
                if (segundos !== null) {
                    sub = segundos <= 1 ? 'Actualizado hace un instante' : 'Actualizado hace ' + segundos + ' s';
                }
                fijarEstado('is-live', 'En vivo', sub);
            };

            const renderEstadoVacio = function (titulo, subtitulo, icono, girando) {
                if (!listaEl) return;
                listaEl.innerHTML = '<div class="vtr-state">' +
                    '<ion-icon name="' + esc(icono) + '"' + (girando ? ' class="vtr-spin"' : '') + '></ion-icon>' +
                    '<strong>' + esc(titulo) + '</strong>' +
                    '<span>' + esc(subtitulo) + '</span>' +
                    '</div>';
            };

            const renderVentas = function (ventas, nuevasIds) {
                if (!listaEl) return;
                if (!ventas || ventas.length === 0) {
                    renderEstadoVacio(
                        'Aún no hay ventas registradas',
                        'Las ventas que realicen las cajas aparecerán aquí automáticamente.',
                        'receipt-outline',
                        false
                    );
                    return;
                }

                const html = ventas.map(function (v) {
                    const id = Number(v.id) || 0;
                    const status = Number(v.status) || 0;
                    const cliente = v.cliente || {};
                    const nombreCliente = cliente.nombre || 'Cliente ocasional';
                    const cedula = cliente.cedula || '';
                    const productos = Array.isArray(v.productos) ? v.productos : [];
                    const badgeClass = status === 2 ? 'vtr-badge--credito' : (status === 4 ? 'vtr-badge--mayor' : 'vtr-badge--detal');

                    const productosHtml = productos.length
                        ? productos.map(function (p) {
                            return '<span class="vtr-chip"><span class="vtr-chip-qty">' +
                                esc(fmtCantidad(p.cantidad)) + '×</span>' + esc(p.nombre || 'Producto') + '</span>';
                        }).join('')
                        : '<span class="vtr-chip vtr-chip--vacio">Sin productos registrados</span>';

                    let altHtml = '';
                    if (Number(v.total_bs) > 0) {
                        altHtml += '<div class="vtr-amount-alt">Bs ' + esc(fmtNumero(v.total_bs)) + '</div>';
                    }
                    if (Number(v.total_cop) > 0) {
                        altHtml += '<div class="vtr-amount-alt">COP ' + esc(fmtNumero(v.total_cop)) + '</div>';
                    }

                    const fechaTexto = v.hora ? esc(v.hora) : '';
                    const fechaDetalle = v.es_hoy ? 'Hoy' : (v.fecha ? esc(v.fecha) : '');
                    let tiempoHtml = '';
                    if (fechaTexto || fechaDetalle) {
                        tiempoHtml = '<span class="vtr-time"><ion-icon name="time-outline"></ion-icon>' +
                            fechaTexto + (fechaDetalle ? (fechaTexto ? ' · ' : '') + fechaDetalle : '') +
                            '</span>';
                    }
                    const sucursalHtml = v.sucursal
                        ? '<span class="vtr-branch"><ion-icon name="storefront-outline"></ion-icon>' + esc(v.sucursal) + '</span>'
                        : '';
                    const cedulaHtml = cedula ? '<div class="vtr-customer-doc">C.I. ' + esc(cedula) + '</div>' : '';
                    const esNueva = nuevasIds && nuevasIds.has(id) ? ' vtr-card--nueva' : '';
                    const detalleUrl = 'detallesVenta.php?id=' + encodeURIComponent(String(id));

                    return '<article class="vtr-card' + esNueva + '" data-order="' + id + '" data-status="' + status + '">' +
                        '<div class="vtr-card-main">' +
                            '<div class="vtr-card-top">' +
                                '<span class="vtr-order-id">Venta #' + id + '</span>' +
                                '<span class="vtr-badge ' + badgeClass + '">' + esc(v.tipo_venta || 'Venta') + '</span>' +
                                '<span class="vtr-badge vtr-badge--pago">' + esc(v.tipo_pago || 'Sin especificar') + '</span>' +
                                '<span class="vtr-card-meta">' + sucursalHtml + tiempoHtml + '</span>' +
                            '</div>' +
                            '<div class="vtr-card-grid">' +
                                '<div class="vtr-customer">' +
                                    '<div class="vtr-avatar" aria-hidden="true">' + esc(iniciales(nombreCliente)) + '</div>' +
                                    '<div class="vtr-customer-info">' +
                                        '<div class="vtr-customer-name">' + esc(nombreCliente) + '</div>' +
                                        cedulaHtml +
                                    '</div>' +
                                '</div>' +
                                '<div class="vtr-products-wrap">' +
                                    '<div class="vtr-products-label">Productos</div>' +
                                    '<div class="vtr-products">' + productosHtml + '</div>' +
                                '</div>' +
                            '</div>' +
                            '<div class="vtr-card-foot">' +
                                '<span class="vtr-meta"><ion-icon name="person-outline"></ion-icon>Cajero: ' + esc(v.usuario || 'Sin usuario') + '</span>' +
                                '<a class="vtr-detail-link" href="' + esc(detalleUrl) + '" target="_blank" rel="noopener noreferrer">Ver detalle <ion-icon name="chevron-forward-outline"></ion-icon></a>' +
                            '</div>' +
                        '</div>' +
                        '<div class="vtr-card-amount">' +
                            '<span class="vtr-amount-label">Total</span>' +
                            '<div class="vtr-amount-usd">$ ' + esc(fmtNumero(v.total_usd)) + '</div>' +
                            altHtml +
                        '</div>' +
                    '</article>';
                }).join('');

                listaEl.innerHTML = html;
            };

            const crearToast = function (iconoNombre, texto) {
                if (!toastsEl) return;
                const toast = document.createElement('div');
                toast.className = 'vtr-toast';
                const icono = document.createElement('ion-icon');
                icono.setAttribute('name', iconoNombre);
                const contenido = document.createElement('div');
                contenido.textContent = texto;
                toast.appendChild(icono);
                toast.appendChild(contenido);
                toastsEl.appendChild(toast);
                while (toastsEl.children.length > 3) {
                    toastsEl.removeChild(toastsEl.firstElementChild);
                }
                setTimeout(function () {
                    toast.classList.add('is-out');
                    setTimeout(function () {
                        if (toast.parentNode) toast.parentNode.removeChild(toast);
                    }, 260);
                }, 5500);
            };

            const notificarNuevas = function (nuevasVentas) {
                if (!nuevasVentas || nuevasVentas.length === 0) return;
                if (nuevasVentas.length > 3) {
                    crearToast('pulse-outline', nuevasVentas.length + ' ventas nuevas registradas');
                    return;
                }
                nuevasVentas.slice().reverse().forEach(function (v) {
                    const cliente = v.cliente && v.cliente.nombre ? v.cliente.nombre : 'Cliente ocasional';
                    crearToast('pulse-outline', 'Nueva venta #' + (Number(v.id) || 0) + ' · $ ' + fmtNumero(v.total_usd) + ' · ' + cliente);
                });
            };

            const aplicarDatos = function (data) {
                const ventas = Array.isArray(data.ventas) ? data.ventas : [];
                const esPrimera = !inicializado || reiniciarDeteccion;
                const nuevasIds = new Set();
                const nuevasVentas = [];

                if (esPrimera) {
                    idsVistos = new Set();
                    ventas.forEach(function (v) { idsVistos.add(Number(v.id) || 0); });
                    ultimoIdVisto = ventas.reduce(function (max, v) {
                        return Math.max(max, Number(v.id) || 0);
                    }, 0);
                    if ((Number(data.ultima_id) || 0) > ultimoIdVisto) {
                        ultimoIdVisto = Number(data.ultima_id) || 0;
                    }
                    inicializado = true;
                    reiniciarDeteccion = false;
                    nuevasSesion = 0;
                } else {
                    const maxActual = ventas.reduce(function (max, v) {
                        return Math.max(max, Number(v.id) || 0);
                    }, Number(data.ultima_id) || 0);
                    ventas.forEach(function (v) {
                        const id = Number(v.id) || 0;
                        if (!idsVistos.has(id) && id > ultimoIdVisto) {
                            nuevasIds.add(id);
                            nuevasVentas.push(v);
                        }
                    });
                    ventas.forEach(function (v) { idsVistos.add(Number(v.id) || 0); });
                    if (maxActual > ultimoIdVisto) ultimoIdVisto = maxActual;
                    if (nuevasIds.size > 0) nuevasSesion += nuevasIds.size;
                }

                const key = JSON.stringify(ventas.map(function (v) {
                    return [
                        v.id, v.status, v.total_usd, v.total_bs, v.total_cop, v.tipo_pago,
                        v.cliente ? v.cliente.nombre : '', v.cliente ? v.cliente.cedula : '',
                        v.hora, v.fecha, v.es_hoy ? 1 : 0, v.sucursal, v.usuario,
                        Array.isArray(v.productos) ? v.productos.map(function (p) {
                            return [p.id, p.cantidad, p.nombre];
                        }) : []
                    ];
                }));
                if (key !== ultimoKey) {
                    ultimoKey = key;
                    renderVentas(ventas, nuevasIds);
                }

                if (statCountEl) statCountEl.textContent = String(ventas.length);
                if (statLimitEl) statLimitEl.textContent = String(limite);
                if (statTotalEl) statTotalEl.textContent = '$ ' + fmtNumero(Number(data.total_usd) || 0);
                if (statNuevasEl) statNuevasEl.textContent = String(nuevasSesion);
                if (countPillEl) countPillEl.textContent = String(ventas.length);
                if (statActualizadoEl) {
                    const actualizado = data.actualizado ? String(data.actualizado) : '';
                    statActualizadoEl.textContent = actualizado.length >= 19 ? actualizado.slice(11, 19) : '--:--:--';
                }

                if (!esPrimera && nuevasVentas.length > 0) {
                    notificarNuevas(nuevasVentas);
                }
            };

            const filtrosActuales = function () {
                return {
                    limite: limite,
                    sucursal: sucursalEl ? sucursalEl.value : ''
                };
            };

            const limpiarTemporizador = function () {
                if (temporizador) {
                    clearTimeout(temporizador);
                    temporizador = null;
                }
            };

            const cancelarPeticion = function () {
                const c = controlador;
                controlador = null;
                enCurso = false;
                esperandoCambios = false;
                if (c) {
                    try { c.abort(); } catch (e) { /* sin problema */ }
                }
                if (refrescarBtn) {
                    refrescarBtn.disabled = false;
                    refrescarBtn.classList.remove('is-loading');
                }
            };

            const terminarPeticion = function (controller) {
                if (controlador !== controller) return;
                controlador = null;
                enCurso = false;
                esperandoCambios = false;
                if (refrescarBtn) {
                    refrescarBtn.disabled = false;
                    refrescarBtn.classList.remove('is-loading');
                }
            };

            const programarSiguiente = function (ms) {
                limpiarTemporizador();
                if (document.visibilityState === 'hidden') {
                    actualizarTiempoEstado();
                    return;
                }
                temporizador = setTimeout(function () {
                    temporizador = null;
                    cargarVentas();
                }, Math.max(0, ms || 0));
                actualizarTiempoEstado();
            };

            const cargarVentas = async function (opciones) {
                const inmediato = !!(opciones && opciones.inmediato);

                if (document.visibilityState === 'hidden') {
                    actualizarTiempoEstado();
                    return;
                }

                if (enCurso) {
                    if (!inmediato) return;
                    cancelarPeticion();
                }
                limpiarTemporizador();

                const filtros = filtrosActuales();
                // Solo se pide espera cuando ya se tiene una firma de referencia.
                const usarFirma = !inmediato && firmaActual !== '' && !reiniciarDeteccion;
                const controller = new AbortController();
                controlador = controller;
                enCurso = true;
                esperandoCambios = usarFirma;

                if (refrescarBtn) {
                    refrescarBtn.disabled = !usarFirma;
                    refrescarBtn.classList.toggle('is-loading', !usarFirma);
                }
                actualizarTiempoEstado();

                const timeoutId = setTimeout(function () {
                    try { controller.abort(); } catch (e) { /* sin problema */ }
                }, usarFirma ? TIMEOUT_ESPERA_MS : TIMEOUT_NORMAL_MS);
                const params = new URLSearchParams();
                params.set('limite', String(filtros.limite));
                params.set('_', String(Date.now()));
                if (filtros.sucursal !== '') params.set('sucursal', filtros.sucursal);
                if (usarFirma) {
                    params.set('firma', firmaActual);
                    params.set('espera', String(ESPERA_LONG_POLL));
                }

                try {
                    const fetchFn = typeof window.fetchSilencioso === 'function'
                        ? window.fetchSilencioso.bind(window)
                        : window.fetch.bind(window);
                    const resp = await fetchFn('ventas_tiempo_real_api.php?' + params.toString(), {
                        method: 'GET',
                        cache: 'no-store',
                        credentials: 'same-origin',
                        headers: { 'Accept': 'application/json' },
                        signal: controller.signal
                    });

                    if (controlador !== controller) return;

                    if (resp.redirected && /\/index\.php|\/login\//i.test(resp.url || '')) {
                        window.location.href = resp.url;
                        return;
                    }

                    let data = null;
                    try { data = await resp.json(); } catch (e) { data = null; }

                    if (controlador !== controller) return;

                    const actuales = filtrosActuales();
                    if (filtros.limite !== actuales.limite || filtros.sucursal !== actuales.sucursal) {
                        // Cambiaron los filtros mientras llegaba la respuesta.
                        terminarPeticion(controller);
                        cargarVentas({ inmediato: true });
                        return;
                    }

                    if (!resp.ok || !data || !data.ok) {
                        const error = new Error((data && data.error) ? data.error : 'No se pudieron cargar las ventas.');
                        error.controlado = true;
                        throw error;
                    }

                    ultimoError = '';
                    ultimaCargaOkMs = Date.now();
                    if (typeof data.firma === 'string' && data.firma !== '') {
                        firmaActual = data.firma;
                    }
                    aplicarDatos(data);
                    terminarPeticion(controller);
                    // La respuesta llegó porque hubo cambios o venció la espera:
                    // se reabre la escucha de inmediato para la próxima venta.
                    programarSiguiente(0);
                } catch (err) {
                    if (controlador !== controller) return;
                    terminarPeticion(controller);
                    if (err && err.name === 'AbortError') {
                        ultimoError = 'El servidor tardó demasiado en responder.';
                    } else if (err && err.controlado) {
                        ultimoError = err.message;
                    } else {
                        ultimoError = 'No se pudo conectar con el servidor.';
                    }
                    if (ultimoKey === '') {
                        renderEstadoVacio(
                            'No se pudieron cargar las ventas',
                            'Reintentando automáticamente…',
                            'cloud-offline-outline',
                            false
                        );
                    }
                    programarSiguiente(REINTENTO_ERROR_MS);
                } finally {
                    clearTimeout(timeoutId);
                }
            };

            const reiniciarPorFiltro = function (mensaje) {
                reiniciarDeteccion = true;
                firmaActual = '';
                ultimoKey = '';
                ultimoError = '';
                cancelarPeticion();
                limpiarTemporizador();
                renderEstadoVacio('Actualizando ventas…', mensaje, 'sync-outline', true);
                cargarVentas({ inmediato: true });
            };

            if (segEl) {
                segEl.addEventListener('click', function (ev) {
                    const btn = ev.target.closest ? ev.target.closest('.vtr-seg-btn') : null;
                    if (!btn) return;
                    const nuevo = Number(btn.dataset.limite);
                    if (LIMITES_VALIDOS.indexOf(nuevo) === -1 || nuevo === limite) return;
                    limite = nuevo;
                    segEl.querySelectorAll('.vtr-seg-btn').forEach(function (b) {
                        const activo = Number(b.dataset.limite) === limite;
                        b.classList.toggle('active', activo);
                        b.setAttribute('aria-pressed', activo ? 'true' : 'false');
                    });
                    if (statLimitEl) statLimitEl.textContent = String(limite);
                    reiniciarPorFiltro('Consultando las ventas con el filtro seleccionado.');
                });
            }

            if (sucursalEl) {
                sucursalEl.addEventListener('change', function () {
                    reiniciarPorFiltro('Consultando las ventas de la sucursal seleccionada.');
                });
            }

            if (refrescarBtn) {
                refrescarBtn.addEventListener('click', function () {
                    if (document.visibilityState === 'hidden') return;
                    cargarVentas({ inmediato: true });
                });
            }

            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'hidden') {
                    cancelarPeticion();
                    limpiarTemporizador();
                    actualizarTiempoEstado();
                } else {
                    actualizarTiempoEstado();
                    cargarVentas({ inmediato: true });
                }
            });

            window.addEventListener('online', function () {
                if (document.visibilityState !== 'hidden') {
                    cargarVentas({ inmediato: true });
                }
            });

            window.addEventListener('offline', function () {
                ultimoError = 'Sin conexión a internet.';
                actualizarTiempoEstado();
            });

            // Solo actualiza el texto "actualizado hace X s"; no hace peticiones.
            setInterval(function () {
                actualizarTiempoEstado();
            }, 1000);

            cargarVentas();
        })();
    </script>
</body>

</html>
