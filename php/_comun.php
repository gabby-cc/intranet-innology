<?php
declare(strict_types=1);


ini_set('display_errors', '0');
ini_set('log_errors', '1');
ob_start();

function responder(int $codigo, array $payload): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();   // descarta avisos, espacios o texto suelto
    }
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Respuesta 500 para errores inesperados.
 * Siempre queda registrado en el log; el detalle técnico solo viaja al navegador
 * cuando APP_DEBUG es true (definido en conexion.php, solo en desarrollo).
 */
function errorInterno(Throwable $e, string $contexto): never
{
    error_log('[Innology] ' . $contexto . ': ' . $e->getMessage());

    $payload = ['ok' => false, 'error' => 'Error interno del servidor.'];
    if (defined('APP_DEBUG') && APP_DEBUG === true) {
        $payload['detalle'] = $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    responder(500, $payload);
}

/** Lee el cuerpo de la petición cuando llega como JSON. */
function leerJson(): array
{
    $crudo = file_get_contents('php://input');
    $datos = json_decode($crudo === false ? '' : $crudo, true);
    return is_array($datos) ? $datos : [];
}
