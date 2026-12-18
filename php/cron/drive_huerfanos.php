<?php
declare(strict_types=1);

/**
 * Busca en Google Drive archivos que subió la intranet pero que no están en la tabla `documentos`
 * (p. ej. si el servidor se apagó justo entre la subida y el registro).
 *
 *   php php/cron/drive_huerfanos.php             solo los muestra
 *   php php/cron/drive_huerfanos.php --aplicar   los manda a la papelera de Drive (30 días para recuperarlos)
 *
 * Solo por consola. Solo mira lo que subió este mismo entorno hace más de 24 horas. Si acabas de restaurar un respaldo
 * viejo de la base, NO uses --aplicar: los documentos posteriores al respaldo aparecerían como huérfanos.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../contratos/_contratos.php';
while (ob_get_level() > 0) {
    ob_end_clean();
}
require_once __DIR__ . '/../conexion.php';

try {
    $drive = driveContratos($conexion);
    if ($drive === null) {
        exit("Google Drive no está configurado en este entorno.\n");
    }
    $registrados = array_flip(array_column(
        $conexion->query('SELECT drive_id FROM documentos WHERE drive_id IS NOT NULL')->fetch_all(MYSQLI_ASSOC), 'drive_id'
    ));
    $huerfanos = array_filter($drive->archivosSubidos(24), static fn(array $f): bool => !isset($registrados[$f['id']]));
    $aplicar = in_array('--aplicar', $argv, true);
    foreach ($huerfanos as $f) {
        echo "{$f['creado']}  {$f['nombre']}  ({$f['id']})" . PHP_EOL;
        if ($aplicar) {
            $drive->papelera($f['id']);
        }
    }
    echo count($huerfanos) . ' archivo(s) sin registrar' . ($aplicar ? ', enviados a la papelera.' : '.') . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
