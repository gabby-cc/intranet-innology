<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';
require_once __DIR__ . '/_storage.php';

const TIPOS_DOCUMENTO = ['Cotización', 'Presentación comercial', 'Convenio', 'Acuerdo', 'Documentación de ventas', 'Documento de colaboración', 'Otro'];
const CATEGORIAS_PLANTILLA = ['Cotización', 'Presentación comercial', 'Propuesta', 'Otro'];
const EXT_COMERCIAL = ['pdf', 'doc', 'docx', 'xlsx', 'pptx', 'txt'];
const MAX_ARCHIVO = 10 * 1024 * 1024;   // 10 MB

const SQL_DOCUMENTOS = "
    SELECT d.id_documento_comercial AS id, d.id_cartera_cliente, d.id_cartera_alianza,
           IF(d.id_cartera_cliente IS NOT NULL, 'Cliente', 'Alianza') AS tipo_cartera,
           COALESCE(c.empresa, a.empresa) AS empresa,
           COALESCE(c.numero_registro, a.numero_registro) AS numero_empresa,
           d.nombre_archivo, d.tipo_documento, d.fecha_carga,
           CONCAT(u.nombre, ' ', u.apellido_paterno) AS usuario
    FROM documentos_comerciales d
    LEFT JOIN cartera_clientes c ON c.id_cartera_cliente = d.id_cartera_cliente
    LEFT JOIN cartera_alianzas a ON a.id_cartera_alianza = d.id_cartera_alianza
    JOIN empleados u ON u.id_empleado = d.id_usuario_carga";

const SQL_PLANTILLAS = "
    SELECT p.id_plantilla_comercial AS id, p.nombre_plantilla AS nombre, p.categoria, p.descripcion,
           p.nombre_archivo AS archivo, p.fecha_carga, p.activo,
           CONCAT(u.nombre, ' ', u.apellido_paterno) AS usuario
    FROM plantillas_comerciales p
    JOIN empleados u ON u.id_empleado = p.id_usuario_carga";

function extension(string $nombre): string
{
    return strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
}

function hayArchivoNuevo(): bool
{
    return isset($_FILES['archivo']) && !is_array($_FILES['archivo']['error']) && $_FILES['archivo']['error'] !== UPLOAD_ERR_NO_FILE;
}

function datosPlantilla(array $in): array
{
    $nombre = texto($in, 'nombre', 150);
    $categoria = (string)($in['categoria'] ?? '');
    if ($nombre === null) throw new InvalidArgumentException('El nombre de la plantilla es obligatorio.');
    if (!in_array($categoria, CATEGORIAS_PLANTILLA, true)) throw new InvalidArgumentException('Selecciona una categoría válida.');
    return [
        'nombre' => $nombre, 'categoria' => $categoria,
        'descripcion' => texto($in, 'descripcion', 1000),
        'activo' => (int)($in['activo'] ?? 1) === 1 ? 1 : 0,
    ];
}

