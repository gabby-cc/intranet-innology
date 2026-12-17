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
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$rutaFirmado = null;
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

    // PDF que se firmó: el más reciente del contrato
    $st = $conexion->prepare('SELECT nombre_archivo, ruta_local FROM documentos WHERE id_contrato = ? ORDER BY fecha_subida DESC, id_documento DESC LIMIT 1');
    $st->bind_param('i', $idContrato);
    $st->execute();
    $docOriginal = $st->get_result()->fetch_assoc() ?: null;

    // La copia firmada se arma antes de guardar nada; si falla, la firma se registra igual (sin copia)
    $firmado = null;
    try {
        $firmado = generarPdfFirmado($contrato, $docOriginal, $png, $ip, $ahora);
        $rutaFirmado = $firmado['ruta'];
    } catch (Throwable $e) {
        error_log('[Innology] Contrato ' . $contrato['folio'] . ': no se pudo generar el PDF firmado: ' . $e->getMessage());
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
            $st = $conexion->prepare('INSERT INTO documentos (id_contrato, nombre_archivo, ruta_local, fecha_subida) VALUES (?, ?, ?, NOW())');
            $st->bind_param('iss', $idContrato, $firmado['nombre'], $firmado['ruta']);
            $st->execute();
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

    $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    $responsables = empleadosConModulo($conexion, MOD_CONTRATOS);
    notificar($conexion, array_map(static fn(array $f): array => ['empleado', (int)$f['id_empleado']], $responsables),
        'contrato', 'Contrato firmado', "{$contrato['empresa']} firmó el contrato {$contrato['folio']} «{$contrato['titulo']}».");

    // El cliente recibe la respuesta ya; los correos (con el PDF adjunto) salen después
    responderYSeguir(200, ['ok' => true, 'data' => [
        'contrato'   => $contrato,
        'documentos' => documentosContrato($conexion, $idContrato),
        'firma'      => firmaContrato($conexion, $idContrato),
        'historial'  => historialContrato($conexion, $idContrato),
        'pdfFirmado' => $firmado !== null,
    ]]);

    $adjuntos = [];
    if ($firmado !== null) {
        $ruta = rutaSegura($firmado['ruta']);
        if ($ruta !== null && filesize($ruta) <= 15 * 1024 * 1024) {
            $adjuntos[] = ['nombre' => $firmado['nombre'], 'tipo' => 'application/pdf', 'contenido' => (string)file_get_contents($ruta)];
        }
    }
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

} catch (InvalidArgumentException $e) {
    if ($rutaFirmado !== null) {
        borrarArchivo($rutaFirmado);
    }
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (LogicException $e) {
    if ($rutaFirmado !== null) {
        borrarArchivo($rutaFirmado);
    }
    responder(409, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($rutaFirmado !== null) {
        borrarArchivo($rutaFirmado);
    }
    errorInterno($e, 'contratos/firmar.php');
}
