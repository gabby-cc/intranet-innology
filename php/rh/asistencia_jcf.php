<?php
declare(strict_types=1);

/**
 * Asistencia y retardos de Jóvenes Construyendo el Futuro (tabla asistencia_jcf, ver sql/011).
 *
 * A diferencia de los Trainees (php/rh/horas.php), aquí NO se calculan horas: los JCF tienen un periodo
 * de participación establecido. Solo se registra, por día, si asistió y a qué hora entró, para saber si hubo retardo.
 * La hora de entrada esperada y la tolerancia están en horarios_turno (turno = 'JCF').
 *
 *   GET                              → registros + horario de los JCF
 *   POST { accion: 'guardar', ... }  → un registro (nuevo o edición)
 *   POST { accion: 'pase_lista', fecha, registros: [...] } → la asistencia de varios jóvenes en un día
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana

const TURNO_JCF = 'JCF';
const ASISTENCIAS_JCF = ['Asistio', 'Falta', 'Justificada'];

function fechaValida(string $valor): bool
{
    $f = DateTime::createFromFormat('Y-m-d', $valor);
    return $f && $f->format('Y-m-d') === $valor;
}

function horaValida(string $valor): bool
{
    $h = DateTime::createFromFormat('H:i', $valor);
    return $h && $h->format('H:i') === $valor;
}

/** Valida un registro. La hora de entrada es obligatoria solo si asistió; en faltas se guarda vacía. */
function limpiarRegistro(array $in, string $fecha): array
{
    $d = [
        'joven_id'      => (int)($in['joven_id'] ?? 0),
        'fecha'         => $fecha,
        'asistencia'    => trim((string)($in['asistencia'] ?? 'Asistio')),
        'entrada'       => trim((string)($in['entrada'] ?? '')),
        'observaciones' => trim((string)($in['observaciones'] ?? '')),
    ];
    if ($d['joven_id'] <= 0) {
        throw new InvalidArgumentException('Selecciona un joven.');
    }
    if (!fechaValida($d['fecha'])) {
        throw new InvalidArgumentException('La fecha no es válida.');
    }
    if (!in_array($d['asistencia'], ASISTENCIAS_JCF, true)) {
        throw new InvalidArgumentException('El tipo de asistencia no es válido.');
    }
    if ($d['asistencia'] === 'Asistio') {
        if (!horaValida($d['entrada'])) {
            throw new InvalidArgumentException('Si asistió, la hora de entrada es obligatoria.');
        }
    } else {
        $d['entrada'] = null;   // falta o justificada: no hay hora de entrada
    }
    $d['observaciones'] = $d['observaciones'] === '' ? null : mb_substr($d['observaciones'], 0, 1000);
    return $d;
}

