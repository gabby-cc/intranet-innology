<?php
declare(strict_types=1);

/**
 * Historial de un ticket en PDF, con huella SHA-256 (ver _historial_pdf.php y sql/027).
 *
 *   GET  ?idTicket=N
 *        → descarga el PDF. Lo puede pedir quien puede ver el ticket (el servidor lo comprueba):
 *          Administración, el consultor asignado o el cliente dueño del ticket. El cliente recibe la versión
 *          sin notas internas. La huella queda registrada (destinatario_tipo = 'descarga').
 *          Cabecera X-Huella-SHA256 = SHA-256 del archivo descargado.
 *
 *   POST { idTicket, destinatario: 'administrador' | 'cliente' | 'consultor' }
 *        → genera el PDF y lo envía como adjunto con la misma cuenta de correo de Soporte (php/_correo.php).
 *          Solo Administración y el consultor asignado. Si va al cliente, es la versión sin notas internas.
 *          Cada correo queda en bitacora_correos_tickets y la huella en huellas_pdf_tickets con a quién se envió.
 *          Si un correo falla, se anota y se avisa en la respuesta; el PDF y su huella quedan registrados igual.
 */

require_once __DIR__ . '/_historial_pdf.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $metodo = $_SERVER['REQUEST_METHOD'];

    /* ---------- DESCARGAR ---------- */
    if ($metodo === 'GET') {
        $idTicket = (int)($_GET['idTicket'] ?? 0);
        if ($idTicket <= 0) {
            throw new InvalidArgumentException('Falta el ticket del que quieres el historial.');
        }
        $ticket = ticketOFalla($conexion, $sesion, $idTicket);   // 403/404 si no puede verlo
        $paraCliente = nivelTickets($sesion) === 'cliente';

        $pdf = generarHistorialPdf($conexion, $ticket, $sesion, $paraCliente);
        registrarHuellaPdf($conexion, $idTicket, $pdf, $sesion, 'descarga', null, 'no_aplica');

        // El archivo sale tal cual se calculó su huella: no se le agrega ni se le quita nada
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $pdf['nombre'] . '"');
        header('Content-Length: ' . strlen($pdf['pdf']));
        header('X-Huella-SHA256: ' . $pdf['hash']);
        header('Cache-Control: no-store');
        echo $pdf['pdf'];
        exit;
    }

    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    /* ---------- ENVIAR POR CORREO ---------- */
    exigirNivel($sesion, 'admin', 'consultor');
    $in = leerJson();
    $idTicket = (int)($in['idTicket'] ?? 0);
    if ($idTicket <= 0) {
        throw new InvalidArgumentException('Falta el ticket del que quieres enviar el historial.');
    }
    $ticket = ticketOFalla($conexion, $sesion, $idTicket);   // el consultor solo los que tiene asignados
    $tipoDestino = (string)($in['destinatario'] ?? '');
    $destinatarios = destinatariosHistorialPdf($conexion, $ticket, $tipoDestino);

    $pdf = generarHistorialPdf($conexion, $ticket, $sesion, $tipoDestino === 'cliente');
    $correos = implode(', ', array_column($destinatarios, 'correo'));
    // La huella se registra ANTES de enviar (estado 'fallido' hasta saber el resultado): ningún PDF sale sin registro
    $idHuella = registrarHuellaPdf($conexion, $idTicket, $pdf, $sesion, $tipoDestino, $correos, 'fallido');

    $envio = enviarHistorialPdf($conexion, $ticket, $pdf, $destinatarios, $idHuella);
    $estado = match (true) {
        $envio['fallido'] === 0 => 'exitoso',
        $envio['exitoso'] === 0 => 'fallido',
        default                 => 'parcial',
    };
    try {
        $st = $conexion->prepare('UPDATE huellas_pdf_tickets SET estado_envio = ? WHERE id_huella = ?');
        $st->bind_param('si', $estado, $idHuella);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] historial_pdf.php, estado del envío: ' . $e->getMessage());
    }

    $nombreDestino = ['administrador' => 'a Administración', 'cliente' => 'al cliente', 'consultor' => 'al consultor'][$tipoDestino];
    if ($envio['exitoso'] > 0) {
        // Queda en el seguimiento del ticket (sin cambiar su fecha de actualización)
        try {
            registrarHistorial($conexion, $idTicket, $sesion, 'historial_pdf', null, $pdf['hash'],
                "Historial en PDF enviado {$nombreDestino} (huella SHA-256 {$pdf['hashContenido']})");
        } catch (Throwable $e) {
            error_log('[Innology] historial_pdf.php, historial: ' . $e->getMessage());
        }
    }

    responder(200, ['ok' => true, 'data' => [
        'estado'        => $estado,
        'enviados'      => $envio['exitoso'],
        'fallidos'      => $envio['fallido'],
        'errores'       => $envio['errores'],
        'destinatarios' => array_column($destinatarios, 'correo'),
        'archivo'       => $pdf['nombre'],
        'hash'          => $pdf['hash'],
        'huella'        => $pdf['hashContenido'],
    ]]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/historial_pdf.php');
}
