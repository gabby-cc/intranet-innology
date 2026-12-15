<?php
declare(strict_types=1);

/**
 * Correos automáticos de Tickets (salen de la cuenta de Soporte, ver php/correo_config.php).
 *
 *   - Ticket nuevo → a todos los empleados activos con el módulo Administración (los que pueden asignarlo),
 *                    menos a quien lo creó. Lleva folio, cliente, tipo, prioridad, descripción y un enlace al ticket.
 *   - Ticket asignado / reasignado / escalado → solo al consultor que lo recibe, con los mismos datos y el enlace.
 *   - Recordatorio de ticket abierto → solo al consultor actual, cada N horas hábiles (ver _recordatorios_tickets.php).
 *
 * Nunca rompe la operación principal: si el correo falla, solo queda en el log de PHP (el aviso de la campana sí llega).
 * Si la intranet no tiene cuenta de correo configurada, no se intenta enviar nada.
 */

require_once __DIR__ . '/../_correo.php';
require_once __DIR__ . '/../_notificaciones.php';

/**
 * Dirección de la intranet para los enlaces de los correos, sin "/" al final.
 * Se toma de 'url_intranet' (php/correo_config.php o tabla configuracion); si no está, de la dirección
 * con la que se abrió la página (ojo: "localhost" solo funciona en la computadora del servidor).
 */
function urlIntranet(mysqli $c): string
{
    $fija = rtrim((string)(configuracionCorreo($c)['url_intranet'] ?? ''), '/');
    if (preg_match('#^https?://#i', $fija)) {
        return $fija;
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$|^\[[0-9a-fA-F:]+\](:\d+)?$/', $host)) {
        $host = 'localhost';   // nunca se arma un enlace con una cabecera rara
    }
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $carpeta = ($p = strrpos($script, '/php/')) !== false ? substr($script, 0, $p) : '';
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . $host . $carpeta;
}

/** Enlace que abre el detalle del ticket en la intranet (si no hay sesión, primero pide entrar). */
function enlaceTicket(mysqli $c, string $folio): string
{
    return urlIntranet($c) . '/intranet.html#ticket=' . rawurlencode($folio);
}

/**
 * Arma el correo de un ticket. $filas = etiqueta => valor. Devuelve [texto plano, html].
 */
function redactarCorreoTicket(mysqli $c, string $nombre, string $titulo, string $intro, array $filas, string $boton, string $url): array
{
    $h = static fn(?string $t): string => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
    $empresa = (configuracionCorreo($c, 'soporte')['empresa'] ?? '') ?: 'Innology Services';

    $texto = ($nombre !== '' ? "Hola, {$nombre}" : 'Hola') . ":\n\n{$intro}\n\n";
    $tabla = '';
    foreach ($filas as $etiqueta => $valor) {
        $texto .= "{$etiqueta}: {$valor}\n";
        $tabla .= '<tr><td style="padding:8px 12px 8px 0;color:#6B7280;vertical-align:top;white-space:nowrap;">' . $h($etiqueta)
            . '</td><td style="padding:8px 0;color:#1F2937;font-weight:600;">' . nl2br($h($valor)) . '</td></tr>';
    }
    $texto .= "\n{$boton}: {$url}\n\nIntranet {$empresa}\n(Correo automático, no es necesario responder.)\n";

    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"></head>'
        . '<body style="margin:0;padding:24px;background:#F3F4F6;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1F2937;">'
        . '<div style="max-width:560px;margin:0 auto;background:#FFFFFF;border-radius:8px;border-top:5px solid #C8102E;padding:28px;">'
        . '<h1 style="margin:0 0 16px;font-size:20px;color:#1F2937;">' . $h($titulo) . '</h1>'
        . '<p style="margin:0 0 12px;">Hola' . ($nombre !== '' ? ', <strong>' . $h($nombre) . '</strong>' : '') . ':</p>'
        . '<p style="margin:0 0 12px;">' . $h($intro) . '</p>'
        . '<table style="border-collapse:collapse;width:100%;font-size:14px;margin:0 0 20px;">' . $tabla . '</table>'
        . '<p style="margin:0 0 12px;"><a href="' . $h($url) . '" style="display:inline-block;background:#C8102E;color:#FFFFFF;text-decoration:none;'
        . 'padding:12px 22px;border-radius:6px;font-weight:bold;">' . $h($boton) . '</a></p>'
        . '<p style="margin:0 0 20px;font-size:12px;color:#6B7280;word-break:break-all;">Si el botón no funciona, copia este enlace: ' . $h($url) . '</p>'
        . '<p style="margin:20px 0 0;font-size:12px;color:#6B7280;">Intranet ' . $h($empresa) . ' · Correo automático, no es necesario responder.</p>'
        . '</div></body></html>';

    return [$texto, $html];
}

