<?php
declare(strict_types=1);

/**
 * Personal de RH (sql/022): Trainees, JCF, internos y externos en un solo expediente.
 *
 *   GET                                   → lista. Filtros opcionales: ?tipo=Trainee|JCF|Interno|Externo|todos,
 *                                           ?activo=activos (por defecto)|inactivos|todos, ?q=texto
 *   GET ?id=N                             → expediente de una persona; trae 'termino': fecha de término y días restantes
 *                                           (Trainee: días hábiles que le faltan según su turno; JCF: un año exacto desde su inicio)
 *   POST { accion: 'crear', tipo, ... }   → alta: datos generales + los del tipo, en una transacción
 *   POST { accion: 'editar', id, ... }    → edición (el tipo no se puede cambiar)
 *   POST { accion: 'cambiar_activo', id, activo }
 *
 * Al crear y al editar se avisa (409) si ya hay otra persona con el mismo nombre completo, teléfono o correo, del tipo
 * que sea y aunque esté inactiva. Con guardarDuplicado: true se guarda de todos modos (php/_duplicados.php).
 *
 * No se borra a nadie: cuando alguien termina se marca como Inactivo y su expediente se conserva.
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana
require_once __DIR__ . '/../_invitaciones.php';     // correoOpcional()
require_once __DIR__ . '/../_duplicados.php';       // aviso "Ya existe un registro con estos mismos datos"
require_once __DIR__ . '/_personal.php';

const MAX_HORAS_REQUERIDAS = 5000;

function fechaOpcional(string $valor, string $etiqueta): ?string
{
    if ($valor === '') {
        return null;
    }
    $f = DateTime::createFromFormat('Y-m-d', $valor);
    if (!$f || $f->format('Y-m-d') !== $valor) {
        throw new InvalidArgumentException("La {$etiqueta} no es válida.");
    }
    return $valor;
}

function textoMax(string $valor, int $max, string $etiqueta): ?string
{
    if (mb_strlen($valor) > $max) {
        throw new InvalidArgumentException("{$etiqueta}: máximo {$max} caracteres.");
    }
    return $valor === '' ? null : $valor;
}

/** Valida el formulario. Devuelve ['general' => [...], 'detalle' => [...]] según el tipo. */
function limpiarPersonal(array $in, int $tipo): array
{
    $v = static fn(string $k): string => trim((string)($in[$k] ?? ''));

    $g = [
        'nombre'           => $v('nombre'),
        'apellido_paterno' => $v('apellido_paterno'),
        'apellido_materno' => textoMax($v('apellido_materno'), 100, 'Apellido materno'),
        'telefono'         => $v('telefono'),
        'correo'           => correoOpcional($in, 'correo'),
        'fecha_nacimiento' => fechaOpcional($v('fecha_nacimiento'), 'fecha de nacimiento'),
        'direccion'        => textoMax($v('direccion'), 1000, 'Dirección'),
        'observaciones'    => textoMax($v('observaciones'), 5000, 'Observaciones'),
        'activo'           => $v('activo') === '0' ? 0 : 1,
    ];
    if ($g['nombre'] === '' || $g['apellido_paterno'] === '') {
        throw new InvalidArgumentException('El nombre y el apellido paterno son obligatorios.');
    }
    textoMax($g['nombre'], 100, 'Nombre');
    textoMax($g['apellido_paterno'], 100, 'Apellido paterno');
    if ($g['telefono'] === '' && $tipo === TIPO_TRAINEE) {
        throw new InvalidArgumentException('El teléfono es obligatorio.');
    }
    if ($g['telefono'] !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $g['telefono'])) {
        throw new InvalidArgumentException('El teléfono no tiene un formato válido.');
    }
    $g['telefono'] = $g['telefono'] === '' ? null : $g['telefono'];

    $d = [];
    if ($tipo === TIPO_TRAINEE || $tipo === TIPO_JCF) {
        $d['estatus'] = $v('estatus') ?: 'Pendiente';
        if (!in_array($d['estatus'], ESTATUS_SELECCION, true)) {
            throw new InvalidArgumentException('El estado no es válido.');
        }
        $d['fecha_inicio'] = fechaOpcional($v('fecha_inicio'), 'fecha de inicio');
    }

    if ($tipo === TIPO_TRAINEE) {
        $d['universidad'] = textoMax($v('universidad'), 150, 'Universidad');
        $d['carrera'] = textoMax($v('carrera'), 150, 'Carrera');
        $d['turno'] = textoMax($v('turno'), 50, 'Turno');
        if ($d['universidad'] === null || $d['carrera'] === null || $d['turno'] === null) {
            throw new InvalidArgumentException('Universidad, carrera y turno son obligatorios.');
        }
        $horas = $v('horas_requeridas');
        if ($horas !== '' && (!ctype_digit($horas) || (int)$horas < 1 || (int)$horas > MAX_HORAS_REQUERIDAS)) {
            throw new InvalidArgumentException('Las horas requeridas deben ser un número entero entre 1 y ' . MAX_HORAS_REQUERIDAS . '.');
        }
        $d['horas_requeridas'] = $horas === '' ? null : (int)$horas;
    } else {
        // JCF, Interno y Externo: experiencia y profesión o puesto
        $d['experiencia'] = textoMax($v('experiencia'), 150, 'Experiencia');
        $d['profesion'] = textoMax($v('profesion'), 150, 'Profesión');
        if ($d['profesion'] === null) {
            throw new InvalidArgumentException('La profesión o puesto es obligatoria.');
        }
        // JCF: la fecha de liberación no se captura; es un año exacto después de la fecha de inicio (sql/024)
    }
    return ['general' => $g, 'detalle' => $d];
}

