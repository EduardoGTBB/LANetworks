<?php

declare(strict_types=1);
session_start();

$formato_req = strtolower(trim((string)($_GET['formato'] ?? 'csv')));
$es_json     = ($formato_req === 'json');

// 🛡️ ZERO TRUST: Validar sesión activa (Solo personal interno LAN)
if (!isset($_SESSION['id_user_admin']) || isset($_SESSION['id_usuario_cliente'])) {
    http_response_code(403);
    if ($es_json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'Acceso denegado. Función exclusiva para personal de LAN.']);
    } else {
        exit('Acceso denegado. Función exclusiva para personal de LAN.');
    }
    exit;
}

require_once 'config.php';
require_once '../lib/funciones_db.php';

/**
 * 🛡️ Previene Formula Injection (Excel / DDE Injection) en celdas de texto
 * manteniendo intactos los tipos numéricos (int/float) para Aspel SAE.
 */
function sanitizarCeldaExcel(mixed $valor): string|int|float
{
    if (is_int($valor) || is_float($valor)) {
        return $valor;
    }

    $texto = (string)($valor ?? '');
    if ($texto !== '' && preg_match('/^[=+\-@\t\r]/', $texto) === 1) {
        return "'" . $texto;
    }

    return $texto;
}

/**
 * Sanitiza una fila completa para salida JSON/SheetJS o CSV
 */
function sanitizarFilaExcel(array $fila): array
{
    return array_map('sanitizarCeldaExcel', $fila);
}

/**
 * Helper compatible con PHP 8.0 - 8.4 para respaldo CSV
 */
function escribirFilaCsv($stream, array $fila): void
{
    fputcsv($stream, sanitizarFilaExcel($fila), ',', '"', '\\');
}