/** ¿La intranet tiene cuenta de correo para Soporte? Si no, solo quedan los avisos de la campana. */
function hayCorreoTickets(mysqli $c): bool
{
    return (configuracionCorreo($c, 'soporte')['smtp_host'] ?? '') !== '';
}

/** Datos del ticket que van en los correos (etiqueta => valor). $ticket = una fila de consultarTickets(). */
function filasCorreoTicket(array $ticket): array
{
    $descripcion = trim((string)$ticket['descripcion']);
    if (mb_strlen($descripcion) > 400) {
        $descripcion = rtrim(mb_substr($descripcion, 0, 400)) . '…';
    }
    $filas = [
        'Folio'       => $ticket['folio'],
        'Asunto'      => $ticket['titulo'],
        'Cliente'     => $ticket['interno'] ? "{$ticket['empresa']} (ticket interno)" : $ticket['empresa'],
        'Solicitante' => $ticket['solicitante'],
    ];
    if ($ticket['pais'] !== '') {
        $filas['País'] = $ticket['pais'];
    }
    return $filas + [
        'Tipo'        => $ticket['tipoTicket'],
        'Prioridad'   => $ticket['prioridad'],
        'Descripción' => $descripcion,
    ];
}

/**
 * A. Ticket nuevo: correo a cada administrador activo (uno por persona), menos a quien lo creó.
 * $ticket = una fila de consultarTickets(). Devuelve cuántos se enviaron y cuántos fallaron.
 */
function correoTicketNuevo(mysqli $c, array $ticket, ?array $excluir = null): array
{
    $resultado = ['enviados' => 0, 'errores' => 0];
    if (!hayCorreoTickets($c)) {
        return $resultado;   // sin cuenta de correo: solo queda el aviso de la campana
    }

    $filas = filasCorreoTicket($ticket);
    $asunto = "Nuevo ticket {$ticket['folio']} ({$ticket['prioridad']}): {$ticket['titulo']}";
    $url = enlaceTicket($c, $ticket['folio']);
    $intro = 'Se registró un ticket nuevo en la intranet y está en espera de asignación:';

    foreach (empleadosConModulo($c, MOD_ADMIN) as $admin) {
        if ($excluir !== null && $excluir[0] === 'empleado' && (int)$excluir[1] === (int)$admin['id_empleado']) {
            continue;   // quien lo creó ya lo sabe
        }
        $nombre = nombreEmpleado($admin['nombre'], $admin['apellido_paterno'], $admin['apellido_materno']);
        [$texto, $html] = redactarCorreoTicket($c, $nombre, "Nuevo ticket {$ticket['folio']}", $intro, $filas, 'Abrir y asignar el ticket', $url);
        $error = intentarCorreo($c, [(string)$admin['correo']], $asunto, $texto, $html, 'soporte');
        if ($error === null) {
            $resultado['enviados']++;
        } else {
            $resultado['errores']++;
            error_log("[Innology] Correo de ticket nuevo {$ticket['folio']} a {$admin['correo']}: {$error}");
        }
    }
    return $resultado;
}

