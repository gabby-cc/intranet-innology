<?php
declare(strict_types=1);

/**
 * POST /php/tickets/asignar.php
 * Cuerpo (JSON): { idTicket, idConsultor, observaciones? }
 * Asigna o reasigna el ticket. Solo con el módulo Administración. El consultor debe ser un empleado
 * activo con acceso al módulo Tickets (lo decide la base de datos, no una lista fija de roles).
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
    $idConsultor = (int)($in['idConsultor'] ?? 0);
    $observaciones = trim((string)($in['observaciones'] ?? ''));
    if ($idTicket <= 0 || $idConsultor <= 0) {
        throw new InvalidArgumentException('Selecciona un consultor.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $consultor = empleadosConModulo($conexion, MOD_TICKETS, $idConsultor);
    if (count($consultor) === 0) {
        throw new InvalidArgumentException('Esa persona no puede atender tickets (está inactiva o no tiene acceso al módulo Tickets).');
    }
    $nombreNuevo = nombreEmpleado($consultor[0]['nombre'], $consultor[0]['apellido_paterno'], $consultor[0]['apellido_materno']);

    // Si ya es la persona asignada, no hay nada que cambiar (se compara por id: dos personas pueden llamarse igual)
    if (($ticket['idResponsable'] ?? null) === $idConsultor) {
        responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, $ticket)]);
    }
    $anterior = $ticket['responsable'] !== 'Sin asignar' ? $ticket['responsable'] : null;

    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare('UPDATE tickets SET id_consultor_actual = ?, fecha_actualizacion = NOW() WHERE id_ticket = ?');
        $st->bind_param('ii', $idConsultor, $idTicket);
        $st->execute();

        $idAsignador = (int)$sesion['id'];
        $obs = $observaciones !== '' ? $observaciones : null;
        $st = $conexion->prepare(
            'INSERT INTO asignaciones_ticket (id_ticket, id_consultor, id_asignador, fecha_asignacion, observaciones)
             VALUES (?, ?, ?, NOW(), ?)'
        );
        $st->bind_param('iiis', $idTicket, $idConsultor, $idAsignador, $obs);
        $st->execute();

        // Un ticket recién abierto pasa a "Asignado"; si ya estaba en trabajo, conserva su estado
        if ($ticket['estadoBD'] === 'Abierto') {
            cambiarEstado($conexion, $idTicket, 'Asignado');
        }

        registrarHistorial(
            $conexion, $idTicket, $sesion, $anterior === null ? 'asignacion' : 'reasignacion',
            $anterior, $nombreNuevo,
            $anterior === null ? "Ticket asignado a {$nombreNuevo}" : "Ticket reasignado de {$anterior} a {$nombreNuevo}"
        );
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Avisos: al consultor nuevo, al anterior (si había) y al cliente
    $folio = $ticket['folio'];
    $actor = destinoDeSesion($sesion);
    $involucrados = involucradosTicket($conexion, $idTicket);
    notificar($conexion, [['empleado', $idConsultor]], 'ticket', 'Ticket asignado',
        "Se te asignó el ticket {$folio}: «{$ticket['titulo']}».", $idTicket, $actor);
    $idAnterior = $ticket['idResponsable'] ?? null;
    if ($idAnterior !== null && $idAnterior !== $idConsultor) {
        notificar($conexion, [['empleado', (int)$idAnterior]], 'ticket', 'Ticket reasignado',
            "El ticket {$folio} se reasignó a {$nombreNuevo}.", $idTicket, $actor);
    }
    if ($involucrados['cliente'] !== null) {
        notificar($conexion, [['cliente', $involucrados['cliente']]], 'ticket', 'Ticket en atención',
            "Tu ticket {$folio} ya tiene un consultor asignado: {$nombreNuevo}.", $idTicket);
    }

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Asignó el ticket {$folio} a {$nombreNuevo}.", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/asignar.php');
}
