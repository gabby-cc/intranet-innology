<?php
declare(strict_types=1);

/**
 * Correos automáticos de Tickets (salen de la cuenta de Soporte, ver php/correo_config.php).
 *
 *   - Ticket nuevo → a todos los empleados activos con el módulo Administración (los que pueden asignarlo),
 *                    menos a quien lo creó. Lleva folio, cliente, tipo, prioridad, descripción y un enlace al ticket.
 *   - Ticket asignado / reasignado / escalado → solo al consultor que lo recibe, con los mismos datos y el enlace.
 *   - Recordatorio de ticket abierto → solo al consultor actual, cada N horas hábiles (ver _recordatorios_tickets.php).
 *   - Historial del ticket en PDF → a quien se elija (administración, cliente o consultor), con el PDF adjunto
 *     (ver php/tickets/_historial_pdf.php).
 *
 * Todos usan la misma plantilla (_plantilla_correo_ticket.php) y cada intento queda en la bitácora
 * bitacora_correos_tickets (sql/020): exitoso o fallido, con el error. Un correo que ya salió bien no se vuelve a mandar.
 *
 * Nunca rompe la operación principal: si el correo falla se anota en la bitácora y en el log de PHP, y el ticket
 * sigue su curso (el aviso de la campana sí llega).
 */

require_once __DIR__ . '/../_correo.php';
require_once __DIR__ . '/../_notificaciones.php';
require_once __DIR__ . '/_plantilla_correo_ticket.php';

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

/** ¿La intranet tiene cuenta de correo para Soporte? */
function hayCorreoTickets(mysqli $c): bool
{
    return (configuracionCorreo($c, 'soporte')['smtp_host'] ?? '') !== '';
}

/* ------------------------------------------------------------------ bitácora */

/** ¿Ya salió bien este mismo correo? (mismo ticket, destinatario, tipo y clave) */
function correoTicketYaEnviado(mysqli $c, int $idTicket, string $destinatario, string $tipo, string $clave): bool
{
    try {
        $st = $c->prepare(
            "SELECT 1 FROM bitacora_correos_tickets
             WHERE id_ticket = ? AND tipo_notificacion = ? AND destinatario = ? AND clave = ? AND estado = 'exitoso' LIMIT 1"
        );
        $st->bind_param('isss', $idTicket, $tipo, $destinatario, $clave);
        $st->execute();
        return $st->get_result()->fetch_row() !== null;
    } catch (Throwable $e) {
        // Sin la tabla (falta sql/020) no se puede comprobar: se envía igual
        error_log('[Innology] Bitácora de correos (consulta): ' . $e->getMessage());
        return false;
    }
}

/** Anota un intento de envío. Si no se puede anotar, solo queda en el log: el ticket sigue su curso. */
function registrarCorreoTicket(
    mysqli $c, int $idTicket, string $destinatario, string $tipo, string $clave, string $asunto, ?string $error
): void {
    try {
        $estado = $error === null ? 'exitoso' : 'fallido';
        $destinatario = mb_substr($destinatario, 0, 190);
        $asunto = mb_substr($asunto, 0, 255);
        $st = $c->prepare(
            'INSERT INTO bitacora_correos_tickets
                (id_ticket, destinatario, tipo_notificacion, clave, asunto, fecha_envio, estado, mensaje_error)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?)'
        );
        $st->bind_param('issssss', $idTicket, $destinatario, $tipo, $clave, $asunto, $estado, $error);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora de correos (registro): ' . $e->getMessage());
    }
}

/**
 * Envía UN correo de ticket y lo anota en la bitácora. Nunca lanza excepciones.
 * Devuelve ['estado' => 'exitoso' | 'fallido' | 'duplicado', 'error' => ?string].
 * 'duplicado' = ese mismo correo ya había salido bien antes: no se manda otra vez ni se anota.
 * $adjuntos = archivos que van con el correo (ver intentarCorreo en php/_correo.php).
 */
