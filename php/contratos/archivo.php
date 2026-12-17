<?php
declare(strict_types=1);

/**
 * GET /php/contratos/archivo.php?id=<id_documento>[&ver=1]
 * Entrega el PDF de un contrato solo a quien puede ver ese contrato
 * (módulo Contratos: todos; cliente: los suyos que ya se le enviaron).
 */

require_once __DIR__ . '/_contratos.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin', 'cliente');

    $id = (int)($_GET['id'] ?? 0);
    $st = $conexion->prepare('SELECT id_contrato, nombre_archivo, ruta_local FROM documentos WHERE id_documento = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $doc = $st->get_result()->fetch_assoc();
    if (!$doc) {
        responder(404, ['ok' => false, 'error' => 'El documento no existe o no tienes acceso a él.']);
    }
    contratoOFalla($conexion, $sesion, (int)$doc['id_contrato']);   // responde 404 si no puede ver el contrato

    enviarArchivo(rutaDocumentoContrato((string)$doc['ruta_local']), (string)$doc['nombre_archivo'], !empty($_GET['ver']));

} catch (Throwable $e) {
    errorInterno($e, 'contratos/archivo.php');
}
