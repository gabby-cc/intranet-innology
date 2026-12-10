<?php
declare(strict_types=1);

// Sesión, permisos por rol y responder() compartidos (php/_auth.php y php/_comun.php)
require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana
require_once __DIR__ . '/../_invitaciones.php';     // correo al candidato

const ESTATUS_VALIDOS = ['Programada', 'Realizada', 'Cancelada', 'No asistio'];

/* ---------- Validación y limpieza de los datos del formulario ---------- */
function limpiarDatos(array $in): array
{
    $v = static fn(string $k): string => trim((string)($in[$k] ?? ''));

    $d = [
        'fecha'         => $v('fecha'),
        'hora'          => $v('hora'),
        'modalidad'     => $v('modalidad') ?: 'Online',
        'enlace'        => $v('enlace'),
        'estatus'       => $v('estatus') ?: 'Programada',
        'observaciones' => $v('observaciones'),
    ];

    $f = DateTime::createFromFormat('Y-m-d', $d['fecha']);
    if (!$f || $f->format('Y-m-d') !== $d['fecha']) {
        throw new InvalidArgumentException('La fecha no es válida.');
    }
    $h = DateTime::createFromFormat('H:i', $d['hora']);
    if (!$h || $h->format('H:i') !== $d['hora']) {
        throw new InvalidArgumentException('La hora no es válida.');
    }
    if (!in_array($d['modalidad'], ['Online', 'Presencial'], true)) {
        throw new InvalidArgumentException('La modalidad no es válida.');
    }
    if (!in_array($d['estatus'], ESTATUS_VALIDOS, true)) {
        throw new InvalidArgumentException('El estado no es válido.');
    }

    // El enlace solo aplica a entrevistas online
    if ($d['modalidad'] === 'Presencial' || $d['enlace'] === '') {
        $d['enlace'] = null;
    } elseif (!preg_match('~^https?://~i', $d['enlace']) || !filter_var($d['enlace'], FILTER_VALIDATE_URL) || strlen($d['enlace']) > 1000) {
        throw new InvalidArgumentException('El enlace no es válido (debe empezar con https://).');
    }
    if ($d['observaciones'] === '') {
        $d['observaciones'] = null;
    }
    return $d;
}

/** Campos de la invitación por correo (php/_invitaciones.php), a partir de los datos ya validados de la entrevista. */
function invitacionDe(mysqli $c, array $in, array $d): array
{
    return limpiarInvitacion($c, $in, [
        'presencial' => $d['modalidad'] === 'Presencial', 'enlace' => $d['enlace'],
        'fecha' => $d['fecha'], 'hora' => $d['hora'], 'estatus' => $d['estatus'],
    ], false);
}

/** Responsable elegido en el formulario (alguien con el módulo RH). Si no llega o no es válido, se queda $siNo. */
function responsableDe(mysqli $c, array $in, int $siNo): int
{
    $id = (int)($in['responsable_id'] ?? 0);
    return $id > 0 && empleadosConModulo($c, MOD_RH, $id) !== [] ? $id : $siNo;
}