function enviarCorreoTicket(
    mysqli $c, int $idTicket, string $destinatario, string $tipo, string $clave, string $asunto, string $texto, string $html,
    array $adjuntos = []
): array {
    if (correoTicketYaEnviado($c, $idTicket, $destinatario, $tipo, $clave)) {
        return ['estado' => 'duplicado', 'error' => null];
    }
    try {
        $error = intentarCorreo($c, [$destinatario], $asunto, $texto, $html, 'soporte', $adjuntos);
    } catch (Throwable $e) {
        $error = 'Error inesperado al enviar: ' . $e->getMessage();
    }
    registrarCorreoTicket($c, $idTicket, $destinatario, $tipo, $clave, $asunto, $error);
    if ($error !== null) {
        error_log("[Innology] Correo de ticket ({$tipo}, {$clave}) a {$destinatario}: {$error}");
    }
    return ['estado' => $error === null ? 'exitoso' : 'fallido', 'error' => $error];
}

/* ------------------------------------------------------------------ contenido */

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
    $filas += [
        'Tipo'      => $ticket['tipoTicket'],
        'Prioridad' => $ticket['prioridad'],
    ];
    // Datos propios del tipo (técnico o funcional, sql/026); solo los que tienen valor
    $corto = static fn(string $t): string => mb_strlen($t) > 300 ? rtrim(mb_substr($t, 0, 300)) . '…' : $t;
    foreach ([
        'Sistema afectado'        => $ticket['sistema'],
        'Ambiente'                => $ticket['ambiente'],
        'Tipo de falla'           => $ticket['tipoFalla'] ?? '',
        'Módulo afectado'         => $ticket['modulo'],
        'Funcionalidad'           => $ticket['funcionalidad'] ?? '',
    ] as $etiqueta => $valor) {
        if (trim((string)$valor) !== '') {
            $filas[$etiqueta] = (string)$valor;
        }
    }
    $filas['Descripción'] = $descripcion;
    if (trim($ticket['mensajeError'] ?? '') !== '') {
        $filas['Mensaje de error'] = $corto(trim($ticket['mensajeError']));
    }
    if (trim($ticket['resultadoEsperado'] ?? '') !== '') {
        $filas['Qué se esperaba'] = $corto(trim($ticket['resultadoEsperado']));
    }
    return $filas;
}

/** Arma un correo de ticket con la plantilla única. Devuelve [texto plano, html]. */
function redactarCorreoTicket(
    mysqli $c, string $tipo, string $nombre, string $titulo, string $intro, array $filas, string $boton, string $url
): array {
    return plantillaCorreoTicket([
        'tipo'    => $tipo,
        'empresa' => (configuracionCorreo($c, 'soporte')['empresa'] ?? '') ?: 'Innology Services',
        'titulo'  => $titulo,
        'nombre'  => $nombre,
        'intro'   => $intro,
        'filas'   => $filas,
        'boton'   => $boton,
        'url'     => $url,
    ]);
}

/* ------------------------------------------------------------------ los tres avisos */

/**
 * A. Ticket nuevo: correo a cada administrador activo (uno por persona), menos a quien lo creó.
 * $ticket = una fila de consultarTickets(). Devuelve cuántos salieron, fallaron o ya se habían enviado.
 */
