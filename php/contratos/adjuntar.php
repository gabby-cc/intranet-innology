<?php
declare(strict_types=1);

/**
 * POST /php/contratos/adjuntar.php   (multipart/form-data, solo el módulo Contratos)
 * Campos: id (contrato), tipo ('Contrato' | 'Anexo'), archivo
 *   - 'Contrato': versión nueva del PDF; solo mientras está en Borrador (es la que firmará el cliente).
 *   - 'Anexo':    documento de apoyo; en cualquier estado menos Cancelado. El cliente lo ve si ya ve el contrato.
 * Responde los documentos y el historial actualizados.
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$rutaGuardada = null;
$alm = null;
try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin');
    set_time_limit(180);

    $idContrato = (int)($_POST['id'] ?? 0);
    $tipo = (string)($_POST['tipo'] ?? '');
    if (!in_array($tipo, [TIPO_CONTRATO, TIPO_ANEXO], true)) {
        throw new InvalidArgumentException('Elige el tipo de documento.');
    }
    $revisar = static function (array $contrato) use ($tipo): void {
        if ($contrato['estado'] === ESTADO_CANCELADO) {
            throw new LogicException('El contrato está cancelado: ya no se le agregan documentos.');
        }
        if ($tipo === TIPO_CONTRATO && $contrato['estado'] !== ESTADO_BORRADOR) {
            throw new LogicException('El PDF del contrato solo se cambia mientras está en borrador.');
        }
    };
    $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    $revisar($contrato);

    $archivos = archivosDeCampo('archivo');
    $info = guardarArchivo($archivos[0] ?? null, $tipo === TIPO_CONTRATO ? ['pdf'] : EXT_ANEXOS, MAX_PDF_CONTRATO, CARPETA_CONTRATOS);
    $rutaGuardada = $info['ruta'];

    // Primero el archivo y después el registro: si la subida falla, en la base no queda nada
    $alm = almacenarDocumento($conexion, $info['ruta'], "{$contrato['folio']} - {$info['nombre']}", $contrato['idCliente'],
        (int)substr($contrato['fechaCreacion'], 0, 4));

    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare('SELECT id_contrato FROM contratos WHERE id_contrato = ? FOR UPDATE');
        $st->bind_param('i', $idContrato);
        $st->execute();
        $st->get_result()->free();
        // Mientras se subía, alguien pudo enviarlo o cancelarlo
        $contrato = consultarContratos($conexion, $sesion, $idContrato)[0] ?? throw new LogicException('El contrato ya no existe.');
        $revisar($contrato);
        registrarDocumento($conexion, $idContrato, $contrato['idCliente'], $tipo, $info['nombre'], $alm, $sesion);
        registrarHistorialContrato($conexion, $idContrato, $contrato['estado'], $contrato['estado'],
            ($tipo === TIPO_CONTRATO ? 'Nueva versión del contrato' : 'Anexo agregado') . " por {$sesion['nombre']}: {$info['nombre']}");
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }
    $rutaGuardada = null;
    if ($alm['temporal'] !== null) {
        borrarArchivo($alm['temporal']);
    }

    responder(201, ['ok' => true, 'data' => [
        'contrato'   => $contrato,
        'documentos' => documentosContrato($conexion, $sesion, $contrato),
        'firma'      => firmaContrato($conexion, $idContrato),
        'historial'  => historialContrato($conexion, $idContrato),
    ]]);

} catch (Throwable $e) {
    if ($rutaGuardada !== null) {
        deshacerEnDrive($conexion, $alm);
        borrarArchivo($rutaGuardada);
    }
    responderErrorContratos($e, 'contratos/adjuntar.php');
}