/** Advierte si ya hay otra persona con esos datos ($id = la que se está editando: no se cuenta a sí misma). */
function avisarPersonalDuplicado(mysqli $c, array $in, array $g, int $id = 0): void
{
    if (aceptaDuplicado($in)) {
        return;
    }
    $st = $c->prepare('SELECT ' . sqlNombrePersonal() . ' AS nombre, p.telefono, p.correo, p.id_tipo_personal, p.activo
                       FROM personal p WHERE p.id_personal <> ?');
    $st->bind_param('i', $id);
    $st->execute();
    $registros = array_map(static fn(array $f): array => $f + [
        'mostrar' => $f['nombre'] . ' (' . TIPOS_PERSONAL[(int)$f['id_tipo_personal']] . ((int)$f['activo'] === 1 ? '' : ', inactivo') . ')',
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));
    $duplicado = buscarDuplicado($registros, [
        'nombre'   => "{$g['nombre']} {$g['apellido_paterno']} " . ($g['apellido_materno'] ?? ''),
        'telefono' => $g['telefono'],
        'correo'   => $g['correo'],
    ]);
    if ($duplicado !== null) {
        responderDuplicado($duplicado);
    }
}

/** Guarda (alta o edición) los datos propios del tipo. Las tablas de detalle tienen una fila por persona. */
function guardarDetalle(mysqli $c, int $id, int $tipo, array $d): void
{
    if ($tipo === TIPO_TRAINEE) {
        $st = $c->prepare(
            'INSERT INTO personal_trainee (id_personal, universidad, carrera, turno, estatus, fecha_inicio, horas_requeridas)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE universidad = VALUES(universidad), carrera = VALUES(carrera), turno = VALUES(turno),
                                     estatus = VALUES(estatus), fecha_inicio = VALUES(fecha_inicio),
                                     horas_requeridas = VALUES(horas_requeridas)'
        );
        $st->bind_param('isssssi', $id, $d['universidad'], $d['carrera'], $d['turno'], $d['estatus'], $d['fecha_inicio'], $d['horas_requeridas']);
        $st->execute();
    } elseif ($tipo === TIPO_JCF) {
        $st = $c->prepare(
            'INSERT INTO personal_jcf (id_personal, tipo_experiencia, tipo_profesion, estatus, fecha_inicio)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE tipo_experiencia = VALUES(tipo_experiencia), tipo_profesion = VALUES(tipo_profesion),
                                     estatus = VALUES(estatus), fecha_inicio = VALUES(fecha_inicio)'
        );
        $st->bind_param('issss', $id, $d['experiencia'], $d['profesion'], $d['estatus'], $d['fecha_inicio']);
        $st->execute();
    } else {
        // Interno → personal_interno, Externo → personal_externo (sql/025)
        $tabla = $tipo === TIPO_INTERNO ? 'personal_interno' : 'personal_externo';
        $st = $c->prepare(
            "INSERT INTO {$tabla} (id_personal, tipo_experiencia, tipo_profesion)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE tipo_experiencia = VALUES(tipo_experiencia), tipo_profesion = VALUES(tipo_profesion)"
        );
        $st->bind_param('iss', $id, $d['experiencia'], $d['profesion']);
        $st->execute();
    }
}

/** Consulta base de la lista y del expediente. */
function sqlPersonal(string $donde): string
{
    return "SELECT p.id_personal AS id, p.id_tipo_personal AS id_tipo, ct.nombre AS tipo,
                   p.nombre, p.apellido_paterno, p.apellido_materno,
                   CONCAT_WS(' ', p.apellido_paterno, p.apellido_materno) AS apellidos,
                   p.telefono, p.correo, p.fecha_nacimiento, p.direccion, p.observaciones, p.activo,
                   DATE(p.fecha_registro) AS fecha_registro,
                   COALESCE(t.estatus, j.estatus) AS estatus,
                   COALESCE(t.fecha_inicio, j.fecha_inicio) AS fecha_inicio,
                   t.universidad, t.carrera, t.turno, t.horas_requeridas,
                   COALESCE(j.tipo_experiencia, i.tipo_experiencia, x.tipo_experiencia) AS experiencia,
                   COALESCE(j.tipo_profesion, i.tipo_profesion, x.tipo_profesion) AS profesion, j.fecha_fin
            FROM personal p
            INNER JOIN cat_tipos_personal ct ON ct.id_tipo_personal = p.id_tipo_personal
            LEFT JOIN personal_trainee t ON t.id_personal = p.id_personal
            LEFT JOIN personal_jcf j ON j.id_personal = p.id_personal
            LEFT JOIN personal_interno i ON i.id_personal = p.id_personal
            LEFT JOIN personal_externo x ON x.id_personal = p.id_personal
            WHERE {$donde}
            ORDER BY p.apellido_paterno, p.apellido_materno, p.nombre";
}

function normalizarFila(array $f): array
{
    $f['id'] = (int)$f['id'];
    $f['id_tipo'] = (int)$f['id_tipo'];
    $f['activo'] = (int)$f['activo'];
    $f['horas_requeridas'] = $f['horas_requeridas'] === null ? null : (int)$f['horas_requeridas'];
    return $f;
}

function bitacora(mysqli $c, string $accion, int $id, string $descripcion): void
{
    try {
        $u = usuarioActual();
        $idUsuario = $u !== null ? (int)$u['id'] : null;   // quién hizo el cambio
        $st = $c->prepare("INSERT INTO bitacora (tabla_afectada, id_registro, accion, descripcion, id_usuario)
                           VALUES ('personal', ?, ?, ?, ?)");
        $st->bind_param('issi', $id, $accion, $descripcion, $idUsuario);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora: ' . $e->getMessage());
    }
    // Todo movimiento de RH le llega también a Administración (php/_notificaciones.php)
    avisarMovimientoBitacora($c, 'RH', 'personal', $descripcion);
}

try {
    $sesion = requerirModulo(MOD_RH);   // solo quien tenga el módulo RH (lo decide la base de datos)
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $metodo = $_SERVER['REQUEST_METHOD'];

    if ($metodo === 'GET') {
        /* ---------- EXPEDIENTE ---------- */
        if (isset($_GET['id'])) {
            $id = (int)$_GET['id'];
            $st = $conexion->prepare(sqlPersonal('p.id_personal = ?'));
            $st->bind_param('i', $id);
            $st->execute();
            $fila = $st->get_result()->fetch_assoc();
            if (!$fila) {
                responder(404, ['ok' => false, 'error' => 'La persona no existe.']);
            }
            $fila = normalizarFila($fila);
            $hoy = new DateTimeImmutable('today');
            if ($fila['id_tipo'] === TIPO_TRAINEE) {
                // Minutos trabajados: solo los registros con entrada y salida (misma regla que "Registro de horas")
                $st = $conexion->prepare(
                    'SELECT COALESCE(SUM(CASE WHEN hora_salida > hora_entrada
                                              THEN TIME_TO_SEC(hora_salida) - TIME_TO_SEC(hora_entrada) END), 0) DIV 60 AS minutos,
                            MAX(CASE WHEN hora_salida > hora_entrada THEN fecha_horas END) AS ultimo_registro
                     FROM horas_personal WHERE id_personal = ?'
                );
                $st->bind_param('i', $id);
                $st->execute();
                $h = $st->get_result()->fetch_assoc();
                $fila['termino'] = terminoTrainee(
                    (int)$h['minutos'], $fila['horas_requeridas'], horasPorTurno($conexion)[(string)$fila['turno']] ?? null,
                    $fila['fecha_inicio'], $h['ultimo_registro'], $hoy
                );
            } elseif ($fila['id_tipo'] === TIPO_JCF) {
                $fila['termino'] = terminoJcf($fila['fecha_fin'], $hoy);
            }
            responder(200, ['ok' => true, 'data' => $fila]);
        }

        /* ---------- LISTAR (por defecto solo activos) ---------- */
        $donde = ['1 = 1'];
        $tipos = '';
        $valores = [];

        $tipoFiltro = (string)($_GET['tipo'] ?? 'todos');
        if ($tipoFiltro !== '' && $tipoFiltro !== 'todos') {
            $tipo = tipoPersonalDe($tipoFiltro);
            if ($tipo === null) {
                throw new InvalidArgumentException('El tipo no es válido.');
            }
            $donde[] = 'p.id_tipo_personal = ?';
            $tipos .= 'i';
            $valores[] = $tipo;
        }

        $activo = (string)($_GET['activo'] ?? 'activos');
        if ($activo === 'activos') {
            $donde[] = 'p.activo = 1';
        } elseif ($activo === 'inactivos') {
            $donde[] = 'p.activo = 0';
        } elseif ($activo !== 'todos') {
            throw new InvalidArgumentException('El filtro de estatus no es válido.');
        }

        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $donde[] = "(CONCAT_WS(' ', p.nombre, p.apellido_paterno, p.apellido_materno) LIKE ? OR p.correo LIKE ?
                         OR p.telefono LIKE ? OR t.universidad LIKE ? OR t.carrera LIKE ?
                         OR COALESCE(j.tipo_profesion, i.tipo_profesion, x.tipo_profesion) LIKE ?)";
            $patron = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
            $tipos .= 'ssssss';
            array_push($valores, $patron, $patron, $patron, $patron, $patron, $patron);
        }

        $st = $conexion->prepare(sqlPersonal(implode(' AND ', $donde)));
        if ($tipos !== '') {
            $st->bind_param($tipos, ...$valores);
        }
        $st->execute();
        $filas = array_map('normalizarFila', $st->get_result()->fetch_all(MYSQLI_ASSOC));
        responder(200, ['ok' => true, 'data' => $filas]);
    }

    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    $in = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($in)) {
        responder(400, ['ok' => false, 'error' => 'Datos inválidos.']);
    }

    switch ($in['accion'] ?? '') {

        /* ---------- ALTA: primero se elige el tipo ---------- */
        case 'crear':
            $tipo = tipoPersonalDe($in['tipo'] ?? '');
            if ($tipo === null) {
                throw new InvalidArgumentException('Elige el tipo de personal.');
            }
            ['general' => $g, 'detalle' => $d] = limpiarPersonal($in, $tipo);
            avisarPersonalDuplicado($conexion, $in, $g);

            $conexion->begin_transaction();
            try {
                $st = $conexion->prepare(
                    'INSERT INTO personal (id_tipo_personal, nombre, apellido_paterno, apellido_materno, telefono, correo,
                                           fecha_nacimiento, direccion, observaciones, activo)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $st->bind_param(
                    'issssssssi',
                    $tipo, $g['nombre'], $g['apellido_paterno'], $g['apellido_materno'], $g['telefono'], $g['correo'],
                    $g['fecha_nacimiento'], $g['direccion'], $g['observaciones'], $g['activo']
                );
                $st->execute();
                $nuevoId = (int)$conexion->insert_id;
                guardarDetalle($conexion, $nuevoId, $tipo, $d);
                $conexion->commit();
            } catch (Throwable $e) {
                $conexion->rollback();
                throw $e;
            }
            $nombre = trim("{$g['nombre']} {$g['apellido_paterno']} " . ($g['apellido_materno'] ?? ''));
            bitacora($conexion, 'INSERT', $nuevoId, 'Se registró a ' . $nombre . ' (' . TIPOS_PERSONAL[$tipo] . ')');
            responder(201, ['ok' => true, 'data' => ['id' => $nuevoId]]);

        /* ---------- EDITAR (el tipo no cambia) ---------- */
        case 'editar':
            $id = (int)($in['id'] ?? 0);
            $st = $conexion->prepare('SELECT id_tipo_personal FROM personal WHERE id_personal = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $actual = $st->get_result()->fetch_assoc();
            if (!$actual) {
                responder(404, ['ok' => false, 'error' => 'La persona no existe.']);
            }
            $tipo = (int)$actual['id_tipo_personal'];
            ['general' => $g, 'detalle' => $d] = limpiarPersonal($in, $tipo);
            avisarPersonalDuplicado($conexion, $in, $g, $id);

            $conexion->begin_transaction();
            try {
                $st = $conexion->prepare(
                    'UPDATE personal
                     SET nombre = ?, apellido_paterno = ?, apellido_materno = ?, telefono = ?, correo = ?,
                         fecha_nacimiento = ?, direccion = ?, observaciones = ?, activo = ?
                     WHERE id_personal = ?'
                );
                $st->bind_param(
                    'ssssssssii',
                    $g['nombre'], $g['apellido_paterno'], $g['apellido_materno'], $g['telefono'], $g['correo'],
                    $g['fecha_nacimiento'], $g['direccion'], $g['observaciones'], $g['activo'], $id
                );
                $st->execute();
                guardarDetalle($conexion, $id, $tipo, $d);
                $conexion->commit();
            } catch (Throwable $e) {
                $conexion->rollback();
                throw $e;
            }
            $nombre = trim("{$g['nombre']} {$g['apellido_paterno']} " . ($g['apellido_materno'] ?? ''));
            bitacora($conexion, 'UPDATE', $id, "Se actualizaron los datos de {$nombre} (" . TIPOS_PERSONAL[$tipo] . ')'
                . ($g['activo'] ? '' : ' (inactivo)'));
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- ACTIVO / INACTIVO (desde el expediente) ---------- */
        case 'cambiar_activo':
            $id = (int)($in['id'] ?? 0);
            $activo = (string)($in['activo'] ?? '') === '0' ? 0 : 1;
            if (!existePersonal($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La persona no existe.']);
            }
            $st = $conexion->prepare('UPDATE personal SET activo = ? WHERE id_personal = ?');
            $st->bind_param('ii', $activo, $id);
            $st->execute();
            $st = $conexion->prepare('SELECT ' . sqlNombrePersonal() . ' AS nombre FROM personal p WHERE p.id_personal = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $nombre = (string)($st->get_result()->fetch_assoc()['nombre'] ?? "#{$id}");
            bitacora($conexion, 'UPDATE', $id, "{$nombre} se marcó como " . ($activo ? 'activo' : 'inactivo'));
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[Innology] personal.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
