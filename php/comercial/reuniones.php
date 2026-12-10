<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';
require_once __DIR__ . '/../_invitaciones.php';   // correo a la persona con la que es la reunión

const ESTATUS = ['Programada', 'Realizada', 'Cancelada', 'Reprogramada'];
const MODALIDADES = ['En línea', 'Presencial'];

const SQL_REUNIONES = "
    SELECT r.id_reunion AS id, r.id_cartera_cliente, r.id_cartera_alianza,
           IF(r.id_cartera_cliente IS NOT NULL, 'Cliente', 'Alianza') AS tipo_cartera,
           COALESCE(c.empresa, a.empresa) AS empresa,
           COALESCE(c.numero_registro, a.numero_registro) AS numero_empresa,
           r.titulo, r.fecha,
           TIME_FORMAT(r.hora_inicio, '%H:%i') AS hora_inicio,
           TIME_FORMAT(r.hora_fin, '%H:%i') AS hora_fin,
           r.modalidad, r.liga_meet, r.descripcion, r.estatus,
           r.nombre_invitado, r.correo_invitado, r.ubicacion, r.indicaciones,
           r.id_usuario_responsable, CONCAT(resp.nombre, ' ', resp.apellido_paterno) AS responsable,
           r.id_usuario_registro, CONCAT(reg.nombre, ' ', reg.apellido_paterno) AS registrado_por
    FROM reuniones_comerciales r
    LEFT JOIN cartera_clientes c ON c.id_cartera_cliente = r.id_cartera_cliente
    LEFT JOIN cartera_alianzas a ON a.id_cartera_alianza = r.id_cartera_alianza
    JOIN empleados resp ON resp.id_empleado = r.id_usuario_responsable
    JOIN empleados reg  ON reg.id_empleado  = r.id_usuario_registro";

/* El Administrador puede modificar cualquier reunión; un usuario Comercial solo las que
   registró o de las que es responsable. */
function puedeModificar(array $usuario, array $r): bool
{
    return $usuario['esAdmin']
        || (int)$r['id_usuario_responsable'] === $usuario['id_empleado']
        || (int)$r['id_usuario_registro'] === $usuario['id_empleado'];
}

function normalizarReunion(array $r, array $usuario): array
{
    foreach (['id', 'id_cartera_cliente', 'id_cartera_alianza', 'id_usuario_responsable', 'id_usuario_registro'] as $k) {
        $r[$k] = $r[$k] !== null ? (int)$r[$k] : null;
    }
    $r['puede_modificar'] = puedeModificar($usuario, $r);
    return $r;
}

