<?php
declare(strict_types=1);

/**
 * Historial de un ticket en PDF, con su huella de integridad SHA-256 (sql/027). Lo usa php/tickets/historial_pdf.php.
 *
 * El PDF lleva:
 *   - Datos del ticket: folio, asunto, cliente, solicitante, tipo, prioridad, estado, consultor, fechas, descripción
 *     y los datos propios del tipo (técnico o funcional).
 *   - Comentarios (autor, fecha y hora), asignaciones / reasignaciones / escalamientos, cambios de estado y demás
 *     eventos del historial, soluciones documentadas y horas registradas (seguimiento).
 *   - Pie en cada página: fecha y hora de generación, quién lo generó, la huella SHA-256 y el número de página.
 *
 * Qué ve cada quien (igual que en la pantalla del ticket):
 *   - Versión "interna" (Administración y consultores): todo, incluidas las notas internas.
 *   - Versión "cliente" (el cliente la descarga o se le envía): sin notas internas, y las horas solo si el ticket ya cerró.
 *
 * La huella (el valor impreso no puede ser el SHA-256 del mismo archivo que lo contiene):
 *   1. Se genera una primera versión con el pie sin huella y se calcula su SHA-256 → hash_contenido (se imprime).
 *   2. Se genera la versión final con ese valor en el pie.
 *   3. Se calcula el SHA-256 de los bytes finales → hash_sha256. Ese archivo ya no se toca: es el que se descarga o envía.
 *   Las dos huellas quedan en huellas_pdf_tickets con quién lo generó y a quién se envió.
 *
 * Librería: Dompdf (vendor/, instalado con Composer; ver composer.json).
 */

require_once __DIR__ . '/_tickets.php';
require_once __DIR__ . '/_correo_tickets.php';

const ZONA_HORARIA_PDF = 'America/Mexico_City';

/** Cómo se llama en el PDF cada tipo de evento de historial_ticket (los que no estén aquí salen tal cual). */
const EVENTOS_HISTORIAL_PDF = [
    'creacion'      => 'Creación',
    'asignacion'    => 'Asignación',
    'reasignacion'  => 'Reasignación',
    'escalamiento'  => 'Escalamiento',
    'cambio_estado' => 'Cambio de estado',
    'solucion'      => 'Solución documentada',
    'adjunto'       => 'Archivo adjunto',
    'historial_pdf' => 'Historial PDF enviado',
];

/** Fecha de la base ("2026-12-17 10:30:00") → "17/12/2026 10:30". */
function fechaPdf(?string $fecha): string
{
    if ($fecha === null || trim($fecha) === '') {
        return '-';
    }
    $t = strtotime($fecha);
    return $t === false ? $fecha : date('d/m/Y H:i', $t);
}

/**
 * Todo lo que va en el PDF de un ticket. $ticket = fila de consultarTickets().
 * $paraCliente = true → sin notas internas, y las horas solo si el ticket ya está cerrado.
 */
