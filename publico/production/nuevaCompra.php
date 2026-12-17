<?php
require_once('includes/requires.php');
if ($_SESSION['nivel'] == 1 || $_SESSION['nivel'] == 2) {

    $topnav = topnav();

    $tipo_u =  $_SESSION['nivel'];
    $query = "SELECT * FROM `sucursales` WHERE bss_id = ?";

    if ($tipo_u == 2) {
        // Solo para los usuarios tipo 2
        $id_sucursal = $_SESSION['sucursal'];
        $query .= " AND id='$id_sucursal'";
    }

    $query .= "  ORDER BY principal DESC";

    $stmt = mysqli_prepare($conexion, $query);
    $stmt->bind_param('i', $bss_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $sucursales = [];
    if ($result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $sucursales[] = $row;
        }
    }
    $stmt->close();

    // Usuarios que han registrado compras (para el filtro por usuario).
    $usuariosFiltro = [];
    $stmtUsuarios = mysqli_prepare($conexion, "SELECT DISTINCT user FROM compras WHERE bss_id = ? AND factura_id IS NULL AND user IS NOT NULL AND user <> '' ORDER BY user");
    if ($stmtUsuarios) {
        $stmtUsuarios->bind_param('i', $bss_id);
        $stmtUsuarios->execute();
        $resUsuarios = $stmtUsuarios->get_result();
        while ($rowU = $resUsuarios->fetch_assoc()) {
            $usuariosFiltro[] = $rowU['user'];
        }
        $stmtUsuarios->close();
    }
?>
    <!DOCTYPE html>
    <html lang='es'>

    <head>

        <title>Compras</title>
        <?php require_once('includes/headers.php'); ?>

        <style>
            .table td,
            .table th {
                padding: .55rem;

            }

            .compras-toolbar {
                display: flex;
                flex-wrap: wrap;
                gap: 12px;
                align-items: flex-end;
                justify-content: space-between;
                margin-bottom: 12px;
            }

            .compras-filtros {
                display: flex;
                flex-wrap: wrap;
                gap: 10px;
                align-items: flex-end;
            }

            .compras-filtros .filtro-item {
                display: flex;
                flex-direction: column;
                min-width: 170px;
            }

            .compras-filtros .filtro-item label {
                font-size: 12px;
                margin-bottom: 4px;
                color: var(--dash-text-muted, #6c757d);
            }

            .compras-filtros .filtro-item-btn {
                min-width: auto;
            }

            .modal-compra .modal-dialog {
                max-width: 760px;
            }

            .modal-compra .modal-body {
                display: block;
                overflow-y: auto;
                max-height: calc(100vh - 210px);
            }

            @media (max-width: 767px) {
                .compras-toolbar,
                .compras-filtros {
                    width: 100%;
                }

                .compras-filtros .filtro-item {
                    flex: 1 1 100%;
                    min-width: 100%;
                }

                .compras-filtros .filtro-item-btn {
                    flex: 0 0 auto;
                }
            }
        </style>
    </head>

    <body class='nav-md'>
        <div class='container body'>
            <div class='main_container'>
                <?php echo $menu ?>
                <!-- top navigation -->
                <?php echo $topnav ?>
                <!-- /top navigation -->
                <!-- page content -->
                <div class='right_col' role='main'>
                    <div class="x_panel">
                        <div class="x_title">
                            <h2>Compras</h2>
                            <div class="clearfix"></div>
                        </div>
                        <div class="x_content">
                            <div class="compras-toolbar">
                                <button type="button" class="btn btn-success" id="btn-nueva-compra">
                                    <i class="fa fa-plus"></i> Nueva compra
                                </button>
                                <div class="compras-filtros">
                                    <div class="filtro-item">
                                        <label for="filtro-sucursal">Sucursal</label>
                                        <select id="filtro-sucursal" class="form-control form-control-sm">
                                            <option value="">Todas</option>
                                            <?php foreach ($sucursales as $row): ?>
                                                <option value="<?= (int) $row['id'] ?>"><?= htmlspecialchars($row['nombre']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="filtro-item">
                                        <label for="filtro-producto">Producto</label>
                                        <input type="text" id="filtro-producto" class="form-control form-control-sm" placeholder="Buscar por producto">
                                    </div>
                                    <div class="filtro-item">
                                        <label for="filtro-usuario">Usuario</label>
                                        <select id="filtro-usuario" class="form-control form-control-sm">
                                            <option value="">Todos</option>
                                            <?php foreach ($usuariosFiltro as $nombreUsuario): ?>
                                                <option value="<?= htmlspecialchars($nombreUsuario) ?>"><?= htmlspecialchars($nombreUsuario) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="filtro-item filtro-item-btn">
                                        <label>&nbsp;</label>
                                        <button type="button" class="btn btn-sm btn-default" id="btn-limpiar-filtros">Limpiar</button>
                                    </div>
                                </div>
                            </div>
                            <p class="font-13 m-b-30">Lista general de los productos agregados al inventario.</p>
                            <div class="card-box table-responsive" style="max-height: 70vh; overflow-y: auto;">
                                <table id="datatable" class="table table-striped table-bordered" style="width:100%">
                                    <thead>
                                        <tr class="headings">
                                            <th class="column-title">Producto</th>
                                            <th class="column-title">Cantidad</th>
                                            <th class="column-title">Usuario</th>
                                            <th class="column-title">Sucursal</th>
                                            <th class="column-title">Fecha</th>
                                            <th class="column-title"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="tbody-compras">
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Registrar compra -->
        <div class="modal fade modal-compra" id="modal-nueva-compra" tabindex="-1" role="dialog" aria-labelledby="modal-nueva-compra-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="modal-nueva-compra-title">Registrar compra</h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <form id='demo-form2' autocomplete="off">
                        <div class="modal-body">
                            <?php if ($tipo_u == 1): ?>
                                <div class='form-group mb-3'>
                                    <label class='form-label' for='sucursal'>Sucursal </label>
                                    <select class="form-control" id="sucursal" name="sucursal">
                                        <?php if (count($sucursales) > 1): ?>
                                            <option value="">-- Seleccione --</option>
                                        <?php endif; ?>

                                        <?php foreach ($sucursales as $row): ?>
                                            <option value="<?= $row['id'] ?>" <?= count($sucursales) === 1 ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($row['nombre']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php else: ?>
                                <input type="hidden" id="sucursal" name="sucursal" value="<?= (int) ($_SESSION['sucursal'] ?? 0) ?>">
                            <?php endif; ?>


                            <div class='mb-3 form-group'>
                                <div class='row'>
                                    <div class="col-lg-4">
                                        <label for='codigo'>Filtro</label>
                                        <input type='text' required="required" class='form-control' name='codigo' placeholder="Nombre" id='codigo'>
                                    </div>
                                    <div class="col-lg-8">
                                        <label for='producto'>Seleccione el producto</label>
                                        <select id="producto" name="producto" class="form-control" required>
                                            <option>-- Indique un filtro --</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div class="mb-3 form-group">
                                <label class="form-label" for="comprado" id="label-comprado">Unidades compradas</label>
                                <input type="text" id="comprado" name="comprado" required="required" class="form-control" placeholder="Cantidad de unidades compradas">
                            </div>

                            <div class="ln_solid"></div>

                            <div class="form-group">
                                <label for="precio">Precio de Compra</label>
                                <div class="row">

                                    <div class="input-con-simbolo col-md-7">
                                        <input type="text" class="form-control form-control-simbolo" id="precio" name="precio" required="required" placeholder="Introduzca el precio">
                                        <span class="simbolo-final">$</span>
                                    </div>

                                    <div class="col-md-5">
                                        <button type="button" style="text-wrap: nowrap;" class="btn w-100 btn-info" id="open-modal-button">Calcular precio</button>
                                    </div>
                                </div>
                            </div>

                            <div class="row mb-3">
                                <div class="col-lg-6">
                                    <label for="cantidad" id="label-cantidad">Unidades por bulto</label>
                                    <input type="number" id="cantidad" placeholder="Unidades por bulto/paquete/caja/etc" name="cantidad" required="required" class="form-control">
                                </div>
                                <div class="col-lg-6">
                                    <label for="porcentaje">Porcentaje</label>
                                    <input type="text" inputmode="decimal" id="porcentaje" name="porcentaje" placeholder="Porcentaje de ganancia" required="required" class="form-control">
                                </div>
                            </div>

                            <div class="form-group mb-3">
                                <label for="proveedor">Proveedor</label>
                                <input type="text" id="proveedor" name="proveedor" placeholder="Nombre del proveedor" required="required" class="form-control">
                            </div>

                            <div class="form-group mb-3">
                                <label for="observacion">Observación <small class="text-muted">(opcional)</small></label>
                                <textarea id="observacion" name="observacion" class="form-control" rows="2" maxlength="500" placeholder="Nota opcional sobre esta compra"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cerrar</button>
                            <input type='submit' class="btn btn-success actualizar" value="Agregar">
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <?php require('../assets/templates/modal.html'); ?>
        <!-- Bootstrap -->
        <script src="../vendors/bootstrap/dist/js/bootstrap.bundle.min.js"></script>
        <script src="../build/js/custom.js"></script>
        <script src="../build/js/modal.js"></script>
        <script src="js/nombre_pagina.js"></script>

        <script>
            // tasas de cambio
            const tasas = {
                'cop': "<?php echo $pesoDolar ?>",
                'bs': "<?php echo $bcv ?>"
            }

            let precio_consultado
            let producto_consultado

            // Porcentaje: solo dígitos y un punto decimal (la coma se normaliza a punto)
            $(document).ready(function() {
                const el = document.getElementById('porcentaje');
                el.addEventListener('input', () => {
                    const partes = el.value.replace(/,/g, '.').replace(/[^0-9.]/g, '').split('.');
                    el.value = partes.length > 2 ? partes.shift() + '.' + partes.join('') : partes.join('.');
                });
            })



            // Consultar productos
            function obtener_registros(producto) {
                var $sucursal = $('#sucursal');
                var sucursal = $sucursal.length ? $sucursal.val() : '';

                if ($('#sucursal').length && $('#sucursal').val() == '') {
                    $('#codigo').val('')
                    Alerta.toast('error', 'Debe seleccionar una sucursal antes de buscar el producto')
                    return
                }


                $.ajax({
                    url: "../../configurar/consulta_codigo_producto.php",
                    type: "POST",
                    dataType: "json", // <-- importante: estamos esperando JSON ahora
                    data: {
                        producto: producto,
                        sucursal: sucursal
                    },
                }).done(function(resultado2) {
                    const $select = $("#producto");
                    $select.empty(); // Limpia opciones anteriores

                    if (resultado2.length > 0) {
                        // Agrega las opciones recibidas
                        $select.append(`<option value="">-- Seleccione --</option>`);
                        resultado2.forEach(function(item) {
                            $select.append(`<option value="${item.id}">${item.nombre}</option>`);
                        });
                    } else {
                        // Indique un filtro
                        $select.append('<option value="">-- Indique un filtro --</option>');
                    }
                }).fail(function(jqXHR, textStatus, errorThrown) {
                    console.error("Error en la petición AJAX:", textStatus, errorThrown);
                    $("#producto").html('<option >-- Error al cargar --</option>');
                });
            }

            // Evento al escribir en #codigo
            $(document).on("keyup", "#codigo", function() {
                if ($(this).val().trim() !== "") {
                    obtener_registros($(this).val());
                } else {
                    $("#producto").html('<option value="">-- Indique un filtro --</option>');
                }
            });


            // Resetear formulario
            function form_reset() {
                const form = document.getElementById('demo-form2');
                const select = document.getElementById('sucursal'); // Asegúrate de que el select tenga este ID

                const selectedValue = select ? select.value : ''; // Guarda la opción seleccionada
                form.reset(); // Resetea el formulario
                if (select) {
                    select.value = selectedValue; // Restablece la opción seleccionada
                }

                // Limpia la selección/búsqueda de producto y vuelve a los textos por defecto.
                const producto = document.getElementById('producto');
                if (producto) {
                    producto.innerHTML = '<option value="">-- Indique un filtro --</option>';
                }
                precio_consultado = undefined;
                producto_consultado = undefined;

                const labelComprado = document.getElementById('label-comprado');
                if (labelComprado) labelComprado.textContent = 'Unidades compradas';
                const comprado = document.getElementById('comprado');
                if (comprado) comprado.placeholder = 'Cantidad de unidades compradas';
                const labelCantidad = document.getElementById('label-cantidad');
                if (labelCantidad) labelCantidad.textContent = 'Unidades por bulto';

                // La observación es opcional: se limpia junto con el resto del formulario.
                const observacion = document.getElementById('observacion');
                if (observacion) observacion.value = '';
            }

            $(document).on('change', '#sucursal', function() {
                form_reset()
            }); // resetear form al cambiar el select






            $(document).on('change', '#producto', function() {
                var producto = $(this).val();
                if (producto != "") {
                    buscarProducto(producto);
                }
            });



            //Consultar informacion del producto
            function buscarProducto(codigo) {

                var $sucursal = $('#sucursal');
                var sucursal = $sucursal.length ? $sucursal.val() : '';

                if ($('#sucursal').length && $('#sucursal').val() == '') {
                    $('#codigo').val('')
                    Alerta.toast('error', 'Debe seleccionar una sucursal antes de seleccionar el producto')
                    return
                }

                fetch('precio_producto.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded'
                        },
                        body: new URLSearchParams({
                            producto: codigo,
                            sucursal: sucursal
                        })
                    })
                    .then(res => res.text())
                    .then(text => {
                        let res;
                        try {
                            res = JSON.parse(text);
                        } catch (e) {
                            console.error("Error al parsear JSON:", e);
                            Swal.fire({
                                icon: 'error',
                                title: 'Respuesta no válida',
                                text: 'El servidor no devolvió un JSON válido.'
                            });
                            return;
                        }

                        if (res.success) {
                            precio_consultado = res.data.precio_compra;
                            producto_consultado = res.data.nombre

                            const esKg = String(res.data.unidad || '').toUpperCase() === 'KG';
                            document.getElementById('label-comprado').textContent = esKg ? 'Kilos comprados' : 'Unidades compradas';
                            document.getElementById('comprado').placeholder = esKg ? 'Cantidad de kilos comprados' : 'Cantidad de unidades compradas';
                            document.getElementById('label-cantidad').textContent = esKg ? 'Unidades por bulto (1 para kg)' : 'Unidades por bulto';

                            document.getElementById('comprado').value = '';
                            document.getElementById('precio').value = res.data.precio_compra;
                            document.getElementById('cantidad').value = res.data.cantidad_unidades;
                            document.getElementById('porcentaje').value = res.data.porcentaje;
                            document.getElementById('proveedor').value = res.data.proveedor;
                            //        document.querySelector('[name=nombrepor]').value = res.data.nombre;
                        } else {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Producto no encontrado',
                                text: 'Verifica el código ingresado'
                            });
                        }

                        console.log("Tasas de cambio:", res.pesoDolar, res.bsDolar);
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire({
                            icon: 'error',
                            title: 'Error de conexión',
                            text: 'No se pudo obtener los datos del producto'
                        });
                    });
            }


            function textoContexto(ctx) {
                const n = (v) => Number(v || 0).toLocaleString('es-VE', {maximumFractionDigits: 3});
                return `<div style="text-align:left;font-size:13px">
                    <p><b>${ctx.nombre || ''}</b></p>
                    <p>Stock anterior en sistema: <b>${n(ctx.stock_actual)} ${ctx.unidad || ''}</b></p>
                    <p>Última compra: ${ctx.ultima_compra_at ? ctx.ultima_compra_at + ' (' + n(ctx.ultima_compra_kg) + ')' : 'sin registro'}</p>
                    <p>Vendido desde la última compra: <b>${n(ctx.vendido_desde)}</b></p>
                    <p style="color:#888">Confirme el monto actual si el stock es correcto, o vaya al módulo de ajuste de stock para registrar la diferencia.</p>
                </div>`;
            }

            async function mostrarConciliacion(ctx) {
                if (!ctx) {
                    Alerta.toast('error', 'No se pudo obtener la cantidad anterior.');
                    return false;
                }
                const r = await Swal.fire({
                    title: 'Confirmar cantidad anterior',
                    html: textoContexto(ctx),
                    showDenyButton: true,
                    showCancelButton: true,
                    confirmButtonText: 'Confirmar monto actual',
                    denyButtonText: 'Ir a ajuste de stock',
                    cancelButtonText: 'Cancelar'
                });
                if (r.isConfirmed) return true;
                if (r.isDenied) window.open('ajustes_stock.php', '_blank');
                return false;
            }

            async function enviarCompra(formData) {
                const res = await fetch('../../configurar/nuevaCompra.php', {
                    method: 'POST',
                    body: formData
                });
                const text = await res.text();
                let json;
                try {
                    json = JSON.parse(text);
                } catch (e) {
                    console.error('Error al parsear JSON:', e, text);
                    Alerta.mostrar('error', 'El servidor no devolvió un JSON válido.');
                    return null;
                }
                if (json.requiere_conciliacion) {
                    const confirmado = await mostrarConciliacion(json.contexto);
                    if (!confirmado) return null;
                    formData.set('conciliacion_confirmada', '1');
                    formData.set('stock_visto', String(json.contexto.stock_actual));
                    return enviarCompra(formData);
                }
                return json;
            }

            // ENVIAR LA NUEVA COMPRA AL BACK
            document.getElementById('demo-form2').addEventListener('submit', async function(e) {
                e.preventDefault(); // Evitar envío tradicional

                const form = e.target;
                const formData = new FormData(form);
                // Campos opcionales: pueden viajar vacíos sin bloquear el envío.
                const camposOpcionales = ['observacion'];

                console.log("Enviando datos del formulario:");
                for (let [key, value] of formData.entries()) {
                    if (camposOpcionales.includes(key)) {
                        continue;
                    }
                    if (value == '') {
                        console.log('Campo vacío: ' + key)
                        Alerta.toast('error', 'Error: Campo (a) vacío (s)')
                        return
                    }
                }

                const json = await enviarCompra(formData);
                if (!json) return;
                if (json.success) {
                    Alerta.mostrar('success', json.message);
                    // El modal permanece abierto: solo se limpian los datos de la compra,
                    // conservando la sucursal seleccionada.
                    form_reset();
                    cargarTabla();
                } else {
                    Alerta.mostrar('warning', 'Hubo un problema ' + json.message);
                }
            });


            // CARGAR LA TABLA CON LAS COMPRAS
            function obtenerFiltrosCompras() {
                return {
                    sucursal: (document.getElementById('filtro-sucursal') || {}).value || '',
                    producto: ((document.getElementById('filtro-producto') || {}).value || '').trim(),
                    usuario: (document.getElementById('filtro-usuario') || {}).value || ''
                };
            }

            function cargarTabla() {
                const tabla = document.getElementById('tbody-compras');
                if (!tabla) return;

                const params = new URLSearchParams(obtenerFiltrosCompras());
                fetch('../../configurar/listado_compras.php?' + params.toString())
                    .then(res => res.text())
                    .then(text => {
                        tabla.innerHTML = text;
                    })
                    .catch(err => {
                        console.error("Error en la solicitud:", err);
                        Alerta.mostrar('error', 'No se pudo contactar con el servidor');
                    });
            }

            // Filtros de la tabla de compras
            const filtroSucursalEl = document.getElementById('filtro-sucursal');
            if (filtroSucursalEl) {
                filtroSucursalEl.addEventListener('change', cargarTabla);
            }
            const filtroUsuarioEl = document.getElementById('filtro-usuario');
            if (filtroUsuarioEl) {
                filtroUsuarioEl.addEventListener('change', cargarTabla);
            }
            const filtroProductoEl = document.getElementById('filtro-producto');
            if (filtroProductoEl) {
                let temporizadorProducto = null;
                filtroProductoEl.addEventListener('input', function() {
                    clearTimeout(temporizadorProducto);
                    temporizadorProducto = setTimeout(cargarTabla, 300);
                });
            }
            const btnLimpiarFiltros = document.getElementById('btn-limpiar-filtros');
            if (btnLimpiarFiltros) {
                btnLimpiarFiltros.addEventListener('click', function() {
                    if (filtroSucursalEl) filtroSucursalEl.value = '';
                    if (filtroProductoEl) filtroProductoEl.value = '';
                    if (filtroUsuarioEl) filtroUsuarioEl.value = '';
                    cargarTabla();
                });
            }

            // Abrir el formulario de registro en un modal
            const btnNuevaCompra = document.getElementById('btn-nueva-compra');
            if (btnNuevaCompra) {
                btnNuevaCompra.addEventListener('click', function() {
                    if (window.jQuery && window.jQuery('#modal-nueva-compra').modal) {
                        window.jQuery('#modal-nueva-compra').modal('show');
                    }
                });
            }

            cargarTabla()



            // MODIFICAR EL MODAL
            $(document).ready(function() {
                const modal_body = document.getElementById('modal-body')
                modal_body.style = 'overflow: auto;'
                modal_body.innerHTML = `<h2 class="mb-0 mt-0" id="titulo_modal">Calcular precio </h2>
                <hr>
                    <div class=" form-group">
                        <label  class="form-label"   for="moneda">Moneda </label>
                            <select id="moneda" class="form-control">
                                <option >Seleccione</option>
                                <option value="bs">Bolívares</option>
                                <option value="cop">Pesos</option>
                            </select>
                    </div>

                    <div class=" form-group">
                        <label class="form-label" for="tasa_proveedor">Tasa del proveedor
                        </label>
                            <input type="text" id="tasa_proveedor" class="form-control">
                    </div>

                    <div class=" form-group">
                        <label class="form-label" for="precio_proveedor">Precio
                        </label>
                            <input type="text" id="precio_proveedor" class="form-control">
                    </div>

                    <div class=" form-group">
                        <label  class="form-label"  for="impuesto">Impuesto 
                        </label>
                            <select id="impuesto" class="form-control">
                                <option >Seleccione</option>
                                <option value="exento">Exento</option>
                                <option value="iva">Iva (16%)</option>
                            </select>
                    </div>`

                document.getElementById('modal').style = 'height: 100% !important;'
                const modal_footer = document.getElementById('modal-footer')
                modal_footer.classList.remove('hide')
                modal_footer.innerHTML = `
                           <div class="d-flex" style='gap: 15px;'>
                         <div class="me-2 vista_precio" id="texto_vista_previo"> </div>
                        <div class="me-2 vista_precio" id="vista_previa_precio"></div>
                        </div>

                        <div class="d-flex" style='gap: 8px;'>
                            <button class="btn btn-sm btn-danger" onclick=' modalContainer.classList.remove("active");'>Cerrar</button>
                            <button class="btn btn-sm btn-success" id="btn-actualizar">Actualizar</button>
                        </div>
                        `
                const modal = document.getElementById('w-modal')
                modal.classList.add('w-50', 'h-60')
                modal.style = "padding: 0px;"



                // mostrar modal
                document.getElementById('open-modal-button').addEventListener('click', function() {
                    const precio = document.getElementById('precio').value
                    if (precio.trim() != '') {

                        let texto_superior = (producto_consultado != undefined ? producto_consultado + ' <span title="Precio anterior">PA: </span>$' + precio_consultado : '')
                        document.getElementById('titulo_modal').innerHTML = `Calcular precio <small>${texto_superior}</small>`

                        modalContainer.classList.add("active");
                    } else {
                        Alerta.toast('error', 'Seleccione un producto')
                    }
                })



                var n_precio = 0;

                // Cambiar la tasa
                document.getElementById('moneda').addEventListener('change', function() {
                    document.getElementById('tasa_proveedor').value = tasas[this.value];
                })
                // Calcular precio
                document.getElementById('precio_proveedor').addEventListener('change', function() {
                    if (this.value != '') {
                        calcularPrecio()
                    }
                })
                document.getElementById('impuesto').addEventListener('change', function() {
                    calcularPrecio()
                })

                function calcularPrecio() {
                    const texto_vista_previo = document.getElementById('vista_previa_precio');
                    const divPrecio = document.getElementById('vista_previa_precio');
                    const tasaValor = parseFloat(document.getElementById('tasa_proveedor').value);
                    const precioValor = parseFloat(document.getElementById('precio_proveedor').value);
                    const impuesto = document.getElementById('impuesto').value;
                    let precioViejo = parseFloat(precio_consultado);

                    // Validación de entradas numéricas
                    if (isNaN(tasaValor) || isNaN(precioValor) || tasaValor <= 0 || precioValor < 0) {
                        divPrecio.innerHTML = '';
                        divPrecio.className = ''; // Limpiar clases anteriores
                        return;
                    }


                    // Cálculo del nuevo precio
                    let precioFinal = precioValor / tasaValor;
                    if (impuesto === 'iva') {
                        precioFinal += precioFinal * 0.16;
                    }

                    const precioFinalRecortado = recortarADosDecimales(precioFinal);
                    n_precio = precioFinalRecortado
                    const diferencia = precioFinalRecortado - precioViejo;

                    // Establecer clases visuales según la variación
                    divPrecio.classList.remove('text-success', 'text-danger', 'text-muted');

                    if (diferencia > 0) {
                        divPrecio.classList.add('text-danger');
                        divPrecio.innerHTML = `Incrementó <strong>$${formatNumber(recortarADosDecimales(diferencia))}</strong> &nbsp; → Nuevo precio: $${formatNumber(precioFinalRecortado)}`;
                    } else if (diferencia < 0) {
                        divPrecio.classList.add('text-success');
                        divPrecio.innerHTML = `Disminuyó <strong>$${formatNumber(recortarADosDecimales(Math.abs(diferencia)))}</strong> &nbsp; → Nuevo precio: $${formatNumber(precioFinalRecortado)}`;
                    } else {
                        divPrecio.classList.add('text-muted');
                        divPrecio.innerHTML = `Sin variación &nbsp; → $${formatNumber(precioFinalRecortado)}`;
                    }
                }

                document.getElementById('btn-actualizar').addEventListener('click', function() {
                    if (n_precio != 0) {
                        document.getElementById('precio').value = n_precio
                        document.getElementById('precio_proveedor').value = ''
                        const divPrecio = document.getElementById('vista_previa_precio');
                        divPrecio.innerHTML = '';
                        divPrecio.className = ''; // Limpiar clases anteriores
                        modalContainer.classList.remove("active");
                    }
                })

            })
        </script>
    </body>

    </html>
<?php
} else {
    define('PAGINA_INICIO', '../../index.php');
    header('Location: ' . PAGINA_INICIO);
}
?>