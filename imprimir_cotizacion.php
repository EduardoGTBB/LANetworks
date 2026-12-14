<?php

/**
 * Controlador: imprimir_cotizacion.php
 * Formato: LA NETWORKS & SMART TECHNOLOGIES - Optimizado para Bootstrap 5, Impresión Web y PDF Correo
 */
session_start();

// =========================================================================
// [CAMBIO 1] CABECERAS DE CIBERSEGURIDAD Y VALIDACIÓN ESTRICTA DE ENTRADA
// =========================================================================
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

require 'api/config.php';
require 'lib/utilidades.php';

if (!isset($_SESSION['id_user_admin']) && !isset($_SESSION['id_usuario_cliente'])) {
    header('Location: index.php');
    exit;
}

$id_cot = (int)obtener_id_get('id');
if ($id_cot <= 0) {
    http_response_code(400);
    exit('ID Inválido');
}

/**
 * Helper de sanitización contra XSS compatible con valores nulos en PHP 8+
 */
function limpiar_txt(mixed $valor): string
{
    return htmlspecialchars(trim((string)($valor ?? '')), ENT_QUOTES, 'UTF-8');
}

// 1. Datos Generales de la Cotización
$sql = "SELECT c.*, e.*, dem.calle_numero, dem.colonia, dem.localidad, dem.codigo_postal, dem.municipio, dem.estado, 
        CONCAT(usu.nombre, ' ', usu.apellido_pat, ' ', IFNULL(usu.apellido_mat, '')) as cliente, 
        CONCAT(u.admin_nombre, ' ', u.admin_apell_pat) as vendedor,
        s.id_sae, s.nombre_sucursal, s.estado as sucursal_estado,
        pz.nombre_plaza as plaza_guardada
    FROM cotizacion c
    JOIN empresa e ON c.Empresa_id = e.id_empresa
    LEFT JOIN domicilio_empresa dem ON e.id_empresa = dem.Empresa_id
    LEFT JOIN usuarios_admin u ON c.Usuario_admin_id = u.id_user_admin
    JOIN usuarios usu ON c.Usuario_empresa_id = usu.id_usuario
    LEFT JOIN sucursales s ON c.Sucursal_id = s.id_sucursal
    LEFT JOIN plazas pz ON c.Plaza_id = pz.id_plaza
    WHERE c.id_cotizacion = ?";
$stmt = $pdo->prepare($sql);
$stmt->execute([$id_cot]);
$cot = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$cot) {
    http_response_code(404);
    exit('Cotización no encontrada');
}

// Protección IDOR: Si es cliente del Portal B2B, solo puede ver cotizaciones propias
$es_cliente_b2b = isset($_SESSION['id_usuario_cliente']) && !isset($_SESSION['id_user_admin']);
if ($es_cliente_b2b && (int)$cot['Usuario_empresa_id'] !== (int)$_SESSION['id_usuario_cliente']) {
    http_response_code(403);
    exit('Acceso denegado a esta cotización');
}

$es_multisucursal = empty($cot['Sucursal_id']);
$es_modo_pdf      = isset($_GET['modo_pdf']);
$es_laboratorio   = (!$es_cliente_b2b && isset($_GET['tipo']) && $_GET['tipo'] === 'lab');

// Bandera de control: cambiar a true si en el futuro laboratorio requiere ver la fecha de autorización
$mostrar_fecha_aut_lab = false;

// 2. Detalles de la cotización con orden determinista
$sqlDet = "SELECT d.*, p.descripcion_product, p.clave_product, p.puntos_calibracion,
           pf.pf_equipo, pf.pf_calibracion,
           pp.pp_equipo, pp.pp_calibracion,
           s_dest.nombre_sucursal AS nombre_sucursal_destino,
           s_dest.estado AS estado_sucursal_destino,
           c_dir.calle_numero_cert, c_dir.entre_calle_cert, c_dir.y_calle_cert, c_dir.colonia_cert, c_dir.municipio_cert, c_dir.estado as estado_cert, c_dir.cp_cert,
           e_dir.calle_numero_envio, e_dir.entre_calle_envio, e_dir.y_calle_envio, e_dir.colonia_envio, e_dir.municipio_envio, e_dir.estado_envio, e_dir.cp_envio
           FROM detalle_cotizacion d
           JOIN productos p ON d.Product_id = p.id_product
           LEFT JOIN precios_farmacia pf ON p.id_product = pf.Producto_id
           LEFT JOIN precios_publico pp ON p.id_product = pp.Producto_id
           LEFT JOIN sucursales s_dest ON d.sucursal_destino_id = s_dest.id_sucursal
           LEFT JOIN domicilio_cert_calib c_dir ON d.id_dom_cert = c_dir.id_domicilio_cert
           LEFT JOIN domicilio_envio e_dir ON d.id_dom_envio = e_dir.id_domicilio_envio
           WHERE d.Cotizacion_id = ?
           ORDER BY d.id_detalle_cot ASC";
$stmtDet = $pdo->prepare($sqlDet);
$stmtDet->execute([$id_cot]);
$detalles = $stmtDet->fetchAll(PDO::FETCH_ASSOC);

if ($es_laboratorio) {
    $titulo_cotizacion = 'PDF LABORATORIO';
    if (isset($cot['categoria'])) {
        if ($cot['categoria'] === 'Nuevo') {
            $titulo_cotizacion = 'ORDEN DE SERVICIO DE CALIBRACION DE EQUIPO NUEVO';
        } elseif ($cot['categoria'] === 'Usado') {
            $titulo_cotizacion = 'ORDEN DE SERVICIO DE CALIBRACION DE EQUIPO USADO';
        } elseif ($cot['categoria'] === 'Calibracion') {
            $titulo_cotizacion = 'ORDEN DE SERVICIO DE CALIBRACION';
        }
    }
} else {
    $titulo_cotizacion = 'COTIZACIÓN';
    if (isset($cot['categoria'])) {
        if ($cot['categoria'] === 'Nuevo') {
            $titulo_cotizacion = 'COTIZACIÓN DE EQUIPOS NUEVOS';
        } elseif ($cot['categoria'] === 'Usado') {
            $titulo_cotizacion = 'COTIZACIÓN DE EQUIPOS USADOS';
        } elseif ($cot['categoria'] === 'Calibracion') {
            $titulo_cotizacion = 'COTIZACIÓN DE SERVICIO DE CALIBRACIÓN';
        }
    }
}

