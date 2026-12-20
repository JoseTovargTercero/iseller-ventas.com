<?php
ob_start();
require_once('includes/requires.php');

/**
 * Deja el teléfono en el formato que exige WhatsApp: código de país y
 * número, solo dígitos (sin +, espacios ni guiones). Ej.: +58 412-1234567
 * -> 584121234567. Devuelve '' si no es un número internacional válido.
 */
function normalizar_telefono_whatsapp($telefono): string
{
  $digitos = preg_replace('/\D+/', '', (string) $telefono);
  if ($digitos === '') return '';
  if (strpos($digitos, '00') === 0) $digitos = substr($digitos, 2);
  if (preg_match('/^0(4\d{9})$/', $digitos, $m)) {
    $digitos = '58' . $m[1];
  } elseif (preg_match('/^580(4\d{9})$/', $digitos, $m)) {
    $digitos = '58' . $m[1];
  } elseif (preg_match('/^4\d{9}$/', $digitos)) {
    $digitos = '58' . $digitos;
  }
  if (!preg_match('/^[1-9]\d{7,14}$/', $digitos)) return '';
  if (strpos($digitos, '58') === 0 && !preg_match('/^584\d{9}$/', $digitos)) return '';
  return $digitos;
}

function formatear_telefono_whatsapp(string $digitos): string
{
  if ($digitos === '') return '';
  if (preg_match('/^58(4\d{2})(\d{7})$/', $digitos, $m)) {
    return '+58 ' . $m[1] . '-' . $m[2];
  }
  return '+' . $digitos;
}

