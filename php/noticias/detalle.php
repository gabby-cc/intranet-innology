<?php
declare(strict_types=1);

/**
 * GET /php/noticias/detalle.php?id=N
 * Contenido completo de una noticia que el usuario puede ver. Deja registrado que ya la leyó (noticia_lecturas).
 */

require_once __DIR__ . '/_noticias.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $id = (int)($_GET['id'] ?? 0);

    $noticia = $id > 0 ? (noticiasVisibles($conexion, $sesion, $id, true)[0] ?? null) : null;
    if ($noticia === null) {
        responder(404, ['ok' => false, 'error' => 'La noticia no existe o ya no está disponible.']);
    }

    // Lectura: una sola vez por persona (llave única id_noticia + lector)
    [$tipo, $idUsuario] = destinoDeSesion($sesion);
    $idEmpleado = $tipo === 'empleado' ? $idUsuario : null;
    $idCliente = $tipo === 'cliente' ? $idUsuario : null;
    $st = $conexion->prepare('INSERT IGNORE INTO noticia_lecturas (id_noticia, id_empleado, id_cliente) VALUES (?, ?, ?)');
    $st->bind_param('iii', $id, $idEmpleado, $idCliente);
    $st->execute();
    $noticia['leida'] = true;

    responder(200, ['ok' => true, 'data' => ['noticia' => $noticia]]);
} catch (Throwable $e) {
    errorInterno($e, 'noticias/detalle.php');
}
