<?php
declare(strict_types=1);

/**
 * POST /php/documentos/subir.php   (multipart/form-data)
 * Campos: archivo, nombre? (si viene vacío se usa el nombre del archivo), carpeta (Proyectos | Manuales | Reportes)
 *
 * Cualquier usuario con sesión puede subir. El archivo queda en /storage/documentos.
 * Se avisa a Administración y a quienes atienden tickets (menos a quien lo subió).
 */

require_once __DIR__ . '/_documentos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$rutaGuardada = null;
try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $carpeta = trim((string)($_POST['carpeta'] ?? ''));
    if (!in_array($carpeta, CARPETAS_DOCUMENTOS, true)) {
        throw new InvalidArgumentException('Elige una carpeta válida.');
    }
    $archivos = archivosDeCampo('archivo');
    $info = guardarArchivo($archivos[0] ?? null, EXT_ARCHIVOS_GENERALES, MAX_ARCHIVO_GENERAL, 'documentos');
    $rutaGuardada = $info['ruta'];

    $nombre = trim((string)($_POST['nombre'] ?? ''));
    if ($nombre === '') {
        $nombre = $info['nombre'];
    }
    $nombre = mb_substr($nombre, 0, 255);

    $esEmpleado = $sesion['tipo'] === 'empleado';
    $idEmpleado = $esEmpleado ? (int)$sesion['id'] : null;
    $idCliente = $esEmpleado ? null : (int)$sesion['id'];
    $mime = mimeDeArchivo(RAIZ_STORAGE . '/' . $info['ruta']);
    $bytes = (int)$archivos[0]['size'];

    $st = $conexion->prepare(
        'INSERT INTO documentos_intranet
            (nombre, carpeta, nombre_archivo, ruta_archivo, tipo_mime, tamano_bytes, id_empleado_carga, id_cliente_carga)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->bind_param('sssssiii', $nombre, $carpeta, $info['nombre'], $info['ruta'], $mime, $bytes, $idEmpleado, $idCliente);
    $st->execute();
    $rutaGuardada = null;   // ya quedó registrado: no se borra

    $destinos = array_merge(
        destinosAdministracion($conexion),
        array_map(static fn(array $f): array => ['empleado', (int)$f['id_empleado']], empleadosConModulo($conexion, MOD_TICKETS))
    );
    notificar($conexion, $destinos, 'documento', 'Nuevo documento',
        "{$sesion['nombre']} subió «{$nombre}» a la carpeta {$carpeta}.", null, destinoDeSesion($sesion));

    responder(201, ['ok' => true, 'data' => ['documentos' => documentosVisibles($conexion, $sesion)]]);

} catch (InvalidArgumentException $e) {
    if ($rutaGuardada !== null) {
        borrarArchivo($rutaGuardada);
    }
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($rutaGuardada !== null) {
        borrarArchivo($rutaGuardada);
    }
    errorInterno($e, 'documentos/subir.php');
}
