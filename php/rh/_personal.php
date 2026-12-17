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

/**
 * Cuándo termina un Trainee según sus horas.
 *   promedio semanal = horas cumplidas ÷ semanas desde su primer registro (mínimo 1 semana)
 *   fecha estimada   = hoy + (horas restantes ÷ promedio semanal)
 * Si ya cumplió las horas, la fecha de término es su último registro.
 */
function terminoTrainee(int $minutos, ?int $requeridas, ?string $primerRegistro, ?string $ultimoRegistro, DateTimeImmutable $hoy): array
{
    $cumplidas = round($minutos / 60, 1);
    $r = [
        'horas_cumplidas' => $cumplidas, 'horas_requeridas' => $requeridas, 'horas_restantes' => null,
        'avance' => null, 'promedio_semanal' => null, 'fecha_termino' => null, 'terminado' => false, 'nota' => null,
    ];
    if ($requeridas === null) {
        $r['nota'] = 'Faltan las horas requeridas';
        return diasYSemaforo($r, $hoy);
    }
    $restantes = max(0.0, round($requeridas - $cumplidas, 1));
    $r['horas_restantes'] = $restantes;
    $r['avance'] = min(100, (int)floor($cumplidas * 100 / $requeridas));

    if ($restantes <= 0) {
        $r['terminado'] = true;
        $r['fecha_termino'] = $ultimoRegistro;
    } elseif ($cumplidas <= 0 || $primerRegistro === null) {
        $r['nota'] = 'Sin datos suficientes';
    } else {
        $semanas = max(1.0, ((new DateTimeImmutable($primerRegistro))->diff($hoy)->days + 1) / 7);
        $promedio = $cumplidas / $semanas;
        $r['promedio_semanal'] = round($promedio, 1);
        $dias = (int)ceil($restantes / $promedio * 7);
        $r['fecha_termino'] = $hoy->modify("+{$dias} days")->format('Y-m-d');
    }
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