try {
    // 1. CAPTURAR Y VALIDAR FILTROS CON LISTAS BLANCAS
    $tiposPermitidos = ['comercial', 'laboratorio', 'modelos'];
    $tipo_req        = (string)($_GET['tipo'] ?? 'comercial');
    $tipo_reporte    = in_array($tipo_req, $tiposPermitidos, true) ? $tipo_req : 'comercial';

    $scopesPermitidos = ['todas', 'mis_cotizaciones'];
    $scope_req        = (string)($_GET['scope'] ?? 'todas');
    $scope            = in_array($scope_req, $scopesPermitidos, true) ? $scope_req : 'todas';

    $labsPermitidos  = ['evamsa', '4p'];
    $lab_req         = (string)($_GET['laboratorio'] ?? 'evamsa');
    $laboratorio_req = in_array($lab_req, $labsPermitidos, true) ? $lab_req : 'evamsa';

    $id_admin   = (int)$_SESSION['id_user_admin'];
    $id_cliente = 0;

    // 🛡️ ZERO TRUST: Validar permiso real si solicitan scope=todas sin ser perfil admin
    $es_admin = (isset($_SESSION['perfil']) && $_SESSION['perfil'] === 'admin');
    if ($scope === 'todas' && !$es_admin) {
        $stmtPerm = $pdo->prepare("SELECT mp_ver_todas_cotiz FROM usuarios_admin WHERE id_user_admin = ?");
        $stmtPerm->execute([$id_admin]);
        if ($stmtPerm->fetchColumn() !== 'Activado') {
            $scope = 'mis_cotizaciones';
        }
    }

    $estatus   = trim((string)($_GET['estatus'] ?? ''));
    $categoria = trim((string)($_GET['categoria'] ?? ''));
    $busqueda  = trim((string)($_GET['search'] ?? ''));

    // Validación estricta de fechas YYYY-MM-DD
    $fecha_inicio_raw = trim((string)($_GET['fecha_inicio'] ?? ''));
    $fecha_fin_raw    = trim((string)($_GET['fecha_fin'] ?? ''));
    $fecha_inicio     = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_inicio_raw) ? $fecha_inicio_raw : '';
    $fecha_fin        = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_fin_raw) ? $fecha_fin_raw : '';

    // Validación de rango de folios conservando sufijos (Ej: 10-N a 20-N)
    $pedido_inicio_raw = strtoupper(trim((string)($_GET['pedido_inicio'] ?? '')));
    $pedido_fin_raw    = strtoupper(trim((string)($_GET['pedido_fin'] ?? '')));
    $pedido_inicio     = preg_match('/^[0-9]+(-[A-Z]+)?$/', $pedido_inicio_raw) ? $pedido_inicio_raw : '';
    $pedido_fin        = preg_match('/^[0-9]+(-[A-Z]+)?$/', $pedido_fin_raw) ? $pedido_fin_raw : '';

    // 2. EXTRAER DATOS DESDE BD
    $datos = obtenerReporteExportacion(
        $pdo,
        $estatus,
        $categoria,
        $busqueda,
        $scope,
        $id_admin,
        $id_cliente,
        $fecha_inicio,
        $fecha_fin,
        $pedido_inicio,
        $pedido_fin
    );

    $fecha_actual      = date('Y-m-d_H-i');
    $nombre_lab_sufijo = ($tipo_reporte === 'laboratorio') ? '_LAB_' . strtoupper($laboratorio_req) : '';
    $nombre_base       = 'Reporte_' . ucfirst($tipo_reporte) . '_LAN' . $nombre_lab_sufijo . "_{$fecha_actual}";

    // =========================================================================
    // 3. CONSTRUCCIÓN DE MATRIZ DE DATOS (NÚMEROS PUROS PARA .XLS / ASPEL SAE)
    // =========================================================================
    $filas_excel      = [];
    $columnas_moneda  = [];
    $anchos_columnas  = [];
    $nombre_hoja      = 'Reporte';
    $total_registros  = 0;

    if ($tipo_reporte === 'modelos') {
        $nombre_hoja     = 'Modelos';
        $columnas_moneda = [5, 6, 7, 8];
        $anchos_columnas = [14, 18, 22, 42, 22, 16, 20, 16, 18, 22];

        // Fila 1 = Encabezados (estructura limpia para Aspel SAE y Excel)
        $filas_excel[] = [
            'COTIZACION',
            'CLAVE / MODELO',
            'CONDICIÓN (NUEVO/USADO)',
            'DESCRIPCION',
            'CANTIDAD TOTAL VENDIDA',
            'PRECIO UNITARIO',
            'SUBTOTAL ACUMULADO',
            'IVA ACUMULADO',
            'TOTAL ACUMULADO',
            'PLAZA'
        ];

        $agrupado_cot_modelo = [];
        $totales_por_modelo  = [];

        foreach ($datos as $row) {
            $id_cot    = (int)$row['id_cotizacion'];
            $folio     = !empty($row['folio_especial'])
                ? trim((string)$row['folio_especial'])
                : str_pad((string)$id_cot, 5, '0', STR_PAD_LEFT);
            $folio_num = (int)preg_replace('/[^0-9]/', '', $folio);
            $clave     = trim((string)$row['clave_product']);
            $p_unit    = round((float)$row['precio_unitario'], 2);
            $llave     = $id_cot . '|' . $clave . '|' . number_format($p_unit, 2, '.', '');

            if (!isset($agrupado_cot_modelo[$llave])) {
                $condicion_equipo = trim((string)($row['estado_product'] ?? $row['categoria'] ?? 'N/A'));
                $plaza_limpia     = trim((string)($row['nombre_plaza'] ?? ''));

                $agrupado_cot_modelo[$llave] = [
                    'id_cotizacion'   => $id_cot,
                    'folio_num'       => $folio_num,
                    'cotizacion'      => $folio,
                    'clave'           => $clave,
                    'condicion'       => mb_strtoupper($condicion_equipo, 'UTF-8'),
                    'descripcion'     => trim((string)$row['descripcion_product']),
                    'cantidad'        => 0,
                    'precio_unitario' => $p_unit,
                    'subtotal'        => 0.0,
                    'iva'             => 0.0,
                    'total'           => 0.0,
                    'plaza'           => $plaza_limpia !== '' ? mb_strtoupper($plaza_limpia, 'UTF-8') : 'SIN ESPECIFICAR'
                ];
            }

            $qty = (int)$row['cantidad'];
            $sub = (float)$row['precio_extendido'];
            $iva = $sub * ((float)$row['porcentaje_iva'] / 100);

            $agrupado_cot_modelo[$llave]['cantidad'] += $qty;
            $agrupado_cot_modelo[$llave]['subtotal'] += $sub;
            $agrupado_cot_modelo[$llave]['iva']      += $iva;
            $agrupado_cot_modelo[$llave]['total']    += ($sub + $iva);
        }

        // Orden descendente estricto por número de folio de cotización (ej. 00134-N -> 00127-N)
        $filas_ordenadas = array_values($agrupado_cot_modelo);
        usort($filas_ordenadas, static function (array $a, array $b): int {
            $cmpFolio = $b['folio_num'] <=> $a['folio_num'];
            if ($cmpFolio !== 0) {
                return $cmpFolio;
            }

            // Desempate si coinciden números de distintas categorías (ej. 00051-N y 00051-U)
            $cmpId = $b['id_cotizacion'] <=> $a['id_cotizacion'];
            if ($cmpId !== 0) {
                return $cmpId;
            }

            // Dentro de la misma cotización, orden alfabético por clave de producto
            return strcmp($a['clave'], $b['clave']);
        });

        $total_registros     = count($filas_ordenadas);
        $gran_total_cantidad = 0;
        $gran_total_subtotal = 0.0;
        $gran_total_iva      = 0.0;
        $gran_total_general  = 0.0;

        foreach ($filas_ordenadas as $item) {
            $gran_total_cantidad += $item['cantidad'];
            $gran_total_subtotal += $item['subtotal'];
            $gran_total_iva      += $item['iva'];
            $gran_total_general  += $item['total'];

            $filas_excel[] = sanitizarFilaExcel([
                $item['cotizacion'],
                $item['clave'],
                $item['condicion'],
                $item['descripcion'],
                $item['cantidad'],
                round($item['precio_unitario'], 2),
                round($item['subtotal'], 2),
                round($item['iva'], 2),
                round($item['total'], 2),
                $item['plaza']
            ]);
        }

        if ($total_registros > 0) {
            $filas_excel[] = sanitizarFilaExcel([
                '',
                '',
                '',
                'TOTAL GENERAL',
                $gran_total_cantidad,
                '',
                round($gran_total_subtotal, 2),
                round($gran_total_iva, 2),
                round($gran_total_general, 2),
                ''
            ]);
        }
    } else {
        if ($tipo_reporte === 'laboratorio') {
            $nombre_hoja     = 'Lab_' . strtoupper($laboratorio_req);
            $titulo_lab      = ($laboratorio_req === 'evamsa') ? 'COSTO EVAMSA' : 'COSTO 4PLAB';
            $columnas_moneda = [5];
            $anchos_columnas = [10, 14, 20, 34, 16, 16, 40, 26, 16, 24, 42, 20];

            $filas_excel[] = [
                'CANTIDAD', 'FOLIO', 'FECHA AUTORIZACION', 'RAZON SOCIAL', 'CLAVE',
                $titulo_lab, 'DESCRIPCION', 'PTOS CALIBRACION', 'ID EQUIPO',
                'SUCURSAL', 'DOM SUCURSAL', 'PLAZA'
            ];
        } else {
            $nombre_hoja     = 'Comercial';
            $columnas_moneda = [6, 7, 8, 9, 10];
            $anchos_columnas = [10, 14, 20, 34, 16, 42, 16, 16, 14, 16, 16, 20];

            $filas_excel[] = [
                'CANTIDAD', 'FOLIO', 'FECHA AUTORIZACION', 'RAZON SOCIAL', 'CLAVE',
                'DESCRIPCION', 'PRECIO UNITARIO', 'SUBTOTAL', 'IVA', 'TOTAL',
                'TOTAL PEDIDO', 'PLAZA'
            ];
        }

        $cotizaciones_agrupadas = [];
        foreach ($datos as $row) {
            $cotizaciones_agrupadas[$row['id_cotizacion']][] = $row;
        }

        $total_registros = count($datos);

        foreach ($cotizaciones_agrupadas as $filas) {
            $suma_total   = 0.0;
            $folio_actual = '';
            $total_items  = count($filas);

            if ($tipo_reporte !== 'laboratorio') {
                foreach ($filas as $row) {
                    $subtotal_calc = (float)$row['precio_extendido'];
                    $pct_iva_calc  = (float)$row['porcentaje_iva'];
                    $iva_calc      = $subtotal_calc * ($pct_iva_calc / 100);
                    $suma_total   += ($subtotal_calc + $iva_calc);
                }
            }

            foreach ($filas as $index => $row) {
                $folio_actual = !empty($row['folio_especial'])
                    ? (string)$row['folio_especial']
                    : str_pad((string)$row['id_cotizacion'], 5, '0', STR_PAD_LEFT);
                // $fecha_cot   = (string)$row['fecha_cot'];
                $fecha_aut_raw = trim((string)($row['fecha_autorizacion'] ?? ''));
                $fecha_cot_raw = trim((string)($row['fecha_cot'] ?? ''));

                // Prioriza fecha de autorización; si es histórica o aún no está autorizada, respalda con fecha_cot
                $fecha_efectiva = ($fecha_aut_raw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $fecha_aut_raw) === 1)
                    ? substr($fecha_aut_raw, 0, 10)
                    : (preg_match('/^\d{4}-\d{2}-\d{2}/', $fecha_cot_raw) === 1 ? substr($fecha_cot_raw, 0, 10) : '');
                $empresa     = (string)$row['razon_social'];
                $cantidad    = (int)$row['cantidad'];
                $clave       = (string)$row['clave_product'];
                $plaza       = (string)($row['nombre_plaza'] ?? 'N/A');
                $descripcion = trim((string)$row['descripcion_product']);
                $ptos_calib  = trim((string)($row['puntos_calibracion'] ?? ''));
                $equipo_id   = trim((string)($row['equipo_id'] ?? ''));

                if ($tipo_reporte === 'laboratorio') {
                    $ptos_calib_format  = $ptos_calib !== '' ? str_replace(["\r\n", "\r", "\n"], ' ', $ptos_calib) : 'N/A';

                    // $equipo_id_format   = str_ends_with($folio_actual, '-N') ? '' : ($equipo_id !== '' ? $equipo_id : 'N/A');
                    $es_equipo_nuevo = str_ends_with($folio_actual, '-N')
                        || strtoupper(trim((string)($row['categoria'] ?? ''))) === 'NUEVO';

                    if ($es_equipo_nuevo) {
                        $equipo_id_format = 'N/A';
                    } else {
                        $equipo_id_format = ($equipo_id !== '') ? $equipo_id : 'SIN ID';
                    }

                    $costo_lab_unitario = ($laboratorio_req === 'evamsa') ? (float)$row['pl_evamsa'] : (float)$row['pl_4p'];
                    $costo_lab_total    = round($costo_lab_unitario * $cantidad, 2);

                    $sucursal  = (string)($row['nombre_sucursal'] ?? 'N/A');
                    $calle     = trim((string)($row['calle'] ?? ''));
                    $num_ext   = trim((string)($row['num_ext'] ?? ''));
                    $num_int   = trim((string)($row['num_int'] ?? ''));
                    $colonia   = trim((string)($row['colonia'] ?? ''));
                    $municipio = trim((string)($row['municipio'] ?? ''));
                    $estado    = trim((string)($row['estado'] ?? ''));
                    $cp        = trim((string)($row['cp'] ?? ''));

                    $partes_domicilio = [];
                    if ($calle !== '') {
                        $direccion_calle = $calle;
                        if ($num_ext !== '') $direccion_calle .= ' ' . $num_ext;
                        if ($num_int !== '') $direccion_calle .= ' Int. ' . $num_int;
                        $partes_domicilio[] = $direccion_calle;
                    }
                    if ($colonia !== '')   $partes_domicilio[] = 'Col. ' . $colonia;
                    if ($municipio !== '') $partes_domicilio[] = $municipio;
                    if ($estado !== '')    $partes_domicilio[] = $estado;
                    if ($cp !== '')        $partes_domicilio[] = 'C.P. ' . $cp;

                    $domicilio = !empty($partes_domicilio) ? implode(', ', $partes_domicilio) : 'N/A';

                    $filas_excel[] = sanitizarFilaExcel([
                        $cantidad,
                        $folio_actual,
                        // $fecha_cot,
                        $fecha_efectiva,
                        $empresa,
                        $clave,
                        $costo_lab_total,
                        $descripcion,
                        $ptos_calib_format,
                        $equipo_id_format,
                        $sucursal,
                        $domicilio,
                        $plaza
                    ]);
                } else {
                    $p_unitario       = round((float)$row['precio_unitario'], 2);
                    $subtotal         = round((float)$row['precio_extendido'], 2);
                    $pct_iva          = (float)$row['porcentaje_iva'];
                    $iva              = round($subtotal * ($pct_iva / 100), 2);
                    $total            = round($subtotal + $iva, 2);
                    $val_total_pedido = ($index === $total_items - 1) ? round($suma_total, 2) : '';

                    $filas_excel[] = sanitizarFilaExcel([
                        $cantidad,
                        $folio_actual,
                        // $fecha_cot,
                        $fecha_efectiva,
                        $empresa,
                        $clave,
                        $descripcion,
                        $p_unitario,
                        $subtotal,
                        $iva,
                        $total,
                        $val_total_pedido,
                        $plaza
                    ]);
                }
            }

            if ($tipo_reporte !== 'laboratorio') {
                $filas_excel[] = [
                    '', '', '', '', '', '', '',
                    '▶ FIN DEL FOLIO ' . $folio_actual,
                    '', '', '', ''
                ];
                $filas_excel[] = [];
            }
        }
    }

    // =========================================================================
    // 4A. SALIDA JSON PARA SHEETJS (.XLS BIFF8 EN NAVEGADOR)
    // =========================================================================
    if ($es_json) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        echo json_encode([
            'status'       => 'success',
            'filename'     => $nombre_base . '.xls',
            'sheetName'    => substr($nombre_hoja, 0, 31),
            'totalRows'    => $total_registros,
            'currencyCols' => $columnas_moneda,
            'colWidths'    => array_map(static fn(int $w): array => ['wch' => $w], $anchos_columnas),
            'rows'         => $filas_excel
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }

    // =========================================================================
    // 4B. SALIDA CSV DE RESPALDO (Para vistas aún no migradas a JSON)
    // =========================================================================
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombre_base . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Pragma: no-cache');
    header('Expires: 0');

    $salida = fopen('php://output', 'w');
    fwrite($salida, "\xEF\xBB\xBF");

    foreach ($filas_excel as $idxFila => $fila) {
        if ($idxFila > 0 && !empty($fila)) {
            foreach ($columnas_moneda as $colIdx) {
                if (isset($fila[$colIdx]) && is_numeric($fila[$colIdx])) {
                    $fila[$colIdx] = '$' . number_format((float)$fila[$colIdx], 2);
                }
            }
        }
        escribirFilaCsv($salida, $fila);
    }

    fclose($salida);
    exit;
} catch (\Throwable $e) {
    error_log('[' . date('Y-m-d H:i:s') . '] Error api_exportar_excel: ' . $e->getMessage() . ' (Línea ' . $e->getLine() . ')');
    http_response_code(500);
    if ($es_json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status'  => 'error',
            'message' => 'Ocurrió un error interno al generar el reporte. Intenta nuevamente.'
        ]);
    } else {
        exit('Ocurrió un error interno al generar el reporte. Intenta nuevamente.');
    }
}