function datosHistorialPdf(mysqli $c, array $ticket, bool $paraCliente): array
{
    $idTicket = (int)$ticket['idTicket'];

    // Comentarios (son permanentes: sql/021)
    $st = $c->prepare(
        'SELECT cm.comentario, cm.es_interno, cm.fecha_comentario,
                e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am,
                cl.nombre_contacto AS c_nombre
         FROM comentarios_ticket cm
         LEFT JOIN empleados e ON e.id_empleado = cm.id_empleado
         LEFT JOIN clientes cl ON cl.id_cliente = cm.id_cliente
         WHERE cm.id_ticket = ?
         ORDER BY cm.fecha_comentario, cm.id_comentario'
    );
    $st->bind_param('i', $idTicket);
    $st->execute();
    $comentarios = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $interno = (int)$f['es_interno'] === 1;
        if ($paraCliente && $interno) {
            continue;
        }
        $comentarios[] = [
            'fecha' => (string)$f['fecha_comentario'], 'autor' => autorDe($f) ?: 'Sin autor',
            'texto' => (string)$f['comentario'], 'interno' => $interno,
        ];
    }

    // Asignaciones y reasignaciones (quién lo asignó, a quién y por qué)
    $st = $c->prepare(
        'SELECT a.fecha_asignacion, a.observaciones,
                con.nombre AS con_n, con.apellido_paterno AS con_ap, con.apellido_materno AS con_am,
                asi.nombre AS asi_n, asi.apellido_paterno AS asi_ap, asi.apellido_materno AS asi_am
         FROM asignaciones_ticket a
         LEFT JOIN empleados con ON con.id_empleado = a.id_consultor
         LEFT JOIN empleados asi ON asi.id_empleado = a.id_asignador
         WHERE a.id_ticket = ?
         ORDER BY a.fecha_asignacion, a.id_asignacion'
    );
    $st->bind_param('i', $idTicket);
    $st->execute();
    $asignaciones = [];
    $anterior = null;
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $consultor = nombreEmpleado($f['con_n'], $f['con_ap'], $f['con_am']) ?: '-';
        $asignaciones[] = [
            'fecha'      => (string)$f['fecha_asignacion'],
            'movimiento' => $anterior === null ? 'Asignación' : 'Reasignación',
            'detalle'    => $anterior === null ? "Asignado a {$consultor}" : "De {$anterior} a {$consultor}",
            'por'        => nombreEmpleado($f['asi_n'], $f['asi_ap'], $f['asi_am']) ?: '-',
            // Las observaciones son de uso interno (en la intranet el cliente tampoco las ve)
            'notas'      => $paraCliente ? '' : trim((string)($f['observaciones'] ?? '')),
        ];
        $anterior = $consultor;
    }

    // Escalamientos (con su motivo)
    $st = $c->prepare(
        'SELECT s.fecha_escalamiento, s.motivo, s.observaciones,
                e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am
         FROM escalamientos_ticket s
         LEFT JOIN empleados e ON e.id_empleado = s.id_empleado
         WHERE s.id_ticket = ?
         ORDER BY s.fecha_escalamiento, s.id_escalamiento'
    );
    $st->bind_param('i', $idTicket);
    $st->execute();
    $escalamientos = array_map(static fn(array $f): array => [
        'fecha'  => (string)$f['fecha_escalamiento'],
        'por'    => nombreEmpleado($f['e_n'], $f['e_ap'], $f['e_am']) ?: '-',
        'motivo' => trim((string)$f['motivo']),
        'notas'  => $paraCliente ? '' : trim((string)($f['observaciones'] ?? '')),
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));

    // Historial: creación, cambios de estado, asignaciones, escalamientos, adjuntos y soluciones documentadas
    $st = $c->prepare(
        'SELECT h.tipo_evento, h.valor_anterior, h.valor_nuevo, h.descripcion, h.fecha_evento,
                e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am,
                cl.nombre_contacto AS c_nombre
         FROM historial_ticket h
         LEFT JOIN empleados e ON e.id_empleado = h.id_empleado
         LEFT JOIN clientes cl ON cl.id_cliente = h.id_cliente
         WHERE h.id_ticket = ?
         ORDER BY h.fecha_evento, h.id_historial'
    );
    $st->bind_param('i', $idTicket);
    $st->execute();
    $eventos = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $tipo = (string)$f['tipo_evento'];
        $detalle = trim((string)($f['descripcion'] ?? ''));
        if ($detalle === '' && ($f['valor_anterior'] !== null || $f['valor_nuevo'] !== null)) {
            $detalle = trim(($f['valor_anterior'] ?? '-') . ' → ' . ($f['valor_nuevo'] ?? '-'));
        }
        $eventos[] = [
            'fecha'   => (string)$f['fecha_evento'],
            'evento'  => EVENTOS_HISTORIAL_PDF[$tipo] ?? ucfirst(str_replace('_', ' ', $tipo)),
            'autor'   => autorDe($f) ?: 'Sistema',
            'detalle' => $detalle,
        ];
    }

    // Horas registradas (seguimiento). consultarTickets() ya las quita al cliente mientras el ticket siga abierto.
    $horas = ($paraCliente && !$ticket['esFinal']) ? [] : ($ticket['actividades'] ?? []);

    return compact('comentarios', 'asignaciones', 'escalamientos', 'eventos', 'horas');
}

/**
 * HTML del PDF. $meta = ['generado' => DateTimeImmutable, 'por' => nombre, 'huella' => ?string, 'version' => texto].
 * Con 'huella' = null es la primera versión (la que se usa para calcular la huella impresa).
 */
