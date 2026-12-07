<?php
declare(strict_types=1);

/**
 * POST /php/tickets/cerrar.php
 * Cuerpo (JSON): { idTicket }
 * Cierra el ticket (estado "Cerrado", con fecha de cierre). Solo con el módulo Administración.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivel($sesion, 'admin');

    $in = leerJson();
    $idTicket = (int)($in['idTicket'] ?? 0);
    if ($idTicket <= 0) {
        throw new InvalidArgumentException('Falta el ticket que quieres cerrar.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $conexion->begin_transaction();
    try {
        cambiarEstado($conexion, $idTicket, 'Cerrado', true);
        registrarHistorial($conexion, $idTicket, $sesion, 'cambio_estado', $ticket['estadoBD'], 'Cerrado', 'Ticket cerrado');
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Avisos: al cliente y al consultor que lo atendía
    $involucrados = involucradosTicket($conexion, $idTicket);
    $actor = destinoDeSesion($sesion);
    if ($involucrados['cliente'] !== null) {
        notificar($conexion, [['cliente', $involucrados['cliente']]], 'ticket', 'Ticket resuelto',
            "Tu ticket {$ticket['folio']} «{$ticket['titulo']}» se cerró como resuelto.", $idTicket);
    }
    if ($involucrados['consultor'] !== null) {
        notificar($conexion, [['empleado', $involucrados['consultor']]], 'ticket', 'Ticket cerrado',
            "El ticket {$ticket['folio']} que atendías se cerró.", $idTicket, $actor);
    }

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Cerró el ticket {$ticket['folio']} «{$ticket['titulo']}».", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/cerrar.php');
}
