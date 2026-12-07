<?php
declare(strict_types=1);

/**
 * GET /php/notificaciones/listar.php
 * Avisos SIN LEER del usuario con sesión (empleado o cliente), del más reciente al más antiguo.
 */

require_once __DIR__ . '/../_notificaciones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    generarRecordatorios($conexion, $sesion);   // reuniones / entrevistas de hoy y mañana (una sola vez cada una)
    [$tipo, $id] = destinoDeSesion($sesion);
    $columna = $tipo === 'cliente' ? 'n.id_cliente_destino' : 'n.id_empleado_destino';

    $st = $conexion->prepare(
        "SELECT n.id_notificacion, n.tipo_notificacion, n.titulo, n.mensaje, n.vista, n.fecha_creacion, t.folio
         FROM notificaciones_ticket n
         LEFT JOIN tickets t ON t.id_ticket = n.id_ticket
         WHERE {$columna} = ? AND n.estado_envio = 'pendiente'
         ORDER BY n.fecha_creacion DESC, n.id_notificacion DESC
         LIMIT 50"
    );
    $st->bind_param('i', $id);
    $st->execute();

    $avisos = array_map(static fn(array $f): array => [
        'id'         => (int)$f['id_notificacion'],
        'tipo'       => (string)$f['tipo_notificacion'],
        'titulo'     => (string)($f['titulo'] ?? 'Aviso'),
        'mensaje'    => (string)$f['mensaje'],
        'targetView' => (string)($f['vista'] ?? ''),
        'targetId'   => (string)($f['folio'] ?? ''),
        'fecha'      => (string)$f['fecha_creacion'],
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));

    responder(200, ['ok' => true, 'data' => ['notificaciones' => $avisos]]);

} catch (Throwable $e) {
    errorInterno($e, 'notificaciones/listar.php');
}
