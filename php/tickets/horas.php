<?php
declare(strict_types=1);

/**
 * POST /php/tickets/horas.php
 * Cuerpo (JSON): { idTicket, horas, minutos, nota? }
 * Registra horas trabajadas (se guardan en actividades_ticket.horas_trabajadas, en horas con decimales).
 * Personal con acceso a Tickets o Administración, sobre tickets que puede ver.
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
    $horas = (int)($in['horas'] ?? 0);
    $minutos = (int)($in['minutos'] ?? 0);
    $nota = trim((string)($in['nota'] ?? ''));

    if ($idTicket <= 0 || $horas < 0 || $minutos < 0 || $minutos > 59 || ($horas === 0 && $minutos === 0)) {
        throw new InvalidArgumentException('Indica al menos 1 minuto (los minutos van de 0 a 59).');
    }
    if ($horas > 24) {
        throw new InvalidArgumentException('No se pueden registrar más de 24 horas de una vez.');
    }
    if (mb_strlen($nota) > 1000) {
        throw new InvalidArgumentException('La nota no puede pasar de 1000 caracteres.');
    }

    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $horasDecimal = round($horas + ($minutos / 60), 2);
    $idConsultor = (int)$sesion['id'];
    $descripcion = $nota !== '' ? $nota : NOTA_HORAS_VACIA;

    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare(
            'INSERT INTO actividades_ticket (id_ticket, id_consultor, descripcion, horas_trabajadas, fecha_registro)
             VALUES (?, ?, ?, ?, NOW())'
        );
        $st->bind_param('iisd', $idTicket, $idConsultor, $descripcion, $horasDecimal);
        $st->execute();

        // Al empezar a trabajar, el ticket pasa a "En proceso"
        if (in_array($ticket['estadoBD'], ['Abierto', 'Asignado'], true)) {
            cambiarEstado($conexion, $idTicket, 'En proceso');
        } else {
            tocarTicket($conexion, $idTicket);
        }
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', "Registró {$horasDecimal} h en el ticket {$ticket['folio']}.", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/horas.php');
}
