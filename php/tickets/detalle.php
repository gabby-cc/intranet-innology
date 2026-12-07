<?php
declare(strict_types=1);

/**
 * GET /php/tickets/detalle.php?idTicket=5
 * Ticket con sus comentarios, soluciones documentadas, historial y horas.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $idTicket = (int)($_GET['idTicket'] ?? 0);
    if ($idTicket <= 0) {
        throw new InvalidArgumentException('Falta el ticket que quieres consultar.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, $ticket)]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/detalle.php');
}
