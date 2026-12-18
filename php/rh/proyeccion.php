<?php
declare(strict_types=1);

/**
 * GET /php/rh/proyeccion.php → cuándo termina cada Trainee y JCF activo (no se incluyen los Rechazados).
 *
 *   Trainee (por horas): horas cumplidas (suma del registro de horas) contra horas requeridas.
 *     Días hábiles (lunes a viernes) que necesita para las horas restantes, según las horas al día de su turno.
 *     Sin horas requeridas o sin fecha de inicio → no se puede calcular.
 *   JCF (por fecha): liberación = un año exacto después de su fecha de inicio, y días restantes.
 *   Semáforo: verde > 30 días, amarillo ≤ 30, rojo ≤ 7 o ya terminó.
 *   (El cálculo está en php/rh/_personal.php: terminoTrainee() y terminoJcf().)
 *
 * Respuesta: { hoy, filas: [...] (ordenadas por fecha de término; las que no tienen fecha al final),
 *              por_mes: [{ mes: 'YYYY-MM', total }] }
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/_personal.php';

try {
    requerirModulo(MOD_RH);
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    $hoy = new DateTimeImmutable('today');
    $filas = [];

    /* ---------- Trainees: por horas ---------- */
    $res = $conexion->query(
        "SELECT p.id_personal AS id, " . sqlNombrePersonal() . " AS nombre, t.horas_requeridas, t.fecha_inicio, t.estatus, t.turno,
                COALESCE(SUM(CASE WHEN h.hora_salida > h.hora_entrada
                                  THEN TIME_TO_SEC(h.hora_salida) - TIME_TO_SEC(h.hora_entrada) END), 0) DIV 60 AS minutos,
                MAX(CASE WHEN h.hora_salida > h.hora_entrada THEN h.fecha_horas END) AS ultimo_registro
         FROM personal p
         INNER JOIN personal_trainee t ON t.id_personal = p.id_personal
         LEFT JOIN horas_personal h ON h.id_personal = p.id_personal
         WHERE p.activo = 1 AND p.id_tipo_personal = " . TIPO_TRAINEE . " AND t.estatus <> 'Rechazado'
         GROUP BY p.id_personal"
    );
    $horasTurno = horasPorTurno($conexion);
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
        $filas[] = [
            'id' => (int)$f['id'], 'tipo' => 'Trainee', 'nombre' => $f['nombre'], 'estatus' => $f['estatus'],
            'fecha_inicio' => $f['fecha_inicio'],
        ] + terminoTrainee(
            (int)$f['minutos'],
            $f['horas_requeridas'] === null ? null : (int)$f['horas_requeridas'],
            $horasTurno[(string)$f['turno']] ?? null, $f['fecha_inicio'], $f['ultimo_registro'], $hoy
        );
    }

    /* ---------- JCF: un año exacto desde su fecha de inicio ---------- */
    $res = $conexion->query(
        "SELECT p.id_personal AS id, " . sqlNombrePersonal() . " AS nombre, j.fecha_inicio, j.fecha_fin, j.estatus
         FROM personal p
         INNER JOIN personal_jcf j ON j.id_personal = p.id_personal
         WHERE p.activo = 1 AND p.id_tipo_personal = " . TIPO_JCF . " AND j.estatus <> 'Rechazado'"
    );
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
        $filas[] = [
            'id' => (int)$f['id'], 'tipo' => 'JCF', 'nombre' => $f['nombre'], 'estatus' => $f['estatus'],
            'fecha_inicio' => $f['fecha_inicio'],
            'horas_cumplidas' => null, 'horas_requeridas' => null, 'horas_restantes' => null, 'avance' => null,
            'horas_dia' => null, 'dias_habiles' => null,
        ] + terminoJcf($f['fecha_fin'], $hoy);
    }

    /* ---------- Orden y resumen por mes ---------- */
    $porMes = [];
    foreach ($filas as $fila) {
        if ($fila['fecha_termino'] !== null) {
            $mes = substr($fila['fecha_termino'], 0, 7);
            $porMes[$mes] = ($porMes[$mes] ?? 0) + 1;
        }
    }
    usort($filas, static function (array $a, array $b): int {
        if ($a['fecha_termino'] === null || $b['fecha_termino'] === null) {
            return ($a['fecha_termino'] === null) <=> ($b['fecha_termino'] === null) ?: strcmp($a['nombre'], $b['nombre']);
        }
        return strcmp($a['fecha_termino'], $b['fecha_termino']) ?: strcmp($a['nombre'], $b['nombre']);
    });
    ksort($porMes);

    responder(200, ['ok' => true, 'data' => [
        'hoy'     => $hoy->format('Y-m-d'),
        'filas'   => $filas,
        'por_mes' => array_map(static fn(string $m, int $n): array => ['mes' => $m, 'total' => $n], array_keys($porMes), $porMes),
    ]]);

} catch (Throwable $e) {
    error_log('[Innology] proyeccion.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