function htmlHistorialPdf(mysqli $c, array $ticket, array $datos, array $meta): string
{
    $h = static fn(?string $t): string => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
    $parrafo = static fn(?string $t): string => nl2br($h(trim((string)$t)));
    $empresa = (configuracionCorreo($c, 'soporte')['empresa'] ?? '') ?: 'Innology Services';
    $vacio = static fn(int $columnas, string $texto): string =>
        '<tr><td colspan="' . $columnas . '" class="vacio">' . $texto . '</td></tr>';

    // ---- datos del ticket (etiqueta => valor; los vacíos no se muestran)
    $info = [
        'Folio'              => $ticket['folio'],
        'Asunto'             => $ticket['titulo'],
        'Cliente'            => $ticket['interno'] ? "{$ticket['empresa']} (ticket interno)" : $ticket['empresa'],
        'Solicitante'        => $ticket['solicitante'],
        'Tipo'               => $ticket['tipoTicket'],
        'Prioridad'          => $ticket['prioridad'],
        'Estado actual'      => $ticket['estado'] . ($ticket['estado'] !== $ticket['estadoBD'] ? " ({$ticket['estadoBD']})" : ''),
        'Consultor asignado' => $ticket['responsable'],
        'País'               => $ticket['pais'],
        'Fecha de creación'  => fechaPdf($ticket['fechaCreacion']),
        'Fecha de cierre'    => $ticket['fechaCierre'] ? fechaPdf((string)$ticket['fechaCierre']) : '',
        'Sistema afectado'   => $ticket['sistema'],
        'Ambiente'           => $ticket['ambiente'],
        'Tipo de falla'      => $ticket['tipoFalla'] ?? '',
        'Módulo afectado'    => $ticket['modulo'],
        'Funcionalidad'      => $ticket['funcionalidad'] ?? '',
    ];
    $filasInfo = '';
    foreach ($info as $etiqueta => $valor) {
        if (trim((string)$valor) === '') {
            continue;
        }
        $clase = $etiqueta === 'Prioridad'
            ? ' class="prioridad prioridad-' . (['Crítica' => 'critica', 'Alta' => 'alta', 'Media' => 'media', 'Baja' => 'baja'][(string)$valor] ?? 'otra') . '"'
            : '';
        $filasInfo .= '<tr><th>' . $h($etiqueta) . '</th><td><span' . $clase . '>' . $h((string)$valor) . '</span></td></tr>';
    }
    $bloquesTexto = '<h3>Descripción</h3><div class="texto">' . $parrafo($ticket['descripcion']) . '</div>';
    if (trim($ticket['mensajeError'] ?? '') !== '') {
        $bloquesTexto .= '<h3>Mensaje de error</h3><div class="texto codigo">' . $parrafo($ticket['mensajeError']) . '</div>';
    }
    if (trim($ticket['resultadoEsperado'] ?? '') !== '') {
        $bloquesTexto .= '<h3>Qué se esperaba obtener</h3><div class="texto">' . $parrafo($ticket['resultadoEsperado']) . '</div>';
    }

    // ---- comentarios
    $filas = '';
    foreach ($datos['comentarios'] as $cm) {
        $filas .= '<tr><td class="fecha">' . $h(fechaPdf($cm['fecha'])) . '</td><td class="autor">' . $h($cm['autor'])
            . ($cm['interno'] ? '<br><span class="etiqueta-interna">Nota interna</span>' : '') . '</td>'
            . '<td>' . $parrafo($cm['texto']) . '</td></tr>';
    }
    $tablaComentarios = '<table class="lista"><thead><tr><th class="fecha">Fecha y hora</th><th class="autor">Autor</th>'
        . '<th>Comentario</th></tr></thead><tbody>' . ($filas ?: $vacio(3, 'Sin comentarios.')) . '</tbody></table>';

    // ---- asignaciones, reasignaciones y escalamientos
    $movs = [];
    foreach ($datos['asignaciones'] as $a) {
        $movs[] = [$a['fecha'], $a['movimiento'], $a['detalle'] . ($a['notas'] !== '' ? "\nObservaciones: {$a['notas']}" : ''), $a['por']];
    }
    foreach ($datos['escalamientos'] as $s) {
        $movs[] = [$s['fecha'], 'Escalamiento', 'Motivo: ' . $s['motivo'] . ($s['notas'] !== '' ? "\nObservaciones: {$s['notas']}" : ''), $s['por']];
    }
    usort($movs, static fn(array $x, array $y): int => strcmp($x[0], $y[0]));
    $filas = '';
    foreach ($movs as [$fecha, $mov, $detalle, $por]) {
        $filas .= '<tr><td class="fecha">' . $h(fechaPdf($fecha)) . '</td><td class="autor">' . $h($mov) . '</td>'
            . '<td>' . $parrafo($detalle) . '</td><td class="autor">' . $h($por) . '</td></tr>';
    }
    $tablaAsignaciones = '<table class="lista"><thead><tr><th class="fecha">Fecha y hora</th><th class="autor">Movimiento</th>'
        . '<th>Detalle</th><th class="autor">Realizado por</th></tr></thead><tbody>'
        . ($filas ?: $vacio(4, 'El ticket no ha sido asignado.')) . '</tbody></table>';

    // ---- historial de eventos (incluye los cambios de estado)
    $filas = '';
    foreach ($datos['eventos'] as $ev) {
        $filas .= '<tr><td class="fecha">' . $h(fechaPdf($ev['fecha'])) . '</td><td class="autor">' . $h($ev['evento']) . '</td>'
            . '<td>' . $parrafo($ev['detalle']) . '</td><td class="autor">' . $h($ev['autor']) . '</td></tr>';
    }
    $tablaEventos = '<table class="lista"><thead><tr><th class="fecha">Fecha y hora</th><th class="autor">Evento</th>'
        . '<th>Detalle</th><th class="autor">Realizado por</th></tr></thead><tbody>'
        . ($filas ?: $vacio(4, 'Sin eventos registrados.')) . '</tbody></table>';

    // ---- horas registradas (seguimiento)
    $filas = '';
    $totalMin = 0;
    foreach ($datos['horas'] as $a) {
        $totalMin += (int)$a['minutos'];
        $filas .= '<tr><td class="fecha">' . $h(fechaPdf($a['fechaRegistro'])) . '</td><td class="autor">' . $h($a['autor']) . '</td>'
            . '<td class="num">' . sprintf('%dh %02dm', intdiv((int)$a['minutos'], 60), (int)$a['minutos'] % 60) . '</td>'
            . '<td>' . $parrafo($a['nota'] !== '' ? $a['nota'] : '-') . '</td></tr>';
    }
    if ($filas !== '') {
        $filas .= '<tr class="total"><td colspan="2">Total</td><td class="num">'
            . sprintf('%dh %02dm', intdiv($totalMin, 60), $totalMin % 60) . '</td><td></td></tr>';
    }
    $tablaHoras = '<table class="lista"><thead><tr><th class="fecha">Fecha de registro</th><th class="autor">Consultor</th>'
        . '<th class="num">Horas</th><th>Actividad</th></tr></thead><tbody>'
        . ($filas ?: $vacio(4, 'Sin horas registradas.')) . '</tbody></table>';

    // Título + tabla. Si la tabla es corta van juntos, para que el título no quede solo al pie de una página;
    // las largas se dejan partir (el encabezado de la tabla se repite en la página siguiente).
    $seccion = static fn(string $titulo, string $tabla, int $filas): string => $filas <= 6
        ? '<div class="junto"><h2>' . $h($titulo) . '</h2>' . $tabla . '</div>'
        : '<h2>' . $h($titulo) . '</h2>' . $tabla;

    // ---- pie (se repite en cada página). En la primera versión la huella todavía no existe.
    $huella = $meta['huella'] !== null
        ? '<span class="hash">' . $h($meta['huella']) . '</span>'
        : '<span class="hash">(se calcula al generar el documento)</span>';
    $pie = '<div id="pie"><table><tr><td>'
        . 'Generado el ' . $h($meta['generado']->format('d/m/Y H:i:s')) . ' (' . $h(ZONA_HORARIA_PDF) . ') por ' . $h($meta['por'])
        . ' · ' . $h($meta['version']) . '<br>Huella de integridad SHA-256: ' . $huella
        . '</td></tr></table></div>';

    return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Historial ' . $h($ticket['folio']) . '</title>'
        . '<style>
            @page { margin: 26mm 15mm 24mm 15mm; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #1F2937; line-height: 1.35; }
            #encabezado { position: fixed; top: -19mm; left: 0; right: 0; height: 14mm; border-bottom: 2px solid #C8102E; }
            #encabezado .empresa { font-size: 13pt; font-weight: bold; color: #111827; }
            #encabezado .sub { font-size: 8pt; color: #6B7280; }
            #pie { position: fixed; bottom: -18mm; left: 0; right: 0; height: 14mm; border-top: 1px solid #D1D5DB;
                   font-size: 7pt; color: #4B5563; padding-top: 2mm; }
            #pie table { width: 82%; border-collapse: collapse; }
            #pie td { padding: 0; }
            .hash { font-family: "DejaVu Sans Mono", monospace; font-size: 7pt; color: #111827; }
            h1 { font-size: 16pt; margin: 0 0 2mm; color: #111827; }
            h2 { font-size: 11pt; margin: 6mm 0 2mm; padding-bottom: 1mm; color: #C8102E; border-bottom: 1px solid #E5E7EB; page-break-after: avoid; }
            .junto { page-break-inside: avoid; }
            h3 { font-size: 9pt; margin: 3mm 0 1mm; color: #374151; }
            .subtitulo { color: #6B7280; margin: 0 0 4mm; }
            table.info { width: 100%; border-collapse: collapse; }
            table.info th { width: 34mm; text-align: left; font-weight: normal; color: #6B7280; padding: 1.4mm 2mm; vertical-align: top;
                            border-bottom: 1px solid #F3F4F6; }
            table.info td { padding: 1.4mm 2mm; font-weight: bold; border-bottom: 1px solid #F3F4F6; }
            .texto { border: 1px solid #E5E7EB; background: #F9FAFB; padding: 2.5mm; border-radius: 1mm; }
            .codigo { font-family: "DejaVu Sans Mono", monospace; font-size: 8pt; background: #FEF2F2; border-color: #FECACA; color: #7F1D1D; }
            table.lista { width: 100%; border-collapse: collapse; }
            table.lista th { background: #1F2937; color: #FFFFFF; font-weight: bold; text-align: left; padding: 1.6mm 2mm; font-size: 8pt; }
            table.lista td { padding: 1.6mm 2mm; border-bottom: 1px solid #E5E7EB; vertical-align: top; }
            table.lista tr { page-break-inside: avoid; }
            table.lista .fecha { width: 27mm; white-space: nowrap; }
            table.lista .autor { width: 33mm; }
            table.lista .num { width: 16mm; text-align: right; white-space: nowrap; }
            table.lista tr.total td { font-weight: bold; background: #F9FAFB; }
            td.vacio { color: #9CA3AF; font-style: italic; text-align: center; }
            .etiqueta-interna { font-size: 7pt; color: #92400E; background: #FEF3C7; padding: 0.3mm 1.5mm; border-radius: 1mm; }
            .prioridad { padding: 0.3mm 2mm; border-radius: 1mm; color: #FFFFFF; background: #4B5563; }
            .prioridad-critica { background: #B91C1C; } .prioridad-alta { background: #C2410C; }
            .prioridad-media { background: #A16207; } .prioridad-baja { background: #15803D; }
          </style></head><body>'
        . '<div id="encabezado"><div class="empresa">' . $h($empresa) . '</div>'
        . '<div class="sub">Soporte · Historial del ticket ' . $h($ticket['folio']) . '</div></div>'
        . $pie
        . '<h1>Historial del ticket ' . $h($ticket['folio']) . '</h1>'
        . '<p class="subtitulo">' . $h($ticket['titulo']) . '</p>'
        . '<h2>Información del ticket</h2><table class="info">' . $filasInfo . '</table>' . $bloquesTexto
        . $seccion('Comentarios', $tablaComentarios, count($datos['comentarios']))
        . $seccion('Asignaciones y reasignaciones', $tablaAsignaciones, count($movs))
        . $seccion('Historial de cambios', $tablaEventos, count($datos['eventos']))
        . $seccion('Seguimiento: horas registradas', $tablaHoras, count($datos['horas']))
        . '</body></html>';
}

/** HTML → bytes del PDF (Dompdf). Sin acceso a internet ni a PHP dentro del documento. */
function renderizarPdf(string $html): string
{
    $autoload = __DIR__ . '/../../vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Falta la librería de PDF (Dompdf). En la carpeta de la intranet ejecuta: composer install --no-dev');
    }
    require_once $autoload;

    $opciones = new \Dompdf\Options();
    $opciones->set('isRemoteEnabled', false);   // nada se descarga de internet
    $opciones->set('isPhpEnabled', false);
    $opciones->set('isJavascriptEnabled', false);
    $opciones->set('defaultFont', 'DejaVu Sans');
    $opciones->set('chroot', realpath(__DIR__ . '/../..'));
    $opciones->set('tempDir', sys_get_temp_dir());

    $dompdf = new \Dompdf\Dompdf($opciones);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper('letter', 'portrait');
    $dompdf->render();

    // Número de página en el pie, a la derecha (se escribe en todas las páginas)
    $canvas = $dompdf->getCanvas();
    $fuente = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 112, $canvas->get_height() - 46, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fuente, 7, [0.29, 0.33, 0.39]);

    return (string)$dompdf->output();
}

/**
 * Genera el PDF final con su huella (ver el comentario del inicio del archivo).
 * $sesion = quien lo genera; $paraCliente = versión sin notas internas.
 * Devuelve ['pdf' => bytes finales, 'hash' => SHA-256 de esos bytes, 'hashContenido' => huella impresa,
 *           'nombre' => nombre del archivo, 'generado' => DateTimeImmutable, 'por' => nombre de quien lo generó].
 */
function generarHistorialPdf(mysqli $c, array $ticket, array $sesion, bool $paraCliente): array
{
    $datos = datosHistorialPdf($c, $ticket, $paraCliente);
    $generado = new DateTimeImmutable('now', new DateTimeZone(ZONA_HORARIA_PDF));
    $por = trim((string)($sesion['nombre'] ?? '')) ?: 'Usuario de la intranet';
    $meta = [
        'generado' => $generado,
        'por'      => $por,
        'version'  => $paraCliente ? 'Versión para el cliente' : 'Versión interna (incluye notas internas)',
    ];

    // 1. Primera versión, sin huella → su SHA-256 es la huella que se imprime
    $hashContenido = hash('sha256', renderizarPdf(htmlHistorialPdf($c, $ticket, $datos, $meta + ['huella' => null])));
    // 2. Versión final con la huella en el pie. 3. SHA-256 de los bytes finales (el archivo ya no se modifica)
    $pdf = renderizarPdf(htmlHistorialPdf($c, $ticket, $datos, $meta + ['huella' => $hashContenido]));

    return [
        'pdf'           => $pdf,
        'hash'          => hash('sha256', $pdf),
        'hashContenido' => $hashContenido,
        'nombre'        => 'Historial_' . preg_replace('/[^A-Za-z0-9-]/', '', $ticket['folio']) . '_' . $generado->format('Ymd-His') . '.pdf',
        'generado'      => $generado,
        'por'           => $por,
    ];
}

/**
 * Guarda la huella del PDF en huellas_pdf_tickets (sql/027). Devuelve el id de la fila.
 * Si no se puede guardar, lanza la excepción: un PDF sin su huella registrada no se entrega.
 */
function registrarHuellaPdf(
    mysqli $c, int $idTicket, array $generado, array $sesion, string $destinatarioTipo, ?string $destinatarios, string $estadoEnvio
): int {
    $esEmpleado = ($sesion['tipo'] ?? '') === 'empleado';
    $idEmpleado = $esEmpleado ? (int)$sesion['id'] : null;
    $idCliente = $esEmpleado ? null : (int)$sesion['id'];
    $tamano = strlen($generado['pdf']);
    $fecha = $generado['generado']->format('Y-m-d H:i:s');
    $por = mb_substr($generado['por'], 0, 150);

    $st = $c->prepare(
        'INSERT INTO huellas_pdf_tickets
            (id_ticket, hash_sha256, hash_contenido, nombre_archivo, tamano_bytes, fecha_generacion,
             id_empleado, id_cliente, generado_por, destinatario_tipo, destinatarios, estado_envio)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->bind_param(
        'isssisiissss',
        $idTicket, $generado['hash'], $generado['hashContenido'], $generado['nombre'], $tamano, $fecha,
        $idEmpleado, $idCliente, $por, $destinatarioTipo, $destinatarios, $estadoEnvio
    );
    $st->execute();
    return (int)$c->insert_id;
}

/**
 * A quién se le envía el historial: 'administrador' | 'cliente' | 'consultor'.
 * Devuelve [['correo' => ..., 'nombre' => ...], ...]. Si no hay a quién, error de validación con la razón.
 */
function destinatariosHistorialPdf(mysqli $c, array $ticket, string $tipo): array
{
    if ($tipo === 'administrador') {
        $lista = array_map(static fn(array $e): array => [
            'correo' => (string)$e['correo'],
            'nombre' => nombreEmpleado($e['nombre'], $e['apellido_paterno'], $e['apellido_materno']),
        ], empleadosConModulo($c, MOD_ADMIN));
        if ($lista === []) {
            throw new InvalidArgumentException('No hay administradores activos a quienes enviarlo.');
        }
        return $lista;
    }

    if ($tipo === 'cliente') {
        $st = $c->prepare(
            'SELECT cl.correo, cl.nombre_contacto, cl.estatus
             FROM tickets t INNER JOIN clientes cl ON cl.id_cliente = t.id_cliente
             WHERE t.id_ticket = ?'
        );
        $idTicket = (int)$ticket['idTicket'];
        $st->bind_param('i', $idTicket);
        $st->execute();
        $cliente = $st->get_result()->fetch_assoc();
        if (!$cliente) {
            throw new InvalidArgumentException('Este ticket es interno: no tiene un cliente a quien enviarlo.');
        }
        if (!cuentaActiva($cliente['estatus'])) {
            throw new InvalidArgumentException('La cuenta del cliente de este ticket está inactiva.');
        }
        return [['correo' => (string)$cliente['correo'], 'nombre' => (string)$cliente['nombre_contacto']]];
    }

    if ($tipo === 'consultor') {
        if ($ticket['idResponsable'] === null) {
            throw new InvalidArgumentException('El ticket todavía no tiene consultor asignado.');
        }
        $st = $c->prepare('SELECT correo, nombre, apellido_paterno, apellido_materno FROM empleados WHERE id_empleado = ?');
        $idConsultor = (int)$ticket['idResponsable'];
        $st->bind_param('i', $idConsultor);
        $st->execute();
        $e = $st->get_result()->fetch_assoc();
        if (!$e) {
            throw new InvalidArgumentException('No se encontró al consultor del ticket.');
        }
        return [['correo' => (string)$e['correo'], 'nombre' => nombreEmpleado($e['nombre'], $e['apellido_paterno'], $e['apellido_materno'])]];
    }

    throw new InvalidArgumentException('Elige a quién enviar el historial: administrador, cliente o consultor.');
}

/**
 * Envía el PDF ya generado (los mismos bytes a cada destinatario) con la cuenta de Soporte.
 * Cada envío queda en bitacora_correos_tickets (tipo 'historial_pdf'). Nunca lanza excepciones por el correo.
 * Devuelve ['exitoso' => n, 'fallido' => n, 'errores' => [correo => mensaje]].
 */
function enviarHistorialPdf(mysqli $c, array $ticket, array $generado, array $destinatarios, int $idHuella): array
{
    $resultado = ['exitoso' => 0, 'fallido' => 0, 'errores' => []];
    $folio = $ticket['folio'];
    $filas = [
        'Folio'            => $folio,
        'Asunto'           => $ticket['titulo'],
        'Cliente'          => $ticket['interno'] ? "{$ticket['empresa']} (ticket interno)" : $ticket['empresa'],
        'Estado'           => $ticket['estado'],
        'Prioridad'        => $ticket['prioridad'],
        'Archivo'          => $generado['nombre'],
        'Generado por'     => $generado['por'] . ' · ' . $generado['generado']->format('d/m/Y H:i'),
        'Huella (SHA-256)' => $generado['hashContenido'],
    ];
    $intro = 'Te enviamos el historial completo de este ticket en PDF (archivo adjunto). '
        . 'La huella SHA-256 impresa al pie de cada página permite comprobar que el documento no se modificó.';
    $asunto = "Historial del ticket {$folio}: {$ticket['titulo']}";
    $adjunto = [['nombre' => $generado['nombre'], 'tipo' => 'application/pdf', 'contenido' => $generado['pdf']]];

    foreach ($destinatarios as $d) {
        [$texto, $html] = redactarCorreoTicket(
            $c, 'historial_pdf', $d['nombre'], "Historial del ticket {$folio}", $intro, $filas, 'Abrir el ticket', enlaceTicket($c, $folio)
        );
        $r = enviarCorreoTicket(
            $c, (int)$ticket['idTicket'], $d['correo'], 'historial_pdf', "pdf:{$idHuella}", $asunto, $texto, $html, $adjunto
        );
        if ($r['estado'] === 'fallido') {
            $resultado['fallido']++;
            $resultado['errores'][$d['correo']] = (string)$r['error'];
        } else {
            $resultado['exitoso']++;
        }
    }
    return $resultado;
}
