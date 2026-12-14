$(document).ready(function () {
    // FIX UX: Inicialización segura de Select2 solo cuando el modal se abre
    $('#modalEditarCotizacion').on('shown.bs.modal', function () {
        $('#tipo_precio, #edit_filtro_tipo_producto').each(function () {
            if ($(this).hasClass('select2-hidden-accessible')) {
                $(this).select2('destroy');
            }
            $(this).select2({
                theme: 'bootstrap-5',
                dropdownParent: $('#modalEditarCotizacion'),
                width: '100%'
            });
        });
    });

    // ✨ UX: Convertir automáticamente a mayúsculas lo que el usuario escriba en los folios
    $('#pedido_inicio_filtro, #pedido_fin_filtro').on('input', function () {
        this.value = this.value.toUpperCase();
    });

    const formatoMoneda = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
    const formatoInput = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    $(document).on('blur', '.precio-mask', function () {
        let valor = String($(this).val()).replace(/,/g, '');
        if (valor !== '' && !isNaN(valor)) {
            $(this).val(formatoInput.format(valor));
        } else {
            $(this).val('');
        }
    });

    $(document).on('focus', '.precio-mask', function () {
        let valor = String($(this).val()).replace(/,/g, '');
        $(this).val(valor);
    });

    $(document).on('input', '.precio-mask', function () {
        this.value = this.value.replace(/[^0-9.,]/g, '');
    });

    let windowEmpresas = [];
    let windowProductos = [];
    let preciosProductos = {};
    let rowCount = 0;

    window.windowSucursalesOpcionesEdit = '<option value="">Selecciona destino...</option>';
    let isEditMultiSucursal = false;
    let sucursalesCacheEdit = [];

    //>>>==========================================
    //>>> 1. CARGA INICIAL DE DATOS MAESTROS
    //>>>==========================================
    $.ajax({ url: 'api/api_cotizador.php?action=get_empresas', type: 'GET', success: function (data) { windowEmpresas = data; } });

    $.ajax({
        url: 'api/api_cotizador.php?action=get_productos',
        type: 'GET',
        success: function (data) {
            windowProductos = data;
            data.forEach(prod => {
                preciosProductos[prod.id_product] = prod;
            });
        }
    });

    $(document).on('change', '.chk-desglosar', function () {
        $(this).siblings('.hidden-desglose').val($(this).is(':checked') ? 'Y' : 'N');
    });

    $(document).on('change', '.select-sucursal-fila-edit', function () {
        $(this).attr('data-selected-suc', $(this).val());
    });

    //>>> ==============================================
    //>>> 2. CARGAR TABLA PRINCIPAL CON DATATABLES
    //>>> ==============================================
    function cargarTablaPrincipal() {
        $.ajax({
            url: 'api/api_ver_cotizaciones.php?action=leer',
            method: 'GET',
            cache: false,
            dataType: 'json',
            success: function (data) {
                let tbody = $('#tabla-cotizaciones');
                let $tabla = $('#tableMisCotizaciones');

                if ($.fn.DataTable && $.fn.DataTable.isDataTable($tabla)) {
                    $tabla.DataTable().destroy();
                }

                tbody.empty();

                if (data.length === 0) {
                    tbody.append('<tr><td colspan="6" class="text-center text-muted py-4">No hay cotizaciones registradas.</td></tr>');
                    return;
                }

                let conteo_pendientes_oc = 0;

                data.forEach(function (cot) {
                    let folioVisual = cot.folio_especial ? cot.folio_especial : cot.id_cotizacion.toString().padStart(5, '0');
                    let nombreSol = cot.nombre ? cot.nombre : 'Admin';
                    let apellidoSol = cot.apellido_pat ? cot.apellido_pat : '';
                    let solicitante = `${nombreSol} ${apellidoSol}`.trim();
                    let razonSoc = cot.razon_social ? cot.razon_social : 'Sin Empresa';
                    let nombrePlaza = cot.nombre_plaza ? cot.nombre_plaza.toUpperCase() : 'SIN ESPECIFICAR';

                    let badgeColor = 'bg-soft-primary text-primary';
                    let estatusTexto = cot.estatus ? cot.estatus : 'Guardado para aprobación';

                    // 2. EVALUAR SI ESTÁ PENDIENTE DE ORDEN DE COMPRA
                    if (estatusTexto === 'Autorizada (información completa)' && cot.numero_guia && cot.fecha_entrega && cot.oc_cargada === 'N') {
                        conteo_pendientes_oc++;
                    }

                    if (estatusTexto === 'Autorizada (sin dirección)') badgeColor = 'bg-soft-warning text-warning';
                    if (estatusTexto === 'Autorizada (información completa)') badgeColor = 'bg-soft-success text-success';
                    if (estatusTexto === 'No autorizada') badgeColor = 'bg-soft-danger text-danger';

                    // ✨ 1. LOGÍSTICA INTELIGENTE
                    let btnLogisticaRapida = '';
                    let fechaEstimadaVal = cot.fecha_estimada_recepcion ? cot.fecha_estimada_recepcion : '';

                    if (estatusTexto === 'Autorizada (información completa)') {
                        if (!cot.numero_guia || cot.numero_guia.trim() === '') {
                            btnLogisticaRapida = `<a href="#" class="avatar-text avatar-md bg-soft-danger text-danger border border-danger btn-logistica-modal" style="animation: pulse 1.5s infinite;" data-id="${cot.id_cotizacion}" data-paqueteria="" data-guia="" data-fecha="" data-fecha-est="${fechaEstimadaVal}"><abbr title="¡URGENTE! Añadir Guía" style="text-decoration:none;"><i class="feather-truck"></i></abbr></a>`;
                        } else {
                            btnLogisticaRapida = `<a href="#" class="avatar-text avatar-md bg-soft-success text-success border border-success border-opacity-25 btn-logistica-modal" data-id="${cot.id_cotizacion}" data-paqueteria="${cot.paqueteria}" data-guia="${cot.numero_guia}" data-fecha="${cot.fecha_envio}" data-fecha-est="${fechaEstimadaVal}"><abbr title="Ver/Actualizar Guía" style="text-decoration:none;"><i class="feather-truck"></i></abbr></a>`;
                        }
                    }

                    // ✨ 2. MAPA (DIRECCIONES)
                    let btnCompletarVenta = '';
                    let yaTieneDirecciones = parseInt(cot.tiene_dir) || 0;
                    let equiposSinDir = parseInt(cot.equipos_sin_dir) || 0;

                    if (estatusTexto !== 'Autorizada (información completa)' && estatusTexto !== 'No autorizada' && estatusTexto !== 'Ganada' && estatusTexto !== 'Perdida') {
                        let urgeDireccion = (estatusTexto === 'Autorizada (sin dirección)' || (estatusTexto === 'Guardado para aprobación' && yaTieneDirecciones === 0));
                        let alertaEdicionIncompleta = (yaTieneDirecciones > 0 && equiposSinDir > 0);

                        let colorIcon = 'text-dark';
                        let latido = '';
                        let claseFondo = 'bg-soft-secondary';
                        let textoTooltip = 'Gestionar Direcciones';

                        if (alertaEdicionIncompleta) {
                            // 🚨 Faltan equipos por asignar (Rojo parpadeante)
                            colorIcon = 'text-danger'; latido = 'style="animation: pulse 1.5s infinite;"'; claseFondo = 'bg-soft-danger border border-danger'; textoTooltip = '¡Alerta! Equipos sin dirección.';
                        } else if (urgeDireccion) {
                            // ⚠️ No tiene absolutamente ninguna dirección (Amarillo parpadeante)
                            colorIcon = 'text-warning'; latido = 'style="animation: pulse 2s infinite;"'; claseFondo = 'bg-soft-warning border border-warning'; textoTooltip = '¡Faltan Direcciones! Haz clic aquí.';
                        } else if (yaTieneDirecciones > 0) {
                            // ✅ TAREA COMPLETADA (Azul corporativo)
                            colorIcon = 'text-primary'; claseFondo = 'bg-soft-primary'; textoTooltip = 'Ver/Editar Direcciones (Registro Completo)';
                        }

                        btnCompletarVenta = `<a href="finalizar_venta.php?id=${cot.id_cotizacion}&from=mis_cotizaciones" class="avatar-text avatar-md ${claseFondo} ${colorIcon}" ${latido}><abbr title="${textoTooltip}" style="text-decoration:none;"><i class="feather-map-pin"></i></abbr></a>`;
                    }

                    // ✨ 3. LÓGICA DUAL: BOTÓN EQUIPO ENTREGADO / SUBIR OC / VER OC
                    let btnOC_Entregado = '';

                    if (estatusTexto === 'Autorizada (información completa)' && cot.numero_guia && cot.numero_guia.trim() !== '') {

                        if (!cot.fecha_entrega) {
                            // ⏳ FASE 1: AÚN NO ENTREGADO AL CLIENTE
                            if (typeof ES_CLIENTE_PORTAL !== 'undefined' && !ES_CLIENTE_PORTAL) {
                                btnOC_Entregado = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-primary text-primary border border-primary btn-marcar-entregado" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Marcar como Entregado y Solicitar Orden de Compra" style="text-decoration:none;"><i class="feather-box"></i></abbr></a>`;
                            }
                        } else {
                            // 📦 FASE 2 y 3: EQUIPO ENTREGADO
                            if (cot.oc_cargada === 'N') {
                                if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL) {
                                    btnOC_Entregado = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-danger text-danger border border-danger btn-subir-oc" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}" style="animation: pulse 1.5s infinite;"><abbr title="¡ACCIÓN REQUERIDA! Subir Orden de Compra" style="text-decoration:none;"><i class="feather-upload-cloud"></i></abbr></a>`;
                                } else {
                                    btnOC_Entregado = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-warning text-warning border border-warning" style="animation: pulse 2s infinite;"><abbr title="Esperando OC del cliente. (Entregado: ${cot.fecha_entrega})" style="text-decoration:none;"><i class="feather-clock"></i></abbr></a>`;
                                }
                            } else {
                                // ✅ FASE 3: ORDEN DE COMPRA SUBIDA
                                // ¡AMBOS (Cliente y Admin) verán el botón para EDITAR el documento!
                                btnOC_Entregado = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-success text-white border border-success btn-editar-oc" data-id="${cot.id_cotizacion}" data-recepcion="${cot.numero_recepcion}" data-ruta="${cot.ruta_oc}"><abbr title="Ver PDF o Editar Número de Recepción" style="text-decoration:none;"><i class="feather-edit-3"></i></abbr></a>`;
                            }
                        }
                    }

                    // 4. EDITAR, ELIMINAR Y PDFs
                    let perfilActual = (typeof USER_PERFIL !== 'undefined') ? USER_PERFIL : 'cliente';
                    let esCerrada = (estatusTexto.includes('Autorizada') || estatusTexto === 'No autorizada' || estatusTexto === 'Ganada' || estatusTexto === 'Perdida');

                    let btnEditar = '';
                    let btnEliminar = '';

                    // 🛡️ CIBERSEGURIDAD: Verificamos si es admin o tiene el permiso especial para editar cerradas
                    let puedeEditarCerradas = (perfilActual === 'admin' || (typeof PERMISO_EDITAR_CERRADAS !== 'undefined' && PERMISO_EDITAR_CERRADAS === 'Activado'));

                    if (!esCerrada || puedeEditarCerradas) {
                        let tooltipEdicion = esCerrada ? 'Ver detalles (Autorizado)' : 'Editar información';
                        btnEditar = `<a href="#" class="avatar-text avatar-md bg-soft-primary text-primary btn-editar-modal" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="${tooltipEdicion}" style="text-decoration:none;"><i class="feather-edit"></i></abbr></a>`;
                        
                        // Botón de eliminar habilitado para Admins y Operativos autorizados
                        btnEliminar = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-danger text-danger btn-borrar-cot" data-id="${cot.id_cotizacion}"><abbr title="Eliminar" style="text-decoration:none;"><i class="feather-trash-2"></i></abbr></a>`;
                    }

                    // Ocultamos el PDF de Laboratorio si es Cliente
                    /* let btnPdfLab = (!ES_CLIENTE_PORTAL) ? `<a href="imprimir_cotizacion.php?id=${cot.id_cotizacion}&tipo=lab" target="_blank" class="avatar-text avatar-md bg-soft-info text-info"><abbr title="PDF Laboratorio" style="text-decoration:none;"><i class="feather-thermometer"></i></abbr></a>` : '';
                    let btnPdfComercial = `<a href="imprimir_cotizacion.php?id=${cot.id_cotizacion}" target="_blank" class="avatar-text avatar-md bg-soft-dark text-dark"><abbr title="PDF Comercial" style="text-decoration:none;"><i class="feather-printer"></i></abbr></a>`; */
                    // 🛡️ SOLO LAN: Ocultamos PDF Laboratorio y Envío por Correo en el Portal B2B
                    let esClienteB2B = (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL === true);

                    let btnPdfLab = (!esClienteB2B)
                        ? `<a href="imprimir_cotizacion.php?id=${cot.id_cotizacion}&tipo=lab" target="_blank" class="avatar-text avatar-md bg-soft-info text-info"><abbr title="PDF Laboratorio" style="text-decoration:none;"><i class="feather-thermometer"></i></abbr></a>`
                        : '';

                    let btnPdfComercial = `<a href="imprimir_cotizacion.php?id=${cot.id_cotizacion}" target="_blank" class="avatar-text avatar-md bg-soft-dark text-dark"><abbr title="PDF Comercial" style="text-decoration:none;"><i class="feather-printer"></i></abbr></a>`;

                    let btnEnviarMail = (!esClienteB2B)
                        ? `<a href="javascript:void(0);" class="avatar-text avatar-md btn-enviar-cot-mail" style="background-color: #eef2ff; color: #4f46e5; border: 1px solid #c7d2fe;" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}" data-cat="${cot.categoria || 'Nuevo'}"><abbr title="Enviar Cotización por Correo al Solicitante" style="text-decoration:none;"><i class="feather-mail"></i></abbr></a>`
                        : '';

                    /* //& Pruebas */
                    // NUEVO: ÍCONOS INFORMATIVOS DE DIRECCIONES (SUCURSAL Y ENVÍO)
                    let iconoSucursal = '';
                    let iconoEnvio = '';

                    // Si ya tiene direcciones asignadas y no faltan equipos por direccionar
                    if (yaTieneDirecciones > 0 && equiposSinDir === 0) {
                        iconoSucursal = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-primary text-primary border border-primary border-opacity-25 btn-ver-sucursal" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Ver Sucursal Asignada" style="text-decoration:none;"><i class="feather-home"></i></abbr></a>`;
                        iconoEnvio = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-success text-success border border-success border-opacity-25 btn-ver-envio" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Ver Domicilio de Envío" style="text-decoration:none;"><i class="feather-navigation"></i></abbr></a>`;
                    } else if (yaTieneDirecciones > 0 && equiposSinDir > 0) {
                        iconoSucursal = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-warning text-warning border border-warning border-opacity-25 btn-ver-sucursal" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Ver Sucursales (Incompleto)" style="text-decoration:none;"><i class="feather-home"></i></abbr></a>`;
                        iconoEnvio = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-warning text-warning border border-warning border-opacity-25 btn-ver-envio" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Ver Envíos (Incompleto)" style="text-decoration:none;"><i class="feather-navigation"></i></abbr></a>`;
                    } else {
                        iconoSucursal = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-secondary text-secondary border border-secondary border-opacity-25 btn-ver-sucursal" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Ver Estado de Direcciones" style="text-decoration:none;"><i class="feather-home"></i></abbr></a>`;
                        iconoEnvio = `<a href="javascript:void(0);" class="avatar-text avatar-md bg-soft-secondary text-secondary border border-secondary border-opacity-25 btn-ver-envio" data-id="${cot.id_cotizacion}" data-folio="${folioVisual}"><abbr title="Ver Estado de Envío" style="text-decoration:none;"><i class="feather-navigation"></i></abbr></a>`;
                    }
                    /* //& Pruebas */

                    // MOTOR DINÁMICO DE BOTONES
                   /*  let botonesActivos = [];
                    if (btnCompletarVenta) botonesActivos.push(btnCompletarVenta);
                    if (btnPdfComercial) botonesActivos.push(btnPdfComercial);
                    if (btnPdfLab) botonesActivos.push(btnPdfLab);
                    if (btnLogisticaRapida) botonesActivos.push(btnLogisticaRapida);

                    // Inyectamos nuestro botón Inteligente Dual
                    if (btnOC_Entregado) botonesActivos.push(btnOC_Entregado);

                    botonesActivos.push(iconoSucursal);
                    botonesActivos.push(iconoEnvio);

                    if (btnEditar) botonesActivos.push(btnEditar);
                    if (btnEliminar) botonesActivos.push(btnEliminar);

                    let filasHTML = '';
                    for (let i = 0; i < botonesActivos.length; i += 3) {
                        let rowBotones = botonesActivos.slice(i, i + 3).join('');
                        let marginClass = (i === 0 && botonesActivos.length > 3) ? 'mb-1' : '';
                        filasHTML += `<div class="d-flex justify-content-center gap-1 ${marginClass}">${rowBotones}</div>`;
                    }

                    let contenedorAcciones = `
                        <div class="d-flex flex-column align-items-center justify-content-center mx-auto">
                            ${filasHTML}
                        </div>
                    `; */

                    let botonesActivos = [];
                    if (btnCompletarVenta) botonesActivos.push(btnCompletarVenta);
                    if (btnPdfComercial) botonesActivos.push(btnPdfComercial);
                    if (btnPdfLab) botonesActivos.push(btnPdfLab);
                    if (btnEnviarMail) botonesActivos.push(btnEnviarMail);
                    if (btnLogisticaRapida) botonesActivos.push(btnLogisticaRapida);
                    if (btnOC_Entregado) botonesActivos.push(btnOC_Entregado);

                    botonesActivos.push(iconoSucursal);
                    botonesActivos.push(iconoEnvio);

                    if (btnEditar) botonesActivos.push(btnEditar);
                    if (btnEliminar) botonesActivos.push(btnEliminar);

                    let filasHTML = '';
                    for (let i = 0; i < botonesActivos.length; i += 3) {
                        let rowBotones = botonesActivos.slice(i, i + 3).join('');
                        let marginClass = (i + 3 < botonesActivos.length) ? 'mb-1' : '';
                        filasHTML += `<div class="d-flex justify-content-center gap-1 ${marginClass}">${rowBotones}</div>`;
                    }

                    let contenedorAcciones = `
                        <div class="d-flex flex-column align-items-center justify-content-center mx-auto">
                            ${filasHTML}
                        </div>
                    `;

                    // 5. COLUMNA DE ESTATUS (Oculto para Clientes B2B)
                    let colEstatusHTML = `<span class="badge ${badgeColor}">${estatusTexto}</span>`;
                    let esClienteSeguro = (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL);
                    
                    // Verificamos si es admin o si el operativo tiene el poder
                    let puedeAutorizar = (typeof USER_PERFIL !== 'undefined' && USER_PERFIL === 'admin') || 
                                         (typeof PERMISO_AUTORIZAR !== 'undefined' && PERMISO_AUTORIZAR === 'Activado');

                    // Solo mostramos el botón si NO es cliente
                    if (estatusTexto === 'Guardado para aprobación' && !esClienteSeguro && puedeAutorizar) {
                        colEstatusHTML =`
                            <div class="d-flex align-items-center justify-content-center gap-2">
                                <span class="badge ${badgeColor}">${estatusTexto}</span>
                                <div class="dropdown">
                                    <a href="javascript:void(0);" class="btn btn-sm btn-primary d-flex align-items-center justify-content-center shadow-sm" data-bs-toggle="dropdown" aria-expanded="false" title="Evaluar Cotización" style="width: 30px; height: 30px; padding: 0; border-radius: 6px;">
                                        <i class="feather-check-circle" style="font-size: 15px;"></i>
                                    </a>
                                    <ul class="dropdown-menu shadow-lg border-0 mt-2">
                                        <li><h6 class="dropdown-header text-muted text-uppercase fw-bold" style="font-size: 10px;">Tomar decisión</h6></li>
                                        <li><a class="dropdown-item btn-cambiar-estatus fw-bold text-success py-2" href="#" data-id="${cot.id_cotizacion}" data-estatus="Autorizada (información completa)" data-tienedir="${yaTieneDirecciones}" data-sindir="${equiposSinDir}" data-folio="${folioVisual}"><i class="feather-check-circle me-2"></i> Autorizar</a></li>
                                        <li><a class="dropdown-item btn-cambiar-estatus fw-bold text-danger py-2" href="#" data-id="${cot.id_cotizacion}" data-estatus="No autorizada" data-tienedir="1" data-sindir="0" data-folio="${folioVisual}"><i class="feather-x-circle me-2"></i> Rechazar</a></li>
                                    </ul>
                                </div>
                            </div>
                        `;
                    }

                    // let fechaFiltro = cot.fecha_cot ? cot.fecha_cot : '';

                    const limpiarFechaISO = (val) => {
                        let s = String(val || '').trim();
                        return /^\d{4}-\d{2}-\d{2}/.test(s) ? s.substring(0, 10) : '';
                    };

                    let fechaCotLimpia = limpiarFechaISO(cot.fecha_cot);
                    let fechaAutLimpia = limpiarFechaISO(cot.fecha_autorizacion);

                    // Fecha operativa para el filtro de Periodo: nuevas autorizadas usan fecha_autorizacion; el resto fecha_cot
                    let fechaFiltro = fechaAutLimpia || fechaCotLimpia;

                    let htmlFechasCot = `
                        <span class="fs-11 text-muted d-block mt-1" title="Fecha de elaboración">
                            <i class="feather-calendar me-1"></i>${fechaCotLimpia}
                        </span>
                    `;

                    // Si está autorizada y cuenta con fecha_autorizacion, mostramos solo el badge verde limpio

                    /* <span class="fs-11 text-muted d-block mt-1">
                                        <i class="feather-calendar me-1"></i>${cot.fecha_cot}
                                    </span> */
                    if (fechaAutLimpia && estatusTexto.startsWith('Autorizada')) {
                        htmlFechasCot = `
                            <span class="badge bg-soft-success text-success fw-bold d-inline-block mt-1 px-2 py-1" style="font-size: 11px;" title="Autorizada el ${fechaAutLimpia} | Elaborada el ${fechaCotLimpia}">
                                Aut: ${fechaAutLimpia}
                            </span>
                        `;
                    }

                    let tr = `
                        <tr>
                            <td class="align-middle">
                                <div class="d-flex flex-column align-items-center justify-content-center text-center">
                                    <div class="avatar-image avatar-sm rounded bg-soft-light d-flex align-items-center justify-content-center mb-1">
                                        <img class="img-fluid" src="assets/images/gallery/icono_cot.jpg" style="max-height: 24px;">
                                    </div>
                                    <a class="d-block fw-bold mb-0 text-dark fs-14">${folioVisual}</a>
                                    ${htmlFechasCot}

                                </div>
                            </td>
                            
                            <td class="align-middle" style="max-width: 270px; white-space: normal; overflow-wrap: break-word;">
                                <div class="fw-bolder text-uppercase text-dark mb-1" style="font-size: 13px; line-height: 1.2;">
                                    ${razonSoc}
                                </div>
                                <div class="d-flex flex-column gap-1 mt-2">
                                    <span class="text-muted fw-semibold" style="font-size: 11px;">
                                        <span class="text-dark">Solicitante:</span> ${solicitante}
                                    </span>
                                    <span class="text-primary fw-bold" style="font-size: 11px;">
                                        Plaza: ${nombrePlaza}
                                    </span>
                                </div>
                            </td>
                            
                            <td class="align-middle text-center"><span class="text-dark fw-bold">${formatoMoneda.format(cot.gran_total)}</span></td>
                            
                            <td class="align-middle text-center">
                                <span class="d-none">${estatusTexto}</span>
                                ${colEstatusHTML}
                            </td>

                            <!-- ✨ COLUMNA OCULTA PARA EL FILTRO DE TABS -->
                            <td class="d-none">${cot.categoria ? cot.categoria.toUpperCase() : 'NUEVO'}</td>

                            <!-- ✨ Columna 5: MES (Oculta para filtro nativo) -->
                            <td class="d-none">${fechaFiltro}</td>

                            <td class="text-center align-middle" style="min-width: 155px;">
                                ${contenedorAcciones}
                            </td>
                        </tr>
                    `;
                    tbody.append(tr);
                });

                // ✨ 3. CONTROL DEL BANNER: Mostrar solo a clientes si hay pendientes
                if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL && conteo_pendientes_oc > 0) {
                    $('#contador_oc_pendientes').text(conteo_pendientes_oc);
                    $('#banner_oc_pendientes').slideDown('fast');
                } else {
                    $('#banner_oc_pendientes').slideUp('fast');
                }

                if ($.fn.DataTable) {
                    $tabla.DataTable({
                        language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/es-ES.json' },
                        destroy: true,
                        pageLength: 8,
                        lengthChange: false,
                        ordering: false,
                        searching: true,
                        info: true,
                        // ✨ UX: DOM optimizado (Eliminamos por completo las etiquetas <row> vacías de arriba)
                        dom: "<'#temp-search-dt.d-none'f>" +
                            "<'row m-0'<'col-12 p-0'<'#contenedor-tabs-datatables'>>>" +
                            "<'table-responsive'tr>" +
                            "<'row m-0 align-items-center p-3'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7 d-flex justify-content-end'p>>",

                        initComplete: function () {
                            let tabsHtml = $('#template-tabs-cotizaciones').html();
                            $('#contenedor-tabs-datatables').html(tabsHtml).css({ 'width': '100%', 'display': 'block' });

                            let $search = $('#temp-search-dt .dataTables_filter').detach();
                            $('#temp-search-dt').remove();

                            $('#contenedor-buscador-dt').empty().append($search);

                            // ✨ FIX RESPONSIVO: max-width 300px permite que en móviles se adapte sin desbordarse
                            $('.dataTables_filter').css({ 'margin': '0', 'padding': '0', 'text-align': 'right', 'max-width': '100%' });
                            $('.dataTables_filter label').addClass('mb-0 d-flex align-items-center justify-content-end gap-2 fw-bold text-muted').css({ 'font-size': '13px', 'max-width': '100%' });

                            // Mantenemos 250px en PC, pero encogemos al 100% en celulares
                            $('.dataTables_filter input').addClass('form-control shadow-sm m-0').css({ 'border-radius': '6px', 'border': '1px solid #ced4da', 'height': '34px', 'width': '250px', 'max-width': '100%' });

                            // FIX UX: Disparamos los filtros justo cuando DataTables está 100% indexado
                            setTimeout(() => {
                                $('#filtro_estatus_tabla').trigger('change');
                                $('#filtro_fecha_tabla').trigger('change');

                                if (window.pestanaActivaCotizaciones !== 'TODOS') {
                                    aplicarFiltroCategoria(window.pestanaActivaCotizaciones);
                                    $('.tab-filtro-cat').removeClass('active').attr('aria-selected', 'false');
                                    $(`.tab-filtro-cat[data-categoria="${window.pestanaActivaCotizaciones}"]`).addClass('active').attr('aria-selected', 'true');
                                }
                            }, 100);
                        },

                        drawCallback: function () {
                            $('.dataTables_paginate > .pagination').addClass('pagination-sm mb-0');

                            let api = this.api();
                            let parseValor = function (i) {
                                let text = typeof i === 'string' ? i.replace(/<[^>]*>?/gm, '') : i;
                                return typeof text === 'string' ? text.replace(/[\$,]/g, '') * 1 : typeof text === 'number' ? text : 0;
                            };

                            let total = api.column(2, { search: 'applied' }).data().reduce(function (a, b) {
                                return a + parseValor(b);
                            }, 0);

                            // 🎯 Ubicamos el contenedor inyectado por DataTables
                            let $badgeContainer = $('#contenedor-badge-total');

                            if (total > 0) {
                                let filtroActivo = $('#filtro_estatus_tabla').val();
                                let tabActiva = window.pestanaActivaCotizaciones;

                                // Definimos los colores corporativos exactos para la caja
                                let bordeBox = '#dee2e6';
                                let bordeLateral = '#6c757d';
                                let claseTexto = 'text-secondary';

                                if (filtroActivo === 'Guardado para aprobación') {
                                    bordeBox = '#b8daff'; bordeLateral = '#0d6efd'; claseTexto = 'text-primary';
                                } else if (filtroActivo === 'Autorizada') {
                                    bordeBox = '#c3e6cb'; bordeLateral = '#28a745'; claseTexto = 'text-success';
                                } else if (filtroActivo === 'No autorizada' || tabActiva === 'CANCELADAS') {
                                    bordeBox = '#f5c6cb'; bordeLateral = '#dc3545'; claseTexto = 'text-danger';
                                }

                                // ✨ UX: Diseño idéntico al mockup (Compacto, elegante y delineado)
                                let badgeHTML = `
                                    <div class="d-flex align-items-center bg-white shadow-sm px-3" style="height: 34px; border-radius: 6px; border: 1px solid ${bordeBox}; border-left: 4px solid ${bordeLateral};">
                                        <span class="text-muted fw-bold text-uppercase me-2" style="font-size: 10px;">Total:</span>
                                        <span class="fw-bolder ${claseTexto}" style="font-size: 13px;">${formatoMoneda.format(total)}</span>
                                    </div>`;
                                $badgeContainer.html(badgeHTML);
                            } else {
                                $badgeContainer.empty(); // Limpiamos si no hay total
                            }
                        }
                    });

                    $('#filtro_estatus_tabla').trigger('change');

                    // ✨ FIX UX: Le avisamos a DataTables si el navegador dejó una fecha guardada al recargar
                    if ($('#filtro_fecha_tabla').val() !== '') {
                        $('#filtro_fecha_tabla').trigger('change');
                    }

                    // ✨ RE-APLICAMOS EL FILTRO Y MARCAMOS EL TAB ACTIVO (RETENCIÓN DE ESTADO)
                    if (window.pestanaActivaCotizaciones !== 'TODOS') {
                        aplicarFiltroCategoria(window.pestanaActivaCotizaciones);
                        // Aseguramos que se repinte el Tab
                        setTimeout(() => {
                            $('.tab-filtro-cat').removeClass('active').attr('aria-selected', 'false');
                            $(`.tab-filtro-cat[data-categoria="${window.pestanaActivaCotizaciones}"]`).addClass('active').attr('aria-selected', 'true');
                        }, 50);
                    }

                }
            },
            error: function () {
                $('#tabla-cotizaciones').html('<tr><td colspan="6" class="text-center text-danger py-4">Error al cargar las cotizaciones.</td></tr>');
            }
        });
    }

    // EVENTO PARA FILTRAR POR ESTATUS
    /* $(document).on('change', '#filtro_estatus_tabla', function () {
        let valor = $(this).val();
        let $tablaDT = $('#tableMisCotizaciones').DataTable();

        if (valor) {
            let regex = '^\\s*' + valor;
            $tablaDT.column(3).search(regex, true, false).draw();
        } else {
            $tablaDT.column(3).search('', true, false).draw();
        }
    }); */

    cargarTablaPrincipal();

    //>>>============================================== 
    //>>>           3. MODAL DE EDICIÓN
    //>>>============================================== 
    function verificarBotonFondoEdicion() {
        let cantidadFilas = $('#tab_logic_edit tbody tr.fila-producto').length;
        if (cantidadFilas >= 4) {
            $('#edit_btn_add_row_bottom').slideDown('fast');
        } else {
            $('#edit_btn_add_row_bottom').slideUp('fast');
        }
    }

    function construirFila(index, id_detalle_cot = 0, prod_id = '', precio = '', qty = 1, total = '', esServicio = false, isDesglose = false, sucursal_destino_id = '', equipo_id = '') {
        let opciones = '<option value="">Selecciona...</option>';
        let filtroActual = $('#edit_filtro_tipo_producto').val() || 'TODOS';

        windowProductos.forEach(p => {
            let claveM = p.clave_product.toUpperCase();
            let descM = p.descripcion_product.toUpperCase();
            let estadoBD = p.estado_product ? p.estado_product.toUpperCase().trim() : 'N/A';
            let pasaFiltro = false;

            if (filtroActual === 'TODOS') pasaFiltro = true;
            else if (filtroActual === estadoBD) pasaFiltro = true;
            else if (p.id_product == prod_id) pasaFiltro = true;

            if (pasaFiltro) {
                let selected = (p.id_product == prod_id) ? 'selected' : '';
                let marca = (p.marca_product && p.marca_product !== 'N/A') ? p.marca_product.toUpperCase() : '';
                let textoMarca = marca ? ` | Marca: ${marca}` : '';
                let isSrv = (estadoBD === 'CALIBRACION');

                opciones += `<option value="${p.id_product}" data-servicio="${isSrv}" ${selected}>[${claveM}] ${descM}${textoMarca}</option>`;
            }
        });

        let disabledAttr = esServicio ? 'disabled' : '';
        let checkedDesglose = (isDesglose && !esServicio) ? 'checked' : '';
        let valDesglose = (isDesglose && !esServicio) ? 'Y' : 'N';
        let displayStyle = isEditMultiSucursal ? '' : 'style="display: none;"';

        let precioVal = precio ? formatoInput.format(precio) : '';
        let tdSucursal = `
            <td class="align-middle col-edit-multisucursal" ${displayStyle}>
                <select class="form-select form-select-sm select-sucursal-fila-edit" name="sucursal_fila[]" data-selected-suc="${sucursal_destino_id}">
                    ${window.windowSucursalesOpcionesEdit}
                </select>
            </td>
        `;

        return `
            <tr id="edit_addr${index}" class="fila-producto">
                <td class="text-center align-middle fila-numero">
                    <input type="hidden" name="id_detalle[]" value="${id_detalle_cot}">
                    <span class="num-fila-txt">${index + 1}</span>
                </td>
                <td class="align-middle"><input type="number" name="cantidad_cot[]" class="form-control edit-qty" step="1" min="1" value="${qty}" required></td>
                <td class="align-middle">
                    <select class="form-control select-prod-modal" name="productos[]" required>${opciones}</select>
                    <div class="puntos-calibracion-wrapper mt-2" style="display:none;"></div>
                    <input type="text" name="equipo_id[]" class="form-control form-control-sm mt-2 equipo-id-input border-primary" placeholder="ID del equipo (Opcional)" value="${equipo_id || ''}" style="display:none;">
                </td>
                ${tdSucursal}
                <td class="align-middle text-center">
                    <div class="form-check d-flex justify-content-center align-items-center gap-2 mt-2">
                        <input type="hidden" name="desglosar[]" class="hidden-desglose" value="${valDesglose}">
                        <input class="form-check-input m-0 border-secondary chk-desglosar chk-config" type="checkbox" id="edit_chk_desglosar_${index}" ${checkedDesglose} ${disabledAttr} style="cursor: pointer;">
                        <label class="form-check-label fs-11 text-muted text-start" for="edit_chk_desglosar_${index}" style="cursor: pointer; padding-top: 2px;">
                            Desglosar partida
                        </label>
                    </div>
                    <div class="info-desglose text-center mt-2"></div>
                </td>
                <td class="align-middle"><input type="text" name="unitario[]" class="form-control edit-price precio-mask" value="${precioVal}" autocomplete="off" required></td>
                <td class="align-middle">
                    <div class="d-flex align-items-center gap-2">
                        <input type="text" class="form-control edit-total-visual text-end fw-bold" readonly value="">
                        <input type="hidden" name="total[]" class="edit-total-hidden" value="${total}">
                        <a href="#" class="text-danger btn-eliminar-fila-unica" title="Eliminar fila" style="font-size: 1.2rem;"><i class="feather-trash-2"></i></a>
                    </div>
                </td>
            </tr>
        `;
    }

    // ✨ 1. Modificamos la función para que reciba el parámetro "isReadOnly"
    function cargarSucursalesEdicion(usuarioId, preseleccion_suc = null, preseleccion_plaza = null, isReadOnly = false) {
        let $selectSuc = $('#edit_select_sucursal');
        let $infoPlaza = $('#edit_info_plaza');
        let $wrapperPlaza = $('#wrapper_info_plaza_edit');

        $selectSuc.empty().append('<option value="">Cargando...</option>');
        $infoPlaza.empty().append('<option value="">Cargando plazas...</option>');

        if (usuarioId) {
            $wrapperPlaza.slideDown('fast');
            $.ajax({
                url: 'api/api_cotizador.php?action=get_sucursales_usuario&usuario_id=' + usuarioId,
                method: 'GET',
                dataType: 'json',
                success: function (data) {
                    sucursalesCacheEdit = data;

                    $selectSuc.empty();
                    window.windowSucursalesOpcionesEdit = '<option value="">Selecciona destino...</option>';

                    if (data.length === 0) {
                        $selectSuc.append('<option value="" disabled>Sin sucursales asignadas</option>');
                        window.windowSucursalesOpcionesEdit = '<option value="" disabled>Sin sucursales asignadas</option>';
                    } else {
                        $selectSuc.append('<option value="">Selecciona la sucursal...</option>');

                        // 1.Contar únicamente los Nombre repetidos 
                        let conteoNombres = {};

                        data.forEach(suc => {
                            let nombre = suc.nombre_listo_para_mostrar;
                            conteoNombres[nombre] = (conteoNombres[nombre] || 0) + 1;
                        });

                        let sucursalesAgregadas = new Set();

                        data.forEach(suc => {
                            if (!sucursalesAgregadas.has(suc.id_sucursal)) {
                                sucursalesAgregadas.add(suc.id_sucursal);
                                let nombreBase = suc.nombre_listo_para_mostrar;
                                let nombreVisual = nombreBase;

                                // let nombreVisual = suc.nombre_listo_para_mostrar;

                                if (conteoNombres[nombreBase] > 1) {
                                    let calle = suc.calle ? suc.calle.trim() : '';
                                    let numExt = suc.num_ext ? suc.num_ext.trim() : '';
                                    let idSae = suc.id_sae ? suc.id_sae : '';

                                    let direccionCompleta = calle;
                                    if (numExt !== '') {
                                        direccionCompleta += (direccionCompleta !== '' ? ' No. ' + numExt : 'No. ' + numExt);
                                    }

                                    if (direccionCompleta !== '') {
                                        nombreVisual = `${nombreBase} - (${direccionCompleta})`;
                                    } else if (idSae !== '') {
                                        // Desempate de seguridad si la sucursal no tiene calle registrada
                                        nombreVisual = `${nombreBase} - (SAE: ${idSae})`;
                                    }
                                }

                                $selectSuc.append(`<option value="${suc.id_sucursal}">${nombreVisual}</option>`);
                                window.windowSucursalesOpcionesEdit += `<option value="${suc.id_sucursal}">${nombreVisual}</option>`;
                            }
                        });

                        if (preseleccion_suc) {
                            $selectSuc.val(preseleccion_suc.toString());
                        }

                        if (!$selectSuc.val() && data.length === 1 && !isEditMultiSucursal) {
                            $selectSuc.val(data[0].id_sucursal);
                        }
                    }

                    if ($selectSuc.hasClass('select2-hidden-accessible')) $selectSuc.select2('destroy');
                    $selectSuc.select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%', placeholder: "Selecciona Sucursal..." });

                    // ✨ BLOQUEO PARA SUCURSAL SI ESTÁ AUTORIZADA
                    if (isReadOnly) {
                        $selectSuc.prop('disabled', true);
                    }

                    $('.select-sucursal-fila-edit').each(function () {
                        let valToSelect = $(this).attr('data-selected-suc');
                        $(this).html(window.windowSucursalesOpcionesEdit);
                        if (valToSelect) $(this).val(valToSelect);

                        if ($(this).hasClass('select2-hidden-accessible')) $(this).select2('destroy');
                        if (isEditMultiSucursal) {
                            $(this).select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%', placeholder: "Selecciona Sucursal..." });
                            // ✨ Bloqueamos también los selects internos si es multisucursal
                            if (isReadOnly) $(this).prop('disabled', true);
                        }
                    });

                    let plazasUnicas = new Map();
                    data.forEach(suc => {
                        if (suc.ids_plazas && suc.nombres_plazas) {
                            let ids = suc.ids_plazas.toString().split('||');
                            let nombres = suc.nombres_plazas.split('||');
                            for (let i = 0; i < ids.length; i++) {
                                let idPlaza = ids[i].trim();
                                let nomPlaza = nombres[i].trim();
                                if (idPlaza && nomPlaza) plazasUnicas.set(idPlaza, nomPlaza);
                            }
                        }
                    });

                    if ($infoPlaza.hasClass('select2-hidden-accessible')) $infoPlaza.select2('destroy');
                    $infoPlaza.empty().removeClass('form-select').addClass('form-control').css({ 'pointer-events': '', 'background-image': '', 'appearance': '' });

                    if (plazasUnicas.size === 0) {
                        $infoPlaza.append('<option value="">El usuario no tiene plazas ligadas</option>');
                    } else if (plazasUnicas.size === 1) {
                        let plazaActiva = Array.from(plazasUnicas.entries())[0];
                        $infoPlaza.append(`<option value="${plazaActiva[0]}" selected>${plazaActiva[1]}</option>`);
                    } else {
                        $infoPlaza.append('<option value="">Selecciona la plaza...</option>');
                        plazasUnicas.forEach((nombre, id) => { $infoPlaza.append(`<option value="${id}">${nombre}</option>`); });

                        if (typeof preseleccion_plaza !== 'undefined' && preseleccion_plaza) $infoPlaza.val(preseleccion_plaza.toString());
                        if ($.fn.select2) $infoPlaza.select2({ theme: 'bootstrap-5', width: '100%', minimumResultsForSearch: Infinity });
                    }

                    // ✨ CORRECCIÓN DE CIBERSEGURIDAD: Evaluamos isReadOnly antes de liberar el candado
                    if (isReadOnly || plazasUnicas.size <= 1) {
                        $infoPlaza.prop('disabled', true).removeClass('bg-white').addClass('bg-light').css('pointer-events', 'none');
                    } else {
                        $infoPlaza.prop('disabled', false).removeClass('bg-light').addClass('bg-white').css('pointer-events', 'auto');
                    }

                },
                error: function () {
                    $selectSuc.empty().append('<option value="">Error al cargar</option>');
                    $infoPlaza.empty().append('<option value="">Error al cargar</option>');
                }
            });
        } else {
            sucursalesCacheEdit = [];
            $selectSuc.empty().append('<option value="">Esperando al solicitante...</option>');
            $infoPlaza.empty().append('<option value="">Esperando sucursal...</option>');
            $wrapperPlaza.slideUp('fast');
        }
    }

    // ✨ 2. Aseguramos que cargarSolicitantes transmita la orden de Bloqueo
    function cargarSolicitantes(id_empresa, preseleccion = null, isReadOnly = false, preseleccion_suc = null, preseleccion_plaza = null) {
        $.ajax({
            url: 'api/api_cotizador.php?action=get_usuarios&empresa_id=' + id_empresa,
            method: 'GET',
            success: function (users) {
                let $selSol = $('#edit_select_solicitante');
                $selSol.empty().append('<option value="">Selecciona...</option>');
                users.forEach(u => { $selSol.append(`<option value="${u.id_usuario}">${u.nombre} ${u.apellido_pat} ${u.apellido_mat}</option>`); });

                if (preseleccion) {
                    $selSol.data('old', preseleccion.toString());
                    $selSol.val(preseleccion);
                    // ✨ PASAMOS EL PARÁMETRO isReadOnly AQUÍ
                    cargarSucursalesEdicion(preseleccion, preseleccion_suc, preseleccion_plaza, isReadOnly);
                }

                $selSol.select2({ dropdownParent: $('#modalEditarCotizacion') });

                if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL) {
                    $selSol.prop('disabled', true);
                    if ($('#hidden_edit_usuario').length === 0) {
                        $('#formEditarCotizacion').append(`<input type="hidden" id="hidden_edit_usuario" name="Usuario_id" value="${preseleccion}">`);
                    } else {
                        $('#hidden_edit_usuario').val(preseleccion);
                    }
                }
            }
        });
    }

    $('#edit_select_solicitante').on('change', function () {
        let val = $(this).val();
        if (!val || $(this).data('old') === val) return;
        $(this).data('old', val);
        cargarSucursalesEdicion(val, null, null, false); // Manual siempre es false (editable)
    });

    $('#edit_select_empresa').on('change', function () { cargarSolicitantes($(this).val()); });

    let previousTipoPrecio = '';
    $('#tipo_precio').on('focus click', function () { previousTipoPrecio = $(this).val(); }).on('change', function () {
        let nuevoPrecio = $(this).val();
        if (previousTipoPrecio && nuevoPrecio && previousTipoPrecio !== nuevoPrecio) {
            if (confirm("ATENCIÓN: Cambiar la lista de precios recalculará de forma automática todas las partidas. ¿Deseas continuar?")) {
                previousTipoPrecio = nuevoPrecio;
                $('#tab_logic_edit tbody tr.fila-producto').each(function () { calculateRowEdit($(this)); });
                calcEditTotal();
            } else { $(this).val(previousTipoPrecio); }
        }
    });

    $(document).on('click', '.btn-editar-modal', function (e) {
        e.preventDefault();
        window.productoAgregadoEnEdicion = false;
        let id_cot = $(this).data('id');
        let folioVisualModal = $(this).data('folio');
        $('#modal_folio_badge').text(folioVisualModal.includes('-') ? folioVisualModal : '#' + folioVisualModal);

        $.ajax({
            url: 'api/api_ver_cotizaciones.php?action=get_cotizacion&id=' + id_cot,
            method: 'GET',
            success: function (res) {
                let cot = res.cotizacion;
                let dets = res.detalles;

                let sucId = cot.Sucursal_id;
                // isEditMultiSucursal = !cot.Sucursal_id || cot.Sucursal_id == 0;
                isEditMultiSucursal = (!sucId || sucId == 0 || sucId === '0' || sucId === 'null');
                $('#edit_is_multisucursal').val(isEditMultiSucursal ? '1' : '0');

                // NUEVO: SINCRONIZAR RADIOS DE TIPO DE SUCURSAL
                if (isEditMultiSucursal) {
                    $('#edit_radio_multi').prop('checked', true);
                    $('#edit_radio_multi').next('label').removeClass('text-muted').addClass('text-dark');
                    $('#edit_radio_unica').next('label').removeClass('text-dark').addClass('text-muted');
                } else {
                    $('#edit_radio_unica').prop('checked', true);
                    $('#edit_radio_unica').next('label').removeClass('text-muted').addClass('text-dark');
                    $('#edit_radio_multi').next('label').removeClass('text-dark').addClass('text-muted');
                }

                // ✨ UX/Seguridad: Determinamos si el modal se bloquea
                /*  let isReadOnly = false;
                let perfilActual = (typeof USER_PERFIL !== 'undefined') ? USER_PERFIL : 'cliente'; */

                let isReadOnly = false;
                let perfilActual = (typeof USER_PERFIL !== 'undefined') ? USER_PERFIL : 'cliente';
                let esCerrada = (cot.estatus === 'No autorizada' || cot.estatus.includes('Autorizada') || cot.estatus === 'Ganada' || cot.estatus === 'Perdida');
                let puedeEditarCerradas = (perfilActual === 'admin' || (typeof PERMISO_EDITAR_CERRADAS !== 'undefined' && PERMISO_EDITAR_CERRADAS === 'Activado'));

                if (esCerrada && !puedeEditarCerradas) {
                    // 🔒 Solo bloqueamos si está cerrada Y NO tiene el privilegio (Operativo sin permiso)
                    isReadOnly = true;
                } /* else if (cot.estatus.includes('Autorizada') && perfilActual !== 'admin') {
                    // 🔒 REGLA 2: Autorizadas = Bloqueadas solo si NO eres admin
                    isReadOnly = true;
                } */

                $('#formEditarCotizacion input, #formEditarCotizacion select').prop('disabled', false);
                $('#edit_add_row').show();
                $('#formEditarCotizacion button[type="submit"]').prop('disabled', false).text('Actualizar Cambios').show();

                $('#edit_id_cotizacion').val(cot.id_cotizacion);
                $('#edit_comentarios').val(cot.comentarios);
                $('#division').val(cot.division).trigger('change');
                previousTipoPrecio = cot.tipo_precio;
                $('#tipo_precio').val(cot.tipo_precio).trigger('change');
                $('#edit_tax').val(cot.porcentaje_iva);

                /* let $selEmp = $('#edit_select_empresa');
                $selEmp.empty().append('<option value="">Selecciona un cliente...</option>');
                windowEmpresas.forEach(emp => { $selEmp.append(`<option value="${emp.id_empresa}">${emp.razon_social}</option>`); });
                $selEmp.val(cot.Empresa_id).select2({ dropdownParent: $('#modalEditarCotizacion') }); */
                let $selEmp = $('#edit_select_empresa');
                if ($selEmp.hasClass('select2-hidden-accessible')) {
                    $selEmp.select2('destroy');
                }
                $selEmp.empty().append('<option value="">Selecciona un cliente...</option>');
                windowEmpresas.forEach(emp => { $selEmp.append(`<option value="${emp.id_empresa}">${emp.razon_social}</option>`); });

                $selEmp.data('old', cot.Empresa_id.toString()).val(cot.Empresa_id);
                // Inicializamos de forma segura sin forzar el dropdownParent si da conflicto visual
                $selEmp.select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%' });

                let estatusBD = cot.estatus ? cot.estatus : 'Guardado para aprobación';
                if (estatusBD === 'Autorizada (sin dirección)') estatusBD = 'Autorizada (información completa)';
                $('#edit_estatus').val(estatusBD);

                let $wrapSucursal = $('#wrapper_selector_sucursal_edit');
                let $wrapPrecio = $('#tipo_precio').closest('.mb-4');
                $wrapPrecio.show(); $selEmp.prop('disabled', false);

                if (isEditMultiSucursal) {
                    $wrapSucursal.hide();
                    $('#edit_select_sucursal').prop('required', false);
                    $('.col-edit-multisucursal').show();
                } else {
                    $wrapSucursal.show();
                    $('#edit_select_sucursal').prop('required', true);
                    $('.col-edit-multisucursal').hide();
                }

                /* if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL) {
                    $wrapPrecio.hide();
                    $selEmp.prop('disabled', true);
                    if ($('#hidden_edit_empresa').length === 0) {
                        $('#formEditarCotizacion').append(`<input type="hidden" id="hidden_edit_empresa" name="Empresa_id" value="${cot.Empresa_id}">`);
                        $('#formEditarCotizacion').append(`<input type="hidden" id="hidden_edit_precio" name="tipo_precio" value="${cot.tipo_precio}">`);
                    } else {
                        $('#hidden_edit_empresa').val(cot.Empresa_id);
                        $('#hidden_edit_precio').val(cot.tipo_precio);
                    }
                } */

                // ✨ FIX: Eliminamos $wrapEstatus que no existe y causaba el bloqueo del modal
                if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL) {
                    $wrapPrecio.hide(); $selEmp.prop('disabled', true);

                    if ($('#hidden_edit_empresa').length === 0) {
                        $('#formEditarCotizacion').append(`<input type="hidden" id="hidden_edit_empresa" name="Empresa_id" value="${cot.Empresa_id}">`);
                        $('#formEditarCotizacion').append(`<input type="hidden" id="hidden_edit_precio" name="tipo_precio" value="${cot.tipo_precio}">`);
                    } else {
                        $('#hidden_edit_empresa').val(cot.Empresa_id);
                        $('#hidden_edit_precio').val(cot.tipo_precio);
                    }
                }

                let id_plaza_db = cot.Plaza_id ? cot.Plaza_id : null;
                cargarSolicitantes(cot.Empresa_id, cot.Usuario_empresa_id, isReadOnly, cot.Sucursal_id, id_plaza_db);

                let catBD = cot.categoria ? cot.categoria.toUpperCase().trim() : 'NUEVO';
                if (['NUEVO', 'USADO', 'CALIBRACION'].includes(catBD)) {
                    $('#edit_filtro_tipo_producto').val(catBD).trigger('change');
                } else {
                    $('#edit_filtro_tipo_producto').val('TODOS').trigger('change');
                }
                $('#edit_filtro_tipo_producto').css({ 'pointer-events': 'none', 'background-color': '#e9ecef', 'opacity': '1' });

                let $tbody = $('#edit_tbody_productos');
                $tbody.empty(); rowCount = 0;

                dets.forEach((item, index) => {
                    let esServicio = false;
                    if (preciosProductos[item.Product_id]) {
                        let pData = preciosProductos[item.Product_id];
                        let claveM = pData.clave_product.toUpperCase();
                        let descM = pData.descripcion_product.toUpperCase();
                        let estadoBD = pData.estado_product ? pData.estado_product.toUpperCase().trim() : '';
                        if (estadoBD === 'CALIBRACION' || claveM.includes('SERVICIO') || descM.includes('SERVICIO')) esServicio = true;
                    }

                    $tbody.append(construirFila(index, item.id_detalle_cot, item.Product_id, item.precio_unitario, item.cantidad, item.precio_extendido, esServicio, item.desglosar === 'Y', item.sucursal_destino_id, item.equipo_id));
                    calculateRowEdit($(`#edit_addr${index}`));
                    rowCount++;
                });

                verificarBotonFondoEdicion();

                $('.select-prod-modal').select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%' });

                if (isReadOnly) {
                    $('#formEditarCotizacion input, #formEditarCotizacion select, #formEditarCotizacion textarea').prop('disabled', true);
                    $('#edit_add_row').hide();
                    $('#edit_btn_add_row_bottom').hide();
                    $('.btn-eliminar-fila-unica').hide();
                    $('#formEditarCotizacion button[type="submit"]').hide();
                } else {
                    verificarBotonFondoEdicion();
                }

                $('#modalEditarCotizacion').modal('show');
            }
        });
    });

    $("#edit_add_row, #edit_btn_add_row_bottom").click(function () {
        $("#edit_tbody_productos").append(construirFila(rowCount, 0, '', '', 1, '', false, false, '', ''));
        window.productoAgregadoEnEdicion = true;

        $(`#edit_addr${rowCount} .select-prod-modal`).select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%' });
        $(`#edit_addr${rowCount} .select-sucursal-fila-edit`).select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%', placeholder: "Selecciona Sucursal..." });
        rowCount++;
        recalcularNumerosFila();
        verificarBotonFondoEdicion();
    });

    $(document).on('click', '.btn-eliminar-fila-unica', function (e) {
        e.preventDefault();
        if ($('#edit_tbody_productos tr.fila-producto').length > 1) {
            $(this).closest('tr').remove();
            recalcularNumerosFila();
            calcEditTotal();
            verificarBotonFondoEdicion();
        } else {
            alert("La cotización debe tener al menos un producto.");
        }
    });

    function recalcularNumerosFila() {
        $('#edit_tbody_productos tr.fila-producto').each(function (index) {
            $(this).find('.num-fila-txt').text(index + 1);
        });
    }

    $(document).on('change', '.select-prod-modal, .chk-config', function () {
        let row = $(this).closest('tr');
        calculateRowEdit(row);
        calcEditTotal();
    });

    $(document).on("keyup change", ".edit-qty, #edit_tax", function () {
        let row = $(this).closest('tr');
        if (row.length > 0) calculateRowEdit(row);
        calcEditTotal();
    });

    function calculateRowEdit(row) {
        let prodSelect = row.find('.select-prod-modal');
        let prodId = prodSelect.val();
        let pData = preciosProductos[prodId];
        let $puntosWrapper = row.find('.puntos-calibracion-wrapper');
        let $inputID = row.find('.equipo-id-input');

        if (!pData) {
            row.find('.edit-price').val('');
            row.find('.edit-total-hidden').val('');
            row.find('.edit-total-visual').val('');
            row.find('.info-desglose').html('');
            $puntosWrapper.slideUp('fast').empty();
            $inputID.hide().prop('required', false).val('');
            row.find('.chk-desglosar').prop('disabled', false);
            calcEditTotal();
            return;
        }

        let ptos = pData.puntos_calibracion;
        if (ptos !== null && ptos !== undefined && String(ptos).trim() !== '' && String(ptos).trim() !== 'null') {
            let puntosFormateados = String(ptos).trim().replace(/\n/g, '<br>');
            $puntosWrapper.html(`<span class="badge bg-soft-success text-success px-2 py-1 fs-11 w-100 shadow-sm mt-1" style="white-space: normal; text-align: left; line-height: 1.4; border-left: 3px solid #28a745;"><i class="feather-target me-1 fw-bold"></i> Ptos de calibración: ${puntosFormateados}</span>`).slideDown('fast');
        } else {
            $puntosWrapper.hide().empty();
        }

        let estadoBD = pData.estado_product ? pData.estado_product.toUpperCase().trim() : '';
        let esServicio = (estadoBD === 'CALIBRACION');

        if (esServicio) {
            $inputID.hide().prop('required', false).val('');
            row.find('.chk-desglosar').prop('checked', false).prop('disabled', true);
        } else {
            row.find('.chk-desglosar').prop('disabled', false);

            if (estadoBD === 'USADO') {
                $inputID.show().prop('readonly', false).removeClass('bg-light').prop('required', true).attr('placeholder', 'ID del equipo (Obligatorio)');
            } else {
                $inputID.hide().prop('required', false).val('');
            }
        }

        let qty = parseFloat(row.find('.edit-qty').val()) || 0;
        let tipoPrecio = $('#tipo_precio').val();
        let desglosar = row.find('.chk-desglosar').is(':checked');

        if (!tipoPrecio) {
            row.find('.info-desglose').html('<small class="text-danger fw-bold">Falta lista de precios</small>');
            return;
        }

        let pEquipo = (tipoPrecio === 'Farmacia') ? parseFloat(pData.pf_equipo) : parseFloat(pData.pp_equipo);
        let pCalib = (tipoPrecio === 'Farmacia') ? parseFloat(pData.pf_calib) : parseFloat(pData.pp_calib);
        let pAntesIva = (tipoPrecio === 'Farmacia') ? parseFloat(pData.pf_antes_iva) : parseFloat(pData.pp_antes_iva);

        let textoInformativo = "";

        if (esServicio) {
            row.find('.edit-price').val(pEquipo.toFixed(2));
            textoInformativo = `<small class="text-info d-block fw-bold mt-1">Servicio (${formatoMoneda.format(pEquipo)})</small>`;
        } else {
            row.find('.edit-price').val(pAntesIva.toFixed(2));

            if (desglosar) {
                if (estadoBD === 'USADO') {
                    textoInformativo = `<small class="text-primary d-block fw-bold mt-1">Equipo (${formatoMoneda.format(0)}) + Calibración (${formatoMoneda.format(pAntesIva)})</small>`;
                } else {
                    textoInformativo = `<small class="text-primary d-block fw-bold mt-1">Equipo (${formatoMoneda.format(pEquipo)}) + Calibración (${formatoMoneda.format(pCalib)})</small>`;
                }
            } else {
                textoInformativo = `<small class="text-muted d-block mt-1">Incluye equipo y calibración</small>`;
            }
        }

        row.find('.info-desglose').html(textoInformativo);

        let unitarioRaw = String(row.find('.edit-price').val()).replace(/,/g, '');
        let unitario = parseFloat(unitarioRaw) || 0;
        let totalFila = unitario * qty;

        row.find('.edit-total-hidden').val(totalFila > 0 ? totalFila.toFixed(2) : '');
        row.find('.edit-total-visual').val(totalFila > 0 ? formatoMoneda.format(totalFila) : '');

        calcEditTotal();
    }

    function calcEditTotal() {
        let sub = 0;

        $("#tab_logic_edit tbody tr.fila-producto").each(function () {
            let t = parseFloat($(this).find(".edit-total-hidden").val()) || 0;
            sub += t;
        });

        $("#edit_sub_total").val(sub.toFixed(2));
        $("#edit_sub_total_visual").val(formatoMoneda.format(sub));

        let tax = 16;

        let monto_iva = (sub / 100) * tax;

        let totalFinal = sub + monto_iva;

        $("#edit_total_amount").val(totalFinal.toFixed(2));
        $("#edit_total_amount_visual").val(formatoMoneda.format(totalFinal));
    }

    $('#formEditarCotizacion').on('submit', function (e) {
        e.preventDefault();

        if (!isEditMultiSucursal && !$('#edit_select_sucursal').val()) {
            alert("Debes seleccionar una sucursal de destino antes de guardar.");
            return;
        }

        $('#tab_logic_edit tbody tr.fila-producto').each(function () { calculateRowEdit($(this)); });
        calcEditTotal();

        let btnSubmit = $(this).find('button[type="submit"]');
        let textoOriginal = btnSubmit.text();
        btnSubmit.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Procesando...');

        // Habilitamos todos los campos bloqueados (como la plaza única) temporalmente
        let $disabledFields = $(this).find(':disabled');
        $disabledFields.prop('disabled', false);

        let formData = $(this).serializeArray();

        // Volvemos a bloquearlos inmediatamente para mantener la interfaz segura
        $disabledFields.prop('disabled', true);

        $.ajax({
            url: 'api/api_ver_cotizaciones.php',
            type: 'POST',
            data: $.param(formData),
            success: function (res) {

                btnSubmit.prop('disabled', false).text(textoOriginal);

                if (res.status === 'success') {
                    $('#modalEditarCotizacion').modal('hide');
                    $('.modal-backdrop').remove();

                    let estatusSeleccionado = $('#edit_estatus').val();

                    if (estatusSeleccionado.includes('Autorizada') || window.productoAgregadoEnEdicion) {
                        alert("Cambios guardados. Serás redirigido para verificar las direcciones de los equipos.");
                        window.productoAgregadoEnEdicion = false;
                        window.location.href = 'finalizar_venta.php?id=' + $('#edit_id_cotizacion').val() + '&editado=1&from=mis_cotizaciones';
                    } else {
                        alert("Cambios guardados exitosamente.");
                        cargarTablaPrincipal();
                    }
                } else {
                    alert("Error: " + res.message);
                }
            },
            error: function () {
                alert("Error de conexión al servidor.");
                btnSubmit.prop('disabled', false).text(textoOriginal);
            }
        });
    });

    $(document).on('change', '#edit_filtro_tipo_producto', function () {
        let nuevoFiltro = $(this).val();

        $('#edit_tbody_productos tr.fila-producto').each(function () {
            let $row = $(this);
            let $selectProd = $row.find('.select-prod-modal');
            let idProductoActual = $selectProd.val();

            let opcionesActualizadas = '<option value="">Selecciona...</option>';

            windowProductos.forEach(p => {
                let claveM = p.clave_product.toUpperCase();
                let descM = p.descripcion_product.toUpperCase();
                let estadoBD = p.estado_product ? p.estado_product.toUpperCase().trim() : 'N/A';

                let pasaFiltro = false;
                if (nuevoFiltro === 'TODOS') pasaFiltro = true;
                else if (nuevoFiltro === estadoBD) pasaFiltro = true;
                else if (p.id_product == idProductoActual) pasaFiltro = true;

                if (pasaFiltro) {
                    let selected = (p.id_product == idProductoActual) ? 'selected' : '';
                    let marca = (p.marca_product && p.marca_product !== 'N/A') ? p.marca_product.toUpperCase() : '';
                    let textoMarca = marca ? ` | Marca: ${marca}` : '';
                    let isSrv = (estadoBD === 'CALIBRACION');

                    opcionesActualizadas += `<option value="${p.id_product}" data-servicio="${isSrv}" ${selected}>[${claveM}] ${descM}${textoMarca}</option>`;
                }
            });

            if ($selectProd.hasClass('select2-hidden-accessible')) $selectProd.select2('destroy');
            $selectProd.html(opcionesActualizadas).val(idProductoActual);
            $selectProd.select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%' });
        });
    });

    let $modalContainer = $('#modalEditarCotizacion');
    let $modalScroll = $('#formEditarCotizacion');
    let $btnTopModal = $('#btnBackToTopModal');

    if ($btnTopModal.length) {
        $modalScroll.on('scroll', function () {
            if ($(this).scrollTop() > 200) $btnTopModal.css('display', 'flex');
            else $btnTopModal.css('display', 'none');
        });

        $btnTopModal.on('click', function () {
            $modalScroll[0].scrollTo({ top: 0, behavior: 'smooth' });
        });

        $modalContainer.on('hidden.bs.modal', function () {
            $btnTopModal.css('display', 'none');
        });
    }

    // >>>============================================== 
    // >>> 6. NAVEGACIÓN STATEFUL (AUTO-ABRIR MODAL)
    // >>>============================================== 
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.has('reopen_edit')) {
        let idToOpen = urlParams.get('reopen_edit');
        let cleanUrl = window.location.protocol + "//" + window.location.host + window.location.pathname;
        window.history.replaceState({ path: cleanUrl }, '', cleanUrl);

        setTimeout(() => {
            let $btnEdit = $('.btn-editar-modal[data-id="' + idToOpen + '"]');
            if ($btnEdit.length) $btnEdit.trigger('click');
        }, 800);
    }

    // >>>============================================== 
    // >>> 7. MÓDULO LOGÍSTICO (MODAL Y GUARDADO)
    // >>>============================================== 
    $(document).on('click', '.btn-logistica-modal', function (e) {
        e.preventDefault();

        // 1. Extraemos de forma segura los datos incrustados en el botón
        let id = $(this).data('id');
        let paq = $(this).data('paqueteria');
        let guia = $(this).data('guia');
        let fecha = $(this).data('fecha');
        let fecha_est = $(this).data('fecha-est');

        // 2. Limpiamos el formulario antes de abrirlo
        $('#formLogistica')[0].reset();

        // 3. Inyectamos los datos
        $('#logistica_id_cotizacion').val(id);
        if (paq) $('#logistica_paqueteria').val(paq);
        if (guia) $('#logistica_guia').val(guia);

        // UX: Si ya hay fecha registrada, la mostramos. Si no, ponemos la fecha de HOY por defecto.
        if (fecha) {
            $('#logistica_fecha').val(fecha);
        } else {
            let hoy = new Date().toISOString().split('T')[0];
            $('#logistica_fecha').val(hoy);
        }

        // ✨ UX: Inyectamos la fecha estimada si existe
        if (fecha_est) {
            $('#logistica_fecha_estimada').val(fecha_est);
        }

        // ✨ CIBERSEGURIDAD B2B: Bloquear formulario si es cliente
        if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL === true) {
            // Deshabilita los inputs para evitar escritura y los pinta de gris (bg-light)
            $('#formLogistica select, #formLogistica input').prop('disabled', true).addClass('bg-light');
            // Oculta el botón azul de "Guardar y Notificar"
            $('#formLogistica button[type="submit"]').hide();
            // Cambia el texto del botón de Cancelar a "Cerrar"
            $('#formLogistica button[data-bs-dismiss="modal"]').text('Cerrar');
        } else {
            // Aseguramos que el admin sí pueda editar si venimos de un perfil B2B cruzado
            $('#formLogistica select, #formLogistica input').prop('disabled', false).removeClass('bg-light');
            $('#formLogistica button[type="submit"]').show();
            $('#formLogistica button[data-bs-dismiss="modal"]').text('Cancelar');
        }

        // 4. Mostramos el modal
        $('#modalLogistica').modal('show');
    });

    $('#formLogistica').on('submit', function (e) {
        e.preventDefault();
        let $btn = $(this).find('button[type="submit"]');
        let originalText = $btn.text();
        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Procesando...');

        $.ajax({
            url: 'api/api_ver_cotizaciones.php',
            type: 'POST',
            data: $(this).serialize(),
            dataType: 'json',
            success: function (res) {
                if (res.status === 'success') {
                    $('#modalLogistica').modal('hide');
                    alert(res.message);
                    cargarTablaPrincipal();
                } else {
                    alert("Error: " + res.message);
                }
            },
            error: function (xhr) {
                let errorMsg = "Error interno del servidor. Revisa la consola.";
                if (xhr.responseJSON && xhr.responseJSON.message) errorMsg = xhr.responseJSON.message;
                alert(errorMsg);
            },
            complete: function () {
                $btn.prop('disabled', false).text(originalText);
            }
        });
    });

    // >>>============================================== 
    // >>> 8. FLUJO DE AUTORIZAR / RECHAZAR (ONE-CLICK)
    // >>>============================================== 
    $(document).off('click', '.btn-cambiar-estatus').on('click', '.btn-cambiar-estatus', function (e) {
        e.preventDefault();
        let $link = $(this);
        if ($link.data('procesando')) return;

        let id_cot = $link.data('id');
        let nuevo_estatus = String($link.data('estatus') || '');
        let tiene_dir = parseInt($link.data('tienedir')) || 0;
        let sin_dir = parseInt($link.data('sindir')) || 0;
        let folio = $link.data('folio');

        let esAutorizar = nuevo_estatus.startsWith('Autorizada');
        let verbo = esAutorizar ? 'AUTORIZAR' : 'RECHAZAR';

        if (esAutorizar && (tiene_dir === 0 || sin_dir > 0)) {
            alert("⚠️ Acción denegada: La cotización #" + folio + " tiene equipos sin dirección de certificado o envío.\n\nPor favor, da clic en el ícono del mapa antes de autorizarla.");
            return;
        }

        if (confirm(`¿Estás seguro de que deseas ${verbo} la cotización #${folio}?`)) {
            $link.data('procesando', true);

            $.ajax({
                url: 'api/api_ver_cotizaciones.php',
                type: 'POST',
                data: { action: 'cambiar_estatus', id_cotizacion: id_cot, estatus: nuevo_estatus },
                dataType: 'json',
                success: function (res) {
                    if (res.status === 'success') {
                        cargarTablaPrincipal();
                    } else {
                        alert("Error: " + res.message);
                    }
                },
                error: function () {
                    alert("Error de red al actualizar el estatus.");
                },
                complete: function () {
                    $link.data('procesando', false);
                }
            });
        }
    });
    /* $(document).on('click', '.btn-cambiar-estatus', function (e) {
        e.preventDefault();
        let id_cot = $(this).data('id');
        let nuevo_estatus = String($(this).data('estatus') || '');
        let tiene_dir = parseInt($(this).data('tienedir')) || 0;
        let sin_dir = parseInt($(this).data('sindir')) || 0;
        let folio = $(this).data('folio');

        let esAutorizar = nuevo_estatus.startsWith('Autorizada');
        let verbo = esAutorizar ? 'AUTORIZAR' : 'RECHAZAR';

        if (esAutorizar && (tiene_dir === 0 || sin_dir > 0)) {
            alert("⚠️ Acción denegada: La cotización #" + folio + " tiene equipos sin dirección de certificado o envío.\n\nPor favor, da clic en el ícono del mapa antes de autorizarla.");
            return;
        }

        if (confirm(`¿Estás seguro de que deseas ${verbo} la cotización #${folio}?`)) {
            $.ajax({
                url: 'api/api_ver_cotizaciones.php',
                type: 'POST',
                data: { action: 'cambiar_estatus', id_cotizacion: id_cot, estatus: nuevo_estatus },
                dataType: 'json',
                success: function (res) {
                    if (res.status === 'success') {
                        cargarTablaPrincipal();
                    } else {
                        alert("Error: " + res.message);
                    }
                },
                error: function () {
                    alert("Error de red al actualizar el estatus.");
                }
            });
        }
    }); */

    // Eliminar Cotización
    $(document).on('click', '.btn-borrar-cot', function (e) {
        e.preventDefault();
        if (confirm("¿Estás seguro de Eliminar permanentemente esta cotización?")) {
            $.ajax({
                url: 'api/api_ver_cotizaciones.php',
                type: 'POST',
                data: { action: 'eliminar', id_cotizacion: $(this).data('id') },
                success: function (res) {
                    if (res.status === 'success') {
                        cargarTablaPrincipal();
                    } else {
                        alert("Error al eliminar: " + res.message);
                    }
                }
            });
        }
    });

    // EVENTO PARA EL BUSCADOR CUSTOM (Mis Cotizaciones)
    $(document).on('keyup', '#buscador_custom', function () {
        let valor = $(this).val();
        $('#tableMisCotizaciones').DataTable().search(valor).draw();
    });

    // >>>============================================== 
    // >>> 9. FLUJO OPERATIVO: MARCAR EQUIPO COMO ENTREGADO
    // >>>============================================== 
    $(document).on('click', '.btn-marcar-entregado', function (e) {
        e.preventDefault();
        let id_cot = $(this).data('id');
        let folio = $(this).data('folio');

        if (confirm(`Al marcar la cotización #${folio} como Entregada, se habilitará la opción para que el cliente suba su Orden de Compra y se le notificará por correo.\n\n¿Deseas proceder?`)) {
            let $btn = $(this);
            $btn.css('pointer-events', 'none').css('opacity', '0.5');

            $.ajax({
                url: 'api/api_ver_cotizaciones.php',
                type: 'POST',
                data: { action: 'marcar_entregado', id_cotizacion: id_cot },
                dataType: 'json',
                success: function (res) {
                    if (res.status === 'success') {
                        alert(res.message);
                        cargarTablaPrincipal(); // El botón cambiará automáticamente al reloj amarillo
                    } else {
                        alert("Error: " + res.message);
                        $btn.css('pointer-events', '').css('opacity', '1');
                    }
                },
                error: function () {
                    alert("Error de red. Por favor intenta de nuevo.");
                    $btn.css('pointer-events', '').css('opacity', '1');
                }
            });
        }
    });

    // >>>============================================== 
    // >>> MODULO: SUBIR / EDITAR ORDEN DE COMPRA (AJAX)
    // >>>============================================== 

    // Abrir Modal para NUEVA carga
    $(document).off('click', '.btn-subir-oc').on('click', '.btn-subir-oc', function (e) {
        e.preventDefault();
        $('#formSubirOC')[0].reset();
        $('#oc_id_cotizacion').val($(this).data('id'));
        $('#archivo_oc').prop('required', true); // Obligatorio el PDF
        $('#modalSubirOC .alert-warning').html('Tu equipo ha sido entregado. Por favor, sube tu Orden de Compra para iniciar la facturación.');
        $('#modalSubirOC').modal('show');
    });

    // Abrir Modal para EDITAR carga
    $(document).off('click', '.btn-editar-oc').on('click', '.btn-editar-oc', function (e) {
        e.preventDefault();
        $('#formSubirOC')[0].reset();
        $('#oc_id_cotizacion').val($(this).data('id'));
        $('#oc_recepcion').val($(this).data('recepcion'));
        $('#archivo_oc').prop('required', false); // Opcional (por si solo quiere cambiar el num recepción)

        let rutaPdf = $(this).data('ruta');
        let enlaceActual = rutaPdf ? `<div class="mt-2 text-center"><a href="${rutaPdf}" target="_blank" class="fw-bold text-success text-decoration-underline"><i class="feather-download-cloud me-1"></i>Ver PDF Actual</a></div>` : '';

        $('#modalSubirOC .alert-warning').html(`<b>Modo Edición:</b> Corrige el Número de Recepción o sube un nuevo PDF para reemplazar el actual.${enlaceActual}`);
        $('#modalSubirOC').modal('show');
    });

    // CIBERSEGURIDAD FRONTEND: .off('submit') DESTRUYE PETICIONES DUPLICADAS EN MEMORIA
    $(document).off('submit', '#formSubirOC').on('submit', '#formSubirOC', function (e) {
        e.preventDefault();
        let $btn = $(this).find('button[type="submit"]');
        let originalText = $btn.text();

        let fileInput = $('#archivo_oc')[0].files[0];

        if (fileInput) {
            if (fileInput.size > 2 * 1024 * 1024) {
                alert("El archivo es demasiado grande. El máximo permitido es 2MB.");
                return;
            }
            if (fileInput.type !== "application/pdf") {
                alert("Solo se permiten archivos en formato PDF.");
                return;
            }
        } else if ($('#archivo_oc').prop('required')) {
            alert("Por favor selecciona un archivo PDF.");
            return;
        }

        let formData = new FormData(this);

        // 🛡️ Bloqueo estricto del botón para que el usuario no pueda hacer "Doble Clic" rápido
        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Guardando...');

        $.ajax({
            url: 'api/api_ver_cotizaciones.php',
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            dataType: 'json',
            success: function (res) {
                if (res.status === 'success') {
                    $('#modalSubirOC').modal('hide');
                    alert(res.message);
                    cargarTablaPrincipal();
                } else {
                    alert("Error: " + res.message);
                }
            },
            error: function (xhr) {
                let errorMsg = "Error interno del servidor.";
                if (xhr.responseJSON && xhr.responseJSON.message) errorMsg = xhr.responseJSON.message;
                alert(errorMsg);
            },
            complete: function () {
                $btn.prop('disabled', false).text(originalText);
            }
        });
    });

    // >>>============================================== 
    // >>>  SISTEMA DE PESTAÑAS Y RETENCIÓN DE ESTADO (NAV-TABS)
    // >>>============================================== 

    // 1. Variable Global para recordar en qué pestaña estaba el usuario
    window.pestanaActivaCotizaciones = 'TODOS';

    // 2. Evento: Clic en las Pestañas (Nuevos, Usados, Calibración)
    $(document).on('click', '.tab-filtro-cat', function (e) {
        e.preventDefault();

        // Quitar la clase active de todas las pestañas y ponérsela a la clickeada
        $('.tab-filtro-cat').removeClass('active').attr('aria-selected', 'false');
        $(this).addClass('active').attr('aria-selected', 'true');

        // Leer la categoría que le pusimos en el HTML (data-categoria)
        let categoria = $(this).data('categoria');

        // Guardar el estado para cuando recarguen o editen la tabla
        window.pestanaActivaCotizaciones = categoria;

        // Mandar la orden a DataTables
        aplicarFiltroCategoria(categoria);
    });

    // 3. Función auxiliar para disparar el filtro en DataTables
    function aplicarFiltroCategoria(categoria) {
        let $tablaDT = $('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();

        // ✨ Primero, limpiamos AMBAS columnas (Categoría Oculta y Estatus)
        $tablaDT.column(4).search('');
        $tablaDT.column(3).search('');

        if (categoria === 'TODOS') {
            // Si eligió TODOS, y hay un filtro de estatus global arriba, lo respetamos
            let estatusGlobal = $('#filtro_estatus_tabla').val();
            if (estatusGlobal) {
                $tablaDT.column(3).search('^\\s*' + estatusGlobal, true, false);
            }
            $tablaDT.draw();

        } else if (categoria === 'CANCELADAS') {
            $('#filtro_estatus_tabla').val('No autorizada');
            // ✨ LÓGICA NUEVA: Filtramos la columna 3 (Estatus) buscando "No autorizada"
            $tablaDT.column(3).search('^\\s*No autorizada', true, false).draw();
        } else {
            // Lógica original: Filtramos por NUEVO o USADO en la Columna 4
            let regex = '^\\s*' + categoria + '\\s*$';
            $tablaDT.column(4).search(regex, true, false);

            // Y respetamos el estatus global de arriba si lo hubiera
            let estatusGlobal = $('#filtro_estatus_tabla').val();
            if (estatusGlobal) {
                $tablaDT.column(3).search('^\\s*' + estatusGlobal, true, false);
            }
            $tablaDT.draw();
        }
    }

    // >>>============================================== 
    // >>> MOTOR DE EXPORTACIÓN INTELIGENTE (.XLS BIFF8 VIA JSON)
    // >>>============================================== 
    let excelExportParams_TMP = {};
    let exportandoExcel = false;

    $(document).off('click', '.btn-exportar-filtrado').on('click', '.btn-exportar-filtrado', function (e) {
        e.preventDefault();

        // 🛡️ ZERO TRUST FRONTEND: Abortar si es un cliente B2B
        if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL === true) {
            alert("No tienes los privilegios necesarios para exportar reportes.");
            return false;
        }

        if (exportandoExcel) {
            return false;
        }

        let tipo = $(this).attr('data-tipo') || $(this).data('tipo');
        let scope = $(this).attr('data-scope') || $(this).data('scope') || 'todas';
        let estatus = $('#filtro_estatus_tabla').val() || '';
        let f_inicio = window.filtroFechaInicio || '';
        let f_fin = window.filtroFechaFin || '';
        let categoria = (window.pestanaActivaCotizaciones === 'TODOS' || window.pestanaActivaCotizaciones === 'CANCELADAS') ? '' : window.pestanaActivaCotizaciones;

        let $tablaDT = $('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();
        let busqueda = $tablaDT.search() || '';

        excelExportParams_TMP = {
            tipo: tipo,
            scope: scope,
            estatus: estatus,
            f_inicio: f_inicio,
            f_fin: f_fin,
            categoria: categoria,
            busqueda: busqueda
        };

        if (tipo === 'laboratorio') {
            $('#modalSelectLaboratorioExcel').modal('show');
        } else {
            descargarReporteExcel(null);
        }
    });

    $(document).off('click', '.btn-confirmar-lab-excel').on('click', '.btn-confirmar-lab-excel', function () {
        let labElegido = $(this).data('lab');
        $('#modalSelectLaboratorioExcel').modal('hide');
        descargarReporteExcel(labElegido);
    });

    function descargarReporteExcel(laboratorio) {
        if (typeof XLSX === 'undefined') {
            alert("No se pudo cargar el componente de Excel (SheetJS). Verifica tu conexión a internet y recarga la página.");
            return;
        }

        let p = excelExportParams_TMP;
        let queryParams = {
            formato: 'json',
            tipo: p.tipo,
            scope: p.scope,
            estatus: p.estatus,
            fecha_inicio: p.f_inicio,
            fecha_fin: p.f_fin,
            pedido_inicio: window.filtroPedidoInicio || '',
            pedido_fin: window.filtroPedidoFin || '',
            categoria: p.categoria,
            search: p.busqueda
        };

        if (laboratorio !== null) {
            queryParams.laboratorio = laboratorio;
        }

        exportandoExcel = true;

        $.ajax({
            url: 'api/api_exportar_excel.php',
            method: 'GET',
            data: queryParams,
            dataType: 'json',
            cache: false,
            success: function (res) {
                if (!res || res.status !== 'success' || !Array.isArray(res.rows)) {
                    alert("Error: " + (res && res.message ? res.message : "No se pudieron obtener los datos del reporte."));
                    return;
                }

                if (res.totalRows === 0) {
                    alert("No hay cotizaciones que coincidan con los filtros seleccionados para exportar.");
                    return;
                }

                try {
                    const ws = XLSX.utils.aoa_to_sheet(res.rows);

                    // Aplicar formato moneda ($#,##0.00) conservando el valor numérico puro en Excel/Aspel SAE
                    if (ws['!ref'] && Array.isArray(res.currencyCols) && res.currencyCols.length > 0) {
                        const rango = XLSX.utils.decode_range(ws['!ref']);
                        for (let R = 1; R <= rango.e.r; ++R) {
                            res.currencyCols.forEach(function (C) {
                                const refCelda = XLSX.utils.encode_cell({ r: R, c: C });
                                const celda = ws[refCelda];
                                if (celda && celda.t === 'n') {
                                    celda.z = '$#,##0.00';
                                }
                            });
                        }
                    }

                    if (Array.isArray(res.colWidths) && res.colWidths.length > 0) {
                        ws['!cols'] = res.colWidths;
                    }

                    const wb = XLSX.utils.book_new();
                    XLSX.utils.book_append_sheet(wb, ws, res.sheetName || 'Reporte');

                    // bookType: 'biff8' genera un .xls binario real (Excel 97-2003) compatible con Aspel SAE
                    XLSX.writeFile(wb, res.filename || 'Reporte_LAN.xls', { bookType: 'biff8' });
                } catch (err) {
                    console.error('Error al construir archivo XLS:', err);
                    alert("Ocurrió un error al generar el archivo .xls en el navegador.");
                }
            },
            error: function (xhr) {
                let msg = "Error al consultar el servidor para generar el reporte.";
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    msg = xhr.responseJSON.message;
                }
                alert(msg);
            },
            complete: function () {
                exportandoExcel = false;
            }
        });
    }

    // >>>============================================== 
    // >>> MOTOR AVANZADO DE RANGOS DE FECHA, FOLIO Y ESTATUS
    // >>>============================================== 

    // 1. Variables globales para retener el filtro
    window.filtroFechaInicio = '';
    window.filtroFechaFin = '';
    window.filtroPedidoInicio = '';
    window.filtroPedidoFin = '';

    // 2. Lógica interactiva del Menú Dropdown
    function toggleFechas() {
        let tipo = $('input[name="tipo_filtro_fecha"]:checked').val();

        // Bloqueamos todos por defecto
        $('#fecha_inicio_filtro, #fecha_fin_filtro').prop('disabled', true).removeClass('bg-white').addClass('bg-light border-0').css({ 'cursor': 'not-allowed', 'color': '#6c757d', 'border': 'none' });
        $('#input_mes_filtro').prop('disabled', true).removeClass('shadow-sm').addClass('bg-light border-0').css({ 'cursor': 'not-allowed', 'color': '#6c757d', 'border': 'none' });
        $('#pedido_inicio_filtro, #pedido_fin_filtro').prop('disabled', true).removeClass('bg-white').addClass('bg-light border-0').css({ 'cursor': 'not-allowed', 'color': '#6c757d', 'border': 'none' });

        // Activamos solo el seleccionado
        if (tipo === 'rango') {
            $('#fecha_inicio_filtro, #fecha_fin_filtro').prop('disabled', false).removeClass('bg-light border-0').css({ 'cursor': 'pointer', 'color': '#0d6efd', 'border': '1px solid #0d6efd' });
        } else if (tipo === 'mes') {
            $('#input_mes_filtro').prop('disabled', false).removeClass('bg-light border-0').addClass('shadow-sm').css({ 'cursor': 'pointer', 'color': '#495057', 'border': '1px solid #ced4da' });
        } else if (tipo === 'pedido') {
            $('#pedido_inicio_filtro, #pedido_fin_filtro').prop('disabled', false).removeClass('bg-light border-0').css({ 'cursor': 'text', 'color': '#0d6efd', 'border': '1px solid #0d6efd' });
        }
    }

    $('input[name="tipo_filtro_fecha"]').on('change', toggleFechas);
    toggleFechas();

    // FIX UX MÓVIL: Prevenir que el clic en los inputs nativos cierre el Dropdown de Bootstrap
    $('#fecha_inicio_filtro, #fecha_fin_filtro, #input_mes_filtro, #pedido_inicio_filtro, #pedido_fin_filtro').on('click touchstart', function (e) {
        e.stopPropagation();
    });

    let hoyDate = new Date();
    let mesActualFormato = hoyDate.getFullYear() + '-' + String(hoyDate.getMonth() + 1).padStart(2, '0');
    $('#input_mes_filtro').val(mesActualFormato);

    // Helper seguro para cerrar el dropdown de periodo en Bootstrap 5
    function cerrarDropdownPeriodo() {
        const btnEl = document.getElementById('btnFiltroPeriodo');
        if (!btnEl) return;

        if (typeof bootstrap !== 'undefined' && bootstrap.Dropdown) {
            bootstrap.Dropdown.getOrCreateInstance(btnEl).hide();
        } else if (typeof $.fn.dropdown === 'function') {
            $(btnEl).dropdown('hide');
        } else {
            $(btnEl).removeClass('show').attr('aria-expanded', 'false');$(btnEl).next('.dropdown-menu').removeClass('show');
        }
    }

    $('#btn_cancelar_periodo').off('click').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        cerrarDropdownPeriodo();
    });

    // NUEVA FUNCIÓN: LIMPIAR FILTRO
    $('#btn_limpiar_periodo').off('click').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();

        window.filtroFechaInicio = '';
        window.filtroFechaFin = '';
        window.filtroPedidoInicio = '';
        window.filtroPedidoFin = '';

        $('#pedido_inicio_filtro').val('');
        $('#pedido_fin_filtro').val('');
        $('#fecha_inicio_filtro').val('');
        $('#fecha_fin_filtro').val('');

        let hoyDate = new Date();
        let mesActualFormato = hoyDate.getFullYear() + '-' + String(hoyDate.getMonth() + 1).padStart(2, '0');
        $('#input_mes_filtro').val(mesActualFormato);

        $('#radio_mes').prop('checked', true);
        toggleFechas();

        $('#texto_periodo').text('Periodo: Todos');

        let $tablaDT =$('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();
        $tablaDT.draw();

        cerrarDropdownPeriodo();
    });

    // APLICAR FILTRO SELECCIONADO (Mes, Rango de Fechas o Rango de Pedidos)
    $('#btn_aceptar_periodo').off('click').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();

        let tipo = $('input[name="tipo_filtro_fecha"]:checked').val();
        let textoFiltro = 'Periodo: Todos';

        window.filtroFechaInicio = '';
        window.filtroFechaFin = '';
        window.filtroPedidoInicio = '';
        window.filtroPedidoFin = '';

        if (tipo === 'mes') {
            let valMes = $('#input_mes_filtro').val();

            if (valMes) {
                let parts = valMes.split('-');
                let y = parseInt(parts[0], 10);
                let m = parseInt(parts[1], 10);

                window.filtroFechaInicio = `${y}-${String(m).padStart(2, '0')}-01`;

                let ultimoDia = new Date(y, m, 0).getDate();
                window.filtroFechaFin = `${y}-${String(m).padStart(2, '0')}-${ultimoDia}`;

                let dateObj = new Date(y, m - 1, 1);
                let mesTexto = dateObj.toLocaleString('es-ES', { month: 'short' }).toUpperCase();
                textoFiltro = `MES: ${mesTexto} ${y}`;
            }
        } else if (tipo === 'rango') {
            let inicio = $('#fecha_inicio_filtro').val();
            let fin = $('#fecha_fin_filtro').val();

            if (inicio && fin) {
                if (inicio > fin) {
                    alert("La fecha de inicio no puede ser mayor a la fecha final.");
                    return;
                }
                window.filtroFechaInicio = inicio;
                window.filtroFechaFin = fin;

                let iniArr = inicio.split('-');
                let finArr = fin.split('-');
                textoFiltro = `RANGO: ${iniArr[2]}/${iniArr[1]}/${iniArr[0].slice(2)} AL ${finArr[2]}/${finArr[1]}/${finArr[0].slice(2)}`;
            } else {
                alert("Por favor selecciona ambas fechas.");
                return;
            }
        } else if (tipo === 'pedido') {
            let p_inicio_raw = $('#pedido_inicio_filtro').val().trim().toUpperCase();
            let p_fin_raw = $('#pedido_fin_filtro').val().trim().toUpperCase();

            if (p_inicio_raw !== '' && p_fin_raw !== '') {
                let num_inicio = parseInt(p_inicio_raw.replace(/[^0-9]/g, ''), 10);
                let num_fin = parseInt(p_fin_raw.replace(/[^0-9]/g, ''), 10);

                if (num_inicio > num_fin) {
                    alert("El folio inicial no puede ser mayor al final.");
                    return;
                }

                window.filtroPedidoInicio = p_inicio_raw;
                window.filtroPedidoFin = p_fin_raw;
                textoFiltro = `FOLIOS: ${p_inicio_raw} AL ${p_fin_raw}`;
            } else {
                alert("Por favor ingresa ambos folios (Ej. 10-N a 20-N).");
                return;
            }
        }

        $('#texto_periodo').text(textoFiltro);

        let $tablaDT =$('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();
        $tablaDT.draw();

        cerrarDropdownPeriodo();
    });
    /* $('#btn_cancelar_periodo').on('click', function () {
        $('#btnFiltroPeriodo').dropdown('toggle'); // Cierra el menú
    });

    // LIMPIAR FILTRO
    $('#btn_limpiar_periodo').on('click', function () {
        window.filtroFechaInicio = '';
        window.filtroFechaFin = '';
        window.filtroPedidoInicio = '';
        window.filtroPedidoFin = '';

        $('#pedido_inicio_filtro').val('');
        $('#pedido_fin_filtro').val('');
        $('#fecha_inicio_filtro').val('');
        $('#fecha_fin_filtro').val('');
        * $('#texto_periodo').text('Periodo: Todos');
        $('#btnFiltroPeriodo').dropdown('toggle'); *

        // 3. Restauramos el mes por defecto (Mes actual)
        let hoyDate = new Date();
        let mesActualFormato = hoyDate.getFullYear() + '-' + String(hoyDate.getMonth() + 1).padStart(2, '0');
        $('#input_mes_filtro').val(mesActualFormato);

        // 4. Regresamos la selección al Radio Button principal y bloqueamos el resto
        $('#radio_mes').prop('checked', true);
        toggleFechas();

        // 5. Restauramos textos y cerramos el menú
        $('#texto_periodo').text('Periodo: Todos');
        $('#btnFiltroPeriodo').dropdown('toggle');

        let $tablaDT = $('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();
        $tablaDT.draw();
    });

    $('#btn_aceptar_periodo').on('click', function () {
        let tipo = $('input[name="tipo_filtro_fecha"]:checked').val();
        let textoFiltro = 'Periodo: Todos';

        // Reseteamos las variables globales antes de evaluar
        window.filtroFechaInicio = '';
        window.filtroFechaFin = '';
        window.filtroPedidoInicio = '';
        window.filtroPedidoFin = '';

        if (tipo === 'mes') {
            let valMes = $('#input_mes_filtro').val();

            if (valMes) {
                let parts = valMes.split('-');
                let y = parseInt(parts[0], 10);
                let m = parseInt(parts[1], 10);

                window.filtroFechaInicio = `${y}-${String(m).padStart(2, '0')}-01`;

                let ultimoDia = new Date(y, m, 0).getDate();
                window.filtroFechaFin = `${y}-${String(m).padStart(2, '0')}-${ultimoDia}`;

                let dateObj = new Date(y, m - 1, 1);
                let mesTexto = dateObj.toLocaleString('es-ES', { month: 'short' }).toUpperCase();
                textoFiltro = `MES: ${mesTexto} ${y}`;
            }
        }
        // ✨ AQUÍ ESTÁ LA CORRECCIÓN: Reactivamos la lógica para 'rango' de fechas
        else if (tipo === 'rango') {
            let inicio = $('#fecha_inicio_filtro').val();
            let fin = $('#fecha_fin_filtro').val();

            if (inicio && fin) {
                if (inicio > fin) {
                    alert("La fecha de inicio no puede ser mayor a la fecha final.");
                    return;
                }
                window.filtroFechaInicio = inicio;
                window.filtroFechaFin = fin;

                let iniArr = inicio.split('-');
                let finArr = fin.split('-');
                textoFiltro = `RANGO: ${iniArr[2]}/${iniArr[1]}/${iniArr[0].slice(2)} AL ${finArr[2]}/${finArr[1]}/${finArr[0].slice(2)}`;
            } else {
                alert("Por favor selecciona ambas fechas.");
                return;
            }
        }
        // Lógica para 'pedido' (Folios)
        * else if (tipo === 'pedido') {
            let p_inicio = parseInt($('#pedido_inicio_filtro').val(), 10);
            let p_fin = parseInt($('#pedido_fin_filtro').val(), 10);

            if (p_inicio && p_fin) {
                if (p_inicio > p_fin) {
                    alert("El folio inicial no puede ser mayor al final.");
                    return;
                }
                window.filtroPedidoInicio = p_inicio;
                window.filtroPedidoFin = p_fin;
                textoFiltro = `FOLIOS: ${p_inicio} AL ${p_fin}`;
            } else {
                alert("Por favor ingresa ambos folios (números).");
                return;
            }
        } *
        else if (tipo === 'pedido') {
            let p_inicio_raw = $('#pedido_inicio_filtro').val().trim().toUpperCase();
            let p_fin_raw = $('#pedido_fin_filtro').val().trim().toUpperCase();

            if (p_inicio_raw !== '' && p_fin_raw !== '') {
                // Extraemos solo el número para validar que el rango lógico sea correcto (Ej: 10 no debe ser mayor a 20)
                let num_inicio = parseInt(p_inicio_raw.replace(/[^0-9]/g, ''), 10);
                let num_fin = parseInt(p_fin_raw.replace(/[^0-9]/g, ''), 10);

                if (num_inicio > num_fin) {
                    alert("El folio inicial no puede ser mayor al final.");
                    return;
                }
                
                window.filtroPedidoInicio = p_inicio_raw;
                window.filtroPedidoFin = p_fin_raw;
                textoFiltro = `FOLIOS: ${p_inicio_raw} AL ${p_fin_raw}`;
            } else {
                alert("Por favor ingresa ambos folios (Ej. 10-N a 20-N).");
                return;
            }
        }

        // Actualizamos el botón visual y cerramos el menú
        $('#texto_periodo').text(textoFiltro);
        $('#btnFiltroPeriodo').dropdown('toggle');

        // Disparamos la recarga de DataTables
        let $tablaDT = $('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();
        $tablaDT.draw();
    }); */

    // Extensión de Búsqueda Personalizada en DataTables
    $.fn.dataTable.ext.search.push(
        function (settings, data, dataIndex) {
            
            // 1. Filtrar por Rango de Fechas o Mes
            if (window.filtroFechaInicio && window.filtroFechaFin) {
                // Capturamos la fecha (que está en la columna oculta índice 5)
                let fechaFilaStr = data[5] ? data[5].trim() : '';
                if (!fechaFilaStr) return true;

                // Solo comparamos la parte de la fecha YYYY-MM-DD
                let soloFecha = fechaFilaStr.substring(0, 10);

                if (soloFecha < window.filtroFechaInicio || soloFecha > window.filtroFechaFin) {
                    return false;
                }
            }

            // 2. Filtrar por Rango de Folios (Pedidos con Sufijo N o U)
            if (window.filtroPedidoInicio !== '' && window.filtroPedidoFin !== '') {
                let celdaFolio = data[0] || ""; 
                
                // Paso A: Quitamos cualquier etiqueta HTML
                let textoPlano = celdaFolio.replace(/<[^>]*>?/gm, '').trim(); 
                
                // Paso B: Tomamos SOLO la primera palabra (ej: "00062-N") ignorando la fecha inferior
                let bloqueFolio = textoPlano.split(/\s+/)[0]; 
                
                // Extraemos número y posible sufijo (-N o -U)
                let matchRegex = /(?:TEMP-)?([0-9]+)(-[a-zA-Z]+)?/.exec(bloqueFolio);

                if (!matchRegex || !matchRegex[1]) return true;

                let folioEntero = parseInt(matchRegex[1], 10);
                let sufijoFila = matchRegex[2] ? matchRegex[2].toUpperCase() : ''; 

                // Procesamos los valores que el usuario escribió en el filtro
                let numFiltroInicio = parseInt(String(window.filtroPedidoInicio).replace(/[^0-9]/g, ''), 10);
                let sufFiltroInicio = String(window.filtroPedidoInicio).replace(/[0-9]/g, '').toUpperCase(); 
                
                if (sufFiltroInicio !== '' && !sufFiltroInicio.startsWith('-')) {
                    sufFiltroInicio = '-' + sufFiltroInicio;
                }

                let numFiltroFin = parseInt(String(window.filtroPedidoFin).replace(/[^0-9]/g, ''), 10);

                // 1. Validamos que esté dentro del rango numérico
                if (folioEntero < numFiltroInicio || folioEntero > numFiltroFin) {
                    return false;
                }

                // 2. Validamos el sufijo si el usuario lo especificó
                if (sufFiltroInicio !== '') {
                    if (sufijoFila !== sufFiltroInicio) {
                        return false;
                    }
                }
            }
            return true;
        }
    );

    // Estatus
    $(document).off('change', '#filtro_estatus_tabla').on('change', '#filtro_estatus_tabla', function () {
        let valor = $(this).val();
        let $tablaDT = $('#tableMisCotizaciones').length ? $('#tableMisCotizaciones').DataTable() : $('#tableAllCotizaciones').DataTable();

        if (window.pestanaActivaCotizaciones === 'CANCELADAS' && valor !== 'No autorizada') {
            window.pestanaActivaCotizaciones = 'TODOS';
            $('.tab-filtro-cat').removeClass('active').attr('aria-selected', 'false');
            $(`.tab-filtro-cat[data-categoria="TODOS"]`).addClass('active').attr('aria-selected', 'true');
            $tablaDT.column(4).search('');
        }

        if (valor) {
            $tablaDT.column(3).search('^\\s*' + valor, true, false).draw();
            if (valor === 'No autorizada' && window.pestanaActivaCotizaciones !== 'CANCELADAS') {
                window.pestanaActivaCotizaciones = 'CANCELADAS';
                $('.tab-filtro-cat').removeClass('active').attr('aria-selected', 'false');
                $(`.tab-filtro-cat[data-categoria="CANCELADAS"]`).addClass('active').attr('aria-selected', 'true');
                $tablaDT.column(4).search('');
            }
        } else {
            $tablaDT.column(3).search('', true, false).draw();
        }
    });

    // >>>============================================== 
    // >>>  VISOR RÁPIDO DE DIRECCIONES SEPARADAS (MODAL)
    // >>>============================================== 
    $(document).on('click', '.btn-ver-sucursal, .btn-ver-envio', function(e) {
        e.preventDefault();
        let id_cot = $(this).data('id');
        let folio = $(this).data('folio');
        let tipoVista = $(this).hasClass('btn-ver-sucursal') ? 'sucursal' : 'envio';

        // Títulos dinámicos según el botón presionado
        let tituloIcono = tipoVista === 'sucursal' ? 'feather-home text-warning' : 'feather-navigation text-success';
        let tituloTexto = tipoVista === 'sucursal' ? 'Dirección de Sucursal' : 'Dirección de Envío';
        
        $('#ver_dir_folio').text('#' + folio);
        $('#contenido_ver_direcciones').html(`
            <div class="text-center py-4">
                <span class="spinner-border text-primary"></span>
                <p class="mt-2 text-muted fw-bold">Cargando información...</p>
            </div>
        `);
        
        // Ajustamos el título del modal dinámicamente
        $('#modalVerDirecciones .modal-title').html(`<i class="${tituloIcono} me-2"></i>${tituloTexto} <span id="ver_dir_folio" class="badge bg-white text-primary ms-2 shadow-sm">#${folio}</span>`);

        $('#modalVerDirecciones').modal('show');

        $.ajax({
            url: 'api/api_finalizar_venta.php?action=get&id_cotizacion=' + id_cot,
            method: 'GET',
            dataType: 'json',
            success: function(res) {
                if(res.status === 'success' && res.data) {
                    let d = res.data;
                    let html = '';

                    /* if(!d.fiscal || !d.fiscal.calle_numero_fiscal) {
                        html = `
                            <div class="alert alert-warning border-0 border-start border-5 border-warning shadow-sm">
                                <i class="feather-info me-2 text-warning fs-5 align-middle"></i>
                                <span class="fw-bold text-dark">Aún no se han enlazado direcciones para esta cotización.</span>
                                <br><small class="text-muted ms-4">Haz clic en el ícono del "Mapa" para configurarlas.</small>
                            </div>
                        `;
                    } */ 
                   let tieneDireccionesAsignadas = Array.isArray(d.detalles) && d.detalles.some(eq =>
                        (eq.c_calle && String(eq.c_calle).trim() !== '') ||
                        (eq.e_calle && String(eq.e_calle).trim() !== '')
                    );

                    if (!tieneDireccionesAsignadas) {
                        html = `
                            <div class="alert alert-warning border-0 border-start border-5 border-warning shadow-sm">
                                <i class="feather-info me-2 text-warning fs-5 align-middle"></i>
                                <span class="fw-bold text-dark">Aún no se han enlazado direcciones para esta cotización.</span>
                                <br><small class="text-muted ms-4">Haz clic en el ícono del "Mapa" para configurarlas.</small>
                            </div>
                        `;
                    }else {
                        // Flujo Sucursal Única vs Multisucursal
                        if (d.es_multisucursal === false) {
                            let eq = d.detalles[0] || {};
                            
                            if (tipoVista === 'sucursal') {
                                let c_calle = eq.c_calle ? `${eq.c_calle}, Col. ${eq.c_colonia || ''}, ${eq.c_municipio || ''}, ${eq.c_estado || ''}. CP: ${eq.c_cp || ''}` : '<span class="text-danger fw-bold">No asignada</span>';
                                html += `
                                    <div class="card border-warning shadow-sm mb-0">
                                        <div class="card-header bg-soft-warning text-warning fw-bold py-2"><i class="feather-award me-2"></i>Sucursal</div>
                                        <div class="card-body py-3 px-4 fs-13 text-dark bg-white">${c_calle}</div>
                                    </div>
                                `;
                            } else {
                                let e_calle = eq.e_calle ? `${eq.e_calle}, Col. ${eq.e_colonia || ''}, ${eq.e_municipio || ''}, ${eq.e_estado || ''}. CP: ${eq.e_cp || ''}` : '<span class="text-danger fw-bold">No asignada</span>';
                                html += `
                                    <div class="card border-success shadow-sm mb-0">
                                        <div class="card-header bg-soft-success text-success fw-bold py-2"><i class="feather-truck me-2"></i>Envío</div>
                                        <div class="card-body py-3 px-4 fs-13 text-dark bg-white">${e_calle}</div>
                                    </div>
                                `;
                            }
                        } else {
                            // Multisucursal: Mostramos tabla pero ocultando la columna que no corresponde
                            let tituloDesglose = tipoVista === 'sucursal' ? 'Desglose de Multisucursal' : 'Desglose de Envíos (Multisucursal)';
                            let headerColumna = tipoVista === 'sucursal' ? 'Sucursal' : 'Envío';

                            html += `
                                <h6 class="fw-bold text-dark border-bottom border-secondary pb-2 mb-3">
                                    <i class="feather-list text-primary me-2"></i>${tituloDesglose}
                                </h6>
                                <div class="table-responsive bg-white rounded shadow-sm border border-gray-200">
                                    <table class="table table-sm table-hover mb-0 fs-12 text-dark">
                                        <thead class="bg-light text-muted text-uppercase fs-10">
                                            <tr>
                                                <th class="ps-3">Producto</th>
                                                <th>${headerColumna}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                            `;
                            
                            d.detalles.forEach(eq => {
                                let datoCelda = '';
                                if (tipoVista === 'sucursal') {
                                    datoCelda = eq.c_calle ? `${eq.c_calle}, Col. ${eq.c_colonia || ''}, ${eq.c_municipio || ''}. CP: ${eq.c_cp || ''}` : '<span class="badge bg-soft-danger text-danger">Pendiente</span>';
                                } else {
                                    datoCelda = eq.e_calle ? `${eq.e_calle}, Col. ${eq.e_colonia || ''}, ${eq.e_municipio || ''}. CP: ${eq.e_cp || ''}` : '<span class="badge bg-soft-danger text-danger">Pendiente</span>';
                                }
                                
                                html += `
                                    <tr>
                                        <td class="ps-3" style="width:40%;"><strong class="text-primary">[${eq.clave_product}]</strong><br>${eq.descripcion_product}</td>
                                        <td class="align-middle">${datoCelda}</td>
                                    </tr>
                                `;
                            });
                            
                            html += `</tbody></table></div>`;
                        }
                    }
                    $('#contenido_ver_direcciones').html(html);
                } else {
                    $('#contenido_ver_direcciones').html('<div class="alert alert-danger shadow-sm"><i class="feather-x-circle me-2"></i>Error al cargar la información.</div>');
                }
            },
            error: function() {
                $('#contenido_ver_direcciones').html('<div class="alert alert-danger shadow-sm"><i class="feather-wifi-off me-2"></i>Error de red. Intenta nuevamente.</div>');
            }
        });
    });

    // ✨ EVENTO: CAMBIAR TIPO DE SUCURSAL AL EDITAR
    $(document).on('change', 'input[name="tipo_sucursal_radio"]', function() {
        let val = $(this).val();
        isEditMultiSucursal = (val === '1');
        
        // Actualizamos el hidden input que enviamos a BD
        $('#edit_is_multisucursal').val(val);

        if (isEditMultiSucursal) {
            // Estilos
            $('#edit_radio_multi').next('label').removeClass('text-muted').addClass('text-dark');
            $('#edit_radio_unica').next('label').removeClass('text-dark').addClass('text-muted');
            
            // Comportamiento de tabla
            $('#wrapper_selector_sucursal_edit').slideUp('fast');
            $('#edit_select_sucursal').prop('required', false);
            $('.col-edit-multisucursal').show(); 
            
            // Inicializar Select2 en las filas si fueron agregadas mientras estaba oculto
            $('.select-sucursal-fila-edit').each(function() {
                if (!$(this).hasClass('select2-hidden-accessible')) {
                    $(this).select2({ theme: 'bootstrap-5', dropdownParent: $('#modalEditarCotizacion'), width: '100%', placeholder: "Selecciona Sucursal..." });
                }
            });
        } else {
            // Estilos
            $('#edit_radio_unica').next('label').removeClass('text-muted').addClass('text-dark');
            $('#edit_radio_multi').next('label').removeClass('text-dark').addClass('text-muted');
            
            // Comportamiento de tabla
            $('#wrapper_selector_sucursal_edit').slideDown('fast');
            $('#edit_select_sucursal').prop('required', true);
            $('.col-edit-multisucursal').hide(); 
        }
    });

    // >>>============================================== 
    // >>> ENVIAR COTIZACIÓN COMERCIAL (HTML -> PDF -> EMAIL)
    // >>>============================================== 
    $(document).off('click', '.btn-enviar-cot-mail').on('click', '.btn-enviar-cot-mail', function (e) {
        e.preventDefault();

        // 🛡️ ZERO TRUST FRONTEND: Bloqueo absoluto en Portal B2B
        if (typeof ES_CLIENTE_PORTAL !== 'undefined' && ES_CLIENTE_PORTAL === true) {
            return false;
        }

        let $btn = $(this);
        let id_cot = $btn.data('id');
        let folio = $btn.data('folio');
        let categoria = $btn.data('cat');

        if (!confirm(`¿Deseas generar y enviar el PDF comercial de la cotización #${folio} (Equipo ${categoria}) con su anexo Excel al solicitante?`)) {
            return;
        }

        let iconoOriginal = $btn.html();
        $btn.css('pointer-events', 'none').html('<span class="spinner-border spinner-border-sm" style="color:#4f46e5;"></span>');

        let $iframe = $('<iframe>', {
            src: `imprimir_cotizacion.php?id=${id_cot}&modo_pdf=1&_t=${Date.now()}`,
            css: {
                position: 'fixed',
                top: '0',
                left: '-10000px',
                width: '756px',
                height: '1200px',
                border: '0',
                background: '#ffffff'
            }
        }).appendTo('body');

        $iframe.one('load', function () {
            let iframeWin = this.contentWindow;

            if (!iframeWin || typeof iframeWin.generarPdfComercialBuffer !== 'function') {
                $iframe.remove();
                alert('❌ Error al inicializar la vista de la cotización para PDF.');
                $btn.css('pointer-events', '').html(iconoOriginal);
                return;
            }

            iframeWin.generarPdfComercialBuffer(folio)
                .then(function (pdfBuffer) {
                    $iframe.remove();

                    // Reconstruimos el Blob en el contexto nativo de la ventana principal
                    let pdfBlob = new Blob([pdfBuffer], { type: 'application/pdf' });
                    let formData = new FormData();
                    formData.append('action', 'enviar_cotizacion_email');
                    formData.append('id_cotizacion', id_cot);
                    formData.append('pdf_cotizacion', pdfBlob, `COTLAN_${folio}.pdf`);

                    $.ajax({
                        url: 'api/api_ver_cotizaciones.php',
                        type: 'POST',
                        data: formData,
                        processData: false,
                        contentType: false,
                        dataType: 'json',
                        success: function (res) {
                            if (res.status === 'success') {
                                alert('✅ ' + res.message);
                            } else {
                                alert('❌ Error: ' + res.message);
                            }
                        },
                        error: function (xhr) {
                            let msg = 'Error de conexión al enviar la cotización.';
                            if (xhr.responseJSON && xhr.responseJSON.message) {
                                msg = xhr.responseJSON.message;
                            }
                            alert('❌ ' + msg);
                        },
                        complete: function () {
                            $btn.css('pointer-events', '').html(iconoOriginal);
                        }
                    });
                })
                .catch(function (err) {
                    $iframe.remove();
                    console.error('Error generando PDF:', err);
                    alert('❌ No se pudo generar el PDF comercial: ' + (err && err.message ? err.message : err));
                    $btn.css('pointer-events', '').html(iconoOriginal);
                });
        });
    });
});