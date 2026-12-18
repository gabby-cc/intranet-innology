<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';
require_once __DIR__ . '/_storage.php';
require_once __DIR__ . '/_multiples.php';   // redes sociales y países (varios por registro)
require_once __DIR__ . '/../_invitaciones.php';   // correo de contacto (sql/013)
require_once __DIR__ . '/../_duplicados.php';     // aviso "Ya existe un registro con estos mismos datos"

const SQL_ALIANZAS = "
    SELECT a.id_cartera_alianza AS id, a.numero_registro, a.fecha, a.empresa,
           a.id_tipo_alianza, t.nombre AS tipo, a.contacto_nombre, a.contacto_correo, a.cargo,
           a.estado_region, a.sitio_web,
           a.id_status_comercial, s.nombre AS status,
           a.id_intento, i.nombre AS intento,
           a.observaciones, DATE(a.fecha_registro) AS fecha_registro,
           CONCAT(u.nombre, ' ', u.apellido_paterno) AS usuario_registro
    FROM cartera_alianzas a
    LEFT JOIN cat_tipos_alianza t      ON t.id_tipo_alianza = a.id_tipo_alianza
    LEFT JOIN cat_status_comercial s   ON s.id_status_comercial = a.id_status_comercial
    LEFT JOIN cat_intentos_contacto i  ON i.id_intento = a.id_intento
    LEFT JOIN empleados u              ON u.id_empleado = a.id_usuario_registro";

function limpiarAlianza(array $in): array
{
    $d = [
        'fecha'               => texto($in, 'fecha', 10),
        'empresa'             => texto($in, 'empresa', 180),
        'id_tipo_alianza'     => entero($in, 'id_tipo_alianza'),
        'contacto_nombre'     => texto($in, 'contacto_nombre', 180),
        'cargo'               => texto($in, 'cargo', 120),
        'estado_region'       => texto($in, 'estado_region', 120),
        'sitio_web'           => urlOpcional(texto($in, 'sitio_web', 500)),
        'id_status_comercial' => entero($in, 'id_status_comercial'),
        'id_intento'          => entero($in, 'id_intento'),
        'observaciones'       => texto($in, 'observaciones', 5000),
    ];
    correoOpcional($in, 'contacto_correo');   // si lo escribieron, que sea válido (se guarda con guardarCorreoContacto)
    if ($d['empresa'] === null) {
        throw new InvalidArgumentException('El nombre de la empresa es obligatorio.');
    }
    if ($d['fecha'] === null) $d['fecha'] = date('Y-m-d');
    if (!fechaValida($d['fecha'])) {
        throw new InvalidArgumentException('La fecha no es válida.');
    }
    return $d;
}

