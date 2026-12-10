<?php
declare(strict_types=1);

// Sesión, permisos por rol y responder() compartidos (php/_auth.php y php/_comun.php)
require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana
require_once __DIR__ . '/../_invitaciones.php';     // correo de contacto (sql/013)

/* ---------- Validación y limpieza de los datos del formulario ---------- */
function limpiarDatos(array $in): array
{
    $v = static fn(string $k): string => trim((string)($in[$k] ?? ''));

    $d = [
        'nombre'        => $v('nombre'),
        'apellidos'     => $v('apellidos'),
        'telefono'      => $v('telefono'),
        'fecha_nacimiento' => $v('fecha_nacimiento'),
        'direccion'     => $v('direccion'),
        'experiencia'   => $v('experiencia'),
        'profesion'     => $v('profesion'),
        'estatus'       => $v('estatus') ?: 'Pendiente',
        'observaciones' => $v('observaciones'),
        // Activo / Inactivo (sql/010). Si no llega, se considera activo.
        'activo'        => $v('activo') === '0' ? 0 : 1,
    ];

    correoOpcional($in, 'correo');   // si lo escribieron, que sea válido (se guarda con guardarCorreoContacto)
    if ($d['nombre'] === '' || $d['apellidos'] === '') {
        throw new InvalidArgumentException('Nombre y apellidos son obligatorios.');
    }
    if ($d['telefono'] !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $d['telefono'])) {
        throw new InvalidArgumentException('El teléfono no tiene un formato válido.');
    }
    if ($d['profesion'] === '') {
        throw new InvalidArgumentException('La profesión o puesto es obligatoria.');
    }
    if (!in_array($d['estatus'], ['Pendiente', 'Aprobado', 'Rechazado'], true)) {
        throw new InvalidArgumentException('El estado no es válido.');
    }
    if ($d['fecha_nacimiento'] !== '') {
        $f = DateTime::createFromFormat('Y-m-d', $d['fecha_nacimiento']);
        if (!$f || $f->format('Y-m-d') !== $d['fecha_nacimiento']) {
            throw new InvalidArgumentException('La fecha de nacimiento no es válida.');
        }
    }
    foreach (['telefono', 'fecha_nacimiento', 'direccion', 'experiencia', 'observaciones'] as $opcional) {
        if ($d[$opcional] === '') {
            $d[$opcional] = null;
        }
    }
    return $d;
}

function existe(mysqli $c, int $id): bool
{
    $st = $c->prepare('SELECT 1 FROM pjcf WHERE id_pjcf = ?');
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

function bitacora(mysqli $c, string $accion, int $id, string $descripcion): void
{
    try {
        $u = usuarioActual();
        $idUsuario = $u !== null ? (int)$u['id'] : null;   // quién hizo el cambio
        $st = $c->prepare("INSERT INTO bitacora (tabla_afectada, id_registro, accion, descripcion, id_usuario)
                           VALUES ('pjcf', ?, ?, ?, ?)");
        $st->bind_param('issi', $id, $accion, $descripcion, $idUsuario);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora: ' . $e->getMessage());
    }
    // Todo movimiento de RH le llega también a Administración (php/_notificaciones.php)
    avisarMovimientoBitacora($c, 'RH', 'pjcf', $descripcion);
}

try {
    $sesion = requerirModulo(MOD_RH);   // solo quien tenga el módulo RH (lo decide la base de datos)
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- LISTAR ---------- */
    if ($metodo === 'GET') {
        $res = $conexion->query(
            'SELECT id_pjcf AS id, nombre, apellidos, telefono, correo, fecha_nacimiento, direccion,
                    tipo_experiencia AS experiencia, tipo_profesion AS profesion,
                    estatus, activo, observaciones, DATE(fecha_registro) AS fecha_registro
             FROM pjcf
             ORDER BY id_pjcf DESC'
        );
        $filas = array_map(static function (array $f): array {
            $f['id'] = (int)$f['id'];
            $f['activo'] = (int)$f['activo'];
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

        case 'crear':
            $d = limpiarDatos($in);
            $st = $conexion->prepare(
                'INSERT INTO pjcf (nombre, apellidos, telefono, fecha_nacimiento, direccion,
                                   tipo_experiencia, tipo_profesion, estatus, observaciones, activo)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param(
                'sssssssssi',
                $d['nombre'], $d['apellidos'], $d['telefono'], $d['fecha_nacimiento'], $d['direccion'],
                $d['experiencia'], $d['profesion'], $d['estatus'], $d['observaciones'], $d['activo']
            );
            $st->execute();
            $nuevoId = (int)$conexion->insert_id;
            guardarCorreoContacto($conexion, 'pjcf', 'id_pjcf', 'correo', $nuevoId, $in);
            bitacora($conexion, 'INSERT', $nuevoId, "Se registró al joven {$d['nombre']} {$d['apellidos']} (JCF)");
            responder(201, ['ok' => true, 'data' => ['id' => $nuevoId]]);

        case 'actualizar':
            $id = (int)($in['id'] ?? 0);
            if (!existe($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'El joven no existe.']);
            }
            $d = limpiarDatos($in);
            $st = $conexion->prepare(
                'UPDATE pjcf
                 SET nombre = ?, apellidos = ?, telefono = ?, fecha_nacimiento = ?, direccion = ?,
                     tipo_experiencia = ?, tipo_profesion = ?, estatus = ?, observaciones = ?, activo = ?
                 WHERE id_pjcf = ?'
            );
            $st->bind_param(
                'sssssssssii',
                $d['nombre'], $d['apellidos'], $d['telefono'], $d['fecha_nacimiento'], $d['direccion'],
                $d['experiencia'], $d['profesion'], $d['estatus'], $d['observaciones'], $d['activo'], $id
            );
            $st->execute();
            guardarCorreoContacto($conexion, 'pjcf', 'id_pjcf', 'correo', $id, $in);
            bitacora($conexion, 'UPDATE', $id, "Se actualizaron los datos de {$d['nombre']} {$d['apellidos']} (JCF)"
                . ($d['activo'] ? '' : ' (inactivo)'));
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        case 'cambiar_estatus':
            $id = (int)($in['id'] ?? 0);
            $estatus = (string)($in['estatus'] ?? '');
            if (!in_array($estatus, ['Pendiente', 'Aprobado', 'Rechazado'], true)) {
                responder(400, ['ok' => false, 'error' => 'El estado no es válido.']);
            }
            if (!existe($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'El joven no existe.']);
            }
            $st = $conexion->prepare('UPDATE pjcf SET estatus = ? WHERE id_pjcf = ?');
            $st->bind_param('si', $estatus, $id);
            $st->execute();
            bitacora($conexion, 'UPDATE', $id, "Cambio de estado a {$estatus} (JCF)");
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- CAMBIAR SOLO ACTIVO / INACTIVO (desde el expediente, sql/010) ---------- */
        case 'cambiar_activo':
            $id = (int)($in['id'] ?? 0);
            $activo = (string)($in['activo'] ?? '') === '0' ? 0 : 1;
            if (!existe($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'El joven no existe.']);
            }
            $st = $conexion->prepare('UPDATE pjcf SET activo = ? WHERE id_pjcf = ?');
            $st->bind_param('ii', $activo, $id);
            $st->execute();
            bitacora($conexion, 'UPDATE', $id, 'Se marcó como ' . ($activo ? 'activo' : 'inactivo') . ' (JCF)');
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[Innology] jcf.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
