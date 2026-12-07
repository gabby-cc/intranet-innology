<?php
declare(strict_types=1);

/**
 * POST /php/tickets/adjuntar.php   (multipart/form-data)
 * Campos: idTicket, archivos[] (uno o varios)
 *
 * Guarda archivos en /storage/tickets y los registra en adjuntos_ticket.
 * Lo puede usar quien puede ver el ticket (cliente dueño, consultor asignado o Administración), mientras siga abierto.
 * Devuelve el detalle completo del ticket, igual que las demás acciones.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$guardados = [];   // rutas guardadas en disco, para borrarlas si algo falla
try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $idTicket = (int)($_POST['idTicket'] ?? 0);
    if ($idTicket <= 0) {
        throw new InvalidArgumentException('Falta el ticket.');
    }
    $ticket = ticketOFalla($conexion, $sesion, $idTicket);
    exigirAbierto($ticket);

    $archivos = archivosDeCampo('archivos');
    if (count($archivos) === 0) {
        throw new InvalidArgumentException('Selecciona al menos un archivo (si es muy grande, el servidor pudo rechazarlo).');
    }
    if (count($archivos) > 10) {
        throw new InvalidArgumentException('Puedes adjuntar hasta 10 archivos a la vez.');
    }

    $esEmpleado = $sesion['tipo'] === 'empleado';
    $idEmpleado = $esEmpleado ? (int)$sesion['id'] : null;
    $idCliente = $esEmpleado ? null : (int)$sesion['id'];

    $conexion->begin_transaction();
    try {
        $st = $conexion->prepare(
            'INSERT INTO adjuntos_ticket (id_ticket, id_empleado_carga, id_cliente_carga, nombre_archivo, ruta_archivo, tipo_mime, tamano_bytes)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $nombres = [];
        foreach ($archivos as $archivo) {
            $info = guardarArchivo($archivo, EXT_ARCHIVOS_GENERALES, MAX_ARCHIVO_GENERAL, 'tickets');
            $guardados[] = $info['ruta'];
            $mime = mimeDeArchivo(RAIZ_STORAGE . '/' . $info['ruta']);
            $bytes = (int)$archivo['size'];
            $st->bind_param('iiisssi', $idTicket, $idEmpleado, $idCliente, $info['nombre'], $info['ruta'], $mime, $bytes);
            $st->execute();
            $nombres[] = $info['nombre'];
        }
        registrarHistorial($conexion, $idTicket, $sesion, 'adjunto', null, null,
            (count($nombres) === 1 ? 'Adjuntó el archivo ' : 'Adjuntó los archivos ') . implode(', ', $nombres));
        tocarTicket($conexion, $idTicket);
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Administración: aviso de este movimiento (no se repite a quien ya recibió uno arriba)
    avisarMovimiento($conexion, 'Tickets', 'Adjuntó ' . implode(', ', $nombres) . " al ticket {$ticket['folio']}.", 'view-tickets', 'ticket', $idTicket);

    responder(200, ['ok' => true, 'data' => detalleTicket($conexion, $sesion, ticketOFalla($conexion, $sesion, $idTicket))]);

} catch (InvalidArgumentException $e) {
    foreach ($guardados as $ruta) {
        borrarArchivo($ruta);
    }
    errorValidacion($e);
} catch (Throwable $e) {
    foreach ($guardados as $ruta) {
        borrarArchivo($ruta);
    }
    errorInterno($e, 'tickets/adjuntar.php');
}
