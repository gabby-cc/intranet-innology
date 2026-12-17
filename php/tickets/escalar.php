<?php
declare(strict_types=1);

/**
 * POST /php/tickets/escalar.php
 * Cuerpo (JSON): { idTicket, idConsultor?, motivo? }
 * Deja registrado el escalamiento del ticket (las horas ya capturadas se conservan). Solo con el módulo Administración.
 * Si viene idConsultor y es otra persona, el ticket pasa a ella igual que en asignar.php: se guarda la fecha de
 * asignación, se reinicia el conteo de recordatorios y el consultor que lo recibe recibe un correo.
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
    $motivo = trim((string)($in['motivo'] ?? ''));
    if ($idTicket <= 0 || $idConsultor < 0 || mb_strlen($motivo) > 2000) {
        throw new InvalidArgumentException('Datos de escalamiento no válidos.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    // ¿Cambia de consultor? (si eligen al mismo, solo queda registrado el escalamiento)
    $consultor = null;
    $nombreNuevo = null;
    if ($idConsultor > 0 && ($ticket['idResponsable'] ?? null) !== $idConsultor) {
        $consultor = consultorParaTicket($conexion, $idConsultor);
        $nombreNuevo = nombreEmpleado($consultor['nombre'], $consultor['apellido_paterno'], $consultor['apellido_materno']);
    }

    if ($motivo === '') {
        $motivo = $nombreNuevo !== null
            ? 'Ticket escalado. Las horas ya capturadas se conservan.'   // el "de X a Y" lo deja aplicarAsignacion()
            : 'Ticket escalado (responsable: ' . $ticket['responsable'] . '). Horas conservadas.';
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
        if ($consultor !== null) {
            $idAsignacion = aplicarAsignacion($conexion, $sesion, $ticket, $idConsultor, $nombreNuevo, $motivo, true);
        } else {
            tocarTicket($conexion, $idTicket);
        }
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    if ($consultor !== null) {
        avisarAsignacion($conexion, $sesion, $ticket, $idConsultor, $nombreNuevo);
        avisarMovimiento($conexion, 'Tickets', "Escaló el ticket {$ticket['folio']} a {$nombreNuevo}.", 'view-tickets', 'ticket', $idTicket);
    } else {
        // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
        avisarMovimiento($conexion, 'Tickets', "Escaló el ticket {$ticket['folio']}.", 'view-tickets', 'ticket', $idTicket);
    }

    $actualizado = ticketOFalla($conexion, $sesion, $idTicket);
    if ($consultor === null) {
        responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, $actualizado)]);
    }

    // Se responde primero y el correo al consultor nuevo sale después (Gmail puede tardar unos segundos)
    responderYSeguir(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, $actualizado)]);
    try {
        correoTicketAsignado($conexion, $actualizado, $consultor, $idAsignacion, ($ticket['idResponsable'] ?? null) !== null, true, destinoDeSesion($sesion));
    } catch (Throwable $e) {
        error_log('[Innology] Correo de ticket escalado: ' . $e->getMessage());
    }
    exit;

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/escalar.php');
}
