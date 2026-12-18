<?php
declare(strict_types=1);

/**
 * Detalles y eliminación de un documento (solo el módulo Contratos).
 *   GET  /php/contratos/documento.php?id=<id_documento>       detalles (y si sigue en Google Drive)
 *   GET  /php/contratos/documento.php?cliente=<id_cliente>    todos los documentos de los contratos de un cliente
 *   POST /php/contratos/documento.php  { id, accion: 'eliminar' }
 *        Con Drive va a la papelera de Drive (30 días para recuperarlo). El registro queda como 'Eliminado'.
 */

require_once __DIR__ . '/_contratos.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin');
    $noExiste = static fn(): never => responder(404, ['ok' => false, 'error' => 'El documento no existe o ya se eliminó.']);

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['cliente'])) {
        $idCliente = (int)$_GET['cliente'];
        $st = $conexion->prepare(
            "SELECT d.id_documento, d.nombre_archivo, d.tipo_documento, d.extension, d.fecha_subida, c.id_contrato, c.folio
             FROM documentos d INNER JOIN contratos c ON c.id_contrato = d.id_contrato
             WHERE c.id_cliente = ? AND d.estado <> 'Eliminado' ORDER BY d.fecha_subida DESC, d.id_documento DESC"
        );
        $st->bind_param('i', $idCliente);
        $st->execute();
        responder(200, ['ok' => true, 'data' => array_map(static fn(array $f): array => [
            'id'         => (int)$f['id_documento'],
            'nombre'     => (string)$f['nombre_archivo'],
            'tipo'       => (string)$f['tipo_documento'],
            'fecha'      => (string)$f['fecha_subida'],
            'idContrato' => (int)$f['id_contrato'],
            'folio'      => (string)$f['folio'],
            'url'        => 'php/contratos/archivo.php?id=' . (int)$f['id_documento'],
        ], $st->get_result()->fetch_all(MYSQLI_ASSOC))]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $doc = documentoPorId($conexion, (int)($_GET['id'] ?? 0)) ?? $noExiste();
        $contrato = contratoOFalla($conexion, $sesion, (int)$doc['id_contrato']);
        $enDrive = null;
        if ($doc['estado'] === DOC_ALMACENADO) {
            try {
                $info = driveContratos($conexion)?->informacion((string)$doc['drive_id']);
                $enDrive = $info === null ? 'Ya no se encuentra en Google Drive' : ($info['papelera'] ? 'En la papelera de Google Drive' : 'Disponible');
            } catch (ErrorDrive $e) {
                $enDrive = $e->getMessage();
            }
        }
        responder(200, ['ok' => true, 'data' => [
            'nombre'     => (string)$doc['nombre_archivo'],
            'tipo'       => (string)$doc['tipo_documento'],
            'extension'  => (string)($doc['extension'] ?? ''),
            'tamano'     => $doc['tamano_bytes'] !== null ? (int)$doc['tamano_bytes'] : null,
            'fecha'      => (string)$doc['fecha_subida'],
            'subidoPor'  => nombreDeQuienSubio($conexion, $doc),
            'cliente'    => $contrato['empresa'],
            'folio'      => $contrato['folio'],
            'estado'     => (string)$doc['estado'],
            'ubicacion'  => $doc['estado'] === DOC_ALMACENADO ? 'Google Drive' : 'Hosting',
            'enDrive'    => $enDrive,
            'sha256'     => (string)($doc['sha256'] ?? ''),
        ]]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }
    $datos = leerJson();
    if (($datos['accion'] ?? '') !== 'eliminar') {
        throw new InvalidArgumentException('Acción no válida.');
    }
    $idDocumento = (int)($datos['id'] ?? 0);
    $doc = documentoPorId($conexion, $idDocumento) ?? $noExiste();
    $idContrato = (int)$doc['id_contrato'];

    $drive = null;
    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare('SELECT id_contrato FROM contratos WHERE id_contrato = ? FOR UPDATE');
        $st->bind_param('i', $idContrato);
        $st->execute();
        $st->get_result()->free();
        $doc = documentoPorId($conexion, $idDocumento, true) ?? throw new LogicException('El documento ya se había eliminado.');
        $contrato = consultarContratos($conexion, $sesion, $idContrato)[0] ?? throw new LogicException('El contrato ya no existe.');
        if (!puedeEliminarDocumento($contrato, (string)$doc['tipo_documento'])) {
            throw new LogicException("El contrato está «{$contrato['estado']}»: este documento ya no se puede eliminar.");
        }
        $idEmpleado = (int)$sesion['id'];
        $st = $conexion->prepare("UPDATE documentos SET estado = 'Eliminado', fecha_eliminacion = NOW(), eliminado_por = ? WHERE id_documento = ?");
        $st->bind_param('ii', $idEmpleado, $idDocumento);
        $st->execute();
        registrarHistorialContrato($conexion, $idContrato, $contrato['estado'], $contrato['estado'],
            "Documento eliminado por {$sesion['nombre']}: {$doc['nombre_archivo']}");
        if ($doc['estado'] === DOC_ALMACENADO) {
            $drive = driveContratos($conexion) ?? throw new ErrorDrive('La conexión con Google Drive no está configurada. Avisa al administrador.');
            $drive->papelera((string)$doc['drive_id']);   // si falla, en la base tampoco se elimina
        }
        $conexion->commit();
    } catch (Throwable $e) {
        if ($drive !== null && !($e instanceof ErrorDrive)) {
            try {
                $drive->papelera((string)$doc['drive_id'], false);   // la base falló después: se regresa de la papelera
            } catch (Throwable $e2) {
                error_log('[Innology] Drive, restaurar: ' . $e2->getMessage());
            }
        }
        $conexion->rollback();
        throw $e;
    }
    if ((string)$doc['ruta_local'] !== '') {
        borrarArchivo(rutaDocumentoContrato((string)$doc['ruta_local']));   // copia que tuviera en el hosting
    }
    bitacoraSistema($conexion, 'documentos', $idDocumento, 'DELETE', "Documento del contrato {$contrato['folio']} eliminado", $idEmpleado);

    responder(200, ['ok' => true, 'data' => [
        'contrato'   => $contrato,
        'documentos' => documentosContrato($conexion, $sesion, $contrato),
        'firma'      => firmaContrato($conexion, $idContrato),
        'historial'  => historialContrato($conexion, $idContrato),
    ]]);

} catch (Throwable $e) {
    responderErrorContratos($e, 'contratos/documento.php');
}
