<?php
declare(strict_types=1);

/**
 * POST /php/tickets/comentar.php
 * Cuerpo (JSON): { idTicket, texto }
 * Lo pueden usar el cliente dueño del ticket y el personal que puede verlo.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $in = leerJson();
    $idTicket = (int)($in['idTicket'] ?? 0);
    $texto = trim((string)($in['texto'] ?? ''));
    if ($idTicket <= 0 || $texto === '' || mb_strlen($texto) > 5000) {
        throw new InvalidArgumentException('Escribe un comentario (máximo 5000 caracteres).');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $esEmpleado = $sesion['tipo'] === 'empleado';
    $idEmpleado = $esEmpleado ? (int)$sesion['id'] : null;
    $idCliente = $esEmpleado ? null : (int)$sesion['id'];

    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare(
            'INSERT INTO comentarios_ticket (id_ticket, id_empleado, id_cliente, comentario, es_interno, fecha_comentario)
             VALUES (?, ?, ?, ?, 0, NOW())'
        );
        $st->bind_param('iiis', $idTicket, $idEmpleado, $idCliente, $texto);
        $st->execute();
        tocarTicket($conexion, $idTicket);
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Aviso del comentario a la otra parte: si comenta el cliente → consultor (o administración si no hay);
    // si comenta el personal → cliente y consultor asignado. Nunca a quien comentó.
    $involucrados = involucradosTicket($conexion, $idTicket);
    $actor = destinoDeSesion($sesion);
    $destinos = [];
    if ($esEmpleado) {
        if ($involucrados['cliente'] !== null) {
            $destinos[] = ['cliente', $involucrados['cliente']];
        }
        if ($involucrados['consultor'] !== null) {
            $destinos[] = ['empleado', $involucrados['consultor']];
        }
    } else {
        $destinos = $involucrados['consultor'] !== null
            ? [['empleado', $involucrados['consultor']]]
            : destinosAdministracion($conexion);
    }
    $resumen = mb_strlen($texto) > 80 ? mb_substr($texto, 0, 80) . '…' : $texto;
    notificar($conexion, $destinos, 'ticket', 'Nuevo comentario',
        "{$sesion['nombre']} comentó en el ticket {$ticket['folio']}: «{$resumen}»", $idTicket, $actor);

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Comentó en el ticket {$ticket['folio']}: «{$resumen}»", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/comentar.php');
}
