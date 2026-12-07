<?php
declare(strict_types=1);

/**
 * POST /php/tickets/escalar.php
 * Cuerpo (JSON): { idTicket, motivo? }
 * Deja registrado el escalamiento del ticket (las horas ya capturadas se conservan). Solo con el módulo Administración.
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
    $motivo = trim((string)($in['motivo'] ?? ''));
    if ($idTicket <= 0 || mb_strlen($motivo) > 2000) {
        throw new InvalidArgumentException('Datos de escalamiento no válidos.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    if ($motivo === '') {
        $motivo = 'Ticket escalado (responsable: ' . $ticket['responsable'] . '). Horas conservadas.';
    }
    $idEmpleado = (int)$sesion['id'];

    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare(
            'INSERT INTO escalamientos_ticket (id_ticket, id_empleado, motivo, fecha_escalamiento) VALUES (?, ?, ?, NOW())'
        );
        $st->bind_param('iis', $idTicket, $idEmpleado, $motivo);
        $st->execute();

        registrarHistorial($conexion, $idTicket, $sesion, 'escalamiento', null, null, $motivo);
        tocarTicket($conexion, $idTicket);
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Escaló el ticket {$ticket['folio']}.", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/escalar.php');
}