$folio_raw = !empty($cot['folio_especial']) ? (string)$cot['folio_especial'] : str_pad((string)$cot['id_cotizacion'], 5, '0', STR_PAD_LEFT);
$folio     = limpiar_txt($folio_raw);
$serie     = 'COTLAN';

$nombre_vendedor = ((int)($cot['Usuario_admin_id'] ?? 0) > 0)
    ? limpiar_txt($cot['vendedor'])
    : limpiar_txt($cot['cliente']);

$dir_cert  = null;
$dir_envio = null;

if (!$es_multisucursal && !empty($detalles)) {
    $d0 = $detalles[0];
    if (!empty(trim((string)($d0['calle_numero_cert'] ?? '')))) {
        $dir_cert = $d0;
    }
    if (!empty(trim((string)($d0['calle_numero_envio'] ?? '')))) {
        $dir_envio = $d0;
    }
}

// Consolidado único de envíos para cotizaciones multisucursal
$envios_multisucursal = [];
if ($es_multisucursal) {
    foreach ($detalles as $d) {
        if (!empty(trim((string)($d['calle_numero_envio'] ?? '')))) {
            $key_envio = trim((string)$d['calle_numero_envio']) . '|' . trim((string)($d['cp_envio'] ?? ''));
            if (!isset($envios_multisucursal[$key_envio])) {
                $calleMulti = limpiar_txt($d['calle_numero_envio']);
                if (!empty($d['entre_calle_envio']) && !empty($d['y_calle_envio'])) {
                    $calleMulti .= ' ' . limpiar_txt($d['entre_calle_envio']) . ' y ' . limpiar_txt($d['y_calle_envio']);
                } elseif (!empty($d['entre_calle_envio'])) {
                    $calleMulti .= ' ' . limpiar_txt($d['entre_calle_envio']);
                }

                $envios_multisucursal[$key_envio] = [
                    'plaza' => 'DIRECCIÓN ASIGNADA',
                    'texto' => $calleMulti . ', Col. ' . limpiar_txt($d['colonia_envio']) . ', C.P. ' . limpiar_txt($d['cp_envio']) . ', ' . limpiar_txt($d['municipio_envio']) . ', ' . limpiar_txt($d['estado_envio'])
                ];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cotización <?php echo $serie . ' ' . $folio; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">

    <!-- ===================================================================== -->
    <!-- [CAMBIO 2] ESTILOS UNIFICADOS PARA IMPRESIÓN WEB Y CAPTURA PDF CORREO -->
    <!-- ===================================================================== -->
    <style>
        body {
            font-family: 'Arial', sans-serif;
            font-size: 11px;
            color: #000;
            background: #f4f6f9;
        }

        body.es-modo-pdf {
            width: 756px !important;
            margin: 0 !important;
            padding: 0 !important;
            background: #ffffff !important;
        }

        body,
        table,
        div,
        p,
        span,
        strong,
        th,
        td {
            text-transform: uppercase !important;
        }

        .table {
            border-color: #000;
            font-size: 11px;
        }

        .table thead th {
            background-color: #00a3f0 !important;
            color: #ffffff !important;
            border-bottom: 2px solid #007bb5 !important;
            text-transform: uppercase;
            font-size: 10px;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .table-bordered th,
        .table-bordered td {
            border: 1px solid #000 !important;
        }

        .notes-box {
            border: 1px solid #000;
            padding: 10px;
            font-weight: bold;
        }

        .doc-info span {
            color: red;
            font-weight: bold;
        }

        @page {
            size: letter portrait;
            margin: 8mm;
        }

        .img-logo-lan {
            max-height: 100px !important;
        }

        .img-banner-sac {
            max-width: 320px !important;
        }

        /* Contenedor exacto de Hoja Carta (756px útiles con margen de 8mm) */
        #hoja-pdf.hoja-pdf-box,
        .pagina-pdf-carta {
            width: 756px !important;
            max-width: 756px !important;
            padding: 4px 12px 2px 12px !important;
            box-sizing: border-box !important;
            background: #ffffff !important;
            display: flex !important;
            flex-direction: column !important;
        }

        /* Vista previa en pantalla Web (simula las hojas Carta reales) *//* Vista previa en pantalla Web (simula las hojas Carta reales) */
        body:not(.es-modo-pdf) #hoja-pdf.hoja-pdf-box,
        body:not(.es-modo-pdf) .pagina-pdf-carta {
            margin: 0 auto 20px auto !important;
            min-height: 995px;
            box-shadow: 0 0 0 1px #dee2e6, 0 4px 12px rgba(0, 0, 0, 0.08);
        }

        /* En modo correo cada página mide exactamente 995px para jsPDF */
        body.es-modo-pdf #hoja-pdf.hoja-pdf-box,
        body.es-modo-pdf .pagina-pdf-carta {
            margin: 0 !important;
        }

        body.es-modo-pdf .pagina-pdf-carta {
            height: 995px !important;
            min-height: 995px !important;
            max-height: 995px !important;
            overflow: hidden !important;
        }

        .contenido-cotizacion,
        .pagina-pdf-carta .cuerpo-pagina {
            width: 100%;
            flex-shrink: 0;
        }

        /* Espaciado equilibrado de cabecera (fiel al diseño anterior) */
        .mb-4 {
            margin-bottom: 1.25rem !important;
        }

        .mb-3 {
            margin-bottom: 0.9rem !important;
        }

        .footer-system {
            margin-top: auto !important;
            margin-bottom: 0 !important;
            margin-left: 0 !important;
            margin-right: 0 !important;
            padding: 8px 0 0 0 !important;
            width: 100% !important;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        /* Compactación ligera SOLO cuando una cotización de 1 hoja rebasa por pocos píxeles */
        #hoja-pdf.ajuste-compacto-1hoja .img-logo-lan {
            max-height: 82px !important;
        }

        #hoja-pdf.ajuste-compacto-1hoja .img-banner-sac {
            max-width: 265px !important;
        }

        #hoja-pdf.ajuste-compacto-1hoja .mb-4 {
            margin-bottom: 0.75rem !important;
        }

        #hoja-pdf.ajuste-compacto-1hoja .mb-3 {
            margin-bottom: 0.5rem !important;
        }

        #hoja-pdf.ajuste-compacto-1hoja .mt-3 {
            margin-top: 0.5rem !important;
        }

        #hoja-pdf.ajuste-compacto-1hoja td.celda-desc-cot {
            padding-top: 0.25rem !important;
            padding-bottom: 0.25rem !important;
        }
        /* Reglas nativas al imprimir o guardar PDF desde el navegador Web */
        @media print {
            .no-print {
                display: none !important;
            }

            html,
            body {
                padding: 0 !important;
                margin: 0 !important;
                background: #ffffff !important;
            }

            #hoja-pdf.hoja-pdf-box,
            .pagina-pdf-carta {
                width: 100% !important;
                max-width: 100% !important;
                margin: 0 !important;
                padding: 2px 12px 0 12px !important;
                box-shadow: none !important;
                outline: none !important;
            }

            /* Cotización de 1 sola hoja en Web: empuja el SAC al fondo */
            #hoja-pdf.hoja-pdf-box.es-una-hoja {
                display: flex !important;
                flex-direction: column !important;
                min-height: 261mm !important;
            }

            /* Páginas intermedias (1 .. N-1) en cotizaciones extensas */
            .pagina-pdf-carta.es-pagina-intermedia-pdf {
                display: block !important;
                height: auto !important;
                min-height: 0 !important;
                max-height: none !important;
                overflow: visible !important;
                break-after: page !important;
                page-break-after: always !important;
            }

            /* Última página (N) en cotizaciones extensas: ancla el SAC al final de la hoja */
            .pagina-pdf-carta.es-ultima-pagina-pdf {
                display: flex !important;
                flex-direction: column !important;
                height: auto !important;
                min-height: 261mm !important;
                max-height: none !important;
                overflow: visible !important;
                break-after: auto !important;
                page-break-after: auto !important;
            }

            thead {
                display: table-header-group !important;
            }

            tr,
            .bloque-totales-sac {
                break-inside: avoid !important;
                page-break-inside: avoid !important;
            }
        }
        /* Debe ir al final de <style> para ganar en especificidad sobre #hoja-pdf.hoja-pdf-box */
        #hoja-pdf.hoja-pdf-box.oculto-por-paginador,
        .oculto-por-paginador {
            display: none !important;
        }

        @media print {
            #hoja-pdf.hoja-pdf-box.oculto-por-paginador,
            .oculto-por-paginador {
                display: none !important;
            }
        }
    </style>
