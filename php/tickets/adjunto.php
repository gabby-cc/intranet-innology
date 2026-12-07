<?php
declare(strict_types=1);

/**
 * GET /php/tickets/adjunto.php?id=<id_adjunto>[&ver=1]
 * Descarga (o con ver=1 muestra en el navegador) un adjunto, solo si el usuario puede ver ese ticket.
 */

require_once __DIR__ . '/_tickets.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $id = (int)($_GET['id'] ?? 0);
    $st = $conexion->prepare('SELECT id_ticket, nombre_archivo, ruta_archivo FROM adjuntos_ticket WHERE id_adjunto = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $adjunto = $st->get_result()->fetch_assoc();
    if (!$adjunto) {
        responder(404, ['ok' => false, 'error' => 'El archivo no existe.']);
    }

    ticketOFalla($conexion, $sesion, (int)$adjunto['id_ticket']);   // corta con 404 si no puede ver el ticket
    enviarArchivo((string)$adjunto['ruta_archivo'], (string)$adjunto['nombre_archivo'], !empty($_GET['ver']));

} catch (Throwable $e) {
    errorInterno($e, 'tickets/adjunto.php');
}
