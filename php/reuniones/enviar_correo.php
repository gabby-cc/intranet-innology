<?php
declare(strict_types=1);

/**
 * POST /php/reuniones/enviar_correo.php   Cuerpo (JSON): { id }
 * Envía (o reenvía) la invitación a los participantes. Solo quien creó la reunión o Administración.
 */

require_once __DIR__ . '/_reuniones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $id = (int)(leerJson()['id'] ?? 0);

    $reunion = $id > 0 ? (consultarReuniones($conexion, $sesion, $id)[0] ?? null) : null;
    if ($reunion === null) {
        responder(404, ['ok' => false, 'error' => 'La reunión no existe o no tienes acceso a ella.']);
    }
    if (!$reunion['puedeEditar']) {
        responder(403, ['ok' => false, 'error' => 'Solo quien creó la reunión (o Administración) puede enviar las invitaciones.']);
    }
    $correo = enviarInvitacionesReunion($conexion, $reunion, idEmpleadoDeSesion($sesion), true);
    responder(200, ['ok' => true, 'data' => ['correo' => $correo]]);
} catch (Throwable $e) {
    errorInterno($e, 'reuniones/enviar_correo.php');
}
