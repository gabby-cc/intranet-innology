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
 * Igual que responder(), pero el script SIGUE corriendo después de contestar: el navegador recibe la respuesta
 * completa al instante y lo lento (por ejemplo, enviar correos) se hace después, sin que nadie espere.
 * Al terminar ese trabajo hay que llamar a exit.
 */
function responderYSeguir(int $codigo, array $payload): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();   // que las demás peticiones de esta persona no esperen a que acabe
    }
    ignore_user_abort(true);
    set_time_limit(120);
    if (function_exists('apache_setenv')) {
        // Apache cierra la conexión al terminar la respuesta: si no, la siguiente petición del navegador
        // podría ir por esta misma conexión y esperaría a que acabe el trabajo pendiente
        apache_setenv('nokeepalive', '1');
    }
    $cuerpo = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Length: ' . strlen($cuerpo));
    header('Connection: close');
    echo $cuerpo;
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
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
