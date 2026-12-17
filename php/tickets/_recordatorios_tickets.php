<?php
declare(strict_types=1);

/**
 * C. Recordatorios automáticos de tickets (los ejecuta php/cron/recordatorios_tickets.php).
 *
 * A cada ticket abierto con consultor se le manda un correo SOLO al consultor actual cada N horas HÁBILES
 * (2 por omisión), contadas desde el último recordatorio o, si aún no hay, desde la fecha de asignación.
 * Solo se cuentan y solo se envían dentro del horario laboral (lunes a viernes de 09:00 a 18:00, hora de
 * America/Mexico_City por omisión). Así, un ticket asignado fuera de horario recibe su correo de asignación al
 * momento, pero su primer recordatorio llega 2 horas después de que empiece el siguiente horario laboral.
 * Todo se cambia en la tabla `configuracion` (ver sql/019_recordatorios_tickets.sql).
 */

require_once __DIR__ . '/_tickets.php';
require_once __DIR__ . '/_correo_tickets.php';

/** Horario de los recordatorios desde la tabla configuracion. Los valores no válidos se cambian por los de omisión. */
function horarioRecordatorios(mysqli $c): array
{
    $conf = leerConfiguracion($c);
    $avisos = [];

    $zona = $conf['timezone'] ?? '';
    try {
        $tz = new DateTimeZone($zona !== '' ? $zona : 'America/Mexico_City');
    } catch (Throwable $e) {
        $avisos[] = "zona horaria «{$zona}» no válida";
        $tz = new DateTimeZone('America/Mexico_City');
    }

    $horas = str_replace(',', '.', $conf['tickets_recordatorio_horas'] ?? '');
    if (!is_numeric($horas) || (float)$horas < 0.25 || (float)$horas > 72) {
        if ($horas !== '') {
            $avisos[] = "tickets_recordatorio_horas «{$horas}» no válido (de 0.25 a 72)";
        }
        $horas = 2;
    }

    $dias = array_values(array_unique(array_filter(
        array_map('intval', preg_split('/[\s,]+/', $conf['horario_laboral_dias'] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: []),
        static fn(int $d): bool => $d >= 1 && $d <= 7
    )));
    if (count($dias) === 0) {
        if (($conf['horario_laboral_dias'] ?? '') !== '') {
            $avisos[] = "horario_laboral_dias «{$conf['horario_laboral_dias']}» no válido";
        }
        $dias = [1, 2, 3, 4, 5];
    }

    $minutos = static function (string $hhmm): ?int {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($hhmm), $m)) {
            return null;
        }
        return (int)$m[1] * 60 + (int)$m[2];
    };
    $inicio = $minutos($conf['horario_laboral_inicio'] ?? '');
    $fin = $minutos($conf['horario_laboral_fin'] ?? '');
    if ($inicio === null || $fin === null || $fin <= $inicio) {
        if (($conf['horario_laboral_inicio'] ?? '') !== '' || ($conf['horario_laboral_fin'] ?? '') !== '') {
            $avisos[] = 'horario_laboral_inicio / horario_laboral_fin no válidos (HH:MM y el fin después del inicio)';
        }
        [$inicio, $fin] = [9 * 60, 18 * 60];
    }

    foreach ($avisos as $a) {
        error_log("[Innology] Recordatorios de tickets: {$a}; se usa el valor de omisión.");
    }
    return [
        'tz'       => $tz,
        'segundos' => (int)round((float)$horas * 3600),
        'horas'    => (float)$horas,
        'dias'     => $dias,
        'inicio'   => $inicio,   // minutos desde las 00:00
        'fin'      => $fin,
        'avisos'   => $avisos,
    ];
}

/** ¿Este momento cae dentro del horario laboral? (el fin no cuenta: a las 18:00 ya no se envía) */
function enHorarioLaboral(DateTimeImmutable $momento, array $h): bool
{
    $m = $momento->setTimezone($h['tz']);
    if (!in_array((int)$m->format('N'), $h['dias'], true)) {
        return false;
    }
    $min = (int)$m->format('G') * 60 + (int)$m->format('i');
    return $min >= $h['inicio'] && $min < $h['fin'];
}

