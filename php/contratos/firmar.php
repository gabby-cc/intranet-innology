<?php
declare(strict_types=1);

/**
 * POST /php/contratos/firmar.php   (JSON, solo el cliente dueño del contrato)
 *   { id, firma: 'data:image/png;base64,...', acepto: true }
 *
 * El contrato debe estar "Enviado" o "Visto". Queda "Firmado" con fecha, IP y la imagen de la firma (tabla firmas),
 * y se guarda una copia del PDF con la hoja de firma al final (el original no se toca); su huella SHA-256 queda
 * en el historial. Después se avisa a quienes tienen el módulo Contratos (campana + correo) y se le manda al
 * cliente su copia firmada por correo.
 *
 * Si Google Drive no entrega el PDF original, no se firma (no habría constancia de qué se firmó). Si lo que falla es
 * subir la copia firmada, la firma vale igual: la copia se queda en el hosting y se pasa a Drive desde el Panel.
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
    exigirNivelContratos($sesion, 'cliente');

    $datos = leerJson();
    $idContrato = (int)($datos['id'] ?? 0);
    $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    if (!in_array($contrato['estado'], [ESTADO_ENVIADO, ESTADO_VISTO], true)) {
        throw new LogicException("Este contrato está «{$contrato['estado']}»: ya no se puede firmar.");
    }
    if (($datos['acepto'] ?? false) !== true) {
        throw new InvalidArgumentException('Marca la casilla para confirmar que leíste y aceptas el contrato.');
    }
    $firmaDataUrl = (string)($datos['firma'] ?? '');
    $png = bytesDeFirma($firmaDataUrl);

    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    $ahora = date('Y-m-d H:i:s');

    // PDF que se firmó: la versión más reciente del contrato
    set_time_limit(180);
    $docOriginal = documentoPrincipal($conexion, $idContrato);
    $bytesOriginal = $docOriginal !== null ? contenidoDocumento($conexion, $docOriginal) : null;
    if ($bytesOriginal !== null) {
        $tmpOriginal = (string)tempnam(sys_get_temp_dir(), 'contrato');
        file_put_contents($tmpOriginal, $bytesOriginal);
        unset($bytesOriginal);
    }

    // La copia firmada se arma antes de guardar nada; si falla, la firma se registra igual (sin copia)
    $firmado = null;
    try {
        $firmado = generarPdfFirmado($contrato, $docOriginal, $tmpOriginal, $png, $ip, $ahora);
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

    $conexion->begin_transaction();
    try {
        // Se bloquea el contrato y se vuelve a revisar: si se firmó o canceló hace un instante, no se firma dos veces
        $st = $conexion->prepare('SELECT id_contrato FROM contratos WHERE id_contrato = ? FOR UPDATE');
        $st->bind_param('i', $idContrato);
        $st->execute();
        $st->get_result()->free();   // hay que leer el resultado antes de la siguiente consulta
        $contrato = contratoOFalla($conexion, $sesion, $idContrato);
        if (!in_array($contrato['estado'], [ESTADO_ENVIADO, ESTADO_VISTO], true)) {
            throw new LogicException("Este contrato está «{$contrato['estado']}»: ya no se puede firmar.");
        }

        $idCliente = (int)$sesion['id'];
        $st = $conexion->prepare('INSERT INTO firmas (id_contrato, id_cliente, firma_digital, ruta_firma, fecha_firma, ip_firma) VALUES (?, ?, ?, NULL, ?, ?)');
        $st->bind_param('iisss', $idContrato, $idCliente, $firmaDataUrl, $ahora, $ip);
        $st->execute();

        $idFirmado = idEstadoContrato($conexion, ESTADO_FIRMADO);
        $st = $conexion->prepare('UPDATE contratos SET id_estado = ?, fecha_firma = ?, ip_firma = ?, fecha_actualizacion = NOW() WHERE id_contrato = ?');
        $st->bind_param('issi', $idFirmado, $ahora, $ip, $idContrato);
        $st->execute();

        $comentario = "Firmado electrónicamente por {$sesion['nombre']}" . ($ip !== '' ? " desde la IP {$ip}" : '') . '.';
        if ($firmado !== null) {
            registrarDocumento($conexion, $idContrato, $idCliente, $firmado['completo'] ? TIPO_FIRMADO : TIPO_CONSTANCIA, $firmado['nombre'], $alm, $sesion);
            $comentario .= ($firmado['completo'] ? ' Se generó el PDF firmado' : ' Se generó la constancia de firma')
                . " (huella SHA-256: {$firmado['hash']}).";
        } else {
            $comentario .= ' No se pudo generar el PDF firmado.';
        }
        registrarHistorialContrato($conexion, $idContrato, $contrato['estado'], ESTADO_FIRMADO, $comentario);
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
    notificar($conexion, array_map(static fn(array $f): array => ['empleado', (int)$f['id_empleado']], $responsables),
        'contrato', 'Contrato firmado', "{$contrato['empresa']} firmó el contrato {$contrato['folio']} «{$contrato['titulo']}».");

    // El cliente recibe la respuesta ya; los correos (con el PDF adjunto) salen después
    responderYSeguir(200, ['ok' => true, 'data' => [
        'contrato'   => $contrato,
        'documentos' => documentosContrato($conexion, $sesion, $contrato),
        'firma'      => firmaContrato($conexion, $idContrato),
        'historial'  => historialContrato($conexion, $idContrato),
        'pdfFirmado' => $firmado !== null,
    ]]);

    $filas = filasCorreoContrato($contrato);
    unset($filas['Fecha límite']);
    $filas['Firmado'] = date('d/m/Y H:i', strtotime($ahora));
    $filas['Firmante'] = $contrato['contacto'];
    $enlace = enlaceContrato($conexion, $contrato['folio']);
    $asunto = "Contrato {$contrato['folio']} firmado: {$contrato['titulo']}";

    foreach ($responsables as $r) {
        enviarCorreoContrato(
            $conexion, (string)$r['correo'], 'contrato_firmado', nombreEmpleado($r['nombre'], $r['apellido_paterno'], $r['apellido_materno']),
            "{$contrato['empresa']} firmó el contrato {$contrato['folio']}",
            'El cliente firmó electrónicamente el contrato.' . ($adjuntos !== [] ? ' Te enviamos la copia firmada en el archivo adjunto.' : ''),
            $filas, 'Ver el contrato', $enlace, $asunto, $adjuntos
        );
    }
    enviarCorreoContrato(
        $conexion, $contrato['correoCliente'], 'contrato_firmado', $contrato['contacto'],
        "Firmaste el contrato {$contrato['folio']}",
        'Gracias, tu firma quedó registrada.' . ($adjuntos !== [] ? ' Te enviamos tu copia firmada en el archivo adjunto.' : ' Puedes descargar tu copia desde la intranet.'),
        $filas, 'Ver el contrato', $enlace, $asunto, $adjuntos
    );
    exit;

} catch (Throwable $e) {
    if ($rutaFirmado !== null) {
        deshacerEnDrive($conexion, $alm);
        borrarArchivo($rutaFirmado);
    }
    responderErrorContratos($e, 'contratos/firmar.php');
}