/**
 * B. Ticket asignado, reasignado o escalado: correo SOLO al consultor que lo recibe (el anterior ya no recibe
 * nada más de este ticket). Si quien asigna se lo asigna a sí mismo, no se le manda.
 * $ticket = el ticket ya actualizado (fila de consultarTickets()); $consultor = fila de consultorParaTicket().
 * Devuelve null si salió bien o no había que mandarlo, o el texto del error.
 */
function correoTicketAsignado(
    mysqli $c, array $ticket, array $consultor, bool $reasignado, bool $escalado, ?array $excluir = null
): ?string {
    if (!hayCorreoTickets($c)) {
        return null;
    }
    if ($excluir !== null && $excluir[0] === 'empleado' && (int)$excluir[1] === (int)$consultor['id_empleado']) {
        return null;
    }

    $folio = $ticket['folio'];
    [$accion, $intro] = match (true) {
        $escalado   => ['escalado', 'Se te escaló este ticket y ahora eres el consultor responsable:'],
        $reasignado => ['reasignado', 'Se te reasignó este ticket y ahora eres el consultor responsable:'],
        default     => ['asignado', 'Se te asignó este ticket:'],
    };
    $nombre = nombreEmpleado($consultor['nombre'], $consultor['apellido_paterno'], $consultor['apellido_materno']);
    [$texto, $html] = redactarCorreoTicket(
        $c, $nombre, "Ticket {$folio} {$accion} a ti", $intro, filasCorreoTicket($ticket),
        'Abrir el ticket', enlaceTicket($c, $folio)
    );
    $asunto = "Ticket {$folio} {$accion} ({$ticket['prioridad']}): {$ticket['titulo']}";

    $error = intentarCorreo($c, [(string)$consultor['correo']], $asunto, $texto, $html, 'soporte');
    if ($error !== null) {
        error_log("[Innology] Correo de ticket {$accion} {$folio} a {$consultor['correo']}: {$error}");
    }
    return $error;
}

/**
 * C. Recordatorio de ticket abierto (php/cron/recordatorios_tickets.php): solo al consultor actual.
 * $asignadoDesde = fecha de asignación ya formateada (o '' si no se conoce). Devuelve null si salió, o el error.
 */
function correoRecordatorioTicket(
    mysqli $c, array $ticket, array $consultor, int $numero, string $asignadoDesde, float $cadaHoras
): ?string {
    $folio = $ticket['folio'];
    $cada = rtrim(rtrim(number_format($cadaHoras, 2, '.', ''), '0'), '.');
    $filas = filasCorreoTicket($ticket);
    $filas = array_slice($filas, 0, 2, true)
        + ['Estado' => $ticket['estado']]
        + ($asignadoDesde !== '' ? ['Asignado desde' => $asignadoDesde] : [])
        + array_slice($filas, 2, null, true);

    $nombre = nombreEmpleado($consultor['nombre'], $consultor['apellido_paterno'], $consultor['apellido_materno']);
    [$texto, $html] = redactarCorreoTicket(
        $c, $nombre, "Recordatorio: ticket {$folio} pendiente",
        "Este ticket sigue abierto y está asignado a ti (recordatorio n.º {$numero}). "
            . "Te lo recordaremos cada {$cada} " . ($cada === '1' ? 'hora hábil' : 'horas hábiles') . ' mientras no se cierre.',
        $filas, 'Abrir el ticket', enlaceTicket($c, $folio)
    );
    $asunto = "Recordatorio: ticket {$folio} ({$ticket['prioridad']}) sigue pendiente: {$ticket['titulo']}";

    $error = intentarCorreo($c, [(string)$consultor['correo']], $asunto, $texto, $html, 'soporte');
    if ($error !== null) {
        error_log("[Innology] Recordatorio del ticket {$folio} a {$consultor['correo']}: {$error}");
    }
    return $error;
}
