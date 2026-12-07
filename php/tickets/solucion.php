<?php
declare(strict_types=1);

/**
 * POST /php/tickets/solucion.php
 * Cuerpo (JSON): { idTicket, texto }
 * Documenta una solución. Cada una queda en el historial (quién y cuándo), y la última también se guarda en
 * tickets.contexto_solucion. Solo personal con acceso a Tickets o Administración, sobre tickets que puede ver.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivel($sesion, 'consultor', 'admin');

    $in = leerJson();
    $idTicket = (int)($in['idTicket'] ?? 0);
    $texto = trim((string)($in['texto'] ?? ''));
    if ($idTicket <= 0 || $texto === '' || mb_strlen($texto) > 5000) {
        throw new InvalidArgumentException('Escribe la solución (máximo 5000 caracteres).');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $conexion->begin_transaction();
    try {
        registrarHistorial($conexion, $idTicket, $sesion, 'solucion', null, null, $texto);

        $st = $conexion->prepare('UPDATE tickets SET contexto_solucion = ?, fecha_actualizacion = NOW() WHERE id_ticket = ?');
        $st->bind_param('si', $texto, $idTicket);
        $st->execute();
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Aviso al cliente: su ticket tiene una solución documentada
    $involucrados = involucradosTicket($conexion, $idTicket);
    if ($involucrados['cliente'] !== null) {
        $resumen = mb_strlen($texto) > 80 ? mb_substr($texto, 0, 80) . '…' : $texto;
        notificar($conexion, [['cliente', $involucrados['cliente']]], 'ticket', 'Solución documentada',
            "Tu ticket {$ticket['folio']} tiene una actualización: «{$resumen}»", $idTicket);
    }

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Documentó la solución del ticket {$ticket['folio']}.", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/solucion.php');
}
