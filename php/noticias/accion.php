<?php
declare(strict_types=1);

/**
 * POST /php/noticias/accion.php   { id, accion }
 *   accion = 'publicar' → se muestra en el Inicio (desde su fecha de publicación)
 *            'borrador' → deja de mostrarse, se conserva para editarla
 *            'eliminar' → baja lógica: ya no aparece en el Inicio ni en la administración
 * Solo para quien tenga el módulo "Noticias".
 */

require_once __DIR__ . '/_noticias.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    $sesion = requerirModulo(MOD_NOTICIAS);
    require_once __DIR__ . '/../conexion.php';

    $in = leerJson();
    $id = (int)($in['id'] ?? 0);
    $accion = (string)($in['accion'] ?? '');
    if (!in_array($accion, ['publicar', 'borrador', 'eliminar'], true)) {
        responder(400, ['ok' => false, 'error' => 'Acción no válida.']);
    }

    $st = $conexion->prepare('SELECT titulo, descripcion, contenido FROM noticias WHERE id_noticia = ? AND eliminada = 0');
    $st->bind_param('i', $id);
    $st->execute();
    $noticia = $st->get_result()->fetch_assoc();
    if (!$noticia) {
        responder(404, ['ok' => false, 'error' => 'La noticia no existe.']);
    }

    $idEmpleado = (int)$sesion['id'];
    if ($accion === 'eliminar') {
        $st = $conexion->prepare('UPDATE noticias SET eliminada = 1, fecha_eliminacion = NOW(), id_empleado_actualiza = ? WHERE id_noticia = ?');
        $st->bind_param('ii', $idEmpleado, $id);
        $texto = 'Eliminó la noticia';
    } else {
        if ($accion === 'publicar' && (trim($noticia['descripcion']) === '' || trim($noticia['contenido']) === '')) {
            responder(422, ['ok' => false, 'error' => 'Para publicar, primero edita la noticia y escribe su descripción y contenido.']);
        }
        $estatus = $accion === 'publicar' ? 'publicada' : 'borrador';
        $st = $conexion->prepare('UPDATE noticias SET estatus = ?, id_empleado_actualiza = ?, fecha_actualizacion = NOW() WHERE id_noticia = ?');
        $st->bind_param('sii', $estatus, $idEmpleado, $id);
        $texto = $accion === 'publicar' ? 'Publicó la noticia' : 'Pasó a borrador la noticia';
    }
    $st->execute();

    avisarMovimiento($conexion, 'Noticias', "{$texto} «{$noticia['titulo']}».", 'view-noticias', 'noticia');

    responder(200, ['ok' => true, 'data' => ['noticia' => $accion === 'eliminar' ? null : (noticiasAdministracion($conexion, $id)[0] ?? null)]]);
} catch (Throwable $e) {
    errorInterno($e, 'noticias/accion.php');
}
