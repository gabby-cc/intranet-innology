<?php
declare(strict_types=1);

/**
 * Historial de reportes mensuales (tabla reportes_generados, ver sql/006). Solo con el módulo Administración.
 *
 * GET  /php/reportes/historial.php  → lista de reportes generados (los más recientes primero)
 * POST /php/reportes/historial.php  → registra un reporte recién generado
 *      Cuerpo (JSON): { empresa, objetivo, periodo, anio, fechaInicio, fechaFin, nombreArchivo, totalTickets, totalHoras }
 *
 * El Excel se arma en el navegador con los tickets de la base; aquí se guardan los parámetros
 * para poder volver a generarlo desde el historial.
 */

require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana
require_once __DIR__ . '/../_auth.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirModulo(MOD_ADMIN);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $filas = $conexion->query(
            'SELECT r.id_reporte, r.empresa, r.objetivo, r.periodo, r.anio, r.fecha_inicio, r.fecha_fin, r.nombre_archivo,
                    r.total_tickets, r.total_horas, r.fecha_creacion,
                    e.nombre, e.apellido_paterno, e.apellido_materno
             FROM reportes_generados r
             LEFT JOIN empleados e ON e.id_empleado = r.id_empleado
             ORDER BY r.fecha_creacion DESC, r.id_reporte DESC
             LIMIT 200'
        )->fetch_all(MYSQLI_ASSOC);

        responder(200, ['ok' => true, 'data' => ['reportes' => array_map(static fn(array $f): array => [
            'id'            => (int)$f['id_reporte'],
            'empresa'       => (string)$f['empresa'],
            'objetivo'      => (string)($f['objetivo'] ?? ''),
            'periodo'       => (string)$f['periodo'],
            'anio'          => (int)$f['anio'],
            'fechaInicio'   => (string)$f['fecha_inicio'],
            'fechaFin'      => (string)$f['fecha_fin'],
            'nombreArchivo' => (string)$f['nombre_archivo'],
            'totalTickets'  => (int)$f['total_tickets'],
            'totalHoras'    => (float)$f['total_horas'],
            'fechaCreacion' => (string)$f['fecha_creacion'],
            'generadoPor'   => nombreEmpleado($f['nombre'], $f['apellido_paterno'], $f['apellido_materno']),
        ], $filas)]]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    $in = leerJson();
    $texto = static fn(string $clave, int $max): string => mb_substr(trim((string)($in[$clave] ?? '')), 0, $max);
    $empresa = $texto('empresa', 180);
    $objetivo = $texto('objetivo', 5000);
    $periodo = $texto('periodo', 20);
    $anio = (int)($in['anio'] ?? 0);
    $inicio = $texto('fechaInicio', 10);
    $fin = $texto('fechaFin', 10);
    $archivo = $texto('nombreArchivo', 255);
    $totalTickets = max(0, (int)($in['totalTickets'] ?? 0));
    $totalHoras = max(0.0, round((float)($in['totalHoras'] ?? 0), 2));

    $fechaValida = static function (string $d): bool {
        $f = DateTime::createFromFormat('Y-m-d', $d);
        return $f !== false && $f->format('Y-m-d') === $d;
    };
    if ($empresa === '' || $periodo === '' || $archivo === '' || $anio < 2000 || $anio > 2100
        || !$fechaValida($inicio) || !$fechaValida($fin) || $inicio > $fin) {
        responder(422, ['ok' => false, 'error' => 'Datos del reporte incompletos o no válidos.']);
    }

    $idEmpleado = (int)$sesion['id'];
    $st = $conexion->prepare(
        'INSERT INTO reportes_generados
            (empresa, objetivo, periodo, anio, fecha_inicio, fecha_fin, nombre_archivo, total_tickets, total_horas, id_empleado)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->bind_param('sssisssidi', $empresa, $objetivo, $periodo, $anio, $inicio, $fin, $archivo, $totalTickets, $totalHoras, $idEmpleado);
    $st->execute();

    $idReporte = (int)$conexion->insert_id;
    avisarMovimiento($conexion, 'Reportes', "Generó el reporte {$archivo}.", 'view-reportes', 'reporte');
    responder(201, ['ok' => true, 'data' => ['id' => $idReporte]]);

} catch (Throwable $e) {
    errorInterno($e, 'reportes/historial.php');
}
