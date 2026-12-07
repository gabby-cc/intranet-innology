<?php
declare(strict_types=1);

/**
 * POST /php/notificaciones/marcar.php
 * Cuerpo (JSON): { id }  → marca ese aviso como leído
 *                { todas: true } → marca todos los avisos del usuario como leídos
 * Solo afecta avisos del propio usuario.
 */

require_once __DIR__ . '/../_notificaciones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    [$tipo, $idUsuario] = destinoDeSesion($sesion);
    $columna = $tipo === 'cliente' ? 'id_cliente_destino' : 'id_empleado_destino';

    $in = leerJson();
    if (!empty($in['todas'])) {
        $st = $conexion->prepare(
            "UPDATE notificaciones_ticket SET estado_envio = 'enviado', fecha_envio = NOW()
             WHERE {$columna} = ? AND estado_envio = 'pendiente'"
        );
        $st->bind_param('i', $idUsuario);
    } else {
        $id = (int)($in['id'] ?? 0);
        if ($id <= 0) {
            responder(422, ['ok' => false, 'error' => 'Falta el aviso a marcar.']);
        }
        $st = $conexion->prepare(
            "UPDATE notificaciones_ticket SET estado_envio = 'enviado', fecha_envio = NOW()
             WHERE id_notificacion = ? AND {$columna} = ?"
        );
        $st->bind_param('ii', $id, $idUsuario);
    }
    $st->execute();

    responder(200, ['ok' => true, 'data' => ['marcadas' => $st->affected_rows]]);

} catch (Throwable $e) {
    errorInterno($e, 'notificaciones/marcar.php');
}
