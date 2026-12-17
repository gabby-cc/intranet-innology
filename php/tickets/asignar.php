<?php
declare(strict_types=1);

/**
 * POST /php/tickets/asignar.php
 * Cuerpo (JSON): { idTicket, idConsultor, observaciones? }
 * Asigna o reasigna el ticket. Solo con el módulo Administración. El consultor debe ser un empleado
 * activo con acceso al módulo Tickets (lo decide la base de datos, no una lista fija de roles).
 * Guarda la fecha de asignación, reinicia el conteo de recordatorios y le manda un correo al consultor que lo recibe.
 */

require_once __DIR__ . '/_tickets.php';
require_once __DIR__ . '/_correo_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivel($sesion, 'admin');

    $in = leerJson();
    $idTicket = (int)($in['idTicket'] ?? 0);
    $idConsultor = (int)($in['idConsultor'] ?? 0);
    $observaciones = trim((string)($in['observaciones'] ?? ''));
    if ($idTicket <= 0 || $idConsultor <= 0) {
        throw new InvalidArgumentException('Selecciona un consultor.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $consultor = consultorParaTicket($conexion, $idConsultor);
    $nombreNuevo = nombreEmpleado($consultor['nombre'], $consultor['apellido_paterno'], $consultor['apellido_materno']);

    // Si ya es la persona asignada, no hay nada que cambiar (se compara por id: dos personas pueden llamarse igual)
    if (($ticket['idResponsable'] ?? null) === $idConsultor) {
        responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, $ticket)]);
    }

    $conexion->begin_transaction();
    try {
        $idAsignacion = aplicarAsignacion($conexion, $sesion, $ticket, $idConsultor, $nombreNuevo, $observaciones !== '' ? $observaciones : null);
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    avisarAsignacion($conexion, $sesion, $ticket, $idConsultor, $nombreNuevo);

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Asignó el ticket {$ticket['folio']} a {$nombreNuevo}.", 'view-tickets', 'ticket', $idTicket);

    // Se responde primero y el correo al consultor sale después (Gmail puede tardar unos segundos)
    $actualizado = ticketOFalla($conexion, $sesion, $idTicket);
    responderYSeguir(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, $actualizado)]);
    try {
        correoTicketAsignado($conexion, $actualizado, $consultor, $idAsignacion, ($ticket['idResponsable'] ?? null) !== null, false, destinoDeSesion($sesion));
    } catch (Throwable $e) {
        error_log('[Innology] Correo de ticket asignado: ' . $e->getMessage());
    }
    exit;

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/asignar.php');
}
