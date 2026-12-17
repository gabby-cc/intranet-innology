<?php
declare(strict_types=1);

/**
 * Plantilla única de los correos de Tickets: ticket nuevo, asignación (o reasignación / escalamiento), recordatorio
 * y envío del historial en PDF.
 * Las tres se ven igual: encabezado con el nombre de la empresa, una etiqueta de color con el tipo de aviso, saludo,
 * los datos del ticket en una tabla (la prioridad con su color), el botón que abre el ticket y el pie.
 *
 * Hecha con tablas y estilos en línea, que es lo que respetan Gmail, Outlook y los clientes de correo del celular.
 * Siempre va acompañada de una versión en texto plano con lo mismo.
 */

/** Cómo se ve cada tipo de aviso: texto de la etiqueta y su color. */
const ESTILO_CORREO_TICKET = [
    'ticket_nuevo' => ['etiqueta' => 'Ticket nuevo',  'color' => '#C8102E'],
    'asignacion'   => ['etiqueta' => 'Asignación',    'color' => '#1D4ED8'],
    'recordatorio' => ['etiqueta' => 'Recordatorio',  'color' => '#B45309'],
    'historial_pdf' => ['etiqueta' => 'Historial',    'color' => '#047857'],
    // Contratos (php/contratos/): misma plantilla, con 'seccion' => 'Contratos'
    'contrato_enviado' => ['etiqueta' => 'Contrato por firmar', 'color' => '#1D4ED8'],
    'contrato_firmado' => ['etiqueta' => 'Contrato firmado',    'color' => '#047857'],
];

/** Color de cada prioridad (las que no estén aquí salen en gris). */
const COLOR_PRIORIDAD_CORREO = [
    'Crítica' => '#B91C1C',
    'Alta'    => '#C2410C',
    'Media'   => '#A16207',
    'Baja'    => '#15803D',
];

/**
 * Arma el correo. Devuelve [texto plano, html].
 *
 * $d = [
 *   'tipo'    => 'ticket_nuevo' | 'asignacion' | 'recordatorio' | 'historial_pdf',
 *   'empresa' => nombre que va en el encabezado y el pie,
 *   'titulo'  => título grande ("Nuevo ticket TK-0005"),
 *   'nombre'  => a quién se saluda ('' → "Hola:"),
 *   'intro'   => párrafo antes de los datos,
 *   'filas'   => etiqueta => valor (la fila 'Prioridad' se pinta con su color),
 *   'boton'   => texto del botón,
 *   'url'     => enlace del botón,
 *   'seccion' => (opcional) texto gris junto al nombre de la empresa; si no viene, "Soporte",
 * ]
 */
function plantillaCorreoTicket(array $d): array
{
    $h = static fn(?string $t): string => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
    $estilo = ESTILO_CORREO_TICKET[$d['tipo']] ?? ['etiqueta' => 'Aviso', 'color' => '#374151'];
    $empresa = (string)$d['empresa'];
    $nombre = trim((string)$d['nombre']);
    $saludo = $nombre !== '' ? "Hola, {$nombre}:" : 'Hola:';

    // ---- texto plano
    $texto = "[{$estilo['etiqueta']}] {$d['titulo']}\n\n{$saludo}\n\n{$d['intro']}\n\n";
    foreach ($d['filas'] as $etiqueta => $valor) {
        $texto .= "{$etiqueta}: {$valor}\n";
    }
    $texto .= "\n{$d['boton']}: {$d['url']}\n\n--\nIntranet {$empresa}\nCorreo automático, no es necesario responder.\n";

    // ---- html
    $filas = '';
    $i = 0;
    foreach ($d['filas'] as $etiqueta => $valor) {
        $fondo = $i++ % 2 === 0 ? '#F9FAFB' : '#FFFFFF';
        $valorHtml = nl2br($h((string)$valor));
        if ($etiqueta === 'Prioridad') {
            $color = COLOR_PRIORIDAD_CORREO[(string)$valor] ?? '#4B5563';
            $valorHtml = '<span style="display:inline-block;padding:2px 10px;border-radius:10px;background:' . $color
                . ';color:#FFFFFF;font-size:12px;font-weight:bold;">' . $h((string)$valor) . '</span>';
        }
        $filas .= '<tr>'
            . '<td style="padding:9px 12px;background:' . $fondo . ';color:#6B7280;font-size:13px;vertical-align:top;white-space:nowrap;width:120px;">' . $h($etiqueta) . '</td>'
            . '<td style="padding:9px 12px;background:' . $fondo . ';color:#111827;font-size:14px;font-weight:600;">' . $valorHtml . '</td>'
            . '</tr>';
    }

    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $h($d['titulo']) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F3F4F6;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F4F6;">'
        . '<tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#FFFFFF;'
        . 'border-radius:8px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#1F2937;line-height:1.5;">'
        // encabezado
        . '<tr><td style="background:#1F2937;border-bottom:4px solid #C8102E;padding:18px 28px;color:#FFFFFF;font-size:17px;font-weight:bold;">'
        . $h($empresa) . ' <span style="color:#9CA3AF;font-weight:normal;font-size:14px;">· ' . $h((string)($d['seccion'] ?? 'Soporte')) . '</span></td></tr>'
        // cuerpo
        . '<tr><td style="padding:26px 28px 8px;">'
        . '<span style="display:inline-block;padding:3px 12px;border-radius:12px;background:' . $estilo['color']
        . ';color:#FFFFFF;font-size:12px;font-weight:bold;letter-spacing:.3px;text-transform:uppercase;">' . $h($estilo['etiqueta']) . '</span>'
        . '<h1 style="margin:12px 0 18px;font-size:21px;color:#111827;">' . $h($d['titulo']) . '</h1>'
        . '<p style="margin:0 0 10px;font-size:15px;">' . $h($saludo) . '</p>'
        . '<p style="margin:0 0 18px;font-size:15px;">' . $h($d['intro']) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E5E7EB;border-radius:6px;'
        . 'border-collapse:separate;overflow:hidden;margin:0 0 24px;">' . $filas . '</table>'
        // botón (tabla: así se ve igual en Outlook)
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 14px;"><tr>'
        . '<td style="background:#C8102E;border-radius:6px;"><a href="' . $h($d['url']) . '" style="display:inline-block;padding:12px 24px;'
        . 'color:#FFFFFF;text-decoration:none;font-size:15px;font-weight:bold;">' . $h($d['boton']) . '</a></td>'
        . '</tr></table>'
        . '<p style="margin:0 0 22px;font-size:12px;color:#6B7280;">Si el botón no funciona, copia este enlace en tu navegador:<br>'
        . '<a href="' . $h($d['url']) . '" style="color:#6B7280;word-break:break-all;">' . $h($d['url']) . '</a></p>'
        . '</td></tr>'
        // pie
        . '<tr><td style="padding:16px 28px;background:#F9FAFB;border-top:1px solid #E5E7EB;font-size:12px;color:#6B7280;">'
        . 'Intranet ' . $h($empresa) . ' · Correo automático, no es necesario responder.</td></tr>'
        . '</table></td></tr></table></body></html>';

    return [$texto, $html];
}
