<?php
declare(strict_types=1);

/**
 * GET /php/documentos/listar.php
 * Documentos que el usuario puede ver (ver reglas en _documentos.php).
 */

require_once __DIR__ . '/_documentos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    responder(200, ['ok' => true, 'data' => [
        'documentos' => documentosVisibles($conexion, $sesion),
        'carpetas'   => CARPETAS_DOCUMENTOS,
    ]]);
} catch (Throwable $e) {
    errorInterno($e, 'documentos/listar.php');
}