/** Segundos de horario laboral entre $desde y $hasta (lo que cae en noches, fines de semana o días no hábiles no cuenta). */
function segundosLaborales(DateTimeImmutable $desde, DateTimeImmutable $hasta, array $h): int
{
    $desde = $desde->setTimezone($h['tz']);
    $hasta = $hasta->setTimezone($h['tz']);
    if ($hasta <= $desde) {
        return 0;
    }
    $total = 0;
    $dia = $desde->setTime(0, 0);
    // Con más de ~2 años sin recordatorio ya está vencido de sobra: no hace falta seguir contando
    for ($i = 0; $dia < $hasta && $i < 800; $i++, $dia = $dia->modify('+1 day')) {
        if (!in_array((int)$dia->format('N'), $h['dias'], true)) {
            continue;
        }
        $abre = $dia->setTime(intdiv($h['inicio'], 60), $h['inicio'] % 60);
        $cierra = $dia->setTime(intdiv($h['fin'], 60), $h['fin'] % 60);
        $a = max($abre, $desde);
        $b = min($cierra, $hasta);
        if ($b > $a) {
            $total += $b->getTimestamp() - $a->getTimestamp();
        }
    }
    return $total;
}

/**
 * Tickets a los que les toca recordatorio en $ahora: abiertos, con consultor activo (módulo Tickets) y con
 * N horas hábiles desde el último recordatorio o la asignación. Fuera de horario laboral no devuelve ninguno.
 * Cada elemento: clave (para la bitácora), id_ticket, id_consultor, referencia (texto de la base), asignacion (fecha o null),
 * numero (recordatorio que toca) y consultor (fila de empleadosConModulo).
 * $deLaBase convierte una fecha guardada por MySQL (NOW()) en un momento de la zona del horario.
 */
function ticketsConRecordatorioPendiente(mysqli $c, array $h, DateTimeImmutable $ahora, callable $deLaBase): array
{
    if (!enHorarioLaboral($ahora, $h)) {
        return [];
    }
    $consultores = [];
    foreach (empleadosConModulo($c, MOD_TICKETS) as $e) {
        $consultores[(int)$e['id_empleado']] = $e;
    }

    $res = $c->query(
        'SELECT t.id_ticket, t.id_consultor_actual, t.recordatorios_enviados, t.fecha_asignacion,
                COALESCE(t.fecha_ultimo_recordatorio, t.fecha_asignacion, t.fecha_creacion) AS referencia
         FROM tickets t
         INNER JOIN cat_estados_ticket e ON e.id_estado_ticket = t.id_estado_ticket
         WHERE e.es_final = 0 AND t.id_consultor_actual IS NOT NULL
         ORDER BY t.id_ticket'
    );
    $pendientes = [];
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
        $idConsultor = (int)$f['id_consultor_actual'];
        if (!isset($consultores[$idConsultor])) {
            continue;   // el consultor se desactivó o ya no tiene el módulo Tickets: falta reasignarlo
        }
        if (segundosLaborales($deLaBase((string)$f['referencia']), $ahora, $h) < $h['segundos']) {
            continue;
        }
        $numero = (int)$f['recordatorios_enviados'] + 1;
        $pendientes[] = [
            // Identifica este recordatorio en la bitácora: con otra asignación el conteo es otro
            'clave'        => 'recordatorio:' . ($f['fecha_asignacion'] ?? 'sin-fecha') . '#' . $numero,
            'id_ticket'    => (int)$f['id_ticket'],
            'id_consultor' => $idConsultor,
            'referencia'   => (string)$f['referencia'],
            'asignacion'   => $f['fecha_asignacion'] !== null ? $deLaBase((string)$f['fecha_asignacion']) : null,
            'numero'       => $numero,
            'consultor'    => $consultores[$idConsultor],
        ];
    }
    return $pendientes;
}

/**
 * Anota el recordatorio enviado: fecha del último y +1 al conteo. Solo si el ticket sigue con el mismo consultor y
 * la misma referencia (si lo reasignaron mientras salía el correo, el conteo nuevo no se toca).
 * fecha_actualizacion se deja igual: un recordatorio no es un cambio del ticket.
 */
function anotarRecordatorio(mysqli $c, array $p): bool
{
    $st = $c->prepare(
        'UPDATE tickets SET fecha_ultimo_recordatorio = NOW(), recordatorios_enviados = recordatorios_enviados + 1,
                fecha_actualizacion = fecha_actualizacion
         WHERE id_ticket = ? AND id_consultor_actual = ?
           AND COALESCE(fecha_ultimo_recordatorio, fecha_asignacion, fecha_creacion) = ?'
    );
    $st->bind_param('iis', $p['id_ticket'], $p['id_consultor'], $p['referencia']);
    $st->execute();
    return $st->affected_rows === 1;
}