</head>

<body class="<?php echo $es_modo_pdf ? 'es-modo-pdf' : ''; ?>">

    <?php if (!$es_modo_pdf): ?>
        <div id="barra-acciones-web" class="no-print" style="max-width: 756px; margin: 16px auto 12px auto; text-align: right;">
            <button type="button" onclick="imprimirCotizacionWeb();" class="btn btn-primary btn-sm me-2">🖨️ Imprimir / Guardar PDF</button>
            <button type="button" onclick="window.close();" class="btn btn-secondary btn-sm">Cerrar</button>
        </div>
    <?php endif; ?>

    <div id="hoja-pdf" class="hoja-pdf-box">
        <div class="contenido-cotizacion">

            <!-- ============================================================= -->
            <!-- [CAMBIO 3] CABECERA AGRUPADA Y DIRECCIÓN FISCAL CONDICIONAL   -->
            <!-- ============================================================= -->
            <div id="bloque-cabecera-cot">
                <?php if ($cot['division'] == 'LA NETWORKS & SMART TECHNOLOGIES'): ?>
                    <div class="row align-items-center mb-3">
                        <div class="col-2 text-start">
                            <img src="assets/images/logo-lan.png" alt="Logo LAN" class="img-fluid img-logo-lan">
                        </div>

                        <div class="col-9 text-center">
                            <h4 class="fw-bold m-0" style="font-size: 18px; color:#00a3f0;">LA NETWORKS & SMART TECHNOLOGIES, SA DE CV</h4>
                            <p class="fst-italic m-0 small" style="font-size: 10px;">Lab's and LAN's Systems for your Networks...</p>
                            <div class="small mt-1" style="font-size: 9px; line-height: 1.3;">
                                <strong>Régimen Fiscal: (601) General de Ley Personas Morales</strong><br>
                                <strong>R.F.C: N&S060721MU8</strong><br>
                                CERRADA SUR 16 A, No. 31 BIS CASA C, Col. AGRICOLA ORIENTAL, C.P.: 08500, IZTACALCO, CIUDAD DE MEXICO, MEXICO
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="row align-items-center mb-3">
                        <div class="col-2 text-start">
                            <img src="assets/images/logo-lan.png" alt="Logo LAN" class="img-fluid img-logo-lan">
                        </div>

                        <div class="col-9 text-center">
                            <h4 class="fw-bold m-0" style="font-size: 18px; color:#00a3f0;">LA NETWORKS ANALITICAL, SA DE CV</h4>
                            <p class="fst-italic m-0 small" style="font-size: 10px;">Analitical for a better life...</p>
                            <div class="small mt-1" style="font-size: 9px; line-height: 1.3;">
                                <strong>Régimen Fiscal: (601) General de Ley Personas Morales</strong><br>
                                <strong>R.F.C: ST&050309MYA</strong><br>
                                LAGO ALBERTO NO. 416, COL. ANAHUAC II SECCION, C.P. 11320, MIGUEL HIDALGO,
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="row mb-4">
                    <div class="col-6">
                        <p class="m-0" style="font-size:16px; color:#00a3f0;"><strong><?php echo limpiar_txt($titulo_cotizacion); ?></strong></p>
                        <div class="mt-2 mb-2">
                            <span style="display: inline-block; border: 2px solid #343a40; color: #212529; background-color: #f8f9fa; padding: 4px 12px; border-radius: 4px; font-size: 16px; font-weight: 900; letter-spacing: 0.5px; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                SERIE: <?php echo $serie; ?>  |  FOLIO: <?php echo $folio; ?>
                            </span>
                        </div>
                        <p class="m-0"><strong>Fecha de elaboración:</strong> <?php echo date('d/m/Y', strtotime((string)$cot['fecha_cot'])); ?></p>

                        <?php if (!$es_laboratorio): ?>
                            <p class="m-0"><strong>Fecha de vencimiento:</strong> <?php echo date('d/m/Y', strtotime((string)$cot['fecha_cot'] . ' + 30 days')); ?></p>
                        <?php endif; ?>

                        <?php if (!empty($cot['fecha_autorizacion']) && (!$es_laboratorio || $mostrar_fecha_aut_lab)): ?>
                            <p class="m-0" style="color: #198754;">
                                <strong>Fecha de autorización:</strong> <?php echo date('d/m/Y', strtotime((string)$cot['fecha_autorizacion'])); ?>
                            </p>
                        <?php endif; ?>
                        <p class="m-0"><strong>Moneda:</strong> Pesos</p>
                    </div>

                    <div class="col-6 text-end">
                        <?php
                        $plaza_completa = !empty($cot['plaza_guardada'])
                            ? mb_strtoupper(limpiar_txt($cot['plaza_guardada']), 'UTF-8')
                            : 'SIN ESPECIFICAR';

                        $suc_global_crudo = trim((string)($cot['nombre_sucursal'] ?? ''));
                        if ($es_multisucursal) {
                            $nombre_sucursal_pdf = 'MÚLTIPLES SUCURSALES';
                        } elseif ($suc_global_crudo === '-' || $suc_global_crudo === '') {
                            $nombre_sucursal_pdf = 'SIN SUCURSAL';
                        } else {
                            $nombre_sucursal_pdf = mb_strtoupper(limpiar_txt($suc_global_crudo), 'UTF-8');
                        }
                        ?>

                        <?php if (!$es_laboratorio): ?>
                            <p class="m-0"><strong>Atención a:</strong> <?php echo limpiar_txt($cot['cliente']); ?></p>
                        <?php endif; ?>

                        <p class="m-0"><strong>PLAZA:</strong> <?php echo $plaza_completa; ?></p>

                        <?php if ($es_laboratorio && !$es_multisucursal): ?>
                            <p class="m-0"><strong>SUCURSAL:</strong> <?php echo $nombre_sucursal_pdf; ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="row mb-4">
                    <div class="col-12 small" style="line-height: 1.45; font-size: 10px;">
                        <p class="m-0"><strong>Razón Social:</strong> <?php echo limpiar_txt($cot['razon_social'] ?? $cot['nombre_empresa']); ?></p>

                        <?php if (!$es_laboratorio): ?>
                            <?php if (!empty(trim((string)($cot['calle_numero'] ?? '')))): ?>
                                <p class="m-0">
                                    <strong>Dirección:</strong>
                                    Calle: <?php echo limpiar_txt($cot['calle_numero']); ?>,
                                    Col. <?php echo limpiar_txt($cot['colonia'] ?? ''); ?>,
                                    CP: <?php echo limpiar_txt($cot['codigo_postal'] ?? ''); ?>,
                                    <?php echo limpiar_txt(trim(($cot['municipio'] ?? '') . ', ' . ($cot['estado'] ?? ''), ', ')); ?>
                                </p>
                            <?php endif; ?>
                            <p class="m-0"><strong>R.F.C.</strong> <?php echo limpiar_txt($cot['rfc'] ?? ''); ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="row mb-4">
                    <?php if (!$es_multisucursal): ?>
                        <?php if ($dir_cert): ?>
                            <div class="<?php echo $es_laboratorio ? 'col-12' : 'col-6'; ?>">
                                <div style="background-color: #f4f6f9; border-left: 4px solid #00a3f0; padding: 6px 10px; border-radius: 3px; font-size: 9px; line-height: 1.3; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                    <p class="m-0" style="color: #00a3f0; font-size: 10px;"><strong>■ DIRECCIÓN DE CERTIFICADO</strong></p>
                                    <p class="m-0 mt-1">
                                        <?php
                                        $calleCert = limpiar_txt($dir_cert['calle_numero_cert']);
                                        if (!empty($dir_cert['entre_calle_cert']) && !empty($dir_cert['y_calle_cert'])) {
                                            $calleCert .= ' ' . limpiar_txt($dir_cert['entre_calle_cert']) . ' y ' . limpiar_txt($dir_cert['y_calle_cert']);
                                        } elseif (!empty($dir_cert['entre_calle_cert'])) {
                                            $calleCert .= ' ' . limpiar_txt($dir_cert['entre_calle_cert']);
                                        }
                                        echo $calleCert . ', Col. ' . limpiar_txt($dir_cert['colonia_cert']);
                                        ?><br>
                                        <strong>CP:</strong> <?php echo limpiar_txt(($dir_cert['cp_cert'] ?? '') . ', ' . ($dir_cert['municipio_cert'] ?? '') . ', ' . ($dir_cert['estado_cert'] ?? '')); ?>
                                    </p>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($dir_envio && !$es_laboratorio): ?>
                            <div class="col-6">
                                <div style="background-color: #f4f6f9; border-left: 4px solid #28a745; padding: 6px 10px; border-radius: 3px; font-size: 9px; line-height: 1.3; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                    <p class="m-0 text-success" style="font-size: 10px;"><strong>■ DIRECCIÓN DE ENVÍO</strong></p>
                                    <p class="m-0 mt-1">
                                        <?php
                                        $calleEnvio = limpiar_txt($dir_envio['calle_numero_envio']);
                                        if (!empty($dir_envio['entre_calle_envio']) && !empty($dir_envio['y_calle_envio'])) {
                                            $calleEnvio .= ' ' . limpiar_txt($dir_envio['entre_calle_envio']) . ' y ' . limpiar_txt($dir_envio['y_calle_envio']);
                                        } elseif (!empty($dir_envio['entre_calle_envio'])) {
                                            $calleEnvio .= ' ' . limpiar_txt($dir_envio['entre_calle_envio']);
                                        }
                                        echo $calleEnvio . ', Col. ' . limpiar_txt($dir_envio['colonia_envio']);
                                        ?><br>
                                        <strong>CP:</strong> <?php echo limpiar_txt(($dir_envio['cp_envio'] ?? '') . ', ' . ($dir_envio['municipio_envio'] ?? '') . ', ' . ($dir_envio['estado_envio'] ?? '')); ?>
                                    </p>
                                </div>
                            </div>
                        <?php endif; ?>

                    <?php else: ?>
                        <?php if (!empty($envios_multisucursal) && !$es_laboratorio): ?>
                            <div class="col-12">
                                <div style="background-color: #f4f6f9; border-left: 4px solid #28a745; padding: 8px 12px; border-radius: 4px; font-size: 9px; line-height: 1.4; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                    <p class="m-0 text-success" style="font-size: 10px; font-weight: bold; margin-bottom: 4px;">■ Dirección de Envío</p>
                                    <?php foreach ($envios_multisucursal as $ev): ?>
                                        <div style="margin-bottom: 3px;">
                                            📍 <strong><?php echo $ev['plaza']; ?>:</strong> <?php echo $ev['texto']; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div><!-- /#bloque-cabecera-cot -->

            <!-- ============================================================= -->
            <!-- [CAMBIO 4] TABLA AL 100% Y BLOQUES DE CIERRE IDENTIFICADOS    -->
            <!-- ============================================================= -->
            <div class="row mb-3" id="seccion-tabla-partidas">
                <div class="col-12">
                    <table class="table table-bordered table-sm align-middle mb-0" id="tabla-partidas-cot">
                        <thead class="table-light text-center">
                            <tr>
                                <th width="7%">CANTIDAD</th>
                                <th width="12%">CLAVE</th>
                                <th width="<?php echo $es_laboratorio ? '81%' : '59%'; ?>">DESCRIPCIÓN</th>
                                <?php if (!$es_laboratorio): ?>
                                    <th width="11%">P/U</th>
                                    <th width="11%">IMPORTE</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $sumatoria_equipos = 0;
                            foreach ($detalles as $d):
                                $cantidad_item = (int)$d['cantidad'];
                                $sumatoria_equipos += $cantidad_item;
                            ?>
                                <tr>
                                    <td class="text-center"><?php echo $cantidad_item; ?></td>
                                    <td class="text-center"><?php echo limpiar_txt($d['clave_product']); ?></td>

                                    <td class="text-start px-2 py-1">
                                        <div style="line-height: 1.25;">
                                            <?php echo nl2br(limpiar_txt($d['descripcion_product'])); ?>
                                        </div>

                                        <!-- ID del Equipo + Puntos de Calibración en línea horizontal -->
                                        <?php if (!empty($d['equipo_id']) || !empty($d['puntos_calibracion'])): ?>
                                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 3px;">
                                                <?php if (!empty($d['equipo_id'])): ?>
                                                    <span style="display: inline-block; background-color: #f8f9fa !important; border: 1px solid #444 !important; padding: 1px 6px; border-radius: 3px; font-size: 9px; font-weight: bold; line-height: 1.3; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                                        ID EQUIPO: <?php echo limpiar_txt($d['equipo_id']); ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if (!empty($d['puntos_calibracion'])): ?>
                                                    <span style="display: inline-block; background-color: #e6f4ea !important; color: #157347 !important; border-left: 3px solid #28a745 !important; padding: 2px 7px; border-radius: 4px; font-size: 9px; line-height: 1.3; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                                        <strong style="color: #28a745 !important; font-size: 9.5px;">◎ Ptos de calibración:</strong> <?php echo nl2br(limpiar_txt($d['puntos_calibracion'])); ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>

                                        <?php
                                        // Desgloses de Equipo + Calibración (solo comercial)
                                        if (!$es_laboratorio && isset($d['desglosar']) && $d['desglosar'] === 'Y'):
                                            $pEquipo   = ($cot['tipo_precio'] === 'Farmacia') ? (float)$d['pf_equipo'] : (float)$d['pp_equipo'];
                                            $pCalib    = ($cot['tipo_precio'] === 'Farmacia') ? (float)$d['pf_calibracion'] : (float)$d['pp_calibracion'];
                                            $pAntesIva = $pEquipo + $pCalib;

                                            if (isset($cot['categoria']) && $cot['categoria'] === 'Usado') {
                                                $pEquipo = 0.0;
                                                $pCalib  = $pAntesIva;
                                            }

                                            $tEquipo = $pEquipo * $cantidad_item;
                                            $tCalib  = $pCalib * $cantidad_item;
                                        ?>
                                            <div style="margin-top: 4px;">
                                                <?php if ($cantidad_item > 1): ?>
                                                    <span style="color: #0d6efd; font-weight: bold; font-size: 9.5px; display: block;">
                                                        Desglose Total (<?php echo $cantidad_item; ?> pz): Equipo ($<?php echo number_format($tEquipo, 2); ?>) + Calibración ($<?php echo number_format($tCalib, 2); ?>)
                                                    </span>
                                                    <span style="color: #777; font-size: 8.5px; display: block; margin-top: 1px;">
                                                        <i>* Unitario (c/u): Equipo $<?php echo number_format($pEquipo, 2); ?> + Calib. $<?php echo number_format($pCalib, 2); ?></i>
                                                    </span>
                                                <?php else: ?>
                                                    <span style="color: #0d6efd; font-weight: bold; font-size: 9.5px; display: block;">
                                                        Desglose: Equipo ($<?php echo number_format($pEquipo, 2); ?>) + Calibración ($<?php echo number_format($pCalib, 2); ?>)
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>

                                        <?php
                                        // Domicilio de certificado por partida (Multisucursal)
                                        if ($es_multisucursal && (!empty($d['calle_numero_cert']) || (!$es_laboratorio && !empty($d['calle_numero_envio'])))):
                                        ?>
                                            <div style="margin-top: 4px; padding-top: 3px; border-top: 1px dashed #ccc;">
                                                <?php if (!empty($d['calle_numero_cert'])): ?>
                                                    <?php
                                                    $suc_destino_crudo = trim((string)($d['nombre_sucursal_destino'] ?? ''));
                                                    $nombre_destino_print = ($suc_destino_crudo === '-' || $suc_destino_crudo === '')
                                                        ? 'SIN SUCURSAL'
                                                        : limpiar_txt($suc_destino_crudo);

                                                    $calleCertDetalle = limpiar_txt($d['calle_numero_cert']);
                                                    if (!empty($d['entre_calle_cert']) && !empty($d['y_calle_cert'])) {
                                                        $calleCertDetalle .= ' ' . limpiar_txt($d['entre_calle_cert']) . ' y ' . limpiar_txt($d['y_calle_cert']);
                                                    } elseif (!empty($d['entre_calle_cert'])) {
                                                        $calleCertDetalle .= ' ' . limpiar_txt($d['entre_calle_cert']);
                                                    }
                                                    ?>
                                                    <span style="font-size: 8.5px; color: #333; display: block; line-height: 1.25;">
                                                        <strong style="color: #000;">SUCURSAL (<?php echo mb_strtoupper($nombre_destino_print, 'UTF-8'); ?>) — DOMICILIO:</strong>
                                                        <?php echo $calleCertDetalle . ', Col. ' . limpiar_txt($d['colonia_cert']) . ', ' . limpiar_txt($d['municipio_cert']) . ', ' . limpiar_txt($d['estado_cert']) . ' C.P. ' . limpiar_txt($d['cp_cert']); ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <?php if (!$es_laboratorio): ?>
                                        <td class="text-end px-2"><?php echo number_format((float)$d['precio_unitario'], 2); ?></td>
                                        <td class="text-end px-2"><?php echo number_format((float)$d['precio_extendido'], 2); ?></td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>

                            <tr class="fila-resumen-piezas" style="-webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                <td class="text-center align-middle" style="background-color: #e6f7ff !important; color: #00a3f0 !important; border: 2px solid #00a3f0 !important; font-size: 13px; font-weight: 900;">
                                    <?php echo $sumatoria_equipos; ?>
                                </td>
                                <td colspan="<?php echo $es_laboratorio ? '2' : '4'; ?>" class="text-start align-middle" style="background-color: #e6f7ff !important; color: #00a3f0 !important; border: 2px solid #00a3f0 !important; font-size: 13px; font-weight: 900;">
                                    ◄ PIEZA(S) TOTALES EN ESTA COTIZACIÓN
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div id="bloque-cierre-cot">
                <?php if (!empty(trim((string)($cot['comentarios'] ?? '')))): ?>
                    <div class="row mt-2 mb-3 bloque-cierre-item">
                        <div class="col-12">
                            <div class="small text-uppercase" style="font-size: 11px; line-height: 1.4;">
                                <strong>Notas / Observaciones:</strong><br>
                                <?php echo nl2br(limpiar_txt($cot['comentarios'])); ?>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="bloque-totales-sac bloque-cierre-item">
                    <div class="row mt-3 align-items-center">
                        <?php if (!$es_laboratorio): ?>
                            <div class="col-5 ms-auto">
                                <table class="table table-bordered table-striped table-sm mb-0" style="width: 100%">
                                    <tbody>
                                        <tr>
                                            <td class="text-start fw-bold px-2">Subtotal</td>
                                            <td class="text-end px-2">$ <?php echo number_format((float)$cot['importe_total'], 2); ?></td>
                                        </tr>
                                        <tr>
                                            <td class="text-start fw-bold px-2">IVA</td>
                                            <td class="text-end px-2">$ <?php echo number_format((float)$cot['precio_iva'] - (float)$cot['importe_total'], 2); ?></td>
                                        </tr>
                                        <tr style="background-color: #00a3f0 !important; color: #ffffff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact;">
                                            <td class="text-start fw-bold px-2 border-0" style="background-color: #00a3f0 !important; color: #ffffff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact;">Total</td>
                                            <td class="text-end fw-bold px-2 border-0" style="background-color: #00a3f0 !important; color: #ffffff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact;">$ <?php echo number_format((float)$cot['precio_iva'], 2); ?></td>
                                        </tr>
                                    </tbody>
                                </table>
                                <div class="fw-bold small text-uppercase mt-1 text-start" style="font-size: 10px;">
                                    <?php
                                    $texto_letras = trim((string)NumeroALetras::convertir($cot['precio_iva']));
                                    if (!str_ends_with(strtoupper($texto_letras), 'M.N.')) {
                                        $texto_letras .= ' M.N.';
                                    }
                                    echo limpiar_txt($texto_letras);
                                    ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="mt-2">
                                <?php if ($cot['division'] == 'LA NETWORKS & SMART TECHNOLOGIES'): ?>
                                    <img src="assets/images/pdf/LAN-TECHNOLOGIES.jpeg" alt="SAC TECHNOLOGIES" class="img-fluid img-banner-sac">
                                <?php else: ?>
                                    <img src="assets/images/pdf/LAN-ANALITICAL.jpeg" alt="SAC ANALITICAL" class="img-fluid img-banner-sac">
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div><!-- /#bloque-cierre-cot -->

        </div><!-- /.contenido-cotizacion -->

        <footer id="pie-sistema-cot" class="border-top border-secondary footer-system text-center small">
            <div style="font-size: 9px; font-weight: bold; line-height: 1.35;">
                <?php if ($cot['division'] == 'LA NETWORKS & SMART TECHNOLOGIES'): ?>
                    Sistema Automatizado de Cotizaciones (SAC)<br>
                    LA Networks & Smart Technologies S.A. de C.V.
                <?php else: ?>
                    Sistema Automatizado de Cotizaciones (SAC)<br>
                    LA Networks Analitical S.A. de C.V.
                <?php endif; ?>
            </div>
        </footer>
    </div><!-- /#hoja-pdf -->

    <!-- ===================================================================== -->
    <!-- [CAMBIO 5] MOTOR UNIFICADO DE PAGINACIÓN EXACTA (WEB + CORREO)        -->
    <!-- ===================================================================== -->
    <?php if ($es_modo_pdf): ?>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js" referrerpolicy="no-referrer"></script>
    <?php endif; ?>

    <script>
        (function() {
            let promesaPaginacion = null;

            const esperarImagenes = async (raiz = document) => {
                const imgs = Array.from(raiz.querySelectorAll ? raiz.querySelectorAll('img') : document.images);
                await Promise.all(imgs.map(img => {
                    if (img.complete && img.naturalHeight !== 0) return Promise.resolve();
                    return new Promise(resolve => {
                        img.addEventListener('load', resolve, { once: true });
                        img.addEventListener('error', resolve, { once: true });
                    });
                }));
            };

            /**
             * Pagina el DOM de forma idéntica para Web (@media print) y Correo (html2pdf).
             * - Si cabe en 1 hoja: ancla el SAC al final de la hoja única.
             * - Si requiere 2+ hojas: repite el <thead> azul, evita dejar huérfana la fila
             *   de piezas totales y ancla el SAC al final de la última hoja.
             */
            window.paginarCotizacionDom = function() {
                if (promesaPaginacion) return promesaPaginacion;

                promesaPaginacion = (async function() {
                    await esperarImagenes(document);

                    const elemento = document.getElementById('hoja-pdf');
                    if (!elemento) {
                        return { modo: 'unica', elemento: document.body, paginas: [] };
                    }

                    elemento.classList.remove('es-una-hoja', 'ajuste-compacto-1hoja', 'oculto-por-paginador');
                    elemento.style.removeProperty('display');
                    elemento.style.minHeight = '0px';
                    elemento.style.height    = 'auto';
                    await new Promise(resolve => requestAnimationFrame(resolve));

                    const LIMITE_UNA_HOJA   = 982; // <= 261mm en Web y <= 995px en Correo
                    const ALTO_MAX_CUERPO   = 974; // Límite interno seguro en páginas intermedias
                    const ALTO_LIMITE_FINAL = 984; // Límite total (cuerpo + pie SAC) en última página

                    let altoNatural = Math.ceil(elemento.scrollHeight);

                    // Si rebasa 1 hoja por pocos píxeles (<= 1075px), probamos compactación suave
                    if (altoNatural > LIMITE_UNA_HOJA && altoNatural <= 1075) {
                        elemento.classList.add('ajuste-compacto-1hoja');
                        await new Promise(resolve => requestAnimationFrame(resolve));
                        altoNatural = Math.ceil(elemento.scrollHeight);

                        if (altoNatural > LIMITE_UNA_HOJA) {
                            elemento.classList.remove('ajuste-compacto-1hoja');
                            await new Promise(resolve => requestAnimationFrame(resolve));
                        }
                    }

                    // CASO A: Cabe en 1 sola hoja
                    if (altoNatural <= LIMITE_UNA_HOJA) {
                        elemento.classList.add('es-una-hoja');
                        elemento.style.minHeight = '';
                        elemento.style.height    = '';
                        return { modo: 'unica', elemento: elemento, paginas: [elemento] };
                    }

                    // CASO B: Multi-hoja (2 o más páginas)
                    const previo = document.getElementById('contenedor-paginas-pdf');
                    if (previo) previo.remove();

                    const bloqueCabecera = document.getElementById('bloque-cabecera-cot');
                    const tablaOriginal  = document.getElementById('tabla-partidas-cot');
                    const bloqueCierre   = document.getElementById('bloque-cierre-cot');
                    const pieOriginal    = document.getElementById('pie-sistema-cot');

                    const theadOriginal   = tablaOriginal ? tablaOriginal.querySelector('thead') : null;
                    const filasOriginales = tablaOriginal ? Array.from(tablaOriginal.querySelectorAll('tbody > tr')) : [];
                    const itemsCierre     = bloqueCierre ? Array.from(bloqueCierre.querySelectorAll(':scope > .bloque-cierre-item')) : [];

                    const contenedorPaginas = document.createElement('div');
                    contenedorPaginas.id = 'contenedor-paginas-pdf';
                    elemento.insertAdjacentElement('afterend', contenedorPaginas);

                    const paginasDom = [];
                    const medirAlturaCuerpo = (nodoCuerpo) => Math.max(nodoCuerpo.offsetHeight, nodoCuerpo.scrollHeight);

                    const limpiarIdsClonados = (nodo) => {
                        if (!nodo || !nodo.querySelectorAll) return nodo;
                        if (nodo.removeAttribute) nodo.removeAttribute('id');
                        nodo.querySelectorAll('[id]').forEach(el => el.removeAttribute('id'));
                        return nodo;
                    };

                    const crearNuevaPagina = (incluirTabla = true) => {
                        const pagina = document.createElement('div');
                        pagina.className = 'pagina-pdf-carta';
                        // Medimos con altura libre durante el armado para detectar desbordes reales
                        pagina.style.setProperty('height', 'auto', 'important');
                        pagina.style.setProperty('min-height', '0px', 'important');
                        pagina.style.setProperty('max-height', 'none', 'important');

                        const cuerpo = document.createElement('div');
                        cuerpo.className = 'cuerpo-pagina';
                        pagina.appendChild(cuerpo);

                        let tbody     = null;
                        let wrapTabla = null;

                        if (incluirTabla && tablaOriginal) {
                            wrapTabla = document.createElement('div');
                            wrapTabla.className = 'row mb-2';

                            const col = document.createElement('div');
                            col.className = 'col-12';

                            const tablaClon = document.createElement('table');
                            tablaClon.className = tablaOriginal.className;
                            if (theadOriginal) {
                                tablaClon.appendChild(limpiarIdsClonados(theadOriginal.cloneNode(true)));
                            }
                            tbody = document.createElement('tbody');
                            tablaClon.appendChild(tbody);

                            col.appendChild(tablaClon);
                            wrapTabla.appendChild(col);
                            cuerpo.appendChild(wrapTabla);
                        }

                        contenedorPaginas.appendChild(pagina);
                        const estadoPagina = { pagina, cuerpo, tbody, wrapTabla };
                        paginasDom.push(estadoPagina);
                        return estadoPagina;
                    };

                    // 1. Página 1: Cabecera comercial + tabla inicial
                    let actual = crearNuevaPagina(true);
                    if (bloqueCabecera) {
                        actual.cuerpo.insertBefore(limpiarIdsClonados(bloqueCabecera.cloneNode(true)), actual.wrapTabla);
                    }

                    // 2. Repartir filas <tr> completas repitiendo <thead> azul en cada página nueva
                    for (let idx = 0; idx < filasOriginales.length; idx++) {
                        const filaClon      = limpiarIdsClonados(filasOriginales[idx].cloneNode(true));
                        const esFilaResumen = filaClon.classList.contains('fila-resumen-piezas');

                        actual.tbody.appendChild(filaClon);

                        const puedeSaltar = (actual.tbody.children.length > 1) || (paginasDom.length === 1 && filaClon.offsetHeight < 920);

                        if (medirAlturaCuerpo(actual.cuerpo) > ALTO_MAX_CUERPO && puedeSaltar) {
                            actual.tbody.removeChild(filaClon);

                            // Si la fila que salta es "◄ PIEZA(S) TOTALES", se lleva consigo la última partida
                            let filaAcompanante = null;
                            if (esFilaResumen && actual.tbody.children.length >= 2) {
                                filaAcompanante = actual.tbody.lastElementChild;
                                actual.tbody.removeChild(filaAcompanante);
                            }

                            if (actual.tbody.children.length === 0 && actual.wrapTabla) {
                                actual.wrapTabla.remove();
                            }

                            actual = crearNuevaPagina(true);
                            if (filaAcompanante) {
                                actual.tbody.appendChild(filaAcompanante);
                            }
                            actual.tbody.appendChild(filaClon);
                        }
                    }

                    // 3. Agregar Notas, Totales, Imagen SAC y Pie SAC al final de la última página
                    let altoPie = 32;
                    if (pieOriginal) {
                        const pieMedicion = limpiarIdsClonados(pieOriginal.cloneNode(true));
                        actual.pagina.appendChild(pieMedicion);
                        altoPie = pieMedicion.offsetHeight || 32;
                        actual.pagina.removeChild(pieMedicion);
                    }

                    for (let j = 0; j < itemsCierre.length; j++) {
                        const bloqueClon     = limpiarIdsClonados(itemsCierre[j].cloneNode(true));
                        const esUltimoBloque = (j === itemsCierre.length - 1);
                        actual.cuerpo.appendChild(bloqueClon);

                        const limiteDisponible = esUltimoBloque
                            ? (ALTO_LIMITE_FINAL - altoPie - 10)
                            : ALTO_MAX_CUERPO;

                        if (medirAlturaCuerpo(actual.cuerpo) > limiteDisponible && actual.cuerpo.children.length > 1) {
                            actual.cuerpo.removeChild(bloqueClon);
                            actual = crearNuevaPagina(false);
                            actual.cuerpo.appendChild(bloqueClon);
                        }
                    }

                    if (pieOriginal) {
                        if (medirAlturaCuerpo(actual.cuerpo) + altoPie + 10 > ALTO_LIMITE_FINAL && actual.cuerpo.children.length > 0) {
                            actual = crearNuevaPagina(false);
                        }
                        actual.pagina.appendChild(limpiarIdsClonados(pieOriginal.cloneNode(true)));
                    }

                    // 4. Restaurar estilos de hoja Carta y etiquetar intermedias vs última página
                    paginasDom.forEach((estado, index) => {
                        estado.pagina.style.removeProperty('height');
                        estado.pagina.style.removeProperty('min-height');
                        estado.pagina.style.removeProperty('max-height');

                        if (index === paginasDom.length - 1) {
                            estado.pagina.classList.add('es-ultima-pagina-pdf');
                        } else {
                            estado.pagina.classList.add('es-pagina-intermedia-pdf');
                        }
                    });

                    elemento.classList.add('oculto-por-paginador');
                    elemento.style.setProperty('display', 'none', 'important');
                    await new Promise(resolve => requestAnimationFrame(resolve));
                    await esperarImagenes(contenedorPaginas);

                    return {
                        modo: 'multiple',
                        elemento: elemento,
                        paginas: paginasDom.map(p => p.pagina)
                    };
                })();

                return promesaPaginacion;
            };

            <?php if ($es_modo_pdf): ?>
                // =========================================================
                // FLUJO CORREO: CAPTURA CADA PÁGINA EN JSPDF
                // =========================================================
                window.generarPdfComercialBuffer = async function(folio) {
                    if (typeof window.html2pdf !== 'function') {
                        throw new Error('No se cargó la librería html2pdf desde el CDN.');
                    }

                    const resultado       = await window.paginarCotizacionDom();
                    const ALTO_PAGINA_PX  = 995;
                    const margen          = 8;

                    const opcionesPagina = {
                        margin: [margen, margen, margen, margen],
                        filename: 'COTLAN_' + String(folio).replace(/[^A-Za-z0-9_-]/g, '') + '.pdf',
                        image: { type: 'jpeg', quality: 0.98 },
                        html2canvas: {
                            scale: 2,
                            useCORS: true,
                            logging: false,
                            scrollX: 0,
                            scrollY: 0,
                            width: 756,
                            windowWidth: 756,
                            height: ALTO_PAGINA_PX,
                            windowHeight: ALTO_PAGINA_PX
                        },
                        jsPDF: { unit: 'mm', format: 'letter', orientation: 'portrait' }
                    };

                    if (window.frameElement) {
                        window.frameElement.style.height = '1000px';
                    }

                    // 1 sola hoja
                    if (resultado.modo === 'unica') {
                        const hojaUnica = resultado.elemento;
                        hojaUnica.style.minHeight = ALTO_PAGINA_PX + 'px';
                        hojaUnica.style.height    = ALTO_PAGINA_PX + 'px';
                        await new Promise(resolve => requestAnimationFrame(resolve));

                        const workerUnico = window.html2pdf().set(opcionesPagina).from(hojaUnica);
                        await workerUnico.toPdf();
                        const pdfUnico = (await workerUnico.get('pdf')) || workerUnico.prop.pdf;

                        const getTotal = () => typeof pdfUnico.getNumberOfPages === 'function'
                            ? pdfUnico.getNumberOfPages()
                            : pdfUnico.internal.getNumberOfPages();

                        while (getTotal() > 1) {
                            pdfUnico.deletePage(getTotal());
                        }
                        return pdfUnico.output('arraybuffer');
                    }

                    // 2 o más hojas
                    const hojas = resultado.paginas;
                    hojas.forEach(p => p.style.setProperty('display', 'none', 'important'));

                    hojas[0].style.setProperty('display', 'flex', 'important');
                    await new Promise(resolve => requestAnimationFrame(resolve));

                    const workerBase = window.html2pdf().set(opcionesPagina).from(hojas[0]);
                    await workerBase.toPdf();
                    const pdf = (await workerBase.get('pdf')) || workerBase.prop.pdf;

                    const contarPaginasPdf = () => typeof pdf.getNumberOfPages === 'function'
                        ? pdf.getNumberOfPages()
                        : pdf.internal.getNumberOfPages();

                    while (contarPaginasPdf() > 1) {
                        pdf.deletePage(contarPaginasPdf());
                    }

                    const innerW = pdf.internal.pageSize.getWidth() - (margen * 2);
                    const innerH = pdf.internal.pageSize.getHeight() - (margen * 2);

                    for (let k = 1; k < hojas.length; k++) {
                        hojas[k - 1].style.setProperty('display', 'none', 'important');
                        hojas[k].style.setProperty('display', 'flex', 'important');
                        await new Promise(resolve => requestAnimationFrame(resolve));

                        const workerPag = window.html2pdf().set(opcionesPagina).from(hojas[k]);
                        await workerPag.toCanvas();
                        const canvasPag = (await workerPag.get('canvas')) || workerPag.prop.canvas;

                        const imgData   = canvasPag.toDataURL('image/jpeg', 0.98);
                        const altoImgMm = Math.min(innerH, innerW * (canvasPag.height / canvasPag.width));

                        pdf.addPage();
                        pdf.addImage(imgData, 'JPEG', margen, margen, innerW, altoImgMm);
                    }

                    return pdf.output('arraybuffer');
                };
            <?php else: ?>
                // =========================================================
                // FLUJO WEB: IMPRESIÓN VECTORIAL NATIVA CON PAGINACIÓN IDÉNTICA
                // =========================================================
                window.imprimirCotizacionWeb = async function() {
                    await window.paginarCotizacionDom();
                    await new Promise(resolve => requestAnimationFrame(resolve));
                    window.print();
                };

                window.addEventListener('load', function() {
                    window.imprimirCotizacionWeb();
                });
            <?php endif; ?>
        })();
    </script>
</body>

</html>