function existeJoven(mysqli $c, int $id): bool
{
    $st = $c->prepare('SELECT 1 FROM pjcf WHERE id_pjcf = ?');
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

/** Guarda (o reemplaza) la asistencia de un joven en un día. Devuelve el id del registro. */
function guardarRegistro(mysqli $c, array $d, int $usuario): int
{
    $st = $c->prepare(
        'INSERT INTO asistencia_jcf (id_pjcf, fecha, asistencia, hora_entrada, observaciones, id_usuario_registro)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE asistencia = VALUES(asistencia), hora_entrada = VALUES(hora_entrada),
                                 observaciones = VALUES(observaciones), id_asistencia = LAST_INSERT_ID(id_asistencia)'
    );
    $st->bind_param('issssi', $d['joven_id'], $d['fecha'], $d['asistencia'], $d['entrada'], $d['observaciones'], $usuario);
    $st->execute();
    return (int)$c->insert_id;
}

function bitacora(mysqli $c, string $accion, int $id, string $descripcion): void
{
    try {
        $u = usuarioActual();
        $idUsuario = $u !== null ? (int)$u['id'] : null;
        $st = $c->prepare("INSERT INTO bitacora (tabla_afectada, id_registro, accion, descripcion, id_usuario)
                           VALUES ('asistencia_jcf', ?, ?, ?, ?)");
        $st->bind_param('issi', $id, $accion, $descripcion, $idUsuario);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora: ' . $e->getMessage());
    }
    // Todo movimiento de RH le llega también a Administración (php/_notificaciones.php)
    avisarMovimientoBitacora($c, 'RH', 'asistencia_jcf', $descripcion);
}

try {
    $sesion = requerirModulo(MOD_RH);   // solo quien tenga el módulo RH
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- LISTAR ---------- */
    if ($metodo === 'GET') {
        $horario = $conexion->query(
            "SELECT TIME_FORMAT(hora_entrada, '%H:%i') AS hora_entrada, tolerancia_min
             FROM horarios_turno WHERE turno = '" . TURNO_JCF . "'"
        )->fetch_assoc();

        // Retardo: entró después de la hora de los JCF + la tolerancia (en minutos; 0 = puntual)
        $res = $conexion->query(
            "SELECT a.id_asistencia AS id, a.id_pjcf AS joven_id,
                    CONCAT(j.nombre, ' ', j.apellidos) AS joven_nombre, j.activo AS joven_activo,
                    a.fecha, a.asistencia, TIME_FORMAT(a.hora_entrada, '%H:%i') AS entrada, a.observaciones,
                    CASE WHEN a.asistencia <> 'Asistio' OR a.hora_entrada IS NULL OR ht.hora_entrada IS NULL THEN 0
                         WHEN TIME_TO_SEC(a.hora_entrada) > TIME_TO_SEC(ht.hora_entrada) + ht.tolerancia_min * 60
                         THEN CEIL((TIME_TO_SEC(a.hora_entrada) - TIME_TO_SEC(ht.hora_entrada)) / 60)
                         ELSE 0 END AS retardo_min
             FROM asistencia_jcf a
             INNER JOIN pjcf j ON j.id_pjcf = a.id_pjcf
             LEFT JOIN horarios_turno ht ON ht.turno = '" . TURNO_JCF . "'
             ORDER BY a.fecha DESC, j.nombre"
        );
        $registros = array_map(static function (array $f): array {
            $f['id'] = (int)$f['id'];
            $f['joven_id'] = (int)$f['joven_id'];
            $f['joven_activo'] = (int)$f['joven_activo'];
            $f['retardo_min'] = (int)$f['retardo_min'];
            return $f;
        }, $res->fetch_all(MYSQLI_ASSOC));

        responder(200, ['ok' => true, 'data' => [
            'registros' => $registros,
            'horario'   => [
                'entrada'    => $horario['hora_entrada'] ?? null,
                'tolerancia' => isset($horario['tolerancia_min']) ? (int)$horario['tolerancia_min'] : null,
            ],
        ]]);
    }

    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    $in = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($in)) {
        responder(400, ['ok' => false, 'error' => 'Datos inválidos.']);
    }
    $usuario = (int)$sesion['id'];

    switch ($in['accion'] ?? '') {

        /* ---------- UN REGISTRO (nuevo o edición) ---------- */
        case 'guardar':
            $id = (int)($in['id'] ?? 0);
            $d = limpiarRegistro($in, trim((string)($in['fecha'] ?? '')));
            if (!existeJoven($conexion, $d['joven_id'])) {
                throw new InvalidArgumentException('El joven seleccionado no existe.');
            }

            if ($id > 0) {
                // Edición: si se cambió el día y ese día ya tenía registro, la base lo rechaza (uq_asistencia_jcf_dia)
                $st = $conexion->prepare(
                    'UPDATE asistencia_jcf SET id_pjcf = ?, fecha = ?, asistencia = ?, hora_entrada = ?, observaciones = ?
                     WHERE id_asistencia = ?'
                );
                $st->bind_param('issssi', $d['joven_id'], $d['fecha'], $d['asistencia'], $d['entrada'], $d['observaciones'], $id);
                $st->execute();
                if ($st->affected_rows === 0 && !$conexion->query('SELECT 1 FROM asistencia_jcf WHERE id_asistencia = ' . $id)->num_rows) {
                    responder(404, ['ok' => false, 'error' => 'El registro no existe.']);
                }
                bitacora($conexion, 'UPDATE', $id, "Asistencia JCF modificada (joven #{$d['joven_id']}, {$d['fecha']}: {$d['asistencia']})");
            } else {
                $id = guardarRegistro($conexion, $d, $usuario);
                bitacora($conexion, 'INSERT', $id, "Asistencia JCF registrada (joven #{$d['joven_id']}, {$d['fecha']}: {$d['asistencia']})");
            }
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- PASE DE LISTA: varios jóvenes en un mismo día (todo o nada) ---------- */
        case 'pase_lista':
            $fecha = trim((string)($in['fecha'] ?? ''));
            $lista = $in['registros'] ?? [];
            if (!fechaValida($fecha)) {
                throw new InvalidArgumentException('La fecha no es válida.');
            }
            if (!is_array($lista) || count($lista) === 0) {
                throw new InvalidArgumentException('No hay asistencias para guardar.');
            }
            if (count($lista) > 500) {
                throw new InvalidArgumentException('Demasiados registros en un solo pase de lista.');
            }

            $validos = array_map('intval', array_column($conexion->query('SELECT id_pjcf FROM pjcf')->fetch_all(MYSQLI_ASSOC), 'id_pjcf'));
            $datos = [];
            foreach ($lista as $i => $r) {
                try {
                    $d = limpiarRegistro(is_array($r) ? $r : [], $fecha);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException('Fila ' . ($i + 1) . ': ' . $e->getMessage());
                }
                if (!in_array($d['joven_id'], $validos, true)) {
                    throw new InvalidArgumentException('Fila ' . ($i + 1) . ': el joven no existe.');
                }
                $datos[] = $d;
            }

            $conexion->begin_transaction();
            try {
                foreach ($datos as $d) {
                    guardarRegistro($conexion, $d, $usuario);
                }
                $conexion->commit();
            } catch (Throwable $e) {
                $conexion->rollback();
                throw $e;
            }
            $faltas = count(array_filter($datos, static fn(array $d): bool => $d['asistencia'] === 'Falta'));
            bitacora($conexion, 'INSERT', 0, "Pase de lista JCF del {$fecha}: " . count($datos) . " jóvenes ({$faltas} faltas)");
            responder(200, ['ok' => true, 'data' => ['guardados' => count($datos)]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (mysqli_sql_exception $e) {
    if ($e->getCode() === 1062) {
        responder(409, ['ok' => false, 'error' => 'Ese joven ya tiene asistencia registrada en esa fecha. Edita el registro existente.']);
    }
    error_log('[Innology] asistencia_jcf.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
} catch (Throwable $e) {
    error_log('[Innology] asistencia_jcf.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
