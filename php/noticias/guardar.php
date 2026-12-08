<?php
declare(strict_types=1);

/**
 * POST /php/noticias/guardar.php   (multipart/form-data, porque puede llevar imagen)
 *   id                 → vacío para crear, o el id a editar
 *   accion             → 'borrador' | 'publicar'
 *   titulo, descripcion, contenido
 *   fecha_publicacion  → AAAA-MM-DDTHH:MM (si es futura, la noticia queda "programada")
 *   fecha_expiracion   → opcional, hasta cuándo se muestra
 *   es_general         → 1 = para todos; 0 = solo los módulos/roles elegidos
 *   modulos[] / roles[]→ ids de la tabla modulos / roles (se pueden elegir varios)
 *   imagen             → archivo .png/.jpg (opcional)   ·   quitar_imagen = 1 para borrarla
 * Solo para quien tenga el módulo "Noticias".
 */

require_once __DIR__ . '/_noticias.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    $sesion = requerirModulo(MOD_NOTICIAS);
    require_once __DIR__ . '/../conexion.php';

    $txt = static fn(string $k): string => trim((string)($_POST[$k] ?? ''));
    $id = (int)($_POST['id'] ?? 0);
    $accion = $txt('accion') === 'publicar' ? 'publicar' : 'borrador';
    $titulo = $txt('titulo');
    $descripcion = $txt('descripcion');
    $contenido = trim(str_replace("\r\n", "\n", (string)($_POST['contenido'] ?? '')));
    $esGeneral = $txt('es_general') !== '0';
    $modulos = $esGeneral ? [] : idsExistentes($conexion, 'modulos', idsDeLista($_POST['modulos'] ?? []));
    $roles = $esGeneral ? [] : idsExistentes($conexion, 'roles', idsDeLista($_POST['roles'] ?? []));

    /* ---------- Validación ---------- */
    if ($titulo === '' || mb_strlen($titulo) > 200) {
        throw new InvalidArgumentException('El título es obligatorio (máximo 200 caracteres).');
    }
    if (mb_strlen($descripcion) > 500) {
        throw new InvalidArgumentException('La descripción admite máximo 500 caracteres.');
    }
    if (mb_strlen($contenido) > 20000) {
        throw new InvalidArgumentException('El contenido es demasiado largo (máximo 20,000 caracteres).');
    }
    $fechaPub = $txt('fecha_publicacion') === '' ? date('Y-m-d H:i:s') : fechaHoraNoticia($txt('fecha_publicacion'));
    if ($fechaPub === null) {
        throw new InvalidArgumentException('La fecha de publicación no es válida.');
    }
    $fechaExp = null;
    if ($txt('fecha_expiracion') !== '') {
        $fechaExp = fechaHoraNoticia($txt('fecha_expiracion'));
        if ($fechaExp === null) {
            throw new InvalidArgumentException('La fecha de vigencia no es válida.');
        }
        if ($fechaExp <= $fechaPub) {
            throw new InvalidArgumentException('La vigencia debe terminar después de la fecha de publicación.');
        }
    }
    if (!$esGeneral && $modulos === [] && $roles === []) {
        throw new InvalidArgumentException('Elige al menos un módulo o un rol, o marca la noticia como General.');
    }
    // Para publicar se pide la noticia completa; un borrador puede guardarse a medias
    if ($accion === 'publicar' && ($descripcion === '' || $contenido === '')) {
        throw new InvalidArgumentException('Para publicar, escribe la descripción y el contenido de la noticia.');
    }

    $actual = null;
    if ($id > 0) {
        $st = $conexion->prepare('SELECT id_noticia, titulo, imagen_ruta, estatus FROM noticias WHERE id_noticia = ? AND eliminada = 0');
        $st->bind_param('i', $id);
        $st->execute();
        $actual = $st->get_result()->fetch_assoc();
        if (!$actual) {
            responder(404, ['ok' => false, 'error' => 'La noticia no existe.']);
        }
    }

    /* ---------- Imagen (se valida el tipo real del archivo, no solo la extensión) ---------- */
    $imagenNueva = null;
    if (isset($_FILES['imagen']) && ($_FILES['imagen']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $imagenNueva = guardarArchivo($_FILES['imagen'], NOTICIA_EXT_IMAGEN, NOTICIA_MAX_IMAGEN, 'noticias');
    }
    $quitarImagen = $txt('quitar_imagen') === '1';
    $imagenAnterior = $actual['imagen_ruta'] ?? null;

    $estatus = $accion === 'publicar' ? 'publicada' : 'borrador';
    $general = $esGeneral ? 1 : 0;
    $idEmpleado = (int)$sesion['id'];

    $conexion->begin_transaction();
    try {
        if ($actual === null) {
            $rutaImg = $imagenNueva['ruta'] ?? null;
            $nombreImg = $imagenNueva['nombre'] ?? null;
            $st = $conexion->prepare(
                'INSERT INTO noticias (titulo, descripcion, contenido, imagen_ruta, imagen_nombre, fecha_publicacion,
                                       fecha_expiracion, estatus, es_general, id_empleado_autor)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param('ssssssssii', $titulo, $descripcion, $contenido, $rutaImg, $nombreImg, $fechaPub, $fechaExp, $estatus, $general, $idEmpleado);
            $st->execute();
            $id = (int)$conexion->insert_id;
        } else {
            $st = $conexion->prepare(
                'UPDATE noticias SET titulo = ?, descripcion = ?, contenido = ?, fecha_publicacion = ?, fecha_expiracion = ?,
                                     estatus = ?, es_general = ?, id_empleado_actualiza = ?, fecha_actualizacion = NOW()
                 WHERE id_noticia = ?'
            );
            $st->bind_param('ssssssiii', $titulo, $descripcion, $contenido, $fechaPub, $fechaExp, $estatus, $general, $idEmpleado, $id);
            $st->execute();
            if ($imagenNueva !== null || $quitarImagen) {
                $rutaImg = $imagenNueva['ruta'] ?? null;
                $nombreImg = $imagenNueva['nombre'] ?? null;
                $st = $conexion->prepare('UPDATE noticias SET imagen_ruta = ?, imagen_nombre = ? WHERE id_noticia = ?');
                $st->bind_param('ssi', $rutaImg, $nombreImg, $id);
                $st->execute();
            }
        }

        // Destinatarios: se reemplazan completos
        $st = $conexion->prepare('DELETE FROM noticia_modulos WHERE id_noticia = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $st = $conexion->prepare('DELETE FROM noticia_roles WHERE id_noticia = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $st = $conexion->prepare('INSERT INTO noticia_modulos (id_noticia, id_modulo) VALUES (?, ?)');
        foreach ($modulos as $idModulo) {
            $st->bind_param('ii', $id, $idModulo);
            $st->execute();
        }
        $st = $conexion->prepare('INSERT INTO noticia_roles (id_noticia, id_rol) VALUES (?, ?)');
        foreach ($roles as $idRol) {
            $st->bind_param('ii', $id, $idRol);
            $st->execute();
        }
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        if ($imagenNueva !== null) {
            borrarArchivo($imagenNueva['ruta']);   // no dejar archivos sueltos si no se guardó
        }
        throw $e;
    }

    // La imagen anterior se borra del disco solo cuando el cambio ya quedó guardado
    if ($imagenAnterior && ($imagenNueva !== null || $quitarImagen)) {
        borrarArchivo($imagenAnterior);
    }

    $verbo = $actual === null
        ? ($estatus === 'publicada' ? 'Publicó la noticia' : 'Creó el borrador de noticia')
        : ($estatus === 'publicada' ? 'Actualizó y publicó la noticia' : 'Actualizó el borrador de noticia');
    avisarMovimiento($conexion, 'Noticias', "{$verbo} «{$titulo}».", 'view-noticias', 'noticia');

    responder($actual === null ? 201 : 200, ['ok' => true, 'data' => ['noticia' => noticiasAdministracion($conexion, $id)[0] ?? null]]);

} catch (InvalidArgumentException $e) {
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    errorInterno($e, 'noticias/guardar.php');
}
