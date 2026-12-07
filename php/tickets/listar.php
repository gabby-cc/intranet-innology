<?php
declare(strict_types=1);

/**
 * GET /php/tickets/listar.php
 * Tickets que el usuario puede ver (el filtro por rol lo aplica el servidor).
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';   // define $conexion
    $sesion = requerirSesion();                   // OJO: conexion.php usa $usuario para MySQL, por eso la sesión va en $sesion

    responder(200, ['ok' => true, 'data' => ['tickets' => consultarTickets($conexion, $sesion)]]);

} catch (Throwable $e) {
    errorInterno($e, 'tickets/listar.php');
}
