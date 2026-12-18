<?php
declare(strict_types=1);

/* Datos compartidos de "Personal" de RH (sql/022): tipos y consultas que usan varios archivos de php/rh/.
   Personal es solo el expediente de RH; no tiene relación con la tabla empleados (cuentas de la intranet). */

const TIPO_TRAINEE = 1;
const TIPO_JCF = 2;
const TIPO_INTERNO = 3;
const TIPO_EXTERNO = 4;

const TIPOS_PERSONAL = [
    TIPO_TRAINEE => 'Trainee',
    TIPO_JCF     => 'JCF',
    TIPO_INTERNO => 'Interno',
    TIPO_EXTERNO => 'Externo',
];

const ESTATUS_SELECCION = ['Pendiente', 'Aprobado', 'Rechazado'];

// Semáforo de días restantes: verde > 30, amarillo ≤ 30, rojo ≤ 7 o ya terminó
const DIAS_AMARILLO = 30;
const DIAS_ROJO = 7;

// Horas que cubre al día cada turno si la base todavía no tiene horarios_turno.horas_dia (sql/029)
const HORAS_POR_TURNO = ['Tiempo completo' => 9.0, 'Matutino' => 4.0, 'Vespertino' => 4.0];

/** Horas al día de cada turno: ['Tiempo completo' => 9.0, 'Matutino' => 4.0, ...]. Se cambian en horarios_turno.horas_dia. */
function horasPorTurno(mysqli $c): array
{
    $horas = HORAS_POR_TURNO;
    foreach ($c->query('SELECT * FROM horarios_turno')->fetch_all(MYSQLI_ASSOC) as $f) {
        if ((float)($f['horas_dia'] ?? 0) > 0) {
            $horas[$f['turno']] = (float)$f['horas_dia'];
        }
    }
    return $horas;
}

/** El día hábil número $n (lunes a viernes) contando desde $desde; si $desde es hábil, ese es el día 1. */
function diaHabil(DateTimeImmutable $desde, int $n): DateTimeImmutable
{
    $dia = $desde;
    while (true) {
        if ((int)$dia->format('N') <= 5 && --$n <= 0) {
            return $dia;
        }
        $dia = $dia->modify('+1 day');
    }
}

/**
 * Cuándo termina un Trainee: días hábiles completos (lunes a viernes) que necesita para cubrir sus horas.
 *   días hábiles = horas restantes ÷ horas al día de su turno, hacia arriba   (480 h ÷ 9 = 54 días, 486 h)
 *   Sin horas registradas, se cuentan desde su fecha de inicio (ese día es el 1).
 *   Con horas registradas, se restan y lo que falta se cuenta desde el día siguiente a su último registro.
 *   Si esa fecha ya pasó y todavía le faltan horas, se cuenta desde hoy.
 * Si ya cumplió las horas, la fecha de término es su último registro. No se descuentan días festivos.
 *
 * @param $horasDia       horas al día de su turno (horasPorTurno())
 * @param $ultimoRegistro último día con entrada y salida registradas
 */
