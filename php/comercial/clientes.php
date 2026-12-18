<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';
require_once __DIR__ . '/_storage.php';
require_once __DIR__ . '/_multiples.php';   // redes sociales y países (varios por registro)
require_once __DIR__ . '/../_invitaciones.php';   // correo de contacto (sql/013)
require_once __DIR__ . '/../_duplicados.php';     // aviso "Ya existe un registro con estos mismos datos"

const SQL_CLIENTES = "
    SELECT c.id_cartera_cliente AS id, c.numero_registro, c.fecha, c.empresa,
           c.id_giro, g.nombre AS giro, c.contacto_nombre, c.contacto_correo, c.cargo,
           c.estado_region, c.ubicacion, c.sitio_web,
           c.id_erp, e.nombre AS erp, c.version_erp,
           c.id_status_comercial, s.nombre AS status,
           c.id_intento, i.nombre AS intento,
           c.observaciones, DATE(c.fecha_registro) AS fecha_registro,
           CONCAT(u.nombre, ' ', u.apellido_paterno) AS usuario_registro
    FROM cartera_clientes c
    LEFT JOIN cat_giros g              ON g.id_giro = c.id_giro
    LEFT JOIN cat_erp e                ON e.id_erp = c.id_erp
    LEFT JOIN cat_status_comercial s   ON s.id_status_comercial = c.id_status_comercial
    LEFT JOIN cat_intentos_contacto i  ON i.id_intento = c.id_intento
    LEFT JOIN empleados u              ON u.id_empleado = c.id_usuario_registro";

