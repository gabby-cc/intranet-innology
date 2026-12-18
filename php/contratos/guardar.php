<?php
declare(strict_types=1);

/**
 * POST /php/contratos/guardar.php   (multipart/form-data, solo el módulo Contratos)
 * Campos: idCliente, titulo, descripcion?, fechaLimite (AAAA-MM-DD), archivo (PDF)
 *
 * Crea el contrato en "Borrador" con folio consecutivo por año (CT-2026-0007). El cliente todavía no lo ve:
 * aparece en su lista cuando se le envía (accion.php).
 * El PDF se sube primero a Google Drive (Cliente/Año); si la subida falla, el contrato no se crea.
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$rutaGuardada = null;
$alm = null;
try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin');

    $idCliente = (int)($_POST['idCliente'] ?? 0);
    $titulo = trim((string)($_POST['titulo'] ?? ''));
    $descripcion = trim((string)($_POST['descripcion'] ?? ''));
    $fechaLimite = trim((string)($_POST['fechaLimite'] ?? ''));

    $st = $conexion->prepare('SELECT estatus FROM clientes WHERE id_cliente = ?');
    $st->bind_param('i', $idCliente);
    $st->execute();
    $cliente = $st->get_result()->fetch_assoc();
    if (!$cliente || !cuentaActiva($cliente['estatus'])) {
        throw new InvalidArgumentException('Elige un cliente activo de la lista.');
    }
    if ($titulo === '' || mb_strlen($titulo) > 200) {
        throw new InvalidArgumentException('Escribe el título del contrato (máximo 200 caracteres).');
    }
    if (mb_strlen($descripcion) > 5000) {
        throw new InvalidArgumentException('La descripción es muy larga (máximo 5000 caracteres).');
    }
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $fechaLimite);
    if ($fecha === false || $fecha->format('Y-m-d') !== $fechaLimite) {
        throw new InvalidArgumentException('Elige la fecha límite para firmar.');
    }
    if ($fechaLimite < date('Y-m-d')) {
        throw new InvalidArgumentException('La fecha límite no puede ser un día que ya pasó.');
    }

    $archivos = archivosDeCampo('archivo');
    $info = guardarArchivo($archivos[0] ?? null, ['pdf'], MAX_PDF_CONTRATO, CARPETA_CONTRATOS);
    $rutaGuardada = $info['ruta'];

    set_time_limit(180);
    $alm = almacenarDocumento($conexion, $info['ruta'], $info['nombre'], $idCliente, (int)date('Y'));

    $idEmpleado = (int)$sesion['id'];
    $idBorrador = idEstadoContrato($conexion, ESTADO_BORRADOR);

    $conexion->begin_transaction();
    try {
        // Folio consecutivo del año. FOR UPDATE: dos contratos creados al mismo tiempo no toman el mismo número
        $prefijo = 'CT-' . date('Y') . '-';
        $patron = $prefijo . '%';
        $st = $conexion->prepare(
            'SELECT COALESCE(MAX(CAST(SUBSTRING(folio, ?) AS UNSIGNED)), 0) AS ultimo FROM contratos WHERE folio LIKE ? FOR UPDATE'
        );
        $inicio = strlen($prefijo) + 1;
        $st->bind_param('is', $inicio, $patron);
        $st->execute();
        $folio = $prefijo . str_pad((string)((int)$st->get_result()->fetch_assoc()['ultimo'] + 1), 4, '0', STR_PAD_LEFT);

        $st = $conexion->prepare(
            'INSERT INTO contratos (folio, id_cliente, id_empleado, id_estado, titulo, descripcion, fecha_creacion, fecha_limite)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)'
        );
        $st->bind_param('siiisss', $folio, $idCliente, $idEmpleado, $idBorrador, $titulo, $descripcion, $fechaLimite);
        $st->execute();
        $idContrato = (int)$conexion->insert_id;

        registrarDocumento($conexion, $idContrato, $idCliente, TIPO_CONTRATO, $info['nombre'], $alm, $sesion);
        registrarHistorialContrato($conexion, $idContrato, null, ESTADO_BORRADOR, "Contrato creado por {$sesion['nombre']}.");
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }
    $rutaGuardada = null;   // ya quedó registrado: no se borra
    if ($alm['temporal'] !== null) {
        borrarArchivo($alm['temporal']);   // ya está en Drive
    }

    bitacoraSistema($conexion, 'contratos', $idContrato, 'INSERT', "Contrato {$folio} creado", $idEmpleado);

    responder(201, ['ok' => true, 'data' => ['contrato' => contratoOFalla($conexion, $sesion, $idContrato)]]);

} catch (Throwable $e) {
    if ($rutaGuardada !== null) {
        deshacerEnDrive($conexion, $alm);
        borrarArchivo($rutaGuardada);
    }
    responderErrorContratos($e, 'contratos/guardar.php');
}