function obtenerReunion(mysqli $c, int $id, array $usuario): ?array
{
    $st = $c->prepare(SQL_REUNIONES . ' WHERE r.id_reunion = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    return $f ? normalizarReunion($f, $usuario) : null;
}

/**
 * Aviso de reunión comercial en la campana: al responsable y a quien la registró (más $otros), menos a quien hizo el cambio.
 * Administración recibe después el aviso general de movimiento (sin repetirse para quien ya recibió este).
 */
function avisarReunionComercial(mysqli $c, int $id, string $titulo, array $usuario, array $otros = []): void
{
    try {
        $r = obtenerReunion($c, $id, $usuario);
        if (!$r) return;
        $fecha = DateTime::createFromFormat('Y-m-d', (string)$r['fecha']);
        $mensaje = "{$r['titulo']} · {$r['empresa']} · " . ($fecha ? $fecha->format('d/m/Y') : $r['fecha']) . " {$r['hora_inicio']}"
            . " · Responsable: {$r['responsable']}";
        $destinos = [['empleado', (int)$r['id_usuario_responsable']], ['empleado', (int)$r['id_usuario_registro']]];
        foreach ($otros as $idEmpleado) {
            $destinos[] = ['empleado', (int)$idEmpleado];
        }
        notificar($c, $destinos, 'reunion', $titulo, $mensaje, null, ['empleado', $usuario['id_empleado']], 'view-com-calendario');
    } catch (Throwable $e) {
        error_log('[Innology] Aviso de reunión comercial: ' . $e->getMessage());
    }
}

function existe(mysqli $c, string $tabla, string $pk, int $id, string $extra = ''): bool
{
    $st = $c->prepare("SELECT 1 FROM $tabla WHERE $pk = ? $extra");
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

function horaOpcional(array $in, string $k): ?string
{
    $v = texto($in, $k, 5);
    if ($v === null) return null;
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
        throw new InvalidArgumentException('La hora no es válida (use formato HH:MM).');
    }
    return $v;
}

function limpiarReunion(mysqli $c, array $in): array
{
    $tipo = (string)($in['tipo_cartera'] ?? '');
    $idEmpresa = entero($in, 'id_empresa');
    if (!in_array($tipo, ['cliente', 'alianza'], true) || $idEmpresa === null) {
        throw new InvalidArgumentException('Selecciona el tipo de cartera y la empresa.');
    }
    $existe = $tipo === 'cliente'
        ? existe($c, 'cartera_clientes', 'id_cartera_cliente', $idEmpresa)
        : existe($c, 'cartera_alianzas', 'id_cartera_alianza', $idEmpresa);
    if (!$existe) {
        throw new InvalidArgumentException('La empresa seleccionada no existe.');
    }

    $d = [
        'id_cartera_cliente' => $tipo === 'cliente' ? $idEmpresa : null,
        'id_cartera_alianza' => $tipo === 'alianza' ? $idEmpresa : null,
        'titulo'      => texto($in, 'titulo', 180),
        'fecha'       => texto($in, 'fecha', 10),
        'hora_inicio' => horaOpcional($in, 'hora_inicio'),
        'hora_fin'    => horaOpcional($in, 'hora_fin'),
        'responsable' => entero($in, 'id_usuario_responsable'),
        'modalidad'   => (string)($in['modalidad'] ?? 'En línea'),
        'liga_meet'   => urlOpcional(texto($in, 'liga_meet', 1000)),
        'descripcion' => texto($in, 'descripcion', 5000),
        'estatus'     => (string)($in['estatus'] ?? 'Programada'),
    ];
    if ($d['titulo'] === null) throw new InvalidArgumentException('El título de la reunión es obligatorio.');
    if (!fechaValida($d['fecha'])) throw new InvalidArgumentException('La fecha no es válida.');
    if ($d['hora_inicio'] === null) throw new InvalidArgumentException('La hora de inicio es obligatoria.');
    if ($d['hora_fin'] !== null && $d['hora_fin'] <= $d['hora_inicio']) {
        throw new InvalidArgumentException('La hora de finalización debe ser posterior a la de inicio.');
    }
    if (!in_array($d['modalidad'], MODALIDADES, true)) throw new InvalidArgumentException('Modalidad no válida.');
    if (!in_array($d['estatus'], ESTATUS, true)) throw new InvalidArgumentException('Estado no válido.');
    if ($d['responsable'] === null || empleadosConModulo($c, MOD_COMERCIAL, $d['responsable']) === []) {
        throw new InvalidArgumentException('Selecciona un responsable válido.');
    }
    if ($d['modalidad'] === 'Presencial') $d['liga_meet'] = null;
    $d['inv'] = limpiarInvitacion($c, $in, [   // invitación por correo (php/_invitaciones.php)
        'presencial' => $d['modalidad'] === 'Presencial', 'enlace' => $d['liga_meet'],
        'fecha' => $d['fecha'], 'hora' => $d['hora_inicio'], 'estatus' => $d['estatus'],
    ], true);
    return $d;
}

try {
    $usuario = usuarioComercial($conexion);
    $metodo = $_SERVER['REQUEST_METHOD'];

    if ($metodo === 'GET') {
        /* Opciones para los desplegables del formulario */
        if (isset($_GET['opciones'])) {
            $lista = static fn (string $sql): array => array_map(
                static fn (array $f): array => ['id' => (int)$f['id'], 'nombre' => $f['nombre'], 'contacto' => $f['contacto'], 'correo' => $f['correo']],
                $conexion->query($sql)->fetch_all(MYSQLI_ASSOC)
            );
            responder(200, ['ok' => true, 'data' => [
                'clientes' => $lista("SELECT id_cartera_cliente AS id, CONCAT(COALESCE(numero_registro, ''), ' · ', empresa) AS nombre, contacto_nombre AS contacto, contacto_correo AS correo FROM cartera_clientes ORDER BY empresa"),
                'alianzas' => $lista("SELECT id_cartera_alianza AS id, CONCAT(COALESCE(numero_registro, ''), ' · ', empresa) AS nombre, contacto_nombre AS contacto, contacto_correo AS correo FROM cartera_alianzas ORDER BY empresa"),
                // Responsables: empleados activos con el módulo Comercial (lo decide la base: roles_modulos / usuario_permisos)
                'responsables' => array_map(
                    static fn (array $e): array => ['id' => (int)$e['id_empleado'], 'nombre' => trim($e['nombre'] . ' ' . $e['apellido_paterno'])],
                    empleadosConModulo($conexion, MOD_COMERCIAL)
                ),
                'direccion' => direccionEmpresa($conexion) ?? '',
            ]]);
        }

        /* Reuniones de una empresa (para su expediente): ?tipo=cliente|alianza&id=N */
        $where = '';
        $tipo = (string)($_GET['tipo'] ?? '');
        if ($tipo !== '') {
            $col = ['cliente' => 'r.id_cartera_cliente', 'alianza' => 'r.id_cartera_alianza'][$tipo] ?? null;
            if ($col === null) responder(400, ['ok' => false, 'error' => 'Tipo de cartera no válido.']);
            $where = " WHERE $col = " . (int)($_GET['id'] ?? 0);
        }
        $res = $conexion->query(SQL_REUNIONES . $where . ' ORDER BY r.fecha ASC, r.hora_inicio ASC');
        $envios = ultimosEnvios($conexion, 'reunion');   // último correo de cada reunión (o que falló)
        responder(200, ['ok' => true, 'data' => array_map(
            static fn (array $r): array => normalizarReunion($r, $usuario) + ['envio' => $envios[(int)$r['id']] ?? null],
            $res->fetch_all(MYSQLI_ASSOC)
        )]);
    }

    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }
    $in = leerJson();

    switch ($in['accion'] ?? '') {

        case 'crear':
            $d = limpiarReunion($conexion, $in);
            $uid = $usuario['id_empleado'];
            $st = $conexion->prepare(
                'INSERT INTO reuniones_comerciales (id_cartera_cliente, id_cartera_alianza, titulo, fecha, hora_inicio, hora_fin,
                        id_usuario_responsable, modalidad, liga_meet, descripcion, estatus, id_usuario_registro,
                        nombre_invitado, correo_invitado, ubicacion, indicaciones)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param(
                'iissssissssissss',
                $d['id_cartera_cliente'], $d['id_cartera_alianza'], $d['titulo'], $d['fecha'], $d['hora_inicio'], $d['hora_fin'],
                $d['responsable'], $d['modalidad'], $d['liga_meet'], $d['descripcion'], $d['estatus'], $uid,
                $d['inv']['nombre_invitado'], $d['inv']['correo_invitado'], $d['inv']['ubicacion'], $d['inv']['indicaciones']
            );
            $st->execute();
            $id = (int)$conexion->insert_id;
            avisarReunionComercial($conexion, $id, 'Nueva reunión comercial', $usuario);
            bitacora($conexion, 'reuniones_comerciales', 'INSERT', $id, "Se programó la reunión {$d['titulo']}", $uid);
            $correo = $d['inv']['enviar'] ? enviarInvitacion($conexion, 'reunion', $id, $uid) : null;
            responder(201, ['ok' => true, 'data' => ['id' => $id, 'correo' => $correo]]);

        case 'actualizar':
            $id = (int)($in['id'] ?? 0);
            $actual = obtenerReunion($conexion, $id, $usuario);
            if (!$actual) responder(404, ['ok' => false, 'error' => 'La reunión no existe.']);
            if (!$actual['puede_modificar']) exigirAdmin($usuario);

            $d = limpiarReunion($conexion, $in);
            // Si cambió la fecha u hora y el estado no se tocó, pasa a "Reprogramada"
            $cambioHorario = $d['fecha'] !== $actual['fecha'] || $d['hora_inicio'] !== $actual['hora_inicio'];
            if ($cambioHorario && $d['estatus'] === $actual['estatus'] && in_array($actual['estatus'], ['Programada', 'Reprogramada'], true)) {
                $d['estatus'] = 'Reprogramada';
            }
            $st = $conexion->prepare(
                'UPDATE reuniones_comerciales
                 SET id_cartera_cliente = ?, id_cartera_alianza = ?, titulo = ?, fecha = ?, hora_inicio = ?, hora_fin = ?,
                     id_usuario_responsable = ?, modalidad = ?, liga_meet = ?, descripcion = ?, estatus = ?,
                     nombre_invitado = ?, correo_invitado = ?, ubicacion = ?, indicaciones = ?
                 WHERE id_reunion = ?'
            );
            $st->bind_param(
                'iissssissssssssi',
                $d['id_cartera_cliente'], $d['id_cartera_alianza'], $d['titulo'], $d['fecha'], $d['hora_inicio'], $d['hora_fin'],
                $d['responsable'], $d['modalidad'], $d['liga_meet'], $d['descripcion'], $d['estatus'],
                $d['inv']['nombre_invitado'], $d['inv']['correo_invitado'], $d['inv']['ubicacion'], $d['inv']['indicaciones'], $id
            );
            $st->execute();
            // Estas descripciones las usa el Inicio para avisar de reuniones reprogramadas o canceladas
            $descripcion = $d['estatus'] !== $actual['estatus'] && $d['estatus'] === 'Reprogramada' ? "Reunión reprogramada: {$d['titulo']}"
                : ($d['estatus'] !== $actual['estatus'] && $d['estatus'] === 'Cancelada' ? "Reunión cancelada: {$d['titulo']}"
                : "Se modificó la reunión {$d['titulo']}");
            $antes = (int)$actual['id_usuario_responsable'];
            if ($antes !== $d['responsable']) {
                avisarReunionComercial($conexion, $id, 'Te asignaron una reunión comercial', $usuario);
                notificar($conexion, [['empleado', $antes]], 'reunion', 'Reunión comercial reasignada',
                    "La reunión {$d['titulo']} ahora la atiende otra persona.", null, ['empleado', $usuario['id_empleado']], 'view-com-calendario');
            } elseif ($d['estatus'] === 'Cancelada' && $actual['estatus'] !== 'Cancelada') {
                avisarReunionComercial($conexion, $id, 'Reunión comercial cancelada', $usuario);
            } elseif ($cambioHorario) {
                avisarReunionComercial($conexion, $id, 'Reunión comercial reprogramada', $usuario);
            } else {
                avisarReunionComercial($conexion, $id, 'Reunión comercial actualizada', $usuario);
            }
            bitacora($conexion, 'reuniones_comerciales', 'UPDATE', $id, $descripcion, $usuario['id_empleado']);
            $correo = $d['inv']['enviar'] ? enviarInvitacion($conexion, 'reunion', $id, $usuario['id_empleado']) : null;
            responder(200, ['ok' => true, 'data' => ['id' => $id, 'estatus' => $d['estatus'], 'correo' => $correo]]);

        /* Enviar / reenviar el correo (botón del detalle) */
        case 'enviar_correo':
            $id = (int)($in['id'] ?? 0);
            $actual = obtenerReunion($conexion, $id, $usuario);
            if (!$actual) responder(404, ['ok' => false, 'error' => 'La reunión no existe.']);
            if (!$actual['puede_modificar']) exigirAdmin($usuario);
            responder(200, ['ok' => true, 'data' => ['id' => $id, 'correo' => enviarInvitacion($conexion, 'reunion', $id, $usuario['id_empleado'], true)]]);

        case 'cambiar_estatus':
            $id = (int)($in['id'] ?? 0);
            $estatus = (string)($in['estatus'] ?? '');
            $actual = obtenerReunion($conexion, $id, $usuario);
            if (!$actual) responder(404, ['ok' => false, 'error' => 'La reunión no existe.']);
            if (!$actual['puede_modificar']) exigirAdmin($usuario);
            if (!in_array($estatus, ESTATUS, true)) {
                responder(400, ['ok' => false, 'error' => 'Estado no válido.']);
            }
            $st = $conexion->prepare('UPDATE reuniones_comerciales SET estatus = ? WHERE id_reunion = ?');
            $st->bind_param('si', $estatus, $id);
            $st->execute();
            $descripcion = $estatus === 'Cancelada' ? "Reunión cancelada: {$actual['titulo']}"
                : ($estatus === 'Reprogramada' ? "Reunión reprogramada: {$actual['titulo']}" : "Estado de la reunión: $estatus");
            if ($estatus !== $actual['estatus']) {   // solo se registra si de verdad cambió
                avisarReunionComercial($conexion, $id, "Reunión comercial: {$estatus}", $usuario);
                bitacora($conexion, 'reuniones_comerciales', 'UPDATE', $id, $descripcion, $usuario['id_empleado']);
            }
            // Si se cancela y ya se le había invitado, se le avisa
            $correo = $estatus === 'Cancelada' ? enviarInvitacion($conexion, 'reunion', $id, $usuario['id_empleado']) : null;
            responder(200, ['ok' => true, 'data' => ['id' => $id, 'correo' => $correo]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[Innology] reuniones.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
