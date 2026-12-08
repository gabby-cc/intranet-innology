<?php
declare(strict_types=1);

/**
 * GET /php/noticias/imagen.php?id=N
 * Imagen de una noticia (los archivos viven en /storage/noticias, que el navegador no puede abrir directamente).
 * La ve quien puede ver la noticia en el Inicio, o quien administra noticias (para revisar borradores).
 */

require_once __DIR__ . '/_noticias.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $id = (int)($_GET['id'] ?? 0);

    $puedeVer = $id > 0 && (tieneModulo($sesion, MOD_NOTICIAS) || noticiasVisibles($conexion, $sesion, $id) !== []);
    $st = $conexion->prepare('SELECT imagen_ruta, imagen_nombre FROM noticias WHERE id_noticia = ? AND eliminada = 0');
    $st->bind_param('i', $id);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();

    if (!$puedeVer || !$f || empty($f['imagen_ruta'])) {
        responder(404, ['ok' => false, 'error' => 'Imagen no disponible.']);
    }
    header('Cache-Control: private, max-age=86400');   // la URL cambia (?v=) cuando se edita la noticia
    enviarArchivo((string)$f['imagen_ruta'], (string)($f['imagen_nombre'] ?: 'imagen'), true);
} catch (Throwable $e) {
    errorInterno($e, 'noticias/imagen.php');
}