function existeAlianza(mysqli $c, int $id): bool
{
    $st = $c->prepare('SELECT 1 FROM cartera_alianzas WHERE id_cartera_alianza = ?');
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

/** Advierte si ya hay otra alianza con el mismo nombre o correo de contacto ($id = la que se edita, no se cuenta). */
function avisarAlianzaDuplicada(mysqli $c, array $in, array $d, int $id = 0): void
{
    if (aceptaDuplicado($in)) {
        return;
    }
    $st = $c->prepare('SELECT empresa, empresa AS mostrar, contacto_correo AS correo FROM cartera_alianzas WHERE id_cartera_alianza <> ?');
    $st->bind_param('i', $id);
    $st->execute();
    $duplicado = buscarDuplicado($st->get_result()->fetch_all(MYSQLI_ASSOC), [
        'empresa' => $d['empresa'],
        'correo'  => correoOpcional($in, 'contacto_correo'),
    ]);
    if ($duplicado !== null) {
        responderDuplicado($duplicado);
    }
}

function normalizar(array $f): array
{
    foreach (['id', 'id_tipo_alianza', 'id_status_comercial', 'id_intento'] as $k) {
        $f[$k] = $f[$k] !== null ? (int)$f[$k] : null;
    }
    return $f;
}

try {
    $usuario = usuarioComercial($conexion);
    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- LISTAR ---------- */
    if ($metodo === 'GET') {
        $res = $conexion->query(SQL_ALIANZAS . ' ORDER BY a.id_cartera_alianza DESC');
        responder(200, ['ok' => true, 'data' => agregarMultiples($conexion, 'alianza', array_map('normalizar', $res->fetch_all(MYSQLI_ASSOC)))]);
    }
    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    $in = leerJson();

    switch ($in['accion'] ?? '') {

        /* ---------- CREAR (Administrador y usuario Comercial) ---------- */
        case 'crear':
            $d = limpiarAlianza($in);
            avisarAlianzaDuplicada($conexion, $in, $d);
            $comentario = texto($in, 'comentario', 5000);
            $uid = $usuario['id_empleado'];
            $multiples = leerMultiples($conexion, $in);

            $conexion->begin_transaction();
            $st = $conexion->prepare(
                'INSERT INTO cartera_alianzas (fecha, empresa, id_tipo_alianza, contacto_nombre, cargo,
                        estado_region, sitio_web, id_status_comercial, id_intento, observaciones, id_usuario_registro)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param(
                'ssissssiisi',
                $d['fecha'], $d['empresa'], $d['id_tipo_alianza'], $d['contacto_nombre'], $d['cargo'],
                $d['estado_region'], $d['sitio_web'], $d['id_status_comercial'], $d['id_intento'],
                $d['observaciones'], $uid
            );
            $st->execute();
            $nuevoId = (int)$conexion->insert_id;
            guardarCorreoContacto($conexion, 'cartera_alianzas', 'id_cartera_alianza', 'contacto_correo', $nuevoId, $in);
            guardarMultiples($conexion, 'alianza', $nuevoId, $multiples);

            // Número consecutivo visible: AL-0001, AL-0002...
            $numero = 'AL-' . str_pad((string)$nuevoId, 4, '0', STR_PAD_LEFT);
            $st = $conexion->prepare('UPDATE cartera_alianzas SET numero_registro = ? WHERE id_cartera_alianza = ?');
            $st->bind_param('si', $numero, $nuevoId);
            $st->execute();

            if ($comentario !== null) {
                $st = $conexion->prepare(
                    'INSERT INTO comentarios_comerciales (id_cartera_alianza, comentario, id_intento, id_usuario) VALUES (?, ?, ?, ?)'
                );
                $st->bind_param('isii', $nuevoId, $comentario, $d['id_intento'], $uid);
                $st->execute();
            }
            $conexion->commit();

            bitacora($conexion, 'cartera_alianzas', 'INSERT', $nuevoId, "Se registró la alianza {$d['empresa']}", $uid);
            responder(201, ['ok' => true, 'data' => ['id' => $nuevoId]]);

        /* ---------- ACTUALIZAR (solo Administrador) ---------- */
        case 'actualizar':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            if (!existeAlianza($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La alianza no existe.']);
            }
            $d = limpiarAlianza($in);
            avisarAlianzaDuplicada($conexion, $in, $d, $id);
            $multiples = leerMultiples($conexion, $in);

            $conexion->begin_transaction();
            $st = $conexion->prepare(
                'UPDATE cartera_alianzas
                 SET fecha = ?, empresa = ?, id_tipo_alianza = ?, contacto_nombre = ?, cargo = ?,
                     estado_region = ?, sitio_web = ?, id_status_comercial = ?, id_intento = ?, observaciones = ?
                 WHERE id_cartera_alianza = ?'
            );
            $st->bind_param(
                'ssissssiisi',
                $d['fecha'], $d['empresa'], $d['id_tipo_alianza'], $d['contacto_nombre'], $d['cargo'],
                $d['estado_region'], $d['sitio_web'], $d['id_status_comercial'], $d['id_intento'],
                $d['observaciones'], $id
            );
            $st->execute();
            guardarCorreoContacto($conexion, 'cartera_alianzas', 'id_cartera_alianza', 'contacto_correo', $id, $in);
            guardarMultiples($conexion, 'alianza', $id, $multiples);
            $conexion->commit();
            bitacora($conexion, 'cartera_alianzas', 'UPDATE', $id, "Se actualizaron los datos de {$d['empresa']}", $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- CAMBIAR SOLO EL ESTADO (solo Administrador) ---------- */
        case 'cambiar_status':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            $status = entero($in, 'id_status_comercial');
            if (!existeAlianza($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La alianza no existe.']);
            }
            $st = $conexion->prepare('UPDATE cartera_alianzas SET id_status_comercial = ? WHERE id_cartera_alianza = ?');
            $st->bind_param('ii', $status, $id);
            $st->execute();
            bitacora($conexion, 'cartera_alianzas', 'UPDATE', $id, 'Cambio de estado de la alianza', $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- ELIMINAR (solo Administrador; borra también su historial, documentos y reuniones) ---------- */
        case 'eliminar':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            if (!existeAlianza($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La alianza no existe.']);
            }
            $archivos = rutasDocumentosEmpresa($conexion, 'alianza', $id);   // se leen antes de borrar
            $st = $conexion->prepare('DELETE FROM cartera_alianzas WHERE id_cartera_alianza = ?');
            $st->bind_param('i', $id);
            $st->execute();
            foreach ($archivos as $ruta) borrarArchivo($ruta);                 // y se borran del disco
            bitacora($conexion, 'cartera_alianzas', 'DELETE', $id, 'Se eliminó una alianza', $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    if (isset($conexion)) { @$conexion->rollback(); }
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($conexion)) { @$conexion->rollback(); }
    error_log('[Innology] alianzas.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