try {
    $usuario = usuarioComercial($conexion);
    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- LISTAR ---------- */
    if ($metodo === 'GET') {
        if (isset($_GET['plantillas'])) {
            // El usuario Comercial solo ve las plantillas activas
            $where = $usuario['esAdmin'] ? '' : ' WHERE p.activo = 1';
            $res = $conexion->query(SQL_PLANTILLAS . $where . ' ORDER BY p.fecha_carga DESC, p.id_plantilla_comercial DESC');
            responder(200, ['ok' => true, 'data' => array_map(static function (array $f): array {
                $f['id'] = (int)$f['id'];
                $f['activo'] = (int)$f['activo'] === 1;
                $f['formato'] = extension($f['archivo']);
                return $f;
            }, $res->fetch_all(MYSQLI_ASSOC))]);
        }

        $where = '';
        $tipo = (string)($_GET['tipo'] ?? '');
        if ($tipo !== '') {
            $col = ['cliente' => 'd.id_cartera_cliente', 'alianza' => 'd.id_cartera_alianza'][$tipo] ?? null;
            if ($col === null) responder(400, ['ok' => false, 'error' => 'Tipo de cartera no válido.']);
            $where = " WHERE $col = " . (int)($_GET['id'] ?? 0);
        }
        $res = $conexion->query(SQL_DOCUMENTOS . $where . ' ORDER BY d.fecha_carga DESC, d.id_documento_comercial DESC');
        responder(200, ['ok' => true, 'data' => array_map(static function (array $f): array {
            foreach (['id', 'id_cartera_cliente', 'id_cartera_alianza'] as $k) $f[$k] = $f[$k] !== null ? (int)$f[$k] : null;
            $f['formato'] = extension($f['nombre_archivo']);
            return $f;
        }, $res->fetch_all(MYSQLI_ASSOC))]);
    }

    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    // Si el archivo es más grande que post_max_size, PHP descarta todo y llega vacío
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        throw new InvalidArgumentException('El archivo es más grande de lo que permite el servidor.');
    }
    $in = $_POST;

    switch ($in['accion'] ?? '') {

        /* ---------- SUBIR DOCUMENTO DE UNA EMPRESA (Administrador y Comercial) ---------- */
        case 'subir_documento':
            $tipoCartera = (string)($in['tipo_cartera'] ?? '');
            $idEmpresa = entero($in, 'id_empresa');
            $tipoDoc = (string)($in['tipo_documento'] ?? '');
            if (!in_array($tipoCartera, ['cliente', 'alianza'], true) || $idEmpresa === null) {
                throw new InvalidArgumentException('Selecciona el tipo de cartera y la empresa.');
            }
            if (!in_array($tipoDoc, TIPOS_DOCUMENTO, true)) {
                throw new InvalidArgumentException('Selecciona un tipo de documento válido.');
            }
            $st = $conexion->prepare($tipoCartera === 'cliente'
                ? 'SELECT 1 FROM cartera_clientes WHERE id_cartera_cliente = ?'
                : 'SELECT 1 FROM cartera_alianzas WHERE id_cartera_alianza = ?');
            $st->bind_param('i', $idEmpresa);
            $st->execute();
            if ($st->get_result()->num_rows === 0) {
                throw new InvalidArgumentException('La empresa seleccionada no existe.');
            }

            $arch = guardarArchivo($_FILES['archivo'] ?? null, EXT_COMERCIAL, MAX_ARCHIVO, 'comercial/documentos');
            $cli = $tipoCartera === 'cliente' ? $idEmpresa : null;
            $ali = $tipoCartera === 'alianza' ? $idEmpresa : null;
            $uid = $usuario['id_empleado'];
            try {
                $st = $conexion->prepare(
                    'INSERT INTO documentos_comerciales (id_cartera_cliente, id_cartera_alianza, nombre_archivo, ruta_archivo, tipo_documento, id_usuario_carga)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $st->bind_param('iisssi', $cli, $ali, $arch['nombre'], $arch['ruta'], $tipoDoc, $uid);
                $st->execute();
            } catch (Throwable $e) {
                borrarArchivo($arch['ruta']);   // no dejar archivos huérfanos
                throw $e;
            }
            $id = (int)$conexion->insert_id;
            bitacora($conexion, 'documentos_comerciales', 'INSERT', $id, "Documento subido: {$arch['nombre']}", $uid);
            responder(201, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- ELIMINAR DOCUMENTO (solo Administrador) ---------- */
        case 'eliminar_documento':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            $st = $conexion->prepare('SELECT ruta_archivo, nombre_archivo FROM documentos_comerciales WHERE id_documento_comercial = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $doc = $st->get_result()->fetch_assoc();
            if (!$doc) responder(404, ['ok' => false, 'error' => 'El documento no existe.']);
            $st = $conexion->prepare('DELETE FROM documentos_comerciales WHERE id_documento_comercial = ?');
            $st->bind_param('i', $id);
            $st->execute();
            borrarArchivo($doc['ruta_archivo']);
            bitacora($conexion, 'documentos_comerciales', 'DELETE', $id, "Documento eliminado: {$doc['nombre_archivo']}", $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        /* ---------- PLANTILLAS: solo Administrador ---------- */
        case 'subir_plantilla':
            exigirAdmin($usuario);
            $d = datosPlantilla($in);
            $arch = guardarArchivo($_FILES['archivo'] ?? null, EXT_COMERCIAL, MAX_ARCHIVO, 'comercial/plantillas');
            $uid = $usuario['id_empleado'];
            try {
                $st = $conexion->prepare(
                    'INSERT INTO plantillas_comerciales (nombre_plantilla, categoria, descripcion, nombre_archivo, ruta_archivo, id_usuario_carga, activo)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $st->bind_param('sssssii', $d['nombre'], $d['categoria'], $d['descripcion'], $arch['nombre'], $arch['ruta'], $uid, $d['activo']);
                $st->execute();
            } catch (Throwable $e) {
                borrarArchivo($arch['ruta']);
                throw $e;
            }
            $id = (int)$conexion->insert_id;
            bitacora($conexion, 'plantillas_comerciales', 'INSERT', $id, "Plantilla subida: {$d['nombre']}", $uid);
            responder(201, ['ok' => true, 'data' => ['id' => $id]]);

        case 'actualizar_plantilla':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            $st = $conexion->prepare('SELECT ruta_archivo FROM plantillas_comerciales WHERE id_plantilla_comercial = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $actual = $st->get_result()->fetch_assoc();
            if (!$actual) responder(404, ['ok' => false, 'error' => 'La plantilla no existe.']);
            $d = datosPlantilla($in);

            if (hayArchivoNuevo()) {   // reemplazar el archivo
                $arch = guardarArchivo($_FILES['archivo'], EXT_COMERCIAL, MAX_ARCHIVO, 'comercial/plantillas');
                $uid = $usuario['id_empleado'];
                try {
                    $st = $conexion->prepare(
                        'UPDATE plantillas_comerciales
                         SET nombre_plantilla = ?, categoria = ?, descripcion = ?, activo = ?,
                             nombre_archivo = ?, ruta_archivo = ?, fecha_carga = NOW(), id_usuario_carga = ?
                         WHERE id_plantilla_comercial = ?'
                    );
                    $st->bind_param('sssissii', $d['nombre'], $d['categoria'], $d['descripcion'], $d['activo'], $arch['nombre'], $arch['ruta'], $uid, $id);
                    $st->execute();
                } catch (Throwable $e) {
                    borrarArchivo($arch['ruta']);
                    throw $e;
                }
                borrarArchivo($actual['ruta_archivo']);   // se elimina la versión anterior
            } else {
                $st = $conexion->prepare(
                    'UPDATE plantillas_comerciales SET nombre_plantilla = ?, categoria = ?, descripcion = ?, activo = ? WHERE id_plantilla_comercial = ?'
                );
                $st->bind_param('sssii', $d['nombre'], $d['categoria'], $d['descripcion'], $d['activo'], $id);
                $st->execute();
            }
            bitacora($conexion, 'plantillas_comerciales', 'UPDATE', $id, "Plantilla modificada: {$d['nombre']}", $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        case 'cambiar_activo':
            exigirAdmin($usuario);
            $id = (int)($in['id'] ?? 0);
            $activo = (int)($in['activo'] ?? 0) === 1 ? 1 : 0;
            $st = $conexion->prepare('UPDATE plantillas_comerciales SET activo = ? WHERE id_plantilla_comercial = ?');
            $st->bind_param('ii', $activo, $id);
            $st->execute();
            if ($st->affected_rows === 0) {
                $chk = $conexion->prepare('SELECT 1 FROM plantillas_comerciales WHERE id_plantilla_comercial = ?');
                $chk->bind_param('i', $id);
                $chk->execute();
                if ($chk->get_result()->num_rows === 0) responder(404, ['ok' => false, 'error' => 'La plantilla no existe.']);
            }
            bitacora($conexion, 'plantillas_comerciales', 'UPDATE', $id, $activo ? 'Plantilla activada' : 'Plantilla desactivada', $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[Innology] documentos.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
