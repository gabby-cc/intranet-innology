<?php
declare(strict_types=1);

/**
 * GET /php/contratos/archivo.php?id=<id_documento>[&ver=1]
 * Entrega un documento de un contrato (de Google Drive o del hosting) solo a quien puede ver ese contrato
 * (módulo Contratos: todos; cliente: los suyos que ya se le enviaron).
 */

require_once __DIR__ . '/_contratos.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin', 'cliente');

    $doc = documentoPorId($conexion, (int)($_GET['id'] ?? 0));
    if ($doc === null) {
        responder(404, ['ok' => false, 'error' => 'El documento no existe o no tienes acceso a él.']);
    }
    contratoOFalla($conexion, $sesion, (int)$doc['id_contrato']);   // responde 404 si no puede ver el contrato

    if ($doc['estado'] !== DOC_ALMACENADO) {
        enviarArchivo(rutaDocumentoContrato((string)$doc['ruta_local']), (string)$doc['nombre_archivo'], !empty($_GET['ver']));
    }

    session_write_close();   // la descarga de Drive tarda: que no detenga las demás peticiones de esta persona
    $bytes = (string)contenidoDocumento($conexion, $doc);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $nombre = (string)$doc['nombre_archivo'];
    $mime = (string)($doc['mime'] ?? '') ?: 'application/octet-stream';
    $enLinea = !empty($_GET['ver']) && in_array($mime, ['application/pdf', 'image/png', 'image/jpeg'], true);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header(sprintf('Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s', $enLinea ? 'inline' : 'attachment',
        preg_replace('/[^A-Za-z0-9._ -]/', '_', $nombre) ?: 'archivo', rawurlencode($nombre)));
    echo $bytes;
    exit;

} catch (ErrorDrive $e) {
    // Se abre en una pestaña o en el visor: texto simple en vez de JSON
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage();
    exit;
} catch (Throwable $e) {
    errorInterno($e, 'contratos/archivo.php');
}
