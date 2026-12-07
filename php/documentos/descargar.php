<?php
declare(strict_types=1);

/**
 * GET /php/documentos/descargar.php?id=<id_documento>[&ver=1]
 * Descarga un documento del módulo Documentos. El personal puede descargar cualquiera;
 * un cliente solo los que él subió.
 */

require_once __DIR__ . '/_documentos.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $id = (int)($_GET['id'] ?? 0);
    $st = $conexion->prepare('SELECT nombre_archivo, ruta_archivo, id_cliente_carga FROM documentos_intranet WHERE id_documento = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $doc = $st->get_result()->fetch_assoc();

    $esCliente = $sesion['tipo'] === 'cliente';
    if (!$doc || ($esCliente && (int)($doc['id_cliente_carga'] ?? 0) !== (int)$sesion['id'])) {
        responder(404, ['ok' => false, 'error' => 'El documento no existe o no tienes acceso a él.']);
    }

    enviarArchivo((string)$doc['ruta_archivo'], (string)$doc['nombre_archivo'], !empty($_GET['ver']));

} catch (Throwable $e) {
    errorInterno($e, 'documentos/descargar.php');
}