function terminoTrainee(int $minutos, ?int $requeridas, ?float $horasDia, ?string $fechaInicio, ?string $ultimoRegistro, DateTimeImmutable $hoy): array
{
    $cumplidas = round($minutos / 60, 1);
    $r = [
        'horas_cumplidas' => $cumplidas, 'horas_requeridas' => $requeridas, 'horas_restantes' => null,
        'avance' => null, 'horas_dia' => $horasDia, 'dias_habiles' => null,
        'fecha_termino' => null, 'terminado' => false, 'nota' => null,
    ];
    if ($requeridas === null) {
        $r['nota'] = 'Faltan las horas requeridas';
        return diasYSemaforo($r, $hoy);
    }
    $minutosRestantes = max(0, $requeridas * 60 - $minutos);
    $r['horas_restantes'] = round($minutosRestantes / 60, 1);
    $r['avance'] = min(100, (int)floor($minutos * 100 / ($requeridas * 60)));

    if ($minutosRestantes === 0) {
        $r['terminado'] = true;
        $r['fecha_termino'] = $ultimoRegistro;
        return diasYSemaforo($r, $hoy);
    }
    if ($horasDia === null || $horasDia <= 0) {
        $r['nota'] = 'Su turno no tiene horas por día';
        return diasYSemaforo($r, $hoy);
    }
    $r['dias_habiles'] = (int)ceil($minutosRestantes / ($horasDia * 60));

    $inicio = $fechaInicio !== null ? new DateTimeImmutable($fechaInicio) : null;
    $siguiente = $ultimoRegistro !== null ? (new DateTimeImmutable($ultimoRegistro))->modify('+1 day') : null;
    if ($inicio === null && $siguiente === null) {
        $r['nota'] = 'Falta la fecha de inicio';
        return diasYSemaforo($r, $hoy);
    }
    $desde = $inicio === null ? $siguiente : ($siguiente === null ? $inicio : max($inicio, $siguiente));
    $termino = diaHabil($desde, $r['dias_habiles']);
    if ($termino < $hoy) {
        $termino = diaHabil($hoy, $r['dias_habiles']);
    }
    $r['fecha_termino'] = $termino->format('Y-m-d');
    return diasYSemaforo($r, $hoy);
}

/** Cuándo se libera un JCF: un año exacto después de su fecha de inicio (personal_jcf.fecha_fin, sql/024). */
function terminoJcf(?string $fechaFin, DateTimeImmutable $hoy): array
{
    return diasYSemaforo([
        'fecha_termino' => $fechaFin,
        'terminado' => false,
        'nota' => $fechaFin === null ? 'Falta la fecha de inicio' : null,
    ], $hoy);
}

/** Agrega días restantes (negativo si ya pasó) y el color del semáforo a partir de 'fecha_termino'. */
function diasYSemaforo(array $r, DateTimeImmutable $hoy): array
{
    $r['dias_restantes'] = null;
    $r['semaforo'] = null;
    if ($r['fecha_termino'] === null) {
        return $r;
    }
    $dias = (int)$hoy->diff(new DateTimeImmutable($r['fecha_termino']))->format('%r%a');
    $r['dias_restantes'] = $dias;
    $r['terminado'] = $r['terminado'] || $dias < 0;
    $r['semaforo'] = $r['terminado'] || $dias <= DIAS_ROJO ? 'rojo' : ($dias <= DIAS_AMARILLO ? 'amarillo' : 'verde');
    return $r;
}

/** Nombre completo en SQL ("Ana García López"). $a = alias de la tabla personal. */
function sqlNombrePersonal(string $a = 'p'): string
{
    return "CONCAT_WS(' ', {$a}.nombre, {$a}.apellido_paterno, {$a}.apellido_materno)";
}

/** Id del tipo a partir de su id o su nombre ('Trainee', 'JCF', 'Interno', 'Externo'); null si no es válido. */
function tipoPersonalDe(mixed $valor): ?int
{
    if (is_numeric($valor) && isset(TIPOS_PERSONAL[(int)$valor])) {
        return (int)$valor;
    }
    $id = array_search((string)$valor, TIPOS_PERSONAL, true);
    return $id === false ? null : (int)$id;
}

/** ¿Existe esa persona (y, si se indica, es de ese tipo)? */
function existePersonal(mysqli $c, int $id, ?int $tipo = null): bool
{
    if ($id <= 0) {
        return false;
    }
    $st = $c->prepare('SELECT id_tipo_personal FROM personal WHERE id_personal = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $fila = $st->get_result()->fetch_assoc();
    return $fila !== null && ($tipo === null || (int)$fila['id_tipo_personal'] === $tipo);
}

/** Ids de todas las personas de un tipo (para validar listas completas, p. ej. la importación del checador). */
function idsPersonalDeTipo(mysqli $c, int $tipo): array
{
    $st = $c->prepare('SELECT id_personal FROM personal WHERE id_tipo_personal = ?');
    $st->bind_param('i', $tipo);
    $st->execute();
    return array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'id_personal'));
}