function limpiarCliente(array $in): array
{
    $d = [
        'fecha'               => texto($in, 'fecha', 10),
        'empresa'             => texto($in, 'empresa', 180),
        'id_giro'             => entero($in, 'id_giro'),
        'contacto_nombre'     => texto($in, 'contacto_nombre', 180),
        'id_erp'              => entero($in, 'id_erp'),
        'version_erp'         => texto($in, 'version_erp', 100),
        'cargo'               => texto($in, 'cargo', 120),
        'estado_region'       => texto($in, 'estado_region', 120),
        'ubicacion'           => texto($in, 'ubicacion', 255),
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
    // Si no eligen ERP, la versión no tiene sentido
    if ($d['id_erp'] === null) $d['version_erp'] = null;
    return $d;
}

function existeCliente(mysqli $c, int $id): bool
{
    $st = $c->prepare('SELECT 1 FROM cartera_clientes WHERE id_cartera_cliente = ?');
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

function obtenerCliente(mysqli $c, int $id): array
{
    $st = $c->prepare(SQL_CLIENTES . ' WHERE c.id_cartera_cliente = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    return $f ? agregarMultiples($c, 'cliente', [normalizar($f)])[0] : [];
}

/** Advierte si ya hay otra empresa de la cartera con el mismo nombre o correo de contacto ($id = la que se edita, no se cuenta). */
function avisarClienteDuplicado(mysqli $c, array $in, array $d, int $id = 0): void
{
    if (aceptaDuplicado($in)) {
        return;
    }
    $st = $c->prepare('SELECT empresa, empresa AS mostrar, contacto_correo AS correo FROM cartera_clientes WHERE id_cartera_cliente <> ?');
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
    foreach (['id', 'id_giro', 'id_erp', 'id_status_comercial', 'id_intento'] as $k) {
        $f[$k] = $f[$k] !== null ? (int)$f[$k] : null;
    }
    return $f;
}

try {
    $usuario = usuarioComercial($conexion);
    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- LISTAR ---------- */
    if ($metodo === 'GET') {
        $res = $conexion->query(SQL_CLIENTES . ' ORDER BY c.id_cartera_cliente DESC');
        responder(200, ['ok' => true, 'data' => agregarMultiples($conexion, 'cliente', array_map('normalizar', $res->fetch_all(MYSQLI_ASSOC)))]);
    }
    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    $in = leerJson();

    switch ($in['accion'] ?? '') {

        /* ---------- CREAR (Administrador y usuario Comercial) ---------- */
        case 'crear':
            $d = limpiarCliente($in);
            avisarClienteDuplicado($conexion, $in, $d);
            $comentario = texto($in, 'comentario', 5000);
            $uid = $usuario['id_empleado'];
            $multiples = leerMultiples($conexion, $in);

            $conexion->begin_transaction();
            $st = $conexion->prepare(
                'INSERT INTO cartera_clientes (fecha, empresa, id_giro, contacto_nombre, id_erp, version_erp,
                        cargo, estado_region, ubicacion, sitio_web, id_status_comercial, id_intento, observaciones, id_usuario_registro)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param(
                'ssisisssssiisi',
                $d['fecha'], $d['empresa'], $d['id_giro'], $d['contacto_nombre'], $d['id_erp'],
                $d['version_erp'], $d['cargo'], $d['estado_region'], $d['ubicacion'], $d['sitio_web'],
                $d['id_status_comercial'], $d['id_intento'], $d['observaciones'], $uid
            );
            $st->execute();
            $nuevoId = (int)$conexion->insert_id;
            guardarCorreoContacto($conexion, 'cartera_clientes', 'id_cartera_cliente', 'contacto_correo', $nuevoId, $in);
            guardarMultiples($conexion, 'cliente', $nuevoId, $multiples);

            // Número consecutivo visible: CL-0001, CL-0002...
            $numero = 'CL-' . str_pad((string)$nuevoId, 4, '0', STR_PAD_LEFT);
            $st = $conexion->prepare('UPDATE cartera_clientes SET numero_registro = ? WHERE id_cartera_cliente = ?');
            $st->bind_param('si', $numero, $nuevoId);
            $st->execute();

            // El comentario inicial es el primer registro del historial de seguimiento
            if ($comentario !== null) {
                $st = $conexion->prepare(
                    'INSERT INTO comentarios_comerciales (id_cartera_cliente, comentario, id_intento, id_usuario) VALUES (?, ?, ?, ?)'
                );
                $st->bind_param('isii', $nuevoId, $comentario, $d['id_intento'], $uid);
                $st->execute();
            }
            $conexion->commit();

            bitacora($conexion, 'cartera_clientes', 'INSERT', $nuevoId, "Se registró el cliente {$d['empresa']}", $uid);
            responder(201, ['ok' => true, 'data' => ['id' => $nuevoId]]);

        /* ---------- ACTUALIZAR (solo Administrador) ---------- */
        case 'actualizar':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            if (!existeCliente($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La empresa no existe.']);
            }
            $d = limpiarCliente($in);
            avisarClienteDuplicado($conexion, $in, $d, $id);
            $multiples = leerMultiples($conexion, $in);

            $conexion->begin_transaction();
            $st = $conexion->prepare(
                'UPDATE cartera_clientes
                 SET fecha = ?, empresa = ?, id_giro = ?, contacto_nombre = ?, id_erp = ?, version_erp = ?,
                     cargo = ?, estado_region = ?, ubicacion = ?, sitio_web = ?, id_status_comercial = ?,
                     id_intento = ?, observaciones = ?
                 WHERE id_cartera_cliente = ?'
            );
            $st->bind_param(
                'ssisisssssiisi',
                $d['fecha'], $d['empresa'], $d['id_giro'], $d['contacto_nombre'], $d['id_erp'],
                $d['version_erp'], $d['cargo'], $d['estado_region'], $d['ubicacion'], $d['sitio_web'],
                $d['id_status_comercial'], $d['id_intento'], $d['observaciones'], $id
            );
            $st->execute();
            guardarCorreoContacto($conexion, 'cartera_clientes', 'id_cartera_cliente', 'contacto_correo', $id, $in);
            guardarMultiples($conexion, 'cliente', $id, $multiples);
            $conexion->commit();
            bitacora($conexion, 'cartera_clientes', 'UPDATE', $id, "Se actualizaron los datos de {$d['empresa']}", $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- CAMBIAR SOLO EL ESTADO COMERCIAL (solo Administrador) ---------- */
        case 'cambiar_status':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            $status = entero($in, 'id_status_comercial');
            if (!existeCliente($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La empresa no existe.']);
            }
            $st = $conexion->prepare('UPDATE cartera_clientes SET id_status_comercial = ? WHERE id_cartera_cliente = ?');
            $st->bind_param('ii', $status, $id);
            $st->execute();
            bitacora($conexion, 'cartera_clientes', 'UPDATE', $id, 'Cambio de estado comercial', $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- ELIMINAR (solo Administrador; borra también su historial, documentos y reuniones) ---------- */
        case 'eliminar':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            if (!existeCliente($conexion, $id)) {
                responder(404, ['ok' => false, 'error' => 'La empresa no existe.']);
            }
            $archivos = rutasDocumentosEmpresa($conexion, 'cliente', $id);   // se leen antes de borrar
            $st = $conexion->prepare('DELETE FROM cartera_clientes WHERE id_cartera_cliente = ?');
            $st->bind_param('i', $id);
            $st->execute();
            foreach ($archivos as $ruta) borrarArchivo($ruta);                 // y se borran del disco
            bitacora($conexion, 'cartera_clientes', 'DELETE', $id, 'Se eliminó una empresa de la cartera de clientes', $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    if (isset($conexion)) { @$conexion->rollback(); }
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($conexion)) { @$conexion->rollback(); }
    error_log('[Innology] clientes.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
