<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';
require_once __DIR__ . '/_storage.php';

/* GET ?tipo=documento|plantilla&id=N[&ver=1]
   ver=1 abre el archivo en el navegador (solo PDF y TXT) para poder imprimirlo;
   sin "ver" siempre se descarga. */

try {
    $usuario = usuarioComercial($conexion);
    $tipo = (string)($_GET['tipo'] ?? '');
    $id = (int)($_GET['id'] ?? 0);

    if ($tipo === 'documento') {
        $st = $conexion->prepare('SELECT nombre_archivo, ruta_archivo FROM documentos_comerciales WHERE id_documento_comercial = ?');
    } elseif ($tipo === 'plantilla') {
        // Una plantilla desactivada solo la puede descargar el Administrador
        $extra = $usuario['esAdmin'] ? '' : ' AND activo = 1';
        $st = $conexion->prepare("SELECT nombre_archivo, ruta_archivo FROM plantillas_comerciales WHERE id_plantilla_comercial = ?$extra");
    } else {
        responder(400, ['ok' => false, 'error' => 'Tipo de documento no válido.']);
    }
    $st->bind_param('i', $id);
    $st->execute();
    $doc = $st->get_result()->fetch_assoc();
    if (!$doc) responder(404, ['ok' => false, 'error' => 'El documento no existe.']);

    $ruta = rutaSegura($doc['ruta_archivo']);
    if ($ruta === null || !is_file($ruta)) {
        responder(404, ['ok' => false, 'error' => 'El archivo ya no está disponible en el servidor.']);
    }

    $nombre = $doc['nombre_archivo'];
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nombre));
    if ($ascii === '' || $ascii === null) $ascii = 'documento.' . $ext;

    $enLinea = isset($_GET['ver']) && in_array($ext, ['pdf', 'txt'], true);
    while (ob_get_level() > 0) ob_end_clean();   // php/_comun.php abre un búfer: se vacía para que el archivo salga limpio
    header_remove('Content-Type');
    header('Content-Type: ' . (CONTENT_TYPES[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($ruta));
    header('Content-Disposition: ' . ($enLinea ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($nombre));
    header('X-Content-Type-Options: nosniff');
    readfile($ruta);
    exit;

} catch (Throwable $e) {
    error_log('[Innology] descargar.php (comercial): ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
