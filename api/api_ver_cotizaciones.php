<?php

declare(strict_types=1);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['id_user_admin']) && !isset($_SESSION['id_usuario_cliente'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Acceso denegado']);
    exit;
}

require_once 'config.php';
require_once '../lib/funciones_db.php';

header('Content-Type: application/json; charset=utf-8');

try {
    /* $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $es_cliente = isset($_SESSION['id_usuario_cliente']);
    $es_cliente = isset($_SESSION['id_usuario_cliente']) && !isset($_SESSION['id_user_admin']); */

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $es_cliente = isset($_SESSION['id_usuario_cliente']) && !isset($_SESSION['id_user_admin']);
    $es_lan     = isset($_SESSION['id_user_admin']) && !$es_cliente;
    $perfil     = (string)($_SESSION['perfil'] ?? '');

    // ==========================================
    // GET: Leer lista o buscar cotización específica
    // ==========================================
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // $action = $_GET['action'] ?? 'leer';
        $action = (string)($_GET['action'] ?? 'leer');
        

        if ($action === 'leer') {
            if ($es_cliente) {
                $cliente_id = (int)$_SESSION['id_usuario_cliente'];
                echo json_encode(obtenerCotizacionesCliente($pdo, $cliente_id));
            } else {
                $admin_id = (int)$_SESSION['id_user_admin'];
                echo json_encode(obtenerCotizaciones($pdo, $admin_id));
            }
        }elseif ($action === 'leer_todas') {
            $es_admin      = ($es_lan && $perfil === 'admin');
            $tiene_permiso = false;

            if (!$es_admin && $es_lan) {
                $stmtPerm = $pdo->prepare("SELECT mp_ver_todas_cotiz FROM usuarios_admin WHERE id_user_admin = ?");
                $stmtPerm->execute([(int)$_SESSION['id_user_admin']]);
                $tiene_permiso = ($stmtPerm->fetchColumn() === 'Activado');
            }

            if ($es_admin || $tiene_permiso) {
                echo json_encode(obtenerTodasLasCotizaciones($pdo));
            } else {
                echo json_encode([]);
            }
        }elseif ($action === 'get_cotizacion') {
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'ID de cotización inválido.']);
                exit;
            }

            $cotizacion = editarCotizacionporID($pdo, $id);
            if (!$cotizacion) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Cotización no encontrada.']);
                exit;
            }

            // 🛡️ Protección IDOR: un cliente B2B solo puede consultar sus propias cotizaciones
            if ($es_cliente && (int)$cotizacion['Usuario_empresa_id'] !== (int)$_SESSION['id_usuario_cliente']) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado a esta cotización.']);
                exit;
            }

            $detalles = obtenerdetallesCotizacionID($pdo, $id);
            echo json_encode(['status' => 'success', 'cotizacion' => $cotizacion, 'detalles' => $detalles]);    
            /*  $id = (int)($_GET['id'] ?? 0);
            $cotizacion = editarCotizacionporID($pdo, $id);
            $detalles = obtenerdetallesCotizacionID($pdo, $id);
            echo json_encode(['status' => 'success', 'cotizacion' => $cotizacion, 'detalles' => $detalles]); */
        } elseif ($action === 'leer_temporales') {
            if ($es_lan && in_array($perfil, ['admin', 'oper'], true)) {
                $sql = "SELECT c.id_cotizacion, c.folio_especial, c.categoria, c.fecha_cot, c.precio_iva AS gran_total, 
                               e.razon_social, u.nombre, u.apellido_pat, ua.admin_nombre, ua.admin_apell_pat, c.estatus 
                        FROM cotizacion c
                        LEFT JOIN empresa e ON c.Empresa_id = e.id_empresa
                        LEFT JOIN usuarios u ON c.Usuario_empresa_id = u.id_usuario
                        LEFT JOIN usuarios_admin ua ON c.Usuario_admin_id = ua.id_user_admin
                        WHERE c.es_temporal = 'Y'
                        ORDER BY c.id_cotizacion DESC";

                $stmt = $pdo->prepare($sql);
                $stmt->execute();
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            } else {
                echo json_encode([]);
            }
            /* // SOLO trae las cotizaciones que tienen la bandera es_temporal = 'Y'
            if (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin' || $_SESSION['perfil'] === 'oper') {
                $sql = "SELECT c.id_cotizacion, c.folio_especial, c.categoria, c.fecha_cot, c.precio_iva AS gran_total, 
                               e.razon_social, u.nombre, u.apellido_pat, ua.admin_nombre, ua.admin_apell_pat, c.estatus 
                        FROM cotizacion c
                        LEFT JOIN empresa e ON c.Empresa_id = e.id_empresa
                        LEFT JOIN usuarios u ON c.Usuario_empresa_id = u.id_usuario
                        LEFT JOIN usuarios_admin ua ON c.Usuario_admin_id = ua.id_user_admin
                        WHERE c.es_temporal = 'Y'
                        ORDER BY c.id_cotizacion DESC";
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute();
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            } else {
                echo json_encode([]);
            } */
        }/* elseif ($action === 'leer_todas') {
            $es_admin = (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin');
            $tiene_permiso = false;
            
            if (!$es_admin && isset($_SESSION['id_user_admin'])) {
                // ✨ CAMBIO: Ahora consultamos mp_ver_todas_cotiz
                $stmtPerm = $pdo->prepare("SELECT mp_ver_todas_cotiz FROM usuarios_admin WHERE id_user_admin = ?");
                $stmtPerm->execute([$_SESSION['id_user_admin']]);
                $tiene_permiso = ($stmtPerm->fetchColumn() === 'Activado');
            }

            // 🛡️ API SEGURA: Solo devuelve datos si es admin o tiene permiso
            if ($es_admin || $tiene_permiso) {
                echo json_encode(obtenerTodasLasCotizaciones($pdo));
            } else {
                echo json_encode([]);
            }
            * if (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin') {
                echo json_encode(obtenerTodasLasCotizaciones($pdo));

            } else {
                echo json_encode([]);
            } *
        } */
        exit;
    }

    // ==========================================
    // POST: Editar, Eliminar, Logística o Cambiar Estatus
    // ==========================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string)($_POST['action'] ?? '');


        if ($action === 'editar') {
            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            $empresa_id    = (int)($_POST['Empresa_id'] ?? 0);
            $usuario_id    = (int)($_POST['Usuario_id'] ?? 0);
            $sucursal_id   = (int)($_POST['Sucursal_id'] ?? 0);
            $plaza_id      = !empty($_POST['Plaza_id']) ? (int)$_POST['Plaza_id'] : null;
            $is_multi      = (($_POST['is_multisucursal'] ?? '0') === '1');

            if ($id_cotizacion <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'ID de cotización inválido.']);
                exit;
            }

            $cotizacion_actual = editarCotizacionporID($pdo, $id_cotizacion);
            if (!$cotizacion_actual) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'La cotización no existe.']);
                exit;
            }

            // 🛡️ Protección IDOR para clientes B2B
            if ($es_cliente && (int)$cotizacion_actual['Usuario_empresa_id'] !== (int)$_SESSION['id_usuario_cliente']) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: No puedes modificar esta cotización.']);
                exit;
            }

            $es_admin             = ($es_lan && $perfil === 'admin');
            $tiene_permiso_editar = false;

            if (!$es_admin && $es_lan) {
                $stmtPerm = $pdo->prepare("SELECT mp_editar_cerradas FROM usuarios_admin WHERE id_user_admin = ?");
                $stmtPerm->execute([(int)$_SESSION['id_user_admin']]);
                $tiene_permiso_editar = ($stmtPerm->fetchColumn() === 'Activado');
            }

            $estatus_actual = (string)$cotizacion_actual['estatus'];
            $es_cerrada     = (
                str_contains($estatus_actual, 'Autorizada')
                || in_array($estatus_actual, ['No autorizada', 'Ganada', 'Perdida'], true)
            );

            if ($es_cerrada && !$es_admin && !$tiene_permiso_editar) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Operación denegada. No tienes permisos para modificar o eliminar cotizaciones cerradas.'
                ]);
                exit;
            }

            // 🛡️ Anti-Tampering B2B: bloqueamos campos administrativos para clientes
            $estatus_nuevo = trim((string)($_POST['estatus'] ?? 'Guardado para aprobación'));
            $tipo_precio   = trim((string)($_POST['tipo_precio'] ?? ''));
            $porcentaje_iva = (float)($_POST['porcentaje_iva'] ?? 16);
            $es_temporal   = (string)($_POST['es_temporal'] ?? 'N');

            if ($es_cliente) {
                $empresa_id     = (int)$cotizacion_actual['Empresa_id'];
                $usuario_id     = (int)$_SESSION['id_usuario_cliente'];
                $tipo_precio    = (string)$cotizacion_actual['tipo_precio'];
                $estatus_nuevo  = $estatus_actual;
                $porcentaje_iva = (float)$cotizacion_actual['porcentaje_iva'];
                $es_temporal    = (string)$cotizacion_actual['es_temporal'];
            }

            if ($empresa_id === 0 || $usuario_id === 0) {
                echo json_encode(['status' => 'error', 'message' => 'Faltan datos obligatorios (Cliente o Solicitante).']);
                exit;
            }

            if (!$is_multi && $sucursal_id === 0) {
                echo json_encode(['status' => 'error', 'message' => 'Falta seleccionar la Sucursal Destino global.']);
                exit;
            }

            if ($is_multi) {
                $sucursal_id = null;
            }

            $ids_detalles    = $_POST['id_detalle'] ?? [];
            $productos_ids   = $_POST['productos'] ?? [];
            $cantidades      = $_POST['cantidad_cot'] ?? [];
            $unitarios       = $_POST['unitario'] ?? [];
            $totales         = $_POST['total'] ?? [];
            $desglosar_arr   = $_POST['desglosar'] ?? [];
            $sucursales_fila = $_POST['sucursal_fila'] ?? [];
            $equipos_ids     = $_POST['equipo_id'] ?? [];

            $detalles = [];
            for ($i = 0; $i < count($productos_ids); $i++) {
                if (!empty($productos_ids[$i]) && (int)($cantidades[$i] ?? 0) > 0) {
                    $sucursal_destino = ($is_multi && !empty($sucursales_fila[$i])) ? (int)$sucursales_fila[$i] : null;
                    if ($is_multi && empty($sucursal_destino)) {
                        echo json_encode(['status' => 'error', 'message' => 'Falta seleccionar la Sucursal Destino para uno o más productos en la tabla.']);
                        exit;
                    }
                    $detalles[] = [
                        'id_detalle'          => (int)($ids_detalles[$i] ?? 0),
                        'producto_id'         => (int)$productos_ids[$i],
                        'cantidad'            => (int)$cantidades[$i],
                        'precio_unitario'     => (float)str_replace(',', '', (string)($unitarios[$i] ?? '0')),
                        'precio_extendido'    => (float)($totales[$i] ?? 0),
                        'desglosar'           => ($desglosar_arr[$i] ?? 'N') === 'Y' ? 'Y' : 'N',
                        'sucursal_destino_id' => $sucursal_destino,
                        'equipo_id'           => trim((string)($equipos_ids[$i] ?? ''))
                    ];
                }
            }

            // 🔒 Candado estricto al Autorizar (nunca bloquea al Rechazar)
            if (str_starts_with($estatus_nuevo, 'Autorizada')) {
                $validacionDir = validarCotizacionListaParaAutorizar($pdo, $id_cotizacion);
                if (!$validacionDir['valido']) {
                    echo json_encode([
                        'status'  => 'error',
                        'message' => $validacionDir['message']
                    ]);
                    exit;
                }
            }

            $datosCotizacion = [
                'empresa_id'     => $empresa_id,
                'usuario_id'     => $usuario_id,
                'sucursal_id'    => $sucursal_id,
                'plaza_id'       => $plaza_id,
                'importe_total'  => (float)($_POST['sub_total'] ?? 0),
                'precio_iva'     => (float)($_POST['total_amount'] ?? 0),
                'division'       => trim((string)($_POST['division'] ?? '')),
                'tipo_precio'    => $tipo_precio,
                'porcentaje_iva' => $porcentaje_iva,
                'estatus'        => $estatus_nuevo,
                'comentarios'    => trim((string)($_POST['comentarios'] ?? '')),
                'es_temporal'    => ($es_temporal === 'Y') ? 'Y' : 'N'
            ];

            updateCotizacion($pdo, $id_cotizacion, $datosCotizacion, $detalles);

            // Eliminar PDF comercial obsoleto al editar la cotización
            $pdfsAnteriores = glob(__DIR__ . '/../assets/pdf/Cotizaciones/COT_' . $id_cotizacion . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            echo json_encode(['status' => 'success', 'message' => 'Cotización actualizada.']);
        } elseif ($action === 'eliminar') {
            $id = (int)($_POST['id_cotizacion'] ?? 0);
            if ($id <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'ID inválido.']);
                exit;
            }

            $cotizacion_actual = editarCotizacionporID($pdo, $id);
            if (!$cotizacion_actual) {
                echo json_encode(['status' => 'error', 'message' => 'Cotización no encontrada.']);
                exit;
            }

            // 🛡️ Protección IDOR para clientes B2B
            if ($es_cliente && (int)$cotizacion_actual['Usuario_empresa_id'] !== (int)$_SESSION['id_usuario_cliente']) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: No puedes eliminar esta cotización.']);
                exit;
            }

            $es_admin = ($es_lan && $perfil === 'admin');
            $estatus_actual = (string)$cotizacion_actual['estatus'];

            if (!$es_admin && (str_contains($estatus_actual, 'Autorizada') || $estatus_actual === 'No autorizada')) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Operación denegada. No puedes eliminar una cotización que ya está Autorizada o Rechazada.'
                ]);
                exit;
            }

            // 1. Eliminación del archivo físico de la OC si existe
            $stmtOC = $pdo->prepare("SELECT ruta_oc FROM cotizacion WHERE id_cotizacion = ?");
            $stmtOC->execute([$id]);
            $ruta_oc = $stmtOC->fetchColumn();

            if ($ruta_oc && is_file(__DIR__ . '/../' . $ruta_oc)) {
                unlink(__DIR__ . '/../' . $ruta_oc);
            }

            // 2. Eliminar PDF comercial guardado
            $pdfsAnteriores = glob(__DIR__ . '/../assets/pdf/Cotizaciones/COT_' . $id . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            borrarCotizacion($pdo, $id);
            echo json_encode(['status' => 'success', 'message' => 'Cotización eliminada permanentemente.']);
        } elseif ($action === 'guardar_logistica') {
            // 🛡️ ZERO TRUST: Exclusivo para personal interno LAN
            if (!$es_lan) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado.']);
                exit;
            }

            $id_cotizacion  = (int)($_POST['id_cotizacion_logistica'] ?? 0);
            $paqueteria     = trim((string)($_POST['paqueteria'] ?? ''));
            $numero_guia    = trim((string)($_POST['numero_guia'] ?? ''));
            $fecha_envio    = !empty($_POST['fecha_envio']) ? (string)$_POST['fecha_envio'] : null;
            $fecha_estimada = !empty($_POST['fecha_estimada']) ? (string)$_POST['fecha_estimada'] : null;

            if ($id_cotizacion <= 0 || $paqueteria === '' || $numero_guia === '' || empty($fecha_envio) || empty($fecha_estimada)) {
                echo json_encode(['status' => 'error', 'message' => 'Faltan datos de envío.']);
                exit;
            }

            $guardado = guardarLogisticaCotizacion($pdo, $id_cotizacion, $paqueteria, $numero_guia, $fecha_envio, $fecha_estimada);

            if ($guardado) {
                $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);

                if ($datosCliente && !empty($datosCliente['correo'])) {
                    $folio = !empty($datosCliente['folio_especial'])
                        ? (string)$datosCliente['folio_especial']
                        : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);

                    $nombre_pila     = trim((string)$datosCliente['nombre']);
                    $apellido_pat    = trim((string)($datosCliente['apellido_pat'] ?? ''));
                    $palabras_nombre = array_filter(explode(' ', $nombre_pila));
                    $nombre_saludo   = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);

                    $ruta_mail = __DIR__ . '/../mails/mail_notificacion_logistica_local.php';

                    if (is_file($ruta_mail)) {
                        require_once $ruta_mail;
                        enviarCorreoLogistica(
                            (string)$datosCliente['correo'],
                            $nombre_saludo,
                            $folio,
                            $paqueteria,
                            $numero_guia,
                            $fecha_envio,
                            $fecha_estimada
                        );
                    } else {
                        error_log('[' . date('Y-m-d H:i:s') . '] Error crítico: No se encontró ' . $ruta_mail);
                    }
                }

                echo json_encode(['status' => 'success', 'message' => 'Datos de logística actualizados y cliente notificado.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'No se pudo guardar la información de envío.']);
            }
            exit;
        } elseif ($action === 'cambiar_estatus') {
            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            $nuevo_estatus = trim((string)($_POST['estatus'] ?? ''));

            $estatus_permitidos = [
                'Guardado para aprobación',
                'Autorizada (sin dirección)',
                'Autorizada (información completa)',
                'No autorizada'
            ];

            if ($id_cotizacion <= 0 || !in_array($nuevo_estatus, $estatus_permitidos, true)) {
                echo json_encode(['status' => 'error', 'message' => 'Datos o estatus inválidos.']);
                exit;
            }

            // 🛡️ ZERO TRUST BACKEND: Solo Admin o usuario con permiso explícito puede autorizar/rechazar
            $es_admin      = ($es_lan && $perfil === 'admin');
            $tiene_permiso = false;

            if (!$es_admin && $es_lan) {
                $stmtPerm = $pdo->prepare("SELECT mp_autorizar_cotiz FROM usuarios_admin WHERE id_user_admin = ?");
                $stmtPerm->execute([(int)$_SESSION['id_user_admin']]);
                $tiene_permiso = ($stmtPerm->fetchColumn() === 'Activado');
            }

            if (!$es_admin && !$tiene_permiso) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'ACCESO DENEGADO: No tienes los privilegios para autorizar o rechazar cotizaciones. Consulta a tu administrador.']);
                exit;
            }

            // 🔒 Solo exigimos direcciones completas de equipos al AUTORIZAR (Rechazar pasa directo)
            if (str_starts_with($nuevo_estatus, 'Autorizada')) {
                $validacionDir = validarCotizacionListaParaAutorizar($pdo, $id_cotizacion);
                if (!$validacionDir['valido']) {
                    echo json_encode([
                        'status'  => 'error',
                        'message' => $validacionDir['message']
                    ]);
                    exit;
                }
            }

            $tzMx         = new \DateTimeZone('America/Mexico_City');
            $fecha_hoy_mx = (new \DateTimeImmutable('now', $tzMx))->format('Y-m-d');

            if (str_starts_with($nuevo_estatus, 'Autorizada')) {
                $stmtUpdate = $pdo->prepare(
                    "UPDATE cotizacion 
                     SET estatus = ?, 
                         fecha_autorizacion = CASE 
                             WHEN estatus NOT LIKE 'Autorizada%' AND fecha_autorizacion IS NULL THEN ?
                             ELSE fecha_autorizacion
                         END
                     WHERE id_cotizacion = ?"
                );
                $stmtUpdate->execute([$nuevo_estatus, $fecha_hoy_mx, $id_cotizacion]);
            } else {
                $stmtUpdate = $pdo->prepare("UPDATE cotizacion SET estatus = ? WHERE id_cotizacion = ?");
                $stmtUpdate->execute([$nuevo_estatus, $id_cotizacion]);
            }

            // Limpiar caché de PDF comercial para que se regenere con la fecha de autorización
            $pdfsAnteriores = glob(__DIR__ . '/../assets/pdf/Cotizaciones/COT_' . $id_cotizacion . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            echo json_encode(['status' => 'success', 'message' => 'El estatus se ha actualizado correctamente.']);
            exit;
        } elseif ($action === 'marcar_entregado') {
            // 🛡️ ZERO TRUST: Exclusivo para personal interno LAN
            if (!$es_lan) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado.']);
                exit;
            }

            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            if ($id_cotizacion <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'Datos inválidos.']);
                exit;
            }

            if (marcarEquipoEntregado($pdo, $id_cotizacion)) {
                $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);

                if ($datosCliente && !empty($datosCliente['correo'])) {
                    $folio = !empty($datosCliente['folio_especial'])
                        ? (string)$datosCliente['folio_especial']
                        : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);

                    $nombre_pila     = trim((string)$datosCliente['nombre']);
                    $apellido_pat    = trim((string)($datosCliente['apellido_pat'] ?? ''));
                    $palabras_nombre = array_filter(explode(' ', $nombre_pila));
                    $nombre_saludo   = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);

                    $ruta_mail = __DIR__ . '/../mails/mail_solicitud_oc_local.php';

                    if (is_file($ruta_mail)) {
                        require_once $ruta_mail;
                        enviarCorreoSolicitudOC((string)$datosCliente['correo'], $nombre_saludo, $folio);
                    } else {
                        error_log('[' . date('Y-m-d H:i:s') . '] Error crítico: No se encontró ' . $ruta_mail);
                    }
                }
                echo json_encode(['status' => 'success', 'message' => 'Equipo marcado como entregado. El sistema ha enviado un correo solicitando la OC al cliente.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'No se pudo actualizar el estatus en la Base de Datos.']);
            }
            exit;
        } elseif ($action === 'subir_oc') {
            // 🛡️ ZERO TRUST: Exclusivo para clientes B2B
            if (!$es_cliente) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: Solo los clientes B2B pueden subir o editar Órdenes de Compra.']);
                exit;
            }

            $id_cotizacion    = (int)($_POST['id_cotizacion_oc'] ?? 0);
            $numero_recepcion = strtoupper(trim((string)($_POST['numero_recepcion'] ?? '')));

            if ($id_cotizacion <= 0 || $numero_recepcion === '') {
                echo json_encode(['status' => 'error', 'message' => 'Faltan datos obligatorios.']);
                exit;
            }

            if (preg_match('/^[A-Z0-9\-_]{10}$/', $numero_recepcion) !== 1) {
                echo json_encode(['status' => 'error', 'message' => 'El número de recepción debe tener exactamente 10 caracteres alfanuméricos.']);
                exit;
            }

            $id_cliente_sesion = (int)$_SESSION['id_usuario_cliente'];
            $stmt = $pdo->prepare("SELECT ruta_oc, oc_cargada FROM cotizacion WHERE id_cotizacion = ? AND Usuario_empresa_id = ?");
            $stmt->execute([$id_cotizacion, $id_cliente_sesion]);
            $datos_actuales = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$datos_actuales) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: La cotización no pertenece a tu cuenta.']);
                exit;
            }

            $ruta_anterior    = $datos_actuales['ruta_oc'] ?? null;
            $es_primera_carga = ($datos_actuales['oc_cargada'] !== 'Y');
            $ruta_final       = $ruta_anterior;

            if (isset($_FILES['archivo_oc']) && $_FILES['archivo_oc']['error'] === UPLOAD_ERR_OK) {
                $archivo  = $_FILES['archivo_oc'];
                $max_size = 2 * 1024 * 1024; // 2 MB

                if ($archivo['size'] <= 0 || $archivo['size'] > $max_size) {
                    echo json_encode(['status' => 'error', 'message' => 'El archivo supera el límite de 2MB o está vacío.']);
                    exit;
                }

                $mime_real = class_exists(\finfo::class)
                    ? (new \finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name'])
                    : 'application/pdf';

                $cabecera = file_get_contents($archivo['tmp_name'], false, null, 0, 4);
                if ($mime_real !== 'application/pdf' || $cabecera !== '%PDF') {
                    echo json_encode(['status' => 'error', 'message' => 'ALERTA DE SEGURIDAD: El archivo no es un PDF auténtico.']);
                    exit;
                }

                $directorioOcs = __DIR__ . '/../uploads/ocs/';
                if (!is_dir($directorioOcs)) {
                    mkdir($directorioOcs, 0755, true);
                }

                if (!empty($ruta_anterior) && is_file(__DIR__ . '/../' . $ruta_anterior)) {
                    unlink(__DIR__ . '/../' . $ruta_anterior);
                }

                $nombre_seguro = 'OC_' . $id_cotizacion . '_' . time() . '.pdf';
                $ruta_relativa = 'uploads/ocs/' . $nombre_seguro;
                $ruta_absoluta = $directorioOcs . $nombre_seguro;

                if (move_uploaded_file($archivo['tmp_name'], $ruta_absoluta)) {
                    $ruta_final = $ruta_relativa;
                } else {
                    echo json_encode(['status' => 'error', 'message' => 'Error de permisos al guardar el archivo en el servidor.']);
                    exit;
                }
            } elseif (empty($ruta_anterior)) {
                echo json_encode(['status' => 'error', 'message' => 'Debes adjuntar el archivo PDF de la Orden de Compra.']);
                exit;
            }

            $sql = "UPDATE cotizacion SET numero_recepcion = ?, ruta_oc = ?, oc_cargada = 'Y' WHERE id_cotizacion = ? AND Usuario_empresa_id = ?";
            if ($pdo->prepare($sql)->execute([$numero_recepcion, $ruta_final, $id_cotizacion, $id_cliente_sesion])) {
                if ($es_primera_carga) {
                    $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);
                    $folio_real   = ($datosCliente && !empty($datosCliente['folio_especial']))
                        ? (string)$datosCliente['folio_especial']
                        : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);

                    if ($datosCliente && !empty($datosCliente['nombre'])) {
                        $nombre_pila         = trim((string)$datosCliente['nombre']);
                        $apellido_pat        = trim((string)($datosCliente['apellido_pat'] ?? ''));
                        $palabras_nombre     = array_filter(explode(' ', $nombre_pila));
                        $nombre_cliente_real = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);
                    } else {
                        $nombre_cliente_real = (string)($_SESSION['nombre'] ?? 'Cliente');
                    }

                    $ruta_mail = __DIR__ . '/../mails/mail_notificacion_admins_oc_local.php';
                    if (is_file($ruta_mail)) {
                        require_once $ruta_mail;
                        // Envía directamente a recepcion@cotizador.la-analitical-mx.net
                        enviarCorreoFacturacionUnico([], $folio_real, $numero_recepcion, $nombre_cliente_real);
                    } else {
                        error_log('[' . date('Y-m-d H:i:s') . '] Error crítico: No se encontró ' . $ruta_mail);
                    }
                }
                echo json_encode(['status' => 'success', 'message' => 'Orden de compra guardada/actualizada correctamente.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Error al guardar los datos en BD.']);
            }
            exit;
        } elseif ($action === 'enviar_cotizacion_email') {
            // 🛡️ ZERO TRUST: Exclusivo para personal interno de LAN
            if (!$es_lan) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado.']);
                exit;
            }

            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            if ($id_cotizacion <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'ID de cotización inválido.']);
                exit;
            }

            if (!isset($_FILES['pdf_cotizacion']) || $_FILES['pdf_cotizacion']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['status' => 'error', 'message' => 'No se recibió el archivo PDF generado.']);
                exit;
            }

            $archivo = $_FILES['pdf_cotizacion'];
            if ($archivo['size'] <= 0 || $archivo['size'] > 10 * 1024 * 1024) {
                echo json_encode(['status' => 'error', 'message' => 'El tamaño del PDF no es válido (Máx. 10MB).']);
                exit;
            }

            $mime_real = class_exists(\finfo::class)
                ? (new \finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name'])
                : 'application/pdf';

            $cabecera = file_get_contents($archivo['tmp_name'], false, null, 0, 4);
            if ($mime_real !== 'application/pdf' || $cabecera !== '%PDF') {
                echo json_encode(['status' => 'error', 'message' => 'ALERTA DE SEGURIDAD: El archivo recibido no es un PDF auténtico.']);
                exit;
            }

            $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);
            if (!$datosCliente || empty($datosCliente['correo']) || !filter_var($datosCliente['correo'], FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['status' => 'error', 'message' => 'El solicitante no tiene un correo electrónico válido registrado.']);
                exit;
            }

            $folio = !empty($datosCliente['folio_especial'])
                ? (string)$datosCliente['folio_especial']
                : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);
            $folioLimpio = (string)preg_replace('/[^A-Za-z0-9_-]/', '', $folio);

            $directorioPdf = __DIR__ . '/../assets/pdf/Cotizaciones/';
            if (!is_dir($directorioPdf)) {
                mkdir($directorioPdf, 0755, true);
            }

            $pdfsAnteriores = glob($directorioPdf . 'COT_' . $id_cotizacion . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            $nombreArchivoDisco  = 'COT_' . $id_cotizacion . '_' . $folioLimpio . '.pdf';
            $nombreArchivoVisual = 'COTLAN_' . $folioLimpio . '.pdf';
            $rutaAbsoluta        = $directorioPdf . $nombreArchivoDisco;

            if (!move_uploaded_file($archivo['tmp_name'], $rutaAbsoluta)) {
                echo json_encode(['status' => 'error', 'message' => 'Error de permisos al guardar el PDF en el servidor.']);
                exit;
            }

            $nombre_pila     = trim((string)$datosCliente['nombre']);
            $apellido_pat    = trim((string)($datosCliente['apellido_pat'] ?? ''));
            $palabras_nombre = array_filter(explode(' ', $nombre_pila));
            $nombre_saludo   = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);

            $ruta_mail = __DIR__ . '/../mails/mail_enviar_cotizacion_local.php';
            if (!is_file($ruta_mail)) {
                error_log('[' . date('Y-m-d H:i:s') . '] Error crítico: No se encontró ' . $ruta_mail);
                echo json_encode(['status' => 'error', 'message' => 'El servicio de envío de correos no está disponible en este momento.']);
                exit;
            }

            require_once $ruta_mail;
            $enviado = enviarCorreoCotizacionComercial(
                (string)$datosCliente['correo'],
                $nombre_saludo,
                $folio,
                (string)($datosCliente['categoria'] ?? 'Nuevo'),
                $rutaAbsoluta,
                $nombreArchivoVisual
            );

            if ($enviado) {
                echo json_encode([
                    'status'  => 'success',
                    'message' => 'Cotización #' . $folio . ' guardada y enviada con su anexo Excel correctamente.'
                ]);
            } else {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'El PDF se guardó, pero falló el envío SMTP. Revisa el registro del servidor.'
                ]);
            }
            exit;
        }
        /* $action = $_POST['action'] ?? '';
        if ($action === 'editar') {
            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            $empresa_id    = (int)($_POST['Empresa_id'] ?? 0);
            $usuario_id    = (int)($_POST['Usuario_id'] ?? 0);
            $sucursal_id   = (int)($_POST['Sucursal_id'] ?? 0);
            $plaza_id      = !empty($_POST['Plaza_id']) ? (int)$_POST['Plaza_id'] : null;

            $is_multi      = ($_POST['is_multisucursal'] ?? '0') === '1';

            if ($id_cotizacion === 0 || $empresa_id === 0 || $usuario_id === 0) {
                echo json_encode(['status' => 'error', 'message' => 'Faltan datos obligatorios (Cliente o Solicitante).']);
                exit;
            }

            if (!$is_multi && $sucursal_id === 0) {
                echo json_encode(['status' => 'error', 'message' => 'Falta seleccionar la Sucursal Destino global.']);
                exit;
            }

            if ($is_multi) $sucursal_id = null;

            // Verificamos si es Administrador
            $es_admin = (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin');
            
            // 🛡️ Verificamos si tiene el permiso especial
            $tiene_permiso_editar = false;
            if (!$es_admin && isset($_SESSION['id_user_admin'])) {
                $stmtPerm = $pdo->prepare("SELECT mp_editar_cerradas FROM usuarios_admin WHERE id_user_admin = ?");
                $stmtPerm->execute([$_SESSION['id_user_admin']]);
                $tiene_permiso_editar = ($stmtPerm->fetchColumn() === 'Activado');
            }

            $cotizacion_actual = editarCotizacionporID($pdo, $id_cotizacion);

            if ($cotizacion_actual) {
                $estatus_actual = $cotizacion_actual['estatus'];
                $es_cerrada = (strpos($estatus_actual, 'Autorizada') !== false || $estatus_actual === 'No autorizada' || $estatus_actual === 'Ganada' || $estatus_actual === 'Perdida');
                
                // 🔒 REGLA: Si está cerrada, denegamos a menos que sea Admin o tenga el permiso
                if ($es_cerrada && !$es_admin && !$tiene_permiso_editar) {
                    echo json_encode([
                        'status' => 'error',
                        'message' => 'Operación denegada. No tienes permisos para modificar o eliminar cotizaciones cerradas.'
                    ]);
                    exit;
                }
            }
            
            $ids_detalles  = $_POST['id_detalle'] ?? [];
            $productos_ids = $_POST['productos'] ?? [];
            $cantidades    = $_POST['cantidad_cot'] ?? [];
            $unitarios     = $_POST['unitario'] ?? [];
            $totales       = $_POST['total'] ?? [];
            $desglosar_arr = $_POST['desglosar'] ?? [];
            $sucursales_fila = $_POST['sucursal_fila'] ?? [];
            $equipos_ids   = $_POST['equipo_id'] ?? [];

            $detalles = [];
            for ($i = 0; $i < count($productos_ids); $i++) {
                if (!empty($productos_ids[$i]) && (int)$cantidades[$i] > 0) {
                    $sucursal_destino = ($is_multi && !empty($sucursales_fila[$i])) ? (int)$sucursales_fila[$i] : null;
                    if ($is_multi && empty($sucursal_destino)) {
                        echo json_encode(['status' => 'error', 'message' => 'Falta seleccionar la Sucursal Destino para uno o más productos en la tabla.']);
                        exit;
                    }
                    $detalles[] = [
                        'id_detalle'       => (int)($ids_detalles[$i] ?? 0),
                        'producto_id'      => (int)$productos_ids[$i],
                        'cantidad'         => (int)$cantidades[$i],
                        'precio_unitario'  => (float)str_replace(',', '', $unitarios[$i] ?? '0'),
                        'precio_extendido' => (float)$totales[$i],
                        'desglosar'        => $desglosar_arr[$i] ?? 'N',
                        'sucursal_destino_id' => $sucursal_destino,
                        'equipo_id'        => trim($equipos_ids[$i] ?? '')
                    ];
                }
            }

            $estatus_nuevo = trim($_POST['estatus'] ?? 'Guardado para aprobación');

            // 🔒 CANDADO CIBERSEGURIDAD ESTRICTO EN EDICIÓN
            * if (strpos($estatus_nuevo, 'Autorizada') !== false) {
                $stmtCheckDir = $pdo->prepare("SELECT COUNT(*) FROM domicilio_fiscal WHERE Cotizacion_id = ?");
                $stmtCheckDir->execute([$id_cotizacion]);
                $tieneFiscal = $stmtCheckDir->fetchColumn();

                $stmtCheckEquipos = $pdo->prepare("SELECT COUNT(*) FROM detalle_cotizacion WHERE Cotizacion_id = ? AND (id_dom_cert IS NULL OR id_dom_envio IS NULL)");
                $stmtCheckEquipos->execute([$id_cotizacion]);
                $equiposIncompletos = $stmtCheckEquipos->fetchColumn();

                if ($tieneFiscal == 0 || $equiposIncompletos > 0) {
                    echo json_encode([
                        'status' => 'error',
                        'message' => 'ACCESO DENEGADO: No se puede autorizar. Falta la dirección fiscal o hay equipos sin direcciones de envío/certificado.'
                    ]);
                    exit;
                }
            } *
           // 🔒 CANDADO CIBERSEGURIDAD ESTRICTO EN EDICIÓN (Solo aplica al Autorizar, nunca al Rechazar)
            if (str_starts_with($estatus_nuevo, 'Autorizada')) {
                $validacionDir = validarCotizacionListaParaAutorizar($pdo, $id_cotizacion);
                if (!$validacionDir['valido']) {
                    echo json_encode([
                        'status'  => 'error',
                        'message' => $validacionDir['message']
                    ]);
                    exit;
                }
            }

            $datosCotizacion = [
                'empresa_id'    => $empresa_id,
                'usuario_id'    => $usuario_id,
                'sucursal_id'   => $sucursal_id,
                'plaza_id'      => $plaza_id,
                'importe_total' => (float)($_POST['sub_total'] ?? 0),
                'precio_iva'    => (float)($_POST['total_amount'] ?? 0),
                'division'      => trim($_POST['division'] ?? ''),
                'tipo_precio'   => trim($_POST['tipo_precio'] ?? ''),
                'porcentaje_iva' => (float)($_POST['porcentaje_iva'] ?? 16),
                'estatus'       => $estatus_nuevo,
                'comentarios'   => trim($_POST['comentarios'] ?? ''),
                'es_temporal'   => $_POST['es_temporal'] ?? 'N'
            ];

            updateCotizacion($pdo, $id_cotizacion, $datosCotizacion, $detalles);

            // Eliminar PDF comercial obsoleto al editar la cotización
            $pdfsAnteriores = glob(__DIR__ . '/../assets/pdf/Cotizaciones/COT_' . $id_cotizacion . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            echo json_encode(['status' => 'success', 'message' => 'Cotización actualizada.']);

        } elseif ($action === 'eliminar') {
            $id = (int)($_POST['id_cotizacion'] ?? 0);
            $cotizacion_actual = editarCotizacionporID($pdo, $id);

            // Verificamos si es Administrador
            $es_admin = (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin');

            if ($cotizacion_actual) {
                $estatus_actual = $cotizacion_actual['estatus'];
                // 🔒 Si NO es admin, bloqueamos la eliminación de cotizaciones cerradas
                if (!$es_admin && (strpos($estatus_actual, 'Autorizada') !== false || $estatus_actual === 'No autorizada')) {
                    echo json_encode([
                        'status' => 'error',
                        'message' => 'Operación denegada. No puedes eliminar una cotización que ya está Autorizada o Rechazada.'
                    ]);
                    exit;
                }
            }

            // ✨ 1. Eliminación del archivo físico de la OC si existe
            $stmtOC = $pdo->prepare("SELECT ruta_oc FROM cotizacion WHERE id_cotizacion = ?");
            $stmtOC->execute([$id]);
            $ruta_oc = $stmtOC->fetchColumn();
            
            // Si hay ruta y el archivo existe en el servidor, lo destruimos (unlink)
            if ($ruta_oc && file_exists(__DIR__ . '/../' . $ruta_oc)) {
                unlink(__DIR__ . '/../' . $ruta_oc);
            }

            // Eliminar PDF comercial guardado
            $pdfsAnteriores = glob(__DIR__ . '/../assets/pdf/Cotizaciones/COT_' . $id . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            borrarCotizacion($pdo, $id);
            echo json_encode(['status' => 'success', 'message' => 'Cotización eliminada permanentemente.']);

        } elseif ($action === 'guardar_logistica') {
            $id_cotizacion = (int)($_POST['id_cotizacion_logistica'] ?? 0);
            $paqueteria = trim($_POST['paqueteria'] ?? '');
            $numero_guia = trim($_POST['numero_guia'] ?? '');
            $fecha_envio = !empty($_POST['fecha_envio']) ? $_POST['fecha_envio'] : null;
            $fecha_estimada = !empty($_POST['fecha_estimada']) ? $_POST['fecha_estimada'] : null;

            if ($id_cotizacion === 0 || empty($paqueteria) || empty($numero_guia) || empty($fecha_envio) || empty($fecha_estimada)) {
                echo json_encode(['status' => 'error', 'message' => 'Faltan datos de envío.']);
                exit;
            }

            // A. Guardamos la logística en Base de Datos
            $guardado = guardarLogisticaCotizacion($pdo, $id_cotizacion, $paqueteria, $numero_guia, $fecha_envio, $fecha_estimada);

            if ($guardado) {
                // B. Extraemos los datos del cliente
                $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);

                if ($datosCliente && !empty($datosCliente['correo'])) {
                    $folio = $datosCliente['folio_especial'] ? $datosCliente['folio_especial'] : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);

                    // LÓGICA DE NOMBRES
                    $nombre_pila = trim($datosCliente['nombre']);
                    $apellido_pat = trim($datosCliente['apellido_pat'] ?? '');

                    // Dividimos el nombre por espacios para contar cuántos tiene
                    $palabras_nombre = array_filter(explode(' ', $nombre_pila));

                    if (count($palabras_nombre) >= 2) {
                        // Tiene 2 o más nombres (Ej: "MARIA LUISA")
                        $nombre_saludo = $nombre_pila;
                    } else {
                        // Tiene 1 solo nombre (Ej: "ARTURO"), le sumamos el apellido paterno
                        $nombre_saludo = $nombre_pila . ' ' . $apellido_pat;
                    }
                    
                    // C. Inyectamos la capa de correos (Aislada por seguridad MVC)
                    $ruta_mail = __DIR__ . '/../mails/mail_notificacion_logistica_local.php';
                    
                    if (file_exists($ruta_mail)) {
                        require_once $ruta_mail;
                        enviarCorreoLogistica(
                            $datosCliente['correo'], 
                            * $datosCliente['nombre'], *
                            $nombre_saludo,
                            $folio, 
                            $paqueteria, 
                            $numero_guia, 
                            $fecha_envio,
                            $fecha_estimada
                        );
                    } else {
                        error_log("Ciberseguridad: No se encontró el archivo de correo: " . $ruta_mail);
                    }
                }

                echo json_encode(['status' => 'success', 'message' => 'Datos de logística actualizados y cliente notificado.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'No se pudo guardar la información de envío.']);
            }
            exit;
        } elseif ($action === 'cambiar_estatus') {
            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            $nuevo_estatus = trim($_POST['estatus'] ?? '');

            $estatus_permitidos = [
                'Guardado para aprobación',
                'Autorizada (sin dirección)',
                'Autorizada (sin dirección)',
                'Autorizada (información completa)',
                'No autorizada'
            ];

            if ($id_cotizacion <= 0 || !in_array($nuevo_estatus, $estatus_permitidos, true)) {
                echo json_encode(['status' => 'error', 'message' => 'Datos o estatus inválidos.']);
                exit;
            }

            // 🛡️ ZERO TRUST BACKEND: Solo Admin o usuario con permiso explícito puede autorizar/rechazar
            $es_admin = (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin');
            $tiene_permiso = false;

            if (!$es_admin && isset($_SESSION['id_user_admin'])) {
                $stmtPerm = $pdo->prepare("SELECT mp_autorizar_cotiz FROM usuarios_admin WHERE id_user_admin = ?");
                $stmtPerm->execute([$_SESSION['id_user_admin']]);
                $tiene_permiso = ($stmtPerm->fetchColumn() === 'Activado');
            }

            if (!$es_admin && !$tiene_permiso) {
                echo json_encode(['status' => 'error', 'message' => 'ACCESO DENEGADO: No tienes los privilegios para autorizar o rechazar cotizaciones. Consulta a tu administrador.']);
                exit;
            }

            // 🔒 Solo exigimos direcciones completas de equipos al AUTORIZAR (Rechazar pasa directo)
            if (str_starts_with($nuevo_estatus, 'Autorizada')) {
                $validacionDir = validarCotizacionListaParaAutorizar($pdo, $id_cotizacion);
                if (!$validacionDir['valido']) {
                    echo json_encode([
                        'status'  => 'error',
                        'message' => $validacionDir['message']
                    ]);
                    exit;
                }
            }

            $tzMx = new \DateTimeZone('America/Mexico_City');
            $fecha_hoy_mx = (new \DateTimeImmutable('now', $tzMx))->format('Y-m-d');

            if (str_starts_with($nuevo_estatus, 'Autorizada')) {
                $stmtUpdate = $pdo->prepare(
                    "UPDATE cotizacion 
                     SET estatus = ?, 
                         fecha_autorizacion = CASE 
                             WHEN estatus NOT LIKE 'Autorizada%' AND fecha_autorizacion IS NULL THEN ?
                             ELSE fecha_autorizacion
                         END
                     WHERE id_cotizacion = ?"
                );
                $stmtUpdate->execute([$nuevo_estatus, $fecha_hoy_mx, $id_cotizacion]);
            } else {
                $stmtUpdate = $pdo->prepare("UPDATE cotizacion SET estatus = ? WHERE id_cotizacion = ?");
                $stmtUpdate->execute([$nuevo_estatus, $id_cotizacion]);
            }

            // Limpiar caché de PDF comercial para que se regenere con la fecha de autorización
            $pdfsAnteriores = glob(__DIR__ . '/../assets/pdf/Cotizaciones/COT_' . $id_cotizacion . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            * $stmtUpdate = $pdo->prepare("UPDATE cotizacion SET estatus = ? WHERE id_cotizacion = ?");
            $stmtUpdate->execute([$nuevo_estatus, $id_cotizacion]); *

            echo json_encode(['status' => 'success', 'message' => 'El estatus se ha actualizado correctamente.']);
            exit;
        } elseif ($action === 'marcar_entregado') {
            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            
            if ($id_cotizacion === 0) {
                echo json_encode(['status' => 'error', 'message' => 'Datos inválidos.']);
                exit;
            }

            // A. Actualizamos la base de datos (se inserta fecha_entrega actual)
            if (marcarEquipoEntregado($pdo, $id_cotizacion)) {
                
                // B. Traemos al cliente para mandarle su correo automático
                $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);
                
                if ($datosCliente && !empty($datosCliente['correo'])) {
                    $folio = $datosCliente['folio_especial'] ? $datosCliente['folio_especial'] : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);

                    $nombre_pila = trim($datosCliente['nombre']);
                    $apellido_pat = trim($datosCliente['apellido_pat'] ?? '');
                    $palabras_nombre = array_filter(explode(' ', $nombre_pila));

                    $nombre_saludo = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);
                    $fecha_est = $datosCliente['fecha_estimada_recepcion'] ?? '';
                    
                    // C. Inyectamos motor de correos de forma segura (MVC)
                    $ruta_mail = __DIR__ . '/../mails/mail_solicitud_oc_local.php';
                    
                    if (file_exists($ruta_mail)) {
                        require_once $ruta_mail;
                        enviarCorreoSolicitudOC($datosCliente['correo'], $nombre_saludo, $folio);
                    } else {
                        error_log("Ciberseguridad: No se encontró el mail: " . $ruta_mail);
                    }
                }
                echo json_encode(['status' => 'success', 'message' => 'Equipo marcado como entregado. El sistema ha enviado un correo solicitando la OC al cliente.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'No se pudo actualizar el estatus en la Base de Datos.']);
            }
            exit;
        } elseif ($action === 'subir_oc') {
            
            // 🛡️ ZERO TRUST: Prevenir subidas si no es un cliente
            if (!$es_cliente) {
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: Solo los clientes B2B pueden subir o editar Órdenes de Compra.']);
                exit;
            }

            $id_cotizacion = (int)($_POST['id_cotizacion_oc'] ?? 0);
            $numero_recepcion = trim(filter_input(INPUT_POST, 'numero_recepcion', FILTER_SANITIZE_SPECIAL_CHARS) ?? '');

            if ($id_cotizacion === 0 || empty($numero_recepcion)) {
                echo json_encode(['status' => 'error', 'message' => 'Faltan datos obligatorios.']);
                exit;
            }

            if (strlen($numero_recepcion) !== 10) {
                echo json_encode(['status' => 'error', 'message' => 'El número de recepción debe tener exactamente 10 caracteres.']);
                exit;
            }

            $id_cliente_sesion = (int)$_SESSION['id_usuario_cliente'];
            $stmt = $pdo->prepare("SELECT ruta_oc, oc_cargada FROM cotizacion WHERE id_cotizacion = ? AND Usuario_empresa_id = ?");
            $stmt->execute([$id_cotizacion, $id_cliente_sesion]);
            $datos_actuales = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$datos_actuales) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado: La cotización no pertenece a tu cuenta.']);
                exit;
            }

            *  // ✨ 1. CIBERSEGURIDAD Y LÓGICA DE NEGOCIO: Evaluamos el estado ANTES de guardar
            $stmt = $pdo->prepare("SELECT ruta_oc, oc_cargada FROM cotizacion WHERE id_cotizacion = ?");
            $stmt->execute([$id_cotizacion]);
            $datos_actuales = $stmt->fetch(PDO::FETCH_ASSOC); *
            
            $ruta_anterior = $datos_actuales['ruta_oc'] ?? null;
            $es_primera_carga = ($datos_actuales['oc_cargada'] !== 'Y'); // Si no estaba en 'Y', es la primera vez
            
            $ruta_final = $ruta_anterior; // Mantenemos la actual por defecto

            // 2. Proceso de validación y destrucción del archivo viejo (Se mantiene igual)
            if (isset($_FILES['archivo_oc']) && $_FILES['archivo_oc']['error'] === UPLOAD_ERR_OK) {
                $archivo = $_FILES['archivo_oc'];
                $max_size = 2 * 1024 * 1024; // 2 MB

                if ($archivo['size'] > $max_size) {
                    echo json_encode(['status' => 'error', 'message' => 'El archivo supera el límite de 2MB. Intenta comprimirlo.']);
                    exit;
                }

                $mime_permitido = 'application/pdf';
                $mime_real = '';

                if (function_exists('finfo_open')) {
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $mime_real = finfo_file($finfo, $archivo['tmp_name']);
                    finfo_close($finfo);
                } elseif (function_exists('mime_content_type')) {
                    $mime_real = mime_content_type($archivo['tmp_name']);
                } else {
                    $mime_real = $mime_permitido;
                }

                if ($mime_real !== $mime_permitido) {
                    echo json_encode(['status' => 'error', 'message' => 'ALERTA DE SEGURIDAD: El archivo no es un PDF válido.']);
                    exit;
                }

                // Destrucción física del archivo anterior
                if (!empty($ruta_anterior) && file_exists(__DIR__ . "/../" . $ruta_anterior)) {
                    unlink(__DIR__ . "/../" . $ruta_anterior);
                }

                // Crear nombre seguro y subir el nuevo PDF
                $nombre_seguro = "OC_" . $id_cotizacion . "_" . time() . ".pdf";
                $ruta_relativa = "uploads/ocs/" . $nombre_seguro;
                $ruta_absoluta = __DIR__ . "/../" . $ruta_relativa;

                if (move_uploaded_file($archivo['tmp_name'], $ruta_absoluta)) {
                    $ruta_final = $ruta_relativa;
                } else {
                    echo json_encode(['status' => 'error', 'message' => 'Error de permisos al guardar el archivo en el servidor.']);
                    exit;
                }
            } elseif (empty($ruta_anterior)) {
                echo json_encode(['status' => 'error', 'message' => 'Debes adjuntar el archivo PDF de la Orden de Compra.']);
                exit;
            }

            // 3. Actualizamos la BD
            $sql = "UPDATE cotizacion SET numero_recepcion = ?, ruta_oc = ?, oc_cargada = 'Y' WHERE id_cotizacion = ? AND Usuario_empresa_id = ?";
            if ($pdo->prepare($sql)->execute([$numero_recepcion, $ruta_final, $id_cotizacion, $id_cliente_sesion])) {
                
                // ✨ 4. OPTIMIZACIÓN DE CORREO: Solo dispara si es la PRIMERA VEZ
                if ($es_primera_carga) {
                    $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);
                    $folio_real = ($datosCliente && !empty($datosCliente['folio_especial'])) ? $datosCliente['folio_especial'] : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);
                    * $nombre_cliente_real = ($datosCliente && !empty($datosCliente['nombre'])) ? $datosCliente['nombre'] : ($_SESSION['nombre'] ?? 'Cliente'); *

                    // ✨ LÓGICA INTELIGENTE DE NOMBRES
                    if ($datosCliente && !empty($datosCliente['nombre'])) {
                        $nombre_pila = trim($datosCliente['nombre']);
                        $apellido_pat = trim($datosCliente['apellido_pat'] ?? '');
                        $palabras_nombre = array_filter(explode(' ', $nombre_pila));
                        $nombre_cliente_real = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);
                    } else {
                        $nombre_cliente_real = $_SESSION['nombre'] ?? 'Cliente';
                    }

                    * $admins = obtenerCorreosAdministradoresLAN($pdo);
                    
                    if (!empty($admins)) {
                        $ruta_mail = __DIR__ . '/../mails/mail_notificacion_admins_oc.php';
                        if (file_exists($ruta_mail)) {
                            require_once $ruta_mail;
                            
                            // Extraemos SOLO los correos en un arreglo plano ['admin1@lan.com', 'admin2@lan.com']
                            $lista_correos_admins = array_column($admins, 'correo');
                            
                            // Disparamos una sola función con todo el arreglo
                            enviarCorreoFacturacionUnico($lista_correos_admins, $folio_real, $numero_recepcion, $nombre_cliente_real);
                        }
                    } *
                    $ruta_mail = __DIR__ . '/../mails/mail_notificacion_admins_oc_local.php';
                    if (file_exists($ruta_mail)) {
                        require_once $ruta_mail;
                        // Envía directamente a recepcion@cotizador.la-analitical-mx.net
                        enviarCorreoFacturacionUnico([], $folio_real, $numero_recepcion, $nombre_cliente_real);
                    } else {
                        error_log("Ciberseguridad: No se encontró el archivo de correo: " . $ruta_mail);
                    }
                }
                echo json_encode(['status' => 'success', 'message' => 'Orden de compra guardada/actualizada correctamente.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Error al guardar los datos en BD.']);
            }
            exit;
        } elseif ($action === 'enviar_cotizacion_email') {
            // 🛡️ ZERO TRUST: Exclusivo para personal interno de LAN (bloqueado para Portal B2B)
            if ($es_cliente || !isset($_SESSION['id_user_admin'])) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Acceso denegado.']);
                exit;
            }

            $id_cotizacion = (int)($_POST['id_cotizacion'] ?? 0);
            if ($id_cotizacion <= 0) {
                echo json_encode(['status' => 'error', 'message' => 'ID de cotización inválido.']);
                exit;
            }

            if (!isset($_FILES['pdf_cotizacion']) || $_FILES['pdf_cotizacion']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['status' => 'error', 'message' => 'No se recibió el archivo PDF generado.']);
                exit;
            }

            // 🛡️ VALIDACIÓN ZERO TRUST DEL ARCHIVO (Tamaño + MIME real + Firma binaria %PDF)
            $archivo = $_FILES['pdf_cotizacion'];
            if ($archivo['size'] <= 0 || $archivo['size'] > 10 * 1024 * 1024) {
                echo json_encode(['status' => 'error', 'message' => 'El tamaño del PDF no es válido (Máx. 10MB).']);
                exit;
            }

            $mime_real = function_exists('finfo_open')
                ? finfo_file(finfo_open(FILEINFO_MIME_TYPE), $archivo['tmp_name'])
                : 'application/pdf';

            $cabecera = file_get_contents($archivo['tmp_name'], false, null, 0, 4);
            if ($mime_real !== 'application/pdf' || $cabecera !== '%PDF') {
                echo json_encode(['status' => 'error', 'message' => 'ALERTA DE SEGURIDAD: El archivo recibido no es un PDF auténtico.']);
                exit;
            }

            $datosCliente = obtenerDatosClientePorCotizacion($pdo, $id_cotizacion);
            if (!$datosCliente || empty($datosCliente['correo']) || !filter_var($datosCliente['correo'], FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['status' => 'error', 'message' => 'El solicitante no tiene un correo electrónico válido registrado.']);
                exit;
            }

            $folio = !empty($datosCliente['folio_especial'])
                ? (string)$datosCliente['folio_especial']
                : str_pad((string)$id_cotizacion, 5, '0', STR_PAD_LEFT);
            $folioLimpio = preg_replace('/[^A-Za-z0-9_-]/', '', $folio);

            // Ruta portable: MAMP local (assets/pdf/Cotizaciones/) y VPS producción
            $directorioPdf = __DIR__ . '/../assets/pdf/Cotizaciones/';
            if (!is_dir($directorioPdf)) {
                mkdir($directorioPdf, 0755, true);
            }

            // 🧹 LIMPIEZA PREVIA: Borra cualquier PDF anterior de esta cotización
            $pdfsAnteriores = glob($directorioPdf . 'COT_' . $id_cotizacion . '_*.pdf');
            if ($pdfsAnteriores) {
                foreach ($pdfsAnteriores as $archivoViejo) {
                    if (is_file($archivoViejo)) {
                        unlink($archivoViejo);
                    }
                }
            }

            $nombreArchivoDisco  = 'COT_' . $id_cotizacion . '_' . $folioLimpio . '.pdf';
            $nombreArchivoVisual = 'COTLAN_' . $folioLimpio . '.pdf';
            $rutaAbsoluta        = $directorioPdf . $nombreArchivoDisco;

            if (!move_uploaded_file($archivo['tmp_name'], $rutaAbsoluta)) {
                echo json_encode(['status' => 'error', 'message' => 'Error de permisos al guardar el PDF en assets/pdf/Cotizaciones/.']);
                exit;
            }

            // Formateo inteligente del saludo
            $nombre_pila = trim((string)$datosCliente['nombre']);
            $apellido_pat = trim((string)($datosCliente['apellido_pat'] ?? ''));
            $palabras_nombre = array_filter(explode(' ', $nombre_pila));
            $nombre_saludo = (count($palabras_nombre) >= 2) ? $nombre_pila : trim($nombre_pila . ' ' . $apellido_pat);

            $ruta_mail = __DIR__ . '/../mails/mail_enviar_cotizacion_local.php';
            if (!file_exists($ruta_mail)) {
                echo json_encode(['status' => 'error', 'message' => 'No se encontró mails/mail_enviar_cotizacion.php.']);
                exit;
            }

            require_once $ruta_mail;
            $enviado = enviarCorreoCotizacionComercial(
                $datosCliente['correo'],
                $nombre_saludo,
                $folio,
                (string)($datosCliente['categoria'] ?? 'Nuevo'),
                $rutaAbsoluta,
                $nombreArchivoVisual
            );

            if ($enviado) {
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Cotización #' . $folio . ' guardada y enviada con su anexo Excel correctamente.'
                ]);
            } else {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'El PDF se guardó, pero falló el envío SMTP. Revisa el error_log.'
                ]);
            }
            exit;
        } */

        exit;
    }
}catch (\Throwable $e) { // 🛡️ \Throwable atrapa tanto Exceptions como Errores Fatales en PHP 8+
    error_log('[' . date('Y-m-d H:i:s') . '] Error api_ver_cotizaciones: ' . $e->getMessage() . ' (Línea ' . $e->getLine() . ')');
    http_response_code(500);
    echo json_encode([
        'status' => 'error', 
        'message' => 'Falla en el servidor: ' . $e->getMessage() . ' (Línea ' . $e->getLine() . ')'
    ]);
}