function existeEntrevista(mysqli $c, int $id): bool
{
    $st = $c->prepare('SELECT 1 FROM agenda_entrevistas WHERE id_agenda = ?');
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

/**
 * Aviso de entrevista (como las reuniones comerciales): le llega a todo el equipo con el módulo RH y a
 * Administración, menos a quien hizo el cambio. Ej.: "Entrevista con Ana López (Trainee, filtro 2) · 9 dic 2026 10:00".
 */
function avisarEntrevista(mysqli $c, int $id, string $titulo, string $detalle = ''): void
{
    try {
        $st = $c->prepare(
            "SELECT a.fecha_entrevista AS fecha, TIME_FORMAT(a.hora_entrevista, '%H:%i') AS hora, a.modalidad, a.numero_filtro,
                    IF(a.id_trainee IS NOT NULL, 'Trainee', 'JCF') AS tipo,
                    COALESCE(CONCAT(t.nombre, ' ', t.apellidos), CONCAT(j.nombre, ' ', j.apellidos), 'un candidato') AS candidato
             FROM agenda_entrevistas a
             LEFT JOIN trainees t ON t.id_trainee = a.id_trainee
             LEFT JOIN pjcf j ON j.id_pjcf = a.id_pjcf
             WHERE a.id_agenda = ?"
        );
        $st->bind_param('i', $id);
        $st->execute();
        $e = $st->get_result()->fetch_assoc();
        if (!$e) {
            return;
        }
        $fecha = DateTime::createFromFormat('Y-m-d', $e['fecha']);
        $mensaje = "Entrevista con {$e['candidato']} ({$e['tipo']}, filtro {$e['numero_filtro']}) · "
            . ($fecha ? $fecha->format('d/m/Y') : $e['fecha']) . " {$e['hora']} · {$e['modalidad']}"
            . ($detalle !== '' ? ". {$detalle}" : '');

        $destinos = array_map(static fn(array $f): array => ['empleado', (int)$f['id_empleado']], empleadosConModulo($c, MOD_RH));
        $destinos = array_merge($destinos, destinosAdministracion($c));
        $actor = usuarioActual();
        notificar($c, $destinos, 'entrevista', $titulo, $mensaje, null, $actor !== null ? destinoDeSesion($actor) : null);
    } catch (Throwable $ex) {
        error_log('[Innology] Aviso de entrevista: ' . $ex->getMessage());
    }
}

function bitacora(mysqli $c, string $accion, int $id, string $descripcion): void
{
    try {
        $u = usuarioActual();
        $idUsuario = $u !== null ? (int)$u['id'] : null;   // quién hizo el cambio
        $st = $c->prepare("INSERT INTO bitacora (tabla_afectada, id_registro, accion, descripcion, id_usuario)
                           VALUES ('agenda_entrevistas', ?, ?, ?, ?)");
        $st->bind_param('issi', $id, $accion, $descripcion, $idUsuario);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora: ' . $e->getMessage());
    }
    // Todo movimiento de RH le llega también a Administración (php/_notificaciones.php)
    avisarMovimientoBitacora($c, 'RH', 'agenda_entrevistas', $descripcion);
}

try {
    $sesion = requerirModulo(MOD_RH);   // solo quien tenga el módulo RH (lo decide la base de datos)
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- LISTAR (con el nombre del candidato) ---------- */
    if ($metodo === 'GET') {
        // Opciones del formulario: responsables (equipo de RH) y dirección de las instalaciones
        if (isset($_GET['opciones'])) {
            responder(200, ['ok' => true, 'data' => [
                'responsables' => array_map(
                    static fn(array $e): array => ['id' => (int)$e['id_empleado'], 'nombre' => trim($e['nombre'] . ' ' . $e['apellido_paterno'])],
                    empleadosConModulo($conexion, MOD_RH)
                ),
                'usuario_id' => (int)$sesion['id'],
                'direccion'  => direccionEmpresa($conexion) ?? '',
            ]]);
        }

        $envios = ultimosEnvios($conexion, 'entrevista');
        $res = $conexion->query(
            "SELECT a.id_agenda AS id,
                    CASE WHEN a.id_trainee IS NOT NULL THEN 'Trainee' ELSE 'JCF' END AS tipo,
                    COALESCE(a.id_trainee, a.id_pjcf) AS candidato_id,
                    CASE WHEN a.id_trainee IS NOT NULL
                         THEN CONCAT(t.nombre, ' ', t.apellidos)
                         ELSE CONCAT(j.nombre, ' ', j.apellidos) END AS candidato_nombre,
                    COALESCE(t.activo, j.activo, 1) AS candidato_activo,
                    a.numero_filtro AS filtro,
                    a.fecha_entrevista AS fecha,
                    TIME_FORMAT(a.hora_entrevista, '%H:%i') AS hora,
                    a.modalidad,
                    a.liga_sesion AS enlace,
                    a.estatus,
                    a.observaciones,
                    a.correo_invitado, a.ubicacion, a.indicaciones,
                    a.id_usuario_responsable AS responsable_id,
                    CONCAT(e.nombre, ' ', e.apellido_paterno) AS responsable
             FROM agenda_entrevistas a
             LEFT JOIN trainees t ON t.id_trainee = a.id_trainee
             LEFT JOIN pjcf j ON j.id_pjcf = a.id_pjcf
             LEFT JOIN empleados e ON e.id_empleado = a.id_usuario_responsable
             ORDER BY a.fecha_entrevista, a.hora_entrevista"
        );
        $filas = array_map(static function (array $f) use ($envios): array {
            $f['id'] = (int)$f['id'];
            $f['responsable_id'] = (int)$f['responsable_id'];
            $f['envio'] = $envios[$f['id']] ?? null;   // último correo enviado (o que falló)
            $f['candidato_id'] = (int)$f['candidato_id'];
            $f['filtro'] = (int)$f['filtro'];
            $f['candidato_activo'] = (int)$f['candidato_activo'];   // sql/010: 0 = candidato inactivo
            return $f;
        }, $res->fetch_all(MYSQLI_ASSOC));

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

        /* ---------- CREAR ---------- */
        case 'crear':
            $tipo = (string)($in['tipo'] ?? '');
            $candidatoId = (int)($in['candidato_id'] ?? 0);
            if (!in_array($tipo, ['Trainee', 'JCF'], true) || $candidatoId <= 0) {
                throw new InvalidArgumentException('Selecciona un candidato registrado.');
            }

            // Verifica que el candidato exista y calcula el número de filtro (1er, 2do, ...)
            if ($tipo === 'Trainee') {
                $st = $conexion->prepare('SELECT 1 FROM trainees WHERE id_trainee = ?');
                $cuenta = $conexion->prepare('SELECT COALESCE(MAX(numero_filtro), 0) + 1 FROM agenda_entrevistas WHERE id_trainee = ?');
            } else {
                $st = $conexion->prepare('SELECT 1 FROM pjcf WHERE id_pjcf = ?');
                $cuenta = $conexion->prepare('SELECT COALESCE(MAX(numero_filtro), 0) + 1 FROM agenda_entrevistas WHERE id_pjcf = ?');
            }
            $st->bind_param('i', $candidatoId);
            $st->execute();
            if ($st->get_result()->num_rows === 0) {
                throw new InvalidArgumentException('El candidato seleccionado no existe.');
            }
            $cuenta->bind_param('i', $candidatoId);
            $cuenta->execute();
            $numeroFiltro = (int)$cuenta->get_result()->fetch_row()[0];

            $d = limpiarDatos($in);
            $idTrainee = $tipo === 'Trainee' ? $candidatoId : null;
            $idPjcf    = $tipo === 'JCF' ? $candidatoId : null;
            $usuario   = (int)$sesion['id'];
            $inv = invitacionDe($conexion, $in, $d);
            $responsable = responsableDe($conexion, $in, $usuario);

            $st = $conexion->prepare(
                'INSERT INTO agenda_entrevistas
                    (id_trainee, id_pjcf, numero_filtro, fecha_entrevista, hora_entrevista,
                     modalidad, liga_sesion, estatus, observaciones, id_usuario_responsable,
                     correo_invitado, ubicacion, indicaciones)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param(
                'iiissssssisss',
                $idTrainee, $idPjcf, $numeroFiltro, $d['fecha'], $d['hora'],
                $d['modalidad'], $d['enlace'], $d['estatus'], $d['observaciones'], $responsable,
                $inv['correo_invitado'], $inv['ubicacion'], $inv['indicaciones']
            );
            $st->execute();
            $nuevoId = (int)$conexion->insert_id;
            avisarEntrevista($conexion, $nuevoId, 'Nueva entrevista programada');
            bitacora($conexion, 'INSERT', $nuevoId, "Entrevista programada ({$tipo} #{$candidatoId}, filtro {$numeroFiltro}) el {$d['fecha']} {$d['hora']}");
            $correo = $inv['enviar'] ? enviarInvitacion($conexion, 'entrevista', $nuevoId, $usuario) : null;
            responder(201, ['ok' => true, 'data' => ['id' => $nuevoId, 'correo' => $correo]]);

        /* ---------- ACTUALIZAR (el candidato no se puede cambiar) ---------- */
        case 'actualizar':
            $id = (int)($in['id'] ?? 0);
            if (!existeEntrevista($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La entrevista no existe.']);
            }
            $d = limpiarDatos($in);
            $inv = invitacionDe($conexion, $in, $d);
            $antes = $conexion->prepare("SELECT id_usuario_responsable, fecha_entrevista, TIME_FORMAT(hora_entrevista, '%H:%i') AS hora, estatus FROM agenda_entrevistas WHERE id_agenda = ?");
            $antes->bind_param('i', $id);
            $antes->execute();
            $previa = $antes->get_result()->fetch_assoc();
            $responsable = responsableDe($conexion, $in, (int)$previa['id_usuario_responsable']);
            $st = $conexion->prepare(
                'UPDATE agenda_entrevistas
                 SET fecha_entrevista = ?, hora_entrevista = ?, modalidad = ?,
                     liga_sesion = ?, estatus = ?, observaciones = ?,
                     correo_invitado = ?, ubicacion = ?, indicaciones = ?, id_usuario_responsable = ?
                 WHERE id_agenda = ?'
            );
            $st->bind_param(
                'sssssssssii',
                $d['fecha'], $d['hora'], $d['modalidad'], $d['enlace'], $d['estatus'], $d['observaciones'],
                $inv['correo_invitado'], $inv['ubicacion'], $inv['indicaciones'], $responsable, $id
            );
            $st->execute();
            if ($d['estatus'] === 'Cancelada' && $previa['estatus'] !== 'Cancelada') {
                avisarEntrevista($conexion, $id, 'Entrevista cancelada');
            } elseif ($previa['fecha_entrevista'] !== $d['fecha'] || $previa['hora'] !== $d['hora']) {
                avisarEntrevista($conexion, $id, 'Entrevista reprogramada', "Antes: {$previa['fecha_entrevista']} {$previa['hora']}");
            } else {
                avisarEntrevista($conexion, $id, 'Entrevista actualizada', $d['estatus'] !== $previa['estatus'] ? "Estado: {$d['estatus']}" : '');
            }
            bitacora($conexion, 'UPDATE', $id, "Entrevista modificada: {$d['fecha']} {$d['hora']} ({$d['estatus']})");
            $correo = $inv['enviar'] ? enviarInvitacion($conexion, 'entrevista', $id, (int)$sesion['id']) : null;
            responder(200, ['ok' => true, 'data' => ['id' => $id, 'correo' => $correo]]);

        /* ---------- ENVIAR / REENVIAR EL CORREO (botón del detalle) ---------- */
        case 'enviar_correo':
            $id = (int)($in['id'] ?? 0);
            if (!existeEntrevista($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La entrevista no existe.']);
            }
            responder(200, ['ok' => true, 'data' => ['id' => $id, 'correo' => enviarInvitacion($conexion, 'entrevista', $id, (int)$sesion['id'], true)]]);

        /* ---------- CAMBIAR SOLO EL ESTADO ---------- */
        case 'cambiar_estatus':
            $id = (int)($in['id'] ?? 0);
            $estatus = (string)($in['estatus'] ?? '');
            if (!in_array($estatus, ESTATUS_VALIDOS, true)) {
                responder(400, ['ok' => false, 'error' => 'El estado no es válido.']);
            }
            if (!existeEntrevista($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La entrevista no existe.']);
            }
            $st = $conexion->prepare('UPDATE agenda_entrevistas SET estatus = ? WHERE id_agenda = ?');
            $st->bind_param('si', $estatus, $id);
            $st->execute();
            $etiqueta = ['Realizada' => 'Entrevista realizada', 'Cancelada' => 'Entrevista cancelada', 'No asistio' => 'El candidato no asistió'][$estatus] ?? 'Entrevista actualizada';
            avisarEntrevista($conexion, $id, $etiqueta, "Estado: {$estatus}");
            bitacora($conexion, 'UPDATE', $id, "Cambio de estado de la entrevista a {$estatus}");
            // Si se cancela y ya se le había invitado, se le avisa
            $correo = $estatus === 'Cancelada' ? enviarInvitacion($conexion, 'entrevista', $id, (int)$sesion['id']) : null;
            responder(200, ['ok' => true, 'data' => ['id' => $id, 'correo' => $correo]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[Innology] entrevistas.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}