if ($_SESSION['nivel'] == 1 || $_SESSION['nivel'] == 2) {
  $topnav = topnav();
  $cliente = trim((string) ($_GET['cliente'] ?? ''));
  $cedulaCliente = trim((string) ($_GET['cedula'] ?? ''));

  if ($cliente === '' && $cedulaCliente === '') {
    header('Location: creditos.php');
    exit;
  }

  // Si viene cédula desde el listado, se usa para ubicar todos sus créditos.
  // Si solo viene el nombre, se intenta resolver la cédula con sus créditos activos.
  if ($cedulaCliente === '') {
    $stmtCedula = $conexion->prepare("SELECT TRIM(cedula) AS cedula FROM creditos WHERE negocio = ? AND bss_id = ? AND estado = '2' AND TRIM(COALESCE(cedula, '')) <> '' LIMIT 1");
    if ($stmtCedula) {
      $stmtCedula->bind_param('si', $cliente, $bss_id);
      $stmtCedula->execute();
      $rowCedula = $stmtCedula->get_result()->fetch_assoc();
      $stmtCedula->close();
      if ($rowCedula) $cedulaCliente = trim($rowCedula['cedula'] ?? '');
    }
  } elseif ($cliente === '') {
    $stmtNombre = $conexion->prepare("SELECT TRIM(negocio) AS negocio FROM creditos WHERE TRIM(COALESCE(cedula, '')) = ? AND bss_id = ? AND estado = '2' AND TRIM(COALESCE(negocio, '')) <> '' ORDER BY negocio DESC LIMIT 1");
    if ($stmtNombre) {
      $stmtNombre->bind_param('si', $cedulaCliente, $bss_id);
      $stmtNombre->execute();
      $rowNombre = $stmtNombre->get_result()->fetch_assoc();
      $stmtNombre->close();
      if ($rowNombre) $cliente = trim($rowNombre['negocio'] ?? '');
    }
  }

  // Teléfono del cliente para compartir la deuda por WhatsApp
  $telefonoCliente = '';
  if ($cedulaCliente !== '') {
    $stmtTel = $conexion->prepare("SELECT telefono FROM clientes WHERE cedula = ? AND bss_id = ? LIMIT 1");
    if ($stmtTel) {
      $stmtTel->bind_param('si', $cedulaCliente, $bss_id);
      $stmtTel->execute();
      $rowTel = $stmtTel->get_result()->fetch_assoc();
      $stmtTel->close();
      if ($rowTel) $telefonoCliente = trim($rowTel['telefono'] ?? '');
    }
  } else {
    // Si el crédito no tiene cédula, se intenta ubicar al cliente por nombre.
    $stmtTel = $conexion->prepare("SELECT telefono FROM clientes WHERE nombre = ? AND bss_id = ? LIMIT 1");
    if ($stmtTel) {
      $stmtTel->bind_param('si', $cliente, $bss_id);
      $stmtTel->execute();
      $rowTel = $stmtTel->get_result()->fetch_assoc();
      $stmtTel->close();
      if ($rowTel) $telefonoCliente = trim($rowTel['telefono'] ?? '');
    }
  }

  // Guarda el teléfono capturado en el Swal con el formato que exige WhatsApp
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['telefono'])) {
    header('Content-Type: application/json');
    $telefonoIngresado = is_string($_POST['telefono']) ? $_POST['telefono'] : '';
    $digitosTelefono = normalizar_telefono_whatsapp($telefonoIngresado);
    if ($digitosTelefono === '') {
      echo json_encode([
        'success' => false,
        'message' => 'Teléfono inválido. Usa el formato internacional, ej.: +58 412-1234567'
      ]);
      exit;
    }
    $telefonoNuevo = formatear_telefono_whatsapp($digitosTelefono);
    $stmtGuardar = null;
    if ($cedulaCliente !== '') {
      $stmtGuardar = $conexion->prepare("UPDATE clientes SET telefono = ? WHERE bss_id = ? AND cedula = ?");
      if ($stmtGuardar) $stmtGuardar->bind_param('sis', $telefonoNuevo, $bss_id, $cedulaCliente);
    } else {
      $stmtGuardar = $conexion->prepare("UPDATE clientes SET telefono = ? WHERE bss_id = ? AND nombre = ?");
      if ($stmtGuardar) $stmtGuardar->bind_param('sis', $telefonoNuevo, $bss_id, $cliente);
    }
    $ok = $stmtGuardar ? $stmtGuardar->execute() : false;
    echo json_encode(['success' => $ok]);
    if ($stmtGuardar) $stmtGuardar->close();
    exit;
  }
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <title>Control de Créditos — <?= htmlspecialchars($cliente) ?></title>
  <?php require_once('includes/headers.php'); ?>
  <link rel="stylesheet" href="theme.css">
  <link rel="stylesheet" href="../vendors/datatables/jquery.dataTables.min.css">
  <link rel="stylesheet" href="../vendors/datatables/buttons.dataTables.min.css">
  <style>
    .right_col {
      background: var(--dash-bg);
      min-height: 100vh;
      padding: 24px 28px !important;
    }
    .dash-header { margin-bottom: 28px; }
    .dash-header h3 {
      font-size: 20px;
      font-weight: 700;
      color: var(--dash-text);
      margin: 0;
      letter-spacing: -0.3px;
    }
    .dash-header p {
      color: var(--dash-text-muted);
      margin: 2px 0 0;
      font-size: 13px;
    }
    .dash-header {
      flex-wrap: wrap;
      gap: 12px;
    }
    .cliente-datos,
    .credito-tiempos {
      display: flex;
      align-items: center;
      flex-wrap: wrap;
      gap: 6px 8px;
      margin-top: 8px;
      font-size: 12.5px;
      color: var(--dash-text-muted);
    }
    .cliente-datos span,
    .credito-tiempos span {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      background: rgba(255,255,255,.03);
      border: 1px solid var(--dash-border);
      border-radius: 8px;
      padding: 4px 10px;
    }
    .cliente-datos ion-icon {
      color: var(--dash-mint);
      font-size: 14px;
    }
    .cliente-datos b,
    .credito-tiempos b {
      color: var(--dash-text);
      font-weight: 600;
    }
    .credito-tiempos span {
      color: var(--dash-text-muted);
    }
    .credito-tiempos span.vencido {
      border-color: rgba(239,90,111,.35);
      background: rgba(239,90,111,.08);
      color: #ef5a6f;
    }
    .credito-tiempos span.vencido b {
      color: #ef5a6f;
    }
    .credito-estricto {
      display: flex;
      width: fit-content;
      align-items: center;
      gap: 4px;
      margin-top: 5px;
      padding: 2px 8px;
      border-radius: 20px;
      background: rgba(245,180,91,.12);
      border: 1px solid rgba(245,180,91,.3);
      color: #f5b45b;
      font-size: 10.5px;
      font-weight: 700;
      white-space: nowrap;
    }
    .credito-estricto.vencido {
      background: rgba(239,90,111,.12);
      border-color: rgba(239,90,111,.3);
      color: #ef5a6f;
    }
    .credito-estricto ion-icon {
      font-size: 12px;
    }

    .dash-btn-wa {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      align-self: center;
      background: rgba(37,211,102,.1);
      border: 1px solid rgba(37,211,102,.35);
      color: #25d366;
      font-size: 13px;
      font-weight: 600;
      padding: 9px 16px;
      border-radius: 10px;
      transition: all .2s ease;
      cursor: pointer;
    }
    .dash-btn-wa:hover { background: rgba(37,211,102,.18); }
    .dash-btn-wa ion-icon { font-size: 16px; }

    
    .nav-tabs.dash-tabs {
      border-bottom: 1px solid var(--dash-border);
      gap: 4px;
    }
    .nav-tabs.dash-tabs .nav-link {
      border: none;
      color: var(--dash-text-muted);
      font-size: 13px;
      font-weight: 500;
      padding: 10px 20px;
      border-radius: 8px 8px 0 0;
      transition: all 0.2s ease;
      background: transparent;
    }
    .nav-tabs.dash-tabs .nav-link:hover {
      color: var(--dash-text);
      background: rgba(45,212,160,0.04);
    }
    .nav-tabs.dash-tabs .nav-link.active {
      color: var(--dash-mint);
      background: transparent;
      box-shadow: inset 0 -2px 0 var(--dash-mint);
    }

    .dash-table-wrap { overflow-x: auto; padding: 0 16px 16px; }
    .dash-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 13px;
    }
    .dash-table thead th {
      padding: 12px 14px;
      text-align: left;
      font-weight: 600;
      font-size: 12px;
      text-transform: uppercase;
      letter-spacing: .4px;
      color: var(--dash-text-muted);
      border-bottom: 1px solid var(--dash-border);
      background: transparent;
    }
    .dash-table tbody tr {
      transition: background .15s ease;
      border-bottom: 1px solid rgba(46,53,62,.4);
    }
    .dash-table tbody tr:last-child { border-bottom: none; }
    .dash-table tbody tr:hover { background: rgba(45,212,160,.03); }
    .dash-table tbody td {
      padding: 12px 14px;
      color: var(--dash-text);
      vertical-align: middle;
    }
    .dash-table .text-center { text-align: center; }
    .dash-table .text-end { text-align: right; }

    /* Detalle de producto y vista móvil de Créditos otorgados */
    .solo-movil { display: none; }
    .fila-producto-movil { display: none; }
    .fila-compra { background: rgba(255,255,255,.03); }
    .fila-total-global { background: rgba(255,255,255,.06); }
    /* Ojo para ver el detalle del crédito (fila de resumen) */
    .btn-detalles-credito {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 28px;
      height: 28px;
      flex: 0 0 auto;
      margin-left: 6px;
      vertical-align: middle;
      background: rgba(45,212,160,.12);
      border: 1px solid rgba(45,212,160,.35);
      color: var(--dash-mint);
      font-size: 16px;
      padding: 0;
      border-radius: 8px;
      cursor: pointer;
      transition: background .2s ease;
    }
    .btn-detalles-credito:hover { background: rgba(45,212,160,.22); }
    .detalle-credito {
      display: flex;
      flex-direction: column;
      gap: 8px;
      text-align: left;
      font-size: 13px;
    }
    .detalle-credito-item {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      padding: 8px 12px;
      background: rgba(255,255,255,.03);
      border: 1px solid var(--dash-border);
      border-radius: 8px;
    }
    .detalle-credito-item span { color: var(--dash-text-muted); }
    .detalle-credito-item b { color: var(--dash-text); text-align: right; }

    @media (max-width: 767px) {
      .right_col { padding: 12px 10px !important; }
      .dash-header { margin-bottom: 16px; }
      .dash-panel { padding-left: 0; padding-right: 0; }
      .dash-panel .panel-header { padding-left: 12px; padding-right: 12px; }
      .dash-table-wrap { padding: 0 0 12px; }

      #tabla-creditos { display: block; width: 100%; }
      #tabla-creditos thead { display: none; }
      #tabla-creditos tbody { display: block; width: 100%; }
      #tabla-creditos tbody tr { display: block; border-bottom: none; }
      #tabla-creditos tbody td { display: block; padding: 0; border: none; }

      .fila-producto-escritorio { display: none !important; }
      .fila-producto-movil { display: block !important; }
      .fila-producto-movil td { padding: 6px 0 0 !important; }
      .producto-movil {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 10px 12px;
        background: rgba(255,255,255,.02);
        border: 1px solid var(--dash-border);
        border-radius: 10px;
      }
      .producto-movil-cant {
        min-width: 22px;
        font-weight: 700;
        color: var(--dash-mint);
      }
      .producto-movil-nombre {
        flex: 1 1 80px;
        min-width: 0;
        font-weight: 600;
        color: var(--dash-text);
        overflow-wrap: anywhere;
      }
      .producto-movil-usd {
        font-weight: 700;
        color: var(--dash-text);
        white-space: nowrap;
      }
      .producto-movil-usd small { color: var(--dash-text-muted); }

      .fila-compra,
      .fila-total-global {
        display: grid !important;
        gap: 6px 12px;
        margin-top: 6px;
        padding: 10px 12px;
        border-bottom: none !important;
        border-radius: 10px;
      }
      .fila-compra { grid-template-columns: minmax(0, 1fr) auto; background: rgba(255,255,255,.04); }
      .fila-total-global { grid-template-columns: repeat(2, minmax(0, 1fr)); background: rgba(255,255,255,.06); }
      .fila-compra td,
      .fila-total-global td {
        padding: 0 !important;
        text-align: left !important;
        min-width: 0;
        overflow-wrap: anywhere;
      }
      /* En móvil la fila del crédito solo muestra fecha, total USD y el ojo */
      .fila-compra td:nth-child(1),
      .fila-compra td:nth-child(3),
      .fila-compra td:nth-child(4),
      .fila-compra td:nth-child(6),
      .fila-compra .total-bs-celda { display: none !important; }
      .fila-compra td:nth-child(2) { grid-column: 1 / 2; align-self: center; }
      .fila-compra td:nth-child(5) {
        grid-column: 2 / 3;
        display: flex !important;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
        text-align: right !important;
      }
      .fila-compra .btn-detalles-credito { margin-left: 0; }
      .fila-compra td:nth-child(7) { grid-column: 1 / -1; text-align: right !important; }
      .fila-total-global td:first-child { grid-column: 1 / -1; font-weight: 600; }
      .fila-total-global td:last-child { grid-column: 1 / -1; }
      .solo-movil { display: inline; }
    }

    .dash-toggle {
      position: relative;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      font-size: 13px;
      color: var(--dash-text-muted);
      user-select: none;
    }
    .dash-toggle input {
      position: absolute;
      opacity: 0;
      width: 0;
      height: 0;
    }
    .dash-toggle .slider {
      width: 36px;
      height: 20px;
      background: rgba(255,255,255,.1);
      border-radius: 10px;
      position: relative;
      transition: background .2s ease;
      flex-shrink: 0;
    }
    .dash-toggle .slider::after {
      content: '';
      position: absolute;
      width: 16px; height: 16px;
      border-radius: 50%;
      background: var(--dash-text-muted);
      top: 2px; left: 2px;
      transition: transform .2s ease, background .2s ease;
    }
    .dash-toggle input:checked + .slider {
      background: var(--dash-mint);
    }
    .dash-toggle input:checked + .slider::after {
      transform: translateX(16px);
      background: #fff;
    }

    .dash-btn-pagar {
      background: linear-gradient(135deg, #2dd4a0, #25b88a);
      border: none;
      color: #fff;
      font-size: 12px;
      font-weight: 600;
      padding: 6px 16px;
      border-radius: 8px;
      transition: all .2s ease;
      box-shadow: 0 3px 12px rgba(45,212,160,0.25);
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }
    .dash-btn-pagar:hover {
      transform: translateY(-1px);
      box-shadow: 0 6px 20px rgba(45,212,160,0.35);
    }
    .dash-btn-pagar-sm {
      font-size: 11px;
      padding: 4px 12px;
    }

    .dash-btn-eliminar {
      background: rgba(239,90,111,.12);
      border: 1px solid rgba(239,90,111,.35);
      color: #ef5a6f;
      font-size: 11px;
      font-weight: 600;
      padding: 4px 10px;
      border-radius: 8px;
      transition: all .2s ease;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 4px;
      margin-left: 8px;
    }
    .dash-btn-eliminar:hover {
      background: rgba(239,90,111,.22);
    }

    .dash-input {
      background: var(--dash-bg);
      border: 1px solid var(--dash-border);
      color: var(--dash-text);
      border-radius: 8px;
      padding: 9px 14px;
      font-size: 13px;
      width: 100%;
      transition: border-color .2s ease;
    }
    .dash-input:focus {
      border-color: var(--dash-mint);
      outline: none;
      box-shadow: 0 0 0 2px rgba(45,212,160,.12);
    }
    .dash-select-xs {
      background: var(--dash-bg);
      border: 1px solid var(--dash-border);
      color: var(--dash-text);
      border-radius: 8px;
      padding: 9px 14px;
      font-size: 13px;
      transition: border-color .2s ease;
      width: fit-content;
    }
    .dash-select-xs:focus {
      border-color: var(--dash-mint);
      outline: none;
      box-shadow: 0 0 0 2px rgba(45,212,160,.12);
    }

    /* Abonos list */
    .abono-item {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 12px 16px;
      border-bottom: 1px solid rgba(46,53,62,.5);
      transition: background .15s ease;
    }
    .abono-item:hover { background: rgba(45,212,160,.03); }
    .abono-item:last-child { border-bottom: none; }
    .abono-left {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .abono-badge {
      width: 36px; height: 36px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: 700;
      font-size: 14px;
      flex-shrink: 0;
    }
    .abono-badge.usd { background: rgba(45,212,160,.15); color: #2dd4a0; }
    .abono-badge.cop { background: rgba(91,156,245,.15); color: #5b9cf5; }
    .abono-badge.bs  { background: rgba(239,90,111,.15); color: #ef5a6f; }
    .abono-info h6 {
      font-size: 13px;
      font-weight: 600;
      color: var(--dash-text);
      margin: 0;
    }
    .abono-info small {
      font-size: 11px;
      color: var(--dash-text-muted);
    }
    .abono-delete {
      background: none;
      border: none;
      color: var(--dash-text-muted);
      cursor: pointer;
      padding: 4px;
      border-radius: 6px;
      transition: all .2s ease;
      display: inline-flex;
    }
    .abono-delete:hover { color: #ef5a6f; background: rgba(239,90,111,.1); }
    .abono-delete ion-icon { font-size: 16px; }

    .tab-pane.fade {
      background: transparent;
    }
    .tab-pane.fade:not(.show) {
      display: none;
    }

    .loader-overlay {
      position: fixed;
      inset: 0;
      z-index: 99999;
      background: rgba(0,0,0,.4);
      display: grid;
      place-items: center;
    }
    .loader {
      width: 48px;
      height: 6px;
      display: block;
      position: relative;
      border-radius: 4px;
      color: var(--dash-mint);
      box-sizing: border-box;
      animation: animloader 0.6s linear infinite;
    }
    @keyframes animloader {
      0%   { box-shadow: -10px 20px, 10px 35px, 0px 50px }
      25%  { box-shadow: 0px 20px, 0px 35px, 10px 50px }
      50%  { box-shadow: 10px 20px, -10px 35px, 0px 50px }
      75%  { box-shadow: 0px 20px, 0px 35px, -10px 50px }
      100% { box-shadow: -10px 20px, 10px 35px, 0px 50px }
    }

    .swal2-popup {
      background: var(--dash-card) !important;
      border: 1px solid var(--dash-border) !important;
      border-radius: 14px !important;
      padding: 0 !important;
    }
    .swal2-modal { font-family: inherit; }
    .swal2-title {
      color: var(--dash-text) !important;
      font-size: 18px !important;
      font-weight: 600 !important;
      padding: 20px 22px 10px !important;
    }
    .swal2-html-container {
      color: var(--dash-text-muted) !important;
      font-size: 13px !important;
      padding: 0 22px 16px !important;
    }
    .swal2-close {
      color: var(--dash-text-muted) !important;
      font-size: 28px !important;
    }
    .swal2-confirm {
      background: linear-gradient(135deg, #2dd4a0, #25b88a) !important;
      border: none !important;
      border-radius: 8px !important;
      padding: 9px 24px !important;
      font-size: 13px !important;
      font-weight: 600 !important;
      box-shadow: 0 3px 12px rgba(45,212,160,.25) !important;
    }
    .swal2-cancel {
      background: rgba(255,255,255,.06) !important;
      border: 1px solid var(--dash-border) !important;
      color: var(--dash-text-muted) !important;
      border-radius: 8px !important;
      padding: 9px 24px !important;
      font-size: 13px !important;
    }
  </style>
</head>
<body class="nav-md">
<div class="loader-overlay" id="cargando" style="display:none;">
  <span class="loader"></span>
</div>

<div class="container body">
  <div class="main_container">
    <?php echo $menu ?>
    <?php echo $topnav ?>

    <div class="right_col">
      <div class="d-flex justify-content-between dash-header">
        <div>
          <h3>Créditos</h3>
          <p>Cliente: <strong><?= htmlspecialchars($cliente) ?></strong></p>
          <div class="cliente-datos">
            <span>
              <ion-icon name="card-outline"></ion-icon>
              Cédula: <b><?= $cedulaCliente !== '' ? htmlspecialchars($cedulaCliente) : 'Sin cédula' ?></b>
            </span>
            <span>
              <ion-icon name="call-outline"></ion-icon>
              Teléfono: <b><?= $telefonoCliente !== '' ? htmlspecialchars($telefonoCliente) : 'Sin teléfono' ?></b>
            </span>
            <span>
              <ion-icon name="business-outline"></ion-icon>
              Sucursales: <b id="sucursales-cliente">—</b>
            </span>
            <span>
              <ion-icon name="person-outline"></ion-icon>
              Otorgado por: <b id="usuarios-cliente">—</b>
            </span>
          </div>
          <div class="credito-tiempos">
            <span>
              <ion-icon name="time-outline"></ion-icon>
              Último crédito: <b id="ultimo-credito-tiempo">—</b>
            </span>
            <span>
              <ion-icon name="hourglass-outline"></ion-icon>
              Crédito más antiguo pendiente: <b id="credito-viejo-tiempo">—</b>
            </span>
            <span id="seguimiento-estricto-info" class="d-none">
              <ion-icon name="alert-circle-outline"></ion-icon>
              Seguimiento estricto: <b id="seguimiento-estricto-texto">—</b>
            </span>
          </div>
        </div>
        <button type="button" class="dash-btn-wa" onclick="compartirWhatsApp()">
          <ion-icon name="logo-whatsapp"></ion-icon> Compartir deuda
        </button>
      </div>

      <!-- NAV TABS -->
      <ul class="nav nav-tabs dash-tabs mb-3" id="creditosTabs" role="tablist">
        <li class="nav-item" role="presentation">
          <a class="nav-link active" id="tab-otorgados" data-toggle="tab" href="#pane-otorgados" role="tab">Créditos otorgados</a>
        </li>
        <li class="nav-item" role="presentation">
          <a class="nav-link" id="tab-abonos" data-toggle="tab" href="#pane-abonos" role="tab">Deuda total y abonos</a>
        </li>
      </ul>

      <div class="tab-content">
        <!-- TAB 1: CRÉDITOS OTORGADOS -->
        <div class="tab-pane fade show active" id="pane-otorgados" role="tabpanel">
          <div class="dash-panel">
            <div class="panel-header">
              <h6><ion-icon name="receipt-outline" style="margin-right:8px;font-size:16px;color:var(--dash-mint);"></ion-icon>Créditos otorgados</h6>
              <label class="dash-toggle">
                <input type="checkbox" id="mostrarValorInicial">
                <span class="slider"></span>
                Mostrar valor inicial
              </label>
            </div>
            <div class="panel-body p-0">
              <div class="dash-table-wrap">
                <table id="tabla-creditos" class="dash-table" style="width:100%">
                  <thead>
                    <tr>
                      <th>Cant</th>
                      <th>Producto</th>
                      <th>Sucursal</th>
                      <th>Otorgado por</th>
                      <th class="text-center">Valor ($)</th>
                      <th class="text-center">Valor (COP)</th>
                      <th class="text-center">Valor (BS)</th>
                    </tr>
                  </thead>
                  <tbody></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- TAB 2: DEUDA TOTAL Y ABONOS -->
        <div class="tab-pane fade" id="pane-abonos" role="tabpanel">
          <div class="row">
            <div class="col-lg-8 mb-4">
              <div class="dash-panel">
                <div class="panel-header">
                  <h6><ion-icon name="receipt-outline" style="margin-right:8px;font-size:16px;color:var(--dash-mint);"></ion-icon>Deuda total y abonos</h6>
                  <button class="dash-btn-pagar dash-btn-pagar-sm" onclick="procesarPagosSecuencial()">Pagar Todo</button>
                </div>
                <div class="panel-body p-0">
                  <div class="dash-table-wrap">
                    <table id="tabla-abonos" class="dash-table" style="width:100%">
                      <thead>
                        <tr>
                          <th>Cant</th>
                          <th>Producto</th>
                          <th>Sucursal</th>
                          <th>Otorgado por</th>
                          <th class="text-center">Valor ($)</th>
                          <th class="text-center">Valor (COP)</th>
                          <th class="text-center">Valor (BS)</th>
                        </tr>
                      </thead>
                      <tbody></tbody>
                    </table>
                    <div id="alert-pagado" style="padding:0 16px 16px;"></div>
                  </div>
                </div>
              </div>
            </div>

            <div class="col-lg-4 mb-4">
              <div class="dash-panel">
                <div class="panel-header">
                  <h6><ion-icon name="wallet-outline" style="margin-right:8px;font-size:16px;color:var(--dash-mint);"></ion-icon>Abonos</h6>
                </div>
                <div class="panel-body p-0">
                  <div id="abonos-list"></div>
                  <form id="data-form" class="d-flex align-items-center" style="padding:14px 18px;border-top:1px solid var(--dash-border);gap:6px;">
                    <input type="text" id="monto" class="dash-input" placeholder="Monto" style="width:auto;flex:1;">
                    <select id="moneda" class="dash-select-xs">
                      <option value="USD">USD</option>
                      <option value="Bs">Bs</option>
                      <option value="COP">COP</option>
                    </select>
                    <button type="submit" class="dash-btn-pagar dash-btn-pagar-sm" style="padding:9px 14px;">
                      <ion-icon name="save-outline"></ion-icon>
                    </button>
                  </form>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<style>
  .hide { display: none !important; }
</style>

<script src="../vendors/jquery/dist/jquery.min.js"></script>
<script src="../vendors/bootstrap/dist/js/bootstrap.bundle.min.js"></script>
<script src="../build/js/custom.js"></script>
<script src="../build/js/global-loader.js?v=2"></script>

<script>
const cliente = <?php echo json_encode($cliente); ?>;
const cedulaCliente = <?php echo json_encode($cedulaCliente); ?>;
const telefonoCliente = <?php echo json_encode($telefonoCliente); ?>;
let creditosCount = null;
let abonosCount = 0;
let deudaActual = null;
let ordenesCredito = [];
let deudaInicialUSD = 0;

function datosClienteBody() {
  const params = new URLSearchParams();
  if (cliente) params.set('cliente', cliente);
  if (cedulaCliente) params.set('cedula', cedulaCliente);
  return params.toString();
}

function escapeHtml(valor) {
  return String(valor == null ? '' : valor).replace(/[&<>"']/g, function(c) {
    return {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    }[c];
  });
}

// Convierte la fecha de otorgamiento en milisegundos para ordenar los créditos.
function tiempoCredito(ord) {
  const fecha = String((ord && ord.fecha) || '').trim();
  if (!fecha) return Infinity;
  let t = Date.parse(fecha.replace(' ', 'T'));
  if (!isNaN(t)) return t;
  t = Date.parse(fecha);
  if (!isNaN(t)) return t;
  const m = fecha.match(/^(\d{2})-(\d{2})-(\d{4})\s+(\d{2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?$/i);
  if (m) {
    let h = Number(m[4]);
    const ampm = (m[7] || '').toLowerCase();
    if (ampm === 'pm' && h < 12) h += 12;
    if (ampm === 'am' && h === 12) h = 0;
    return new Date(Number(m[3]), Number(m[2]) - 1, Number(m[1]), h, Number(m[5]), Number(m[6] || 0)).getTime();
  }
  return Infinity;
}

function verDetallesCredito(btn) {
  const d = btn.dataset;
  const filas = [
    ['Compra', '#' + d.compra],
    ['Fecha', d.fecha],
    ['Sucursal', d.sucursal],
    ['Otorgado por', d.usuario],
    ['Total USD', '$' + d.usd],
    ['Total COP', d.cop + ' Cop'],
    ['Total BS', d.bs + ' Bs']
  ];
  const html = '<div class="detalle-credito">' + filas.map(([etiqueta, valor]) =>
    `<div class="detalle-credito-item"><span>${escapeHtml(etiqueta)}</span><b>${escapeHtml(valor)}</b></div>`
  ).join('') + '</div>';
  Swal.fire({
    title: 'Detalles del crédito',
    html,
    confirmButtonText: 'Cerrar'
  });
}

async function cargarCreditos() {
  const tbody = document.querySelector('#tabla-creditos tbody');
  if (!tbody) return;
  try {
    const res = await fetch('../../configurar/creditos_por_cliente.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: datosClienteBody()
    });
    if (!res.ok) throw new Error('Error al obtener datos');
    const data = await res.json();
    // Ordenar por fecha de otorgamiento: más antiguo primero, más nuevo al final.
    if (Array.isArray(data.ordenes)) {
      data.ordenes.sort((a, b) => {
        const ta = tiempoCredito(a);
        const tb = tiempoCredito(b);
        if (ta !== tb) return ta - tb;
        return Number(a.id || 0) - Number(b.id || 0);
      });
    }
    const sucursalesCliente = (data.totales_global && data.totales_global.sucursales) ? data.totales_global.sucursales : [];
    const elSucursales = document.getElementById('sucursales-cliente');
    if (elSucursales) {
      elSucursales.textContent = sucursalesCliente.length ? sucursalesCliente.join(', ') : 'Sin sucursal';
    }
    const usuariosCliente = (data.totales_global && data.totales_global.usuarios) ? data.totales_global.usuarios : [];
    const elUsuarios = document.getElementById('usuarios-cliente');
    if (elUsuarios) {
      elUsuarios.textContent = usuariosCliente.length ? usuariosCliente.join(', ') : 'Sin usuario';
    }
    tbody.innerHTML = '';
    creditosCount = data.ordenes.length;
    ordenesCredito = data.ordenes;
    deudaInicialUSD = data.totales_global.usd;
    actualizarResumenSeguimiento(data.ordenes);
    if (data.ordenes.length === 0) { window.location.href = 'creditos.php'; }

    data.ordenes.forEach(ord => {
      const sucursal = ord.sucursal || 'Sin sucursal';
      const usuario = ord.usuario || 'Sin usuario';
      ord.productos.forEach(sub => {
        const { nombre, precio_dolar_visible, precio_peso_visible, precio_bs_visible } = sub.datos;
        const cantidad = sub.cantidad;
        const usd = (precio_dolar_visible * cantidad).toFixed(2);
        const cop = (precio_peso_visible * cantidad).toLocaleString('es-CO');
        const bs = (precio_bs_visible * cantidad).toLocaleString('es-VE', { minimumFractionDigits: 2 });
        tbody.insertAdjacentHTML('beforeend', `
          <tr class="fila-producto-escritorio">
            <td>${sub.cantidad}</td>
            <td>${escapeHtml(nombre)}</td>
            <td>${escapeHtml(sucursal)}</td>
            <td>${escapeHtml(usuario)}</td>
            <td class="text-center">${usd} <small>$</small></td>
            <td class="text-center">${cop} <small>Cop</small></td>
            <td class="text-center">${bs} <small>Bs</small></td>
          </tr>`);
        tbody.insertAdjacentHTML('beforeend', `
          <tr class="fila-producto-movil">
            <td colspan="7">
              <div class="producto-movil">
                <span class="producto-movil-cant">${escapeHtml(sub.cantidad)}</span>
                <span class="producto-movil-nombre">${escapeHtml(nombre)}</span>
                <span class="producto-movil-usd">${usd} <small>$</small></span>
              </div>
            </td>
          </tr>`);
      });
      const ts = ord.totales;
      const ts_inicial = ord.totales_iniciales;
      const ts_inicial_u = ts_inicial.usd.toFixed(2);
      const ts_inicial_c = ts_inicial.cop > 0 ? ts_inicial.cop.toLocaleString('es-CO') : '0,00';
      const ts_inicial_b = ts_inicial.bs > 0 ? ts_inicial.bs.toLocaleString('es-VE', { minimumFractionDigits: 2 }) : '0,00';

      const seguimientoEstricto = Number(ord.seguimiento_estricto) === 1;
      const fechaLimite = String(ord.fecha_limite || '').trim();
      const limiteVencido = seguimientoEstricto && fechaLimite !== '' && fechaLimite < fechaHoyISO();
      const etiquetaEstricto = seguimientoEstricto
        ? `<div class="credito-estricto ${limiteVencido ? 'vencido' : ''}" title="${limiteVencido ? 'Crédito con seguimiento estricto vencido' : 'Crédito con seguimiento estricto'}">
            <ion-icon name="alert-circle-outline"></ion-icon>
            Seguimiento estricto${fechaLimite ? ' · Límite: ' + fechaLimiteTexto(fechaLimite) : ''}
          </div>`
        : '';

      tbody.insertAdjacentHTML('beforeend', `
        <tr class="fila-compra">
          <td>COMPRA: <b>${ord.id}</b></td>
          <td>Fecha: ${ord.fecha}${etiquetaEstricto}</td>
          <td><span class="solo-movil text-muted">Sucursal: </span>${escapeHtml(sucursal)}</td>
          <td><span class="solo-movil text-muted">Otorgado por: </span>${escapeHtml(usuario)}</td>
          <td class="text-center"><b>TOTAL:
            <span class="total_final">${ts.usd.toFixed(2)}</span>
            <span class="total_inicial hide">${ts_inicial_u}</span>
            <small>$</small></b>
            <button type="button" class="btn-detalles-credito" onclick="verDetallesCredito(this)" title="Ver detalles del crédito" aria-label="Ver detalles del crédito"
              data-compra="${escapeHtml(ord.id)}"
              data-fecha="${escapeHtml(ord.fecha)}"
              data-sucursal="${escapeHtml(sucursal)}"
              data-usuario="${escapeHtml(usuario)}"
              data-usd="${escapeHtml(ts.usd.toFixed(2))}"
              data-cop="${escapeHtml(ts.cop.toLocaleString('es-CO'))}"
              data-bs="${escapeHtml(ts.bs.toLocaleString('es-VE', { minimumFractionDigits: 2 }))}"><ion-icon name="eye-outline"></ion-icon></button>
          </td>
          <td class="text-center"><b>TOTAL:
            <span class="total_final">${ts.cop.toLocaleString('es-CO')}</span>
            <span class="total_inicial hide">${ts_inicial_c}</span>
            <small>Cop</small></b>
          </td>
          <td class="text-center"><b class="total-bs-celda">TOTAL:
            <span class="total_final">${ts.bs.toLocaleString('es-VE', { minimumFractionDigits: 2 })}</span>
            <span class="total_inicial hide">${ts_inicial_b}</span>
            <small>Bs</small></b>
            <button data-tipoCompra="${ord.tipoCompra}" data-precioPesoVenta="${ts.cop}" data-precioBsVenta="${ts.bs}" data-id_credito="${ord.id_credito}" data-id="${ord.id}" class="dash-btn-pagar dash-btn-pagar-sm btn-pagar hide" style="margin-left:8px;">Pagar</button>
            <button data-id="${ord.id}" class="dash-btn-eliminar" title="Eliminar crédito y venta" onclick="eliminarCredito(${ord.id})"><ion-icon name="trash-outline"></ion-icon></button>
          </td>
        </tr>`);
    });

    const tg = data.totales_global;
    const sucursalesGlobales = (tg.sucursales && tg.sucursales.length) ? tg.sucursales.join(', ') : 'Sin sucursal';
    const usuariosGlobales = (tg.usuarios && tg.usuarios.length) ? tg.usuarios.join(', ') : 'Sin usuario';
    const tg_inicial_u = tg.total_inicial_dolares.toFixed(2);
    const tg_inicial_c = tg.total_inicial_cop > 0 ? tg.total_inicial_cop.toLocaleString('es-CO') : '0,00';
    const tg_inicial_b = tg.total_inicial_bs > 0 ? tg.total_inicial_bs.toLocaleString('es-VE', { minimumFractionDigits: 2 }) : '0,00';
    tbody.insertAdjacentHTML('beforeend', `
      <tr class="fila-total-global">
        <td colspan="2">DEUDA TOTAL:</td>
        <td><span class="solo-movil text-muted">Sucursal: </span>${escapeHtml(sucursalesGlobales)}</td>
        <td><span class="solo-movil text-muted">Otorgado por: </span>${escapeHtml(usuariosGlobales)}</td>
        <td class="text-center"><b>
          <span class="total_final">${tg.usd.toFixed(2)}</span>
          <span class="total_inicial hide">${tg_inicial_u}</span>
          <small>$</small></b>
        </td>
        <td class="text-center"><b>
          <span class="total_final">${tg.cop.toLocaleString('es-CO')}</span>
          <span class="total_inicial hide">${tg_inicial_c}</span>
          <small>Cop</small></b>
        </td>
        <td class="text-center"><b>
          <span class="total_final">${tg.bs.toLocaleString('es-VE', { minimumFractionDigits: 2 })}</span>
          <span class="total_inicial hide">${tg_inicial_b}</span>
          <small>Bs</small></b>
        </td>
      </tr>`);

    actualizarMetricasTiempo();
  } catch (error) {
    console.error(error);
    tbody.innerHTML = '<tr><td colspan="7" class="text-center text-danger">No fue posible cargar los créditos.</td></tr>';
  }
}

document.getElementById('mostrarValorInicial').addEventListener('change', function() {
  const checked = this.checked;
  document.querySelectorAll('.total_final').forEach(s => s.classList.toggle('hide', checked));
  document.querySelectorAll('.total_inicial').forEach(s => s.classList.toggle('hide', !checked));
});

document.getElementById('data-form').addEventListener('submit', async function(e) {
  e.preventDefault();
  const monto = document.getElementById('monto').value.trim();
  const moneda = document.getElementById('moneda').value.trim();
  if (!monto || !moneda) { Alerta.toast('error', 'Completa todos los campos'); return; }
  try {
    const res = await fetch('../../configurar/registrar_abono.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ cliente, monto, moneda })
    });
    const result = await res.json();
    if (result.success) {
      cargarDeuda();
      Alerta.toast('success', 'Abono registrado correctamente');
      document.getElementById('monto').value = '';
    } else {
      Alerta.toast('error', 'Error: ' + result.message);
    }
  } catch (error) {
    console.error(error);
    Alerta.toast('error', 'Error al registrar el abono');
  }
});

const colores_monedas = { usd: 'usd', cop: 'cop', bs: 'bs' };

async function cargarDeuda() {
  const tbody = document.querySelector('#tabla-abonos tbody');
  if (!tbody) return;
  try {
    const res = await fetch('../../configurar/creditos_por_cliente_total_abonado.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: datosClienteBody()
    });
    if (!res.ok) throw new Error('Error al obtener datos');
    const data = await res.json();
    tbody.innerHTML = '';

    const abonos_div = document.querySelector('#abonos-list');
    const abonos = data.abonos || [];
    abonosCount = abonos.length;
    deudaActual = data.deuda_restante;
    abonos_div.innerHTML = '';
    abonos.forEach(abns => {
      abonos_div.insertAdjacentHTML('beforeend', `
        <div class="abono-item">
          <div class="abono-left">
            <div class="abono-badge ${colores_monedas[abns.moneda]}">${abns.moneda.toUpperCase().substring(0,1)}</div>
            <div class="abono-info">
              <h6>${formatearMiles(abns.monto)} <small>${abns.moneda.toUpperCase()}</small></h6>
              <small>${abns.fecha}</small>
            </div>
          </div>
          <button class="abono-delete" data-id="${abns.id}"><ion-icon name="close-outline"></ion-icon></button>
        </div>`);
    });

    document.querySelectorAll('.abono-delete').forEach(btn => {
      btn.addEventListener('click', function() {
        Swal.fire({
          title: '¿Estás seguro?',
          text: 'Esta acción eliminará el abono.',
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: 'Sí, eliminar',
          cancelButtonText: 'Cancelar'
        }).then(result => {
          if (result.isConfirmed) eliminarAbono(this.getAttribute('data-id'));
        });
      });
    });

    function eliminarAbono(id) {
      fetch('../../configurar/eliminar_abono.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `id=${encodeURIComponent(id)}`
      })
      .then(r => r.json())
      .then(data => {
        if (data.success) { Alerta.toast('success', 'Abono eliminado correctamente'); cargarDeuda(); }
        else { Alerta.toast('error', 'Error: ' + data.message); }
      })
      .catch(err => { console.error(err); Alerta.toast('error', 'Error al eliminar el abono'); });
    }

    const productos = data.productos || [];
    if (productos.length === 0) { window.location.href = 'creditos.php'; return; }

    const sucursalesDeuda = (data.sucursales && data.sucursales.length) ? data.sucursales.join(', ') : 'Sin sucursal';
    const usuariosDeuda = (data.usuarios && data.usuarios.length) ? data.usuarios.join(', ') : 'Sin usuario';

    productos.forEach(prod => {
      const clase = prod.total_usd.toFixed(2) === '0.00' ? 'text-muted' : '';
      tbody.insertAdjacentHTML('beforeend', `
        <tr>
          <td>${prod.cantidad}</td>
          <td>${escapeHtml(prod.nombre)}</td>
          <td>${escapeHtml(prod.sucursal || 'Sin sucursal')}</td>
          <td>${escapeHtml(prod.usuario || 'Sin usuario')}</td>
          <td class="text-center ${clase}">${prod.total_usd.toFixed(2)} <small>$</small></td>
          <td class="text-center ${clase}">${prod.total_cop.toLocaleString('es-CO')} <small>Cop</small></td>
          <td class="text-center ${clase}">${prod.total_bs.toLocaleString('es-VE', { minimumFractionDigits: 2 })} <small>Bs</small></td>
        </tr>`);
    });

    const tg2 = data.deuda_restante;
    tbody.insertAdjacentHTML('beforeend', `
      <tr style="background:rgba(255,255,255,.06);">
        <td colspan="2"><b>DEUDA TOTAL:</b></td>
        <td>${escapeHtml(sucursalesDeuda)}</td>
        <td>${escapeHtml(usuariosDeuda)}</td>
        <td class="text-center"><b>${tg2.usd.toFixed(2)} <small>$</small></b></td>
        <td class="text-center"><b>${tg2.cop.toLocaleString('es-CO')} <small>Cop</small></b></td>
        <td class="text-center"><b>${tg2.bs.toLocaleString('es-VE', { minimumFractionDigits: 2 })} <small>Bs</small></b></td>
      </tr>`);

    document.querySelector('#alert-pagado').innerHTML = tg2.usd.toFixed(2) === '0.00'
      ? `<div style="padding:16px;text-align:center;color:var(--dash-mint);font-size:14px;font-weight:600;"><ion-icon name="checkmark-circle"></ion-icon> ¡Todo pagado! No hay deuda pendiente. <button class="dash-btn-pagar dash-btn-pagar-sm" style="margin-left:12px;" onclick="procesarPagosSecuencial()">Pagar Todo</button></div>`
      : '';

    actualizarMetricasTiempo();
  } catch (error) {
    console.error(error);
    tbody.innerHTML = '<tr><td colspan="7" class="text-center text-danger">No fue posible cargar los créditos.</td></tr>';
  }
}

function formatearMiles(n) {
  const num = parseFloat(n);
  if (isNaN(num)) return n;
  return num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fechaLimiteTexto(fecha) {
  const partes = String(fecha || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
  return partes ? `${partes[3]}/${partes[2]}/${partes[1]}` : String(fecha || '');
}

function fechaHoyISO() {
  const hoy = new Date();
  return `${hoy.getFullYear()}-${String(hoy.getMonth() + 1).padStart(2, '0')}-${String(hoy.getDate()).padStart(2, '0')}`;
}

function actualizarResumenSeguimiento(ordenes) {
  const info = document.getElementById('seguimiento-estricto-info');
  const texto = document.getElementById('seguimiento-estricto-texto');
  if (!info || !texto) return;

  const estrictos = (ordenes || []).filter(ord => Number(ord.seguimiento_estricto) === 1);
  if (estrictos.length === 0) {
    info.classList.add('d-none');
    info.classList.remove('vencido');
    texto.textContent = '—';
    return;
  }

  const fechas = estrictos
    .map(ord => String(ord.fecha_limite || '').trim())
    .filter(fecha => fecha !== '')
    .sort();
  const proximo = fechas[0] || '';
  const vencidos = fechas.filter(fecha => fecha < fechaHoyISO()).length;

  info.classList.remove('d-none');
  info.classList.toggle('vencido', vencidos > 0);
  texto.textContent = estrictos.length + (estrictos.length === 1 ? ' crédito' : ' créditos') +
    (proximo ? ' · Próximo límite: ' + fechaLimiteTexto(proximo) : '');
}

function diasDesdeFecha(fecha) {
  const partes = String(fecha || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!partes) return null;

  const fechaCredito = new Date(Number(partes[1]), Number(partes[2]) - 1, Number(partes[3]));
  const hoy = new Date();
  const fechaHoy = new Date(hoy.getFullYear(), hoy.getMonth(), hoy.getDate());
  return Math.max(0, Math.round((fechaHoy - fechaCredito) / 86400000));
}

function textoHaceDias(dias) {
  if (dias === null || dias === undefined) return '—';
  if (dias === 0) return 'Hoy';
  return 'Hace ' + dias + (dias === 1 ? ' día' : ' días');
}

function actualizarMetricasTiempo() {
  const ultimoEl = document.getElementById('ultimo-credito-tiempo');
  const viejoEl = document.getElementById('credito-viejo-tiempo');
  if (!ultimoEl || !viejoEl) return;
  if (!Array.isArray(ordenesCredito) || ordenesCredito.length === 0) return;
  if (!deudaActual || deudaActual.usd === undefined) return;

  const ordenadas = ordenesCredito.slice().sort((a, b) =>
    String(a.fecha || '').localeCompare(String(b.fecha || ''))
  );

  // Tiempo desde el crédito más reciente.
  const ultimo = ordenadas[ordenadas.length - 1];
  const diasUltimo = diasDesdeFecha(ultimo && ultimo.fecha);
  ultimoEl.textContent = textoHaceDias(diasUltimo);
  ultimoEl.title = ultimo && ultimo.fecha ? 'Último crédito: ' + ultimo.fecha : '';

  // Los abonos se aplican a los créditos más antiguos primero. Se busca el
  // primer crédito que todavía tenga saldo después de aplicar lo abonado.
  const totalUSD = Math.max(0, Number(deudaInicialUSD) || 0);
  const restanteUSD = Math.max(0, Number(deudaActual.usd) || 0);
  let abonadoUSD = Math.max(0, totalUSD - restanteUSD);
  let creditoViejo = null;

  for (const ord of ordenadas) {
    const totalOrden = Number(ord.totales && ord.totales.usd) || 0;
    if (totalOrden <= 0) continue;

    if (abonadoUSD + 0.009 >= totalOrden) {
      abonadoUSD -= totalOrden;
      continue;
    }

    creditoViejo = ord;
    break;
  }

  if (restanteUSD <= 0.009) {
    viejoEl.textContent = 'Sin deuda pendiente';
    viejoEl.title = '';
  } else if (creditoViejo) {
    const diasViejo = diasDesdeFecha(creditoViejo.fecha);
    viejoEl.textContent = textoHaceDias(diasViejo);
    viejoEl.title = 'Crédito pendiente más antiguo: ' + creditoViejo.fecha;
  } else {
    viejoEl.textContent = '—';
    viejoEl.title = '';
  }
}

// Formato que exige WhatsApp: código de país + número, solo dígitos,
// sin +, espacios ni ceros iniciales (ej.: +58 412-1234567 -> 584121234567).
function normalizarTelefonoWhatsApp(tel) {
  let digitos = String(tel || '').replace(/\D/g, '');
  if (!digitos) return '';
  if (digitos.startsWith('00')) digitos = digitos.slice(2);
  if (/^0(4\d{9})$/.test(digitos)) {
    digitos = '58' + digitos.slice(1);
  } else if (/^580(4\d{9})$/.test(digitos)) {
    digitos = '58' + digitos.slice(3);
  } else if (/^4\d{9}$/.test(digitos)) {
    digitos = '58' + digitos;
  }
  if (!/^[1-9]\d{7,14}$/.test(digitos)) return '';
  if (digitos.startsWith('58') && !/^584\d{9}$/.test(digitos)) return '';
  return digitos;
}

function formatearTelefonoWhatsApp(digitos) {
  if (!digitos) return '';
  const ve = digitos.match(/^58(4\d{2})(\d{7})$/);
  return ve ? `+58 ${ve[1]}-${ve[2]}` : '+' + digitos;
}

function guardarTelefono(telefono) {
  const fd = new FormData();
  fd.append('telefono', telefono);
  fetch('creditos_cliente.php?' + datosClienteBody(), { method: 'POST', body: fd }).catch(() => {});
}

function textoDeuda() {
  const total = deudaActual.usd;
  const abonado = Math.max(0, deudaInicialUSD - total);
  const lineas = [
    '*ESTADO DE CUENTA*',
    `Cliente: ${cliente}`,
    `Fecha: ${new Date().toLocaleDateString('es-VE')}`,
    '',
    '*Créditos pendientes*'
  ];
  ordenesCredito.forEach((ord, i) => {
    lineas.push(`*Crédito ${i + 1}* — ${ord.fecha}`);
    ord.productos.forEach(p => lineas.push(`• ${p.cantidad} x ${p.datos.nombre}`));
  });
  lineas.push('', `*Total deuda: $${total.toFixed(2)}*`);
  if (abonado >= 0.01) lineas.push(`*Total abonado: $${abonado.toFixed(2)}*`);
  return lineas.join('\n');
}

async function compartirWhatsApp() {
  if (!deudaActual || ordenesCredito.length === 0) {
    Alerta.toast('info', 'Espera a que termine de cargar la deuda');
    return;
  }
  let telefono = normalizarTelefonoWhatsApp(telefonoCliente);
  if (!telefono) {
    const { value, isConfirmed } = await Swal.fire({
      title: 'Teléfono del cliente',
      input: 'tel',
      inputLabel: `Número de WhatsApp de ${cliente}`,
      inputPlaceholder: '+58 412-1234567',
      inputAttributes: {
        inputmode: 'tel',
        autocomplete: 'tel',
        maxlength: '20'
      },
      didOpen: () => {
        const input = (Swal.getInput ? Swal.getInput() : null) || document.querySelector('.swal2-input');
        if (!input) return;
        // Solo permite +, dígitos, espacios y guiones; máximo 15 dígitos.
        input.addEventListener('input', function() {
          let resultado = '';
          let digitos = 0;
          for (const ch of this.value) {
            if (ch >= '0' && ch <= '9') {
              if (digitos >= 15) continue;
              digitos++;
              resultado += ch;
            } else if (ch === '+' && resultado === '') {
              resultado += '+';
            } else if ((ch === ' ' || ch === '-') && resultado !== '') {
              resultado += ch;
            }
          }
          this.value = resultado;
        });
        input.addEventListener('blur', function() {
          const normalizado = normalizarTelefonoWhatsApp(this.value);
          if (normalizado) this.value = formatearTelefonoWhatsApp(normalizado);
        });
      },
      showCancelButton: true,
      confirmButtonText: 'Enviar',
      cancelButtonText: 'Cancelar',
      inputValidator: v => normalizarTelefonoWhatsApp(v)
        ? undefined
        : 'Ingresa un número internacional válido, ej.: +58 412-1234567'
    });
    if (!isConfirmed) return;
    telefono = normalizarTelefonoWhatsApp(value);
    guardarTelefono(formatearTelefonoWhatsApp(telefono));
  }
  window.open(`https://wa.me/${telefono}?text=${encodeURIComponent(textoDeuda())}`, '_blank');
}

function eliminarCredito(orderId) {
  const esUltimo = creditosCount === 1;
  let aviso = '';
  if (deudaActual) {
    aviso += `<p style="margin:10px 0 0;font-size:12px;">Deuda actual con abonos aplicados:
      <b>${deudaActual.usd.toFixed(2)} $</b> ·
      <b>${deudaActual.cop.toLocaleString('es-CO')} Cop</b> ·
      <b>${deudaActual.bs.toLocaleString('es-VE', { minimumFractionDigits: 2 })} Bs</b></p>`;
  }
  if (esUltimo) {
    aviso += `<p style="margin:10px 0 0;color:#ef5a6f;"><b>Atención:</b> es el último crédito del cliente; al borrarlo se cerrará su cuenta.</p>`;
    if (abonosCount > 0) {
      aviso += `<p style="margin:6px 0 0;color:#ef5a6f;">Al quedar la deuda en cero, los abonos registrados (${abonosCount}) también se eliminarán.</p>`;
    }
  }

  Swal.fire({
    title: `Eliminar crédito #${orderId}`,
    html: `<p>Se eliminará el crédito y la venta asociada.</p><p>¿Deseas regresar los productos al stock?</p>${aviso}`,
    icon: 'warning',
    showDenyButton: true,
    showCancelButton: true,
    confirmButtonText: 'Sí, devolver stock',
    denyButtonText: 'No, borrar sin stock',
    cancelButtonText: 'Cancelar',
    denyButtonColor: '#ef5a6f'
  }).then(result => {
    if (!result.isConfirmed && !result.isDenied) return;
    ejecutarEliminarCredito(orderId, result.isConfirmed ? 1 : 0);
  });
}

async function ejecutarEliminarCredito(orderId, devolverStock) {
  document.getElementById('cargando').style.display = 'grid';
  try {
    const res = await fetch('../../configurar/eliminar_credito.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: `order_id=${encodeURIComponent(orderId)}&devolver_stock=${devolverStock}`
    });
    const data = await res.json();
    if (!data.success) throw new Error(data.message || 'No se pudo eliminar el crédito');

    if (data.cuenta_cerrada) {
      await Swal.fire({
        title: 'Cuenta cerrada',
        text: data.abonos_eliminados > 0
          ? `Crédito y venta eliminados. Se eliminaron ${data.abonos_eliminados} abono(s) porque lo pagado superaba la deuda.`
          : 'Crédito y venta eliminados. El cliente ya no tiene créditos pendientes.',
        icon: 'success',
        confirmButtonText: 'Aceptar'
      });
      window.location.href = 'creditos.php';
      return;
    }

    Alerta.toast('success', 'Crédito y venta eliminados correctamente');
    await Promise.all([cargarCreditos(), cargarDeuda()]);
  } catch (error) {
    console.error(error);
    Alerta.toast('error', error.message || 'Error al eliminar el crédito');
  } finally {
    document.getElementById('cargando').style.display = 'none';
  }
}

document.addEventListener('DOMContentLoaded', cargarCreditos);
document.addEventListener('DOMContentLoaded', cargarDeuda);

function procesarPagosSecuencial() {
  const botones = Array.from(document.querySelectorAll('.btn-pagar'));
  if (botones.length === 0) { Alerta.toast('info', 'No hay pagos pendientes'); return; }
  Swal.fire({
    title: '¿Estás seguro?',
    text: 'Esta acción cambiará el estatus de todos los créditos a pagado.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, procesar',
    cancelButtonText: 'Cancelar'
  }).then(result => { if (result.isConfirmed) procesarPagos(); });
}

async function procesarPagos() {
  const botones = Array.from(document.querySelectorAll('.btn-pagar'));
  if (botones.length === 0) { Alerta.toast('info', 'No hay pagos pendientes'); return; }
  document.getElementById('cargando').style.display = 'grid';
  for (let boton of botones) {
    try {
      await pagar(
        boton.getAttribute('data-id_credito'),
        boton.getAttribute('data-id'),
        boton.getAttribute('data-precioPesoVenta'),
        boton.getAttribute('data-precioBsVenta'),
        boton.getAttribute('data-tipoCompra')
      );
    } catch (error) {
      console.error('Error procesando el pago:', error);
      Alerta.toast('error', 'Error en un pago, se detiene el proceso.');
      break;
    }
  }
  document.getElementById('cargando').style.display = 'none';
  window.location.href = 'creditos.php';
}

async function pagar(credito, compra, precioPesoVenta, precioBsVenta, tipoCompra) {
  const res = await fetch('../../configurar/pagar.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      pagoTipo: 1,
      order_id: compra,
      precioPesoVenta: precioPesoVenta,
      precioBsVenta: precioBsVenta,
    })
  });
  const data = await res.json();
  if (data.success) return data;
  throw new Error(data.message || 'Error en el backend');
}

$(document).ready(function() {
  document.getElementById('cargando').style.display = 'none';
});
</script>
</body>
</html>
<?php
} else {
  define('PAGINA_INICIO', '../../index.php');
  header('Location: ' . PAGINA_INICIO);
}
ob_end_flush();
?>