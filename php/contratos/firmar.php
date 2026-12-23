<?php
declare(strict_types=1);

/**
 * POST /php/contratos/firmar.php   (JSON)   { id, firma: 'data:image/png;base64,...', acepto: true }
 *
 * El contrato lo firman las dos partes, primero el cliente y después Innology Services (sql/031):
 *   1. El cliente dueño del contrato, con el contrato "Enviado" o "Visto"        → queda "Firmado por el cliente".
 *   2. Un administrador (módulo Contratos + módulo Administración), con el contrato "Firmado por el cliente" → "Firmado".
 * Cada firma se confirma una sola vez: después ya no se puede cambiar (el estado ya no lo permite y la firma no se edita).
 *
 * Cada vez se genera una copia del PDF original con la hoja de firmas al final (el original no se toca): primero con
 * la firma del cliente y la de Innology pendiente; al final, con las dos. Su huella SHA-256 queda en el historial.
 * Avisos (campana + correo): cuando firma el cliente, a quienes tienen el módulo Contratos; cuando firma Innology,
 * al cliente y a ellos, con el PDF firmado por ambas partes adjunto.
 *
 * Si Google Drive no entrega el PDF original, o el PDF ya no es el que se guardó, no se firma (no habría constancia de
 * qué se firmó). Si lo que falla es subir la copia firmada, la firma vale igual: la copia se queda en el hosting.
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$rutaFirmado = null;
$alm = null;
$tmpOriginal = null;
try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $esCliente = exigirNivelContratos($sesion, 'admin', 'cliente') === 'cliente';
    if (!$esCliente && !puedeFirmarInnology($sesion)) {
        responder(403, ['ok' => false, 'error' => 'Solo un administrador puede firmar por Innology Services.']);
    }

    $datos = leerJson();
    $idContrato = (int)($datos['id'] ?? 0);
    $contrato = contratoOFalla($conexion, $sesion, $idContrato);

    // ¿Le toca firmar a quien lo pide?
    $revisarEstado = static function (array $ct) use ($esCliente): void {
        $porFirmarCliente = in_array($ct['estado'], [ESTADO_ENVIADO, ESTADO_VISTO], true);
        if ($esCliente ? $porFirmarCliente : $ct['estado'] === ESTADO_FIRMA_CLIENTE) {
            return;
        }
        throw new LogicException(!$esCliente && $porFirmarCliente
            ? 'Primero tiene que firmar el cliente.'
            : "Este contrato está «{$ct['estado']}»: ya no se puede firmar.");
    };
    $revisarEstado($contrato);

    if (($datos['acepto'] ?? false) !== true) {
        throw new InvalidArgumentException($esCliente
            ? 'Marca la casilla para confirmar que leíste y aceptas el contrato.'
            : 'Marca la casilla para confirmar que firmas en representación de Innology Services.');
    }
    $firmaDataUrl = (string)($datos['firma'] ?? '');
    $png = bytesDeFirma($firmaDataUrl);

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    $ahora = date('Y-m-d H:i:s');
    $fechaPdf = static fn(string $f): string => date('d/m/Y H:i:s', strtotime($f)) . ' (hora del centro de México)';

    // Bloques de la hoja de firmas
    $bloqueCliente = static fn(string $png, string $fecha, string $ip): array => [
        'titulo' => 'Firma del cliente',
        'campo'  => 'firma_cliente',
        'filas'  => ['Firmante:' => $contrato['contacto'], 'Correo:' => $contrato['correoCliente'],
                     'Fecha y hora:' => $fechaPdf($fecha), 'Dirección IP:' => $ip !== '' ? $ip : 'No disponible'],
        'png'    => $png,
    ];
    if ($esCliente) {
        $bloques = [
            $bloqueCliente($png, $ahora, $ip),
            ['titulo' => 'Firma de Innology Services', 'pendiente' => 'Pendiente: la firma un administrador de Innology Services después del cliente.'],
        ];
    } else {
        $firmaCliente = firmasContrato($conexion, $idContrato)['cliente'];
        if ($firmaCliente === null || $firmaCliente['imagen'] === null) {
            throw new LogicException('No se encontró la firma del cliente de este contrato.');
        }
        $bloques = [
            $bloqueCliente(bytesDeFirma($firmaCliente['imagen']), $firmaCliente['fecha'], $firmaCliente['ip']),
            [
                'titulo' => 'Firma de Innology Services',
                'campo'  => 'firma_innology',
                'filas'  => ['Firmante:' => $sesion['nombre'], 'En representación de:' => 'Innology Services',
                             'Fecha y hora:' => $fechaPdf($ahora), 'Dirección IP:' => $ip !== '' ? $ip : 'No disponible'],
                'png'    => $png,
            ],
        ];
    }

    // PDF que se firma: la versión más reciente del contrato (el mismo para las dos firmas: después de enviarlo ya no cambia)
    set_time_limit(180);
    $docOriginal = documentoPrincipal($conexion, $idContrato);
    $bytesOriginal = $docOriginal !== null ? contenidoDocumento($conexion, $docOriginal) : null;
    if ($bytesOriginal !== null) {
        $huella = (string)($docOriginal['sha256'] ?? '');
        if ($huella !== '' && !hash_equals($huella, hash('sha256', $bytesOriginal))) {
            throw new LogicException('El PDF del contrato ya no es el que se guardó en la intranet: no se puede firmar. Avisa al administrador.');
        }
        $tmpOriginal = (string)tempnam(sys_get_temp_dir(), 'contrato');
        file_put_contents($tmpOriginal, $bytesOriginal);
        unset($bytesOriginal);
    }

    // La copia firmada se arma antes de guardar nada; si falla, la firma se registra igual (sin copia)
    $firmado = null;
    try {
        // Dentro del contrato: las firmas en sus recuadros y, cuando ya firmaron las dos partes, la fecha (sql/032)
        $ubicacion = $docOriginal !== null ? ubicacionFirmas($conexion, (int)$docOriginal['id_documento']) : [];
        $firmado = generarPdfFirmado($contrato, $docOriginal, $tmpOriginal, $bloques, !$esCliente, $ubicacion, $esCliente ? null : $ahora);
        $rutaFirmado = $firmado['ruta'];
    } catch (Throwable $e) {
        error_log('[Innology] Contrato ' . $contrato['folio'] . ': no se pudo generar el PDF firmado: ' . $e->getMessage());
    } finally {
        if ($tmpOriginal !== null) {
            @unlink($tmpOriginal);
        }
    }
    if ($firmado !== null) {
        $rutaPdf = (string)rutaSegura($firmado['ruta']);
        $enHosting = [
            'estado' => DOC_LOCAL, 'ruta' => $firmado['ruta'], 'temporal' => null, 'extension' => 'pdf', 'mime' => 'application/pdf',
            'tamano' => (int)filesize($rutaPdf), 'sha256' => $firmado['hash'], 'driveId' => null, 'carpetaId' => null,
        ];
        try {
            $alm = almacenarDocumento($conexion, $firmado['ruta'], "{$contrato['folio']} - {$firmado['nombre']}", $contrato['idCliente'],
                (int)substr($contrato['fechaCreacion'], 0, 4));
        } catch (Throwable $e) {
            error_log('[Innology] Contrato ' . $contrato['folio'] . ': la copia firmada se quedó en el hosting: ' . $e->getMessage());
            $alm = $enHosting;
        }
    }

    $nuevoEstado = $esCliente ? ESTADO_FIRMA_CLIENTE : ESTADO_FIRMADO;
    $conexion->begin_transaction();
    try {
        // Se bloquea el contrato y se vuelve a revisar: si se firmó o canceló hace un instante, no se firma dos veces
        $st = $conexion->prepare('SELECT id_contrato FROM contratos WHERE id_contrato = ? FOR UPDATE');
        $st->bind_param('i', $idContrato);
        $st->execute();
        $st->get_result()->free();   // hay que leer el resultado antes de la siguiente consulta
        $contrato = contratoOFalla($conexion, $sesion, $idContrato);
        $revisarEstado($contrato);

        $idEstado = idEstadoContrato($conexion, $nuevoEstado);
        $idFirmante = (int)$sesion['id'];
        if ($esCliente) {
            $st = $conexion->prepare(
                "INSERT INTO firmas (id_contrato, firmante, id_cliente, id_empleado, firma_digital, ruta_firma, fecha_firma, ip_firma)
                 VALUES (?, 'cliente', ?, NULL, ?, NULL, ?, ?)"
            );
            $st->bind_param('iisss', $idContrato, $idFirmante, $firmaDataUrl, $ahora, $ip);
            $st->execute();
            $st = $conexion->prepare('UPDATE contratos SET id_estado = ?, fecha_firma = ?, ip_firma = ?, fecha_actualizacion = NOW() WHERE id_contrato = ?');
            $st->bind_param('issi', $idEstado, $ahora, $ip, $idContrato);
        } else {
            $st = $conexion->prepare(
                "INSERT INTO firmas (id_contrato, firmante, id_cliente, id_empleado, firma_digital, ruta_firma, fecha_firma, ip_firma)
                 VALUES (?, 'innology', NULL, ?, ?, NULL, ?, ?)"
            );
            $st->bind_param('iisss', $idContrato, $idFirmante, $firmaDataUrl, $ahora, $ip);
            $st->execute();
            $st = $conexion->prepare('UPDATE contratos SET id_estado = ?, fecha_actualizacion = NOW() WHERE id_contrato = ?');
            $st->bind_param('ii', $idEstado, $idContrato);
        }
        $st->execute();

        $comentario = ($esCliente ? "Firmado electrónicamente por el cliente ({$sesion['nombre']})" : "Firmado electrónicamente por Innology Services ({$sesion['nombre']})")
            . ($ip !== '' ? " desde la IP {$ip}" : '')
            . (($datos['origen'] ?? '') === 'imagen' ? ', con una imagen de su firma' : '') . '.';
        if ($firmado !== null) {
            registrarDocumento($conexion, $idContrato, (int)$contrato['idCliente'], $firmado['completo'] ? TIPO_FIRMADO : TIPO_CONSTANCIA, $firmado['nombre'], $alm, $sesion);
            $comentario .= ($firmado['completo'] ? ' Se generó el PDF firmado' : ' Se generó la constancia de firma')
                . " (huella SHA-256: {$firmado['hash']}).";
        } else {
            $comentario .= ' No se pudo generar el PDF firmado.';
        }
        if ($esCliente) {
            $comentario .= ' Falta la firma de Innology Services.';
        }
        registrarHistorialContrato($conexion, $idContrato, $contrato['estado'], $nuevoEstado, $comentario);
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }
    $rutaFirmado = null;   // ya quedó registrado: no se borra

    // Los correos necesitan el PDF: si ya está en Drive, se lee antes de quitar la copia del hosting
    $adjuntos = [];
    if ($firmado !== null) {
        $ruta = rutaSegura($firmado['ruta']);
        if ($ruta !== null && filesize($ruta) <= 15 * 1024 * 1024) {
            $adjuntos[] = ['nombre' => $firmado['nombre'], 'tipo' => 'application/pdf', 'contenido' => (string)file_get_contents($ruta)];
        }
        if ($alm['temporal'] !== null) {
            borrarArchivo($alm['temporal']);
        }
    }

    $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    $responsables = empleadosConModulo($conexion, MOD_CONTRATOS);
    $aResponsables = array_map(static fn(array $f): array => ['empleado', (int)$f['id_empleado']], $responsables);
    if ($esCliente) {
        notificar($conexion, $aResponsables, 'contrato', 'Contrato firmado por el cliente',
            "{$contrato['empresa']} firmó el contrato {$contrato['folio']} «{$contrato['titulo']}». Falta la firma de Innology Services.");
    } else {
        notificar($conexion, [['cliente', $contrato['idCliente']]], 'contrato', 'Contrato firmado',
            "Innology Services firmó el contrato {$contrato['folio']} «{$contrato['titulo']}»: ya está firmado por ambas partes.");
        notificar($conexion, $aResponsables, 'contrato', 'Contrato firmado por ambas partes',
            "{$sesion['nombre']} firmó por Innology Services el contrato {$contrato['folio']} de {$contrato['empresa']}.",
            null, destinoDeSesion($sesion));
    }

    // Quien firmó recibe la respuesta ya; los correos (con el PDF adjunto) salen después
    responderYSeguir(200, ['ok' => true, 'data' => datosDetalleContrato($conexion, $sesion, $contrato) + ['pdfFirmado' => $firmado !== null]]);

    $filas = filasCorreoContrato($contrato);
    unset($filas['Fecha límite']);
    $filas['Firmado'] = date('d/m/Y H:i', strtotime($ahora));
    $filas['Firmante'] = $esCliente ? $contrato['contacto'] : "{$sesion['nombre']} (Innology Services)";
    $enlace = enlaceContrato($conexion, $contrato['folio']);

    if ($esCliente) {
        $asunto = "Contrato {$contrato['folio']} firmado por el cliente: {$contrato['titulo']}";
        foreach ($responsables as $r) {
            enviarCorreoContrato(
                $conexion, (string)$r['correo'], 'contrato_firmado', nombreEmpleado($r['nombre'], $r['apellido_paterno'], $r['apellido_materno']),
                "{$contrato['empresa']} firmó el contrato {$contrato['folio']}",
                'El cliente firmó electrónicamente el contrato. Falta la firma de Innology Services: la hace un administrador desde el detalle del contrato.'
                    . ($adjuntos !== [] ? ' Te enviamos la copia con la firma del cliente en el archivo adjunto.' : ''),
                $filas, 'Ver el contrato', $enlace, $asunto, $adjuntos
            );
        }
        enviarCorreoContrato(
            $conexion, $contrato['correoCliente'], 'contrato_firmado', $contrato['contacto'],
            "Firmaste el contrato {$contrato['folio']}",
            'Gracias, tu firma quedó registrada. Falta la firma de Innology Services; cuando firme, te enviaremos el contrato firmado por ambas partes.',
            $filas, 'Ver el contrato', $enlace, $asunto
        );
    } else {
        $asunto = "Contrato {$contrato['folio']} firmado por ambas partes: {$contrato['titulo']}";
        $conPdf = $adjuntos !== [] ? ' Te enviamos la copia firmada en el archivo adjunto.' : ' Puedes descargar la copia firmada desde la intranet.';
        enviarCorreoContrato(
            $conexion, $contrato['correoCliente'], 'contrato_firmado', $contrato['contacto'],
            "Tu contrato {$contrato['folio']} está firmado",
            'Innology Services firmó el contrato: ya está firmado por ambas partes.' . $conPdf,
            $filas, 'Ver el contrato', $enlace, $asunto, $adjuntos
        );
        foreach ($responsables as $r) {
            enviarCorreoContrato(
                $conexion, (string)$r['correo'], 'contrato_firmado', nombreEmpleado($r['nombre'], $r['apellido_paterno'], $r['apellido_materno']),
                "Contrato {$contrato['folio']} firmado por ambas partes",
                "{$sesion['nombre']} firmó por Innology Services el contrato de {$contrato['empresa']}." . $conPdf,
                $filas, 'Ver el contrato', $enlace, $asunto, $adjuntos
            );
        }
    }
    exit;

} catch (Throwable $e) {
    if ($rutaFirmado !== null) {
        deshacerEnDrive($conexion, $alm);
        borrarArchivo($rutaFirmado);
    }
    responderErrorContratos($e, 'contratos/firmar.php');
}