function correoTicketNuevo(mysqli $c, array $ticket, ?array $excluir = null): array
{
    $resultado = ['exitoso' => 0, 'fallido' => 0, 'duplicado' => 0];
    $filas = filasCorreoTicket($ticket);
    $asunto = "Nuevo ticket {$ticket['folio']} ({$ticket['prioridad']}): {$ticket['titulo']}";
    $url = enlaceTicket($c, $ticket['folio']);
    $intro = 'Se registró un ticket nuevo en la intranet y está en espera de asignación:';

    foreach (empleadosConModulo($c, MOD_ADMIN) as $admin) {
        if ($excluir !== null && $excluir[0] === 'empleado' && (int)$excluir[1] === (int)$admin['id_empleado']) {
            continue;   // quien lo creó ya lo sabe
        }
        $nombre = nombreEmpleado($admin['nombre'], $admin['apellido_paterno'], $admin['apellido_materno']);
        [$texto, $html] = redactarCorreoTicket(
            $c, 'ticket_nuevo', $nombre, "Nuevo ticket {$ticket['folio']}", $intro, $filas, 'Abrir y asignar el ticket', $url
        );
        $r = enviarCorreoTicket($c, (int)$ticket['idTicket'], (string)$admin['correo'], 'ticket_nuevo', 'nuevo', $asunto, $texto, $html);
        $resultado[$r['estado']]++;
    }
    return $resultado;
}

/**
 * B. Ticket asignado, reasignado o escalado: correo SOLO al consultor que lo recibe (el anterior ya no recibe
 * nada más de este ticket). Si quien asigna se lo asigna a sí mismo, no se le manda (ni se anota).
 * $ticket = el ticket ya actualizado (fila de consultarTickets()); $consultor = fila de consultorParaTicket();
 * $idAsignacion = la fila de asignaciones_ticket de este movimiento (identifica el correo en la bitácora).
 * Devuelve el resultado de enviarCorreoTicket(), o null si no había que mandarlo.
 */
function correoTicketAsignado(
    mysqli $c, array $ticket, array $consultor, int $idAsignacion, bool $reasignado, bool $escalado, ?array $excluir = null
): ?array {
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
        $c, 'asignacion', $nombre, "Ticket {$folio} {$accion} a ti", $intro, filasCorreoTicket($ticket),
        'Abrir el ticket', enlaceTicket($c, $folio)
    );
    $asunto = "Ticket {$folio} {$accion} ({$ticket['prioridad']}): {$ticket['titulo']}";

    return enviarCorreoTicket(
        $c, (int)$ticket['idTicket'], (string)$consultor['correo'], 'asignacion', "asignacion:{$idAsignacion}", $asunto, $texto, $html
    );
}

/**
 * C. Recordatorio de ticket abierto (php/cron/recordatorios_tickets.php): solo al consultor actual.
 * $clave identifica este recordatorio en la bitácora ('recordatorio:<fecha de asignación>#<número>').
 * $asignadoDesde = fecha de asignación ya formateada (o '' si no se conoce). Devuelve el resultado de enviarCorreoTicket().
 */
function correoRecordatorioTicket(
    mysqli $c, array $ticket, array $consultor, int $numero, string $clave, string $asignadoDesde, float $cadaHoras
): array {
    $folio = $ticket['folio'];
    $cada = rtrim(rtrim(number_format($cadaHoras, 2, '.', ''), '0'), '.');
    $filas = filasCorreoTicket($ticket);
    $filas = array_slice($filas, 0, 2, true)
        + ['Estado' => $ticket['estado']]
        + ($asignadoDesde !== '' ? ['Asignado desde' => $asignadoDesde] : [])
        + array_slice($filas, 2, null, true);

    $nombre = nombreEmpleado($consultor['nombre'], $consultor['apellido_paterno'], $consultor['apellido_materno']);
    [$texto, $html] = redactarCorreoTicket(
        $c, 'recordatorio', $nombre, "Ticket {$folio} pendiente",
        "Este ticket sigue abierto y está asignado a ti (recordatorio n.º {$numero}). "
            . "Te lo recordaremos cada {$cada} " . ($cada === '1' ? 'hora hábil' : 'horas hábiles') . ' mientras no se cierre.',
        $filas, 'Abrir el ticket', enlaceTicket($c, $folio)
    );
    $asunto = "Recordatorio: ticket {$folio} ({$ticket['prioridad']}) sigue pendiente: {$ticket['titulo']}";

    return enviarCorreoTicket($c, (int)$ticket['idTicket'], (string)$consultor['correo'], 'recordatorio', $clave, $asunto, $texto, $html);
}
