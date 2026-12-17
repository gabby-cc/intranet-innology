<?php
declare(strict_types=1);

/**
 * Notificaciones de la intranet (tabla notificaciones_ticket, ver sql/006).
 *
 * Las crea el SERVIDOR cuando pasa algo (ticket creado, asignado, cerrado, reunión agendada, documento subido...),
 * así llegan a la persona correcta aunque esté en otra computadora.
 *
 *   estado_envio = 'pendiente'  → sin leer (aparece en la campana)
 *   estado_envio = 'enviado'    → ya la abrió (fecha_envio = cuándo)
 *
 * Un destino es ['empleado', id] o ['cliente', id].
 */

require_once __DIR__ . '/_auth.php';

/** Vista de la intranet a la que lleva cada tipo de aviso (si no se indica otra al crearlo). */
const VISTA_POR_TIPO = [
    'ticket'     => 'view-tickets',
    'reunion'    => 'view-calendario',
    'documento'  => 'view-documentos',
    'entrevista' => 'view-rh-entrevistas',
    'usuario'    => 'view-usuarios',
    'reporte'    => 'view-reportes',
    'noticia'    => 'view-noticias',
    'contrato'   => 'view-contratos',
];

/** Pantalla que corresponde a cada tabla de la bitácora (avisos de movimientos de RH y Comercial). */
const VISTA_POR_TABLA = [
    'personal'                => 'view-rh-personal',
    'entrevistas_personal'    => 'view-rh-entrevistas',
    'horas_personal'          => 'view-rh-horas',
    'asistencia_personal'     => 'view-rh-horas',
    'documentos_personal'     => 'view-rh-documentos',
    'plantillas_documento'    => 'view-rh-documentos',
    // Tablas anteriores a sql/022 (avisos que ya estaban en la bitácora)
    'trainees'                => 'view-rh-personal',
    'pjcf'                    => 'view-rh-personal',
    'agenda_entrevistas'      => 'view-rh-entrevistas',
    'registro_horas_trainee'  => 'view-rh-horas',
    'asistencia_jcf'          => 'view-rh-horas',
    'documentos_cv'           => 'view-rh-documentos',
    'cartera_clientes'        => 'view-com-clientes',
    'cartera_alianzas'        => 'view-com-alianzas',
    'comentarios_comerciales' => 'view-com-clientes',
    'reuniones_comerciales'   => 'view-com-calendario',
    'documentos_comerciales'  => 'view-com-documentos',
    'plantillas_comerciales'  => 'view-com-documentos',
];

/**
 * Personas que ya recibieron un aviso en ESTA petición ("empleado-3", "cliente-5").
 * Sirve para que el aviso general a Administración no le llegue repetido a quien ya recibió uno específico.
 */
function avisadosEnEstaPeticion(array $agregar = []): array
{
    static $lista = [];
    foreach ($agregar as $clave) {
        $lista[$clave] = true;
    }
    return $lista;
}

/** Quien hizo la acción (para no avisarle de lo que él mismo hizo). */
function destinoDeSesion(array $sesion): array
{
    return [($sesion['tipo'] ?? '') === 'cliente' ? 'cliente' : 'empleado', (int)$sesion['id']];
}

/** Todos los empleados activos con el módulo Administración. */
function destinosAdministracion(mysqli $c): array
{
    return array_map(static fn(array $f): array => ['empleado', (int)$f['id_empleado']], empleadosConModulo($c, MOD_ADMIN));
}

/**
 * Crea un aviso para cada destino (sin repetir y sin incluir a $excluir).
 * Nunca rompe la operación principal: si algo falla solo queda en el log.
 */
function notificar(
    mysqli $c, array $destinos, string $tipo, string $titulo, string $mensaje,
    ?int $idTicket = null, ?array $excluir = null, ?string $vista = null
): void {
    try {
        $vista = $vista ?? (VISTA_POR_TIPO[$tipo] ?? null);
        $titulo = mb_substr($titulo, 0, 150);
        $vistos = [];
        $st = $c->prepare(
            'INSERT INTO notificaciones_ticket
                (id_ticket, id_empleado_destino, id_cliente_destino, tipo_notificacion, titulo, mensaje, vista, estado_envio)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'pendiente\')'
        );
        foreach ($destinos as $d) {
            if (!is_array($d) || count($d) !== 2 || (int)$d[1] <= 0) {
                continue;
            }
            $clave = $d[0] . '-' . (int)$d[1];
            if (isset($vistos[$clave]) || ($excluir !== null && $excluir[0] === $d[0] && (int)$excluir[1] === (int)$d[1])) {
                continue;
            }
            $vistos[$clave] = true;
            avisadosEnEstaPeticion([$clave]);
            $idEmpleado = $d[0] === 'empleado' ? (int)$d[1] : null;
            $idCliente = $d[0] === 'cliente' ? (int)$d[1] : null;
            $st->bind_param('iiissss', $idTicket, $idEmpleado, $idCliente, $tipo, $titulo, $mensaje, $vista);
            $st->execute();
        }
    } catch (Throwable $e) {
        error_log('[Innology] Notificación no creada: ' . $e->getMessage());
    }
}

/** Cliente dueño y consultor actual de un ticket: ['cliente' => id, 'consultor' => id|null] */
function involucradosTicket(mysqli $c, int $idTicket): array
{
    $st = $c->prepare('SELECT id_cliente, id_consultor_actual FROM tickets WHERE id_ticket = ?');
    $st->bind_param('i', $idTicket);
    $st->execute();
    $f = $st->get_result()->fetch_assoc() ?: [];
    return [
        'cliente'   => isset($f['id_cliente']) ? (int)$f['id_cliente'] : null,
        'consultor' => isset($f['id_consultor_actual']) ? (int)$f['id_consultor_actual'] : null,
    ];
}

/**
 * Aviso a Administración de CUALQUIER movimiento (alta, cambio, baja...) en cualquier módulo.
 * Le llega a todos los que tienen el módulo Administración, menos a quien hizo el cambio y menos a quien
 * ya recibió en esta misma petición un aviso más específico (para no repetir).
 *
 * @param string      $modulo      Nombre que se ve en el título: "RH", "Comercial", "Tickets"...
 * @param string      $descripcion Qué pasó (el nombre de quien lo hizo se agrega solo)
 * @param string|null $vista       Pantalla a la que lleva el aviso
 */
function avisarMovimiento(
    mysqli $c, string $modulo, string $descripcion, ?string $vista = null, string $tipo = 'movimiento', ?int $idTicket = null
): void {
    try {
        $actor = usuarioActual();
        if ($actor === null) {
            return;
        }
        $yaAvisados = avisadosEnEstaPeticion();
        $destinos = array_values(array_filter(
            destinosAdministracion($c),
            static fn(array $d): bool => !isset($yaAvisados[$d[0] . '-' . $d[1]])
        ));
        if ($destinos === []) {
            return;
        }
        $quien = trim((string)($actor['nombre'] ?? '')) ?: 'Alguien';
        notificar($c, $destinos, $tipo, "Movimiento en {$modulo}", "{$quien}: {$descripcion}",
            $idTicket, destinoDeSesion($actor), $vista);
    } catch (Throwable $e) {
        error_log('[Innology] Aviso de movimiento no creado: ' . $e->getMessage());
    }
}

/** Aviso de movimiento a partir de un registro de la bitácora de RH o Comercial. */
function avisarMovimientoBitacora(mysqli $c, string $modulo, string $tabla, string $descripcion): void
{
    $tipo = $modulo === 'RH' ? 'rh' : 'comercial';
    $vista = VISTA_POR_TABLA[$tabla] ?? (str_starts_with($tabla, 'cat_') ? 'view-com-catalogos' : null);
    avisarMovimiento($c, $modulo, $descripcion, $vista, $tipo);
}

/**
 * Recordatorios de reuniones de HOY y de MAÑANA para el usuario con sesión (se generan al consultar la campana):
 *   - Reuniones del calendario de la intranet: quien la creó y los invitados.
 *   - Entrevistas de RH programadas: quienes tienen el módulo RH.
 *   - Reuniones comerciales: el responsable y quien la registró (con el módulo Comercial).
 * Cada recordatorio se crea una sola vez (columna `clave`, ver sql/007).
 */
function generarRecordatorios(mysqli $c, array $sesion): void
{
    try {
        [$tipo, $id] = destinoDeSesion($sesion);
        $hoy = date('Y-m-d');
        $manana = date('Y-m-d', strtotime('+1 day'));
        $eventos = [];   // [origen, id, fecha, hora, texto, tipo, vista]

        // 1. Reuniones del calendario de la intranet
        $condicion = $tipo === 'cliente'
            ? 'r.id_cliente_creador = ? OR EXISTS (SELECT 1 FROM reunion_participantes p WHERE p.id_reunion = r.id_reunion AND p.id_cliente = ?)'
            : 'r.id_empleado_creador = ? OR EXISTS (SELECT 1 FROM reunion_participantes p WHERE p.id_reunion = r.id_reunion AND p.id_empleado = ?)';
        $st = $c->prepare(
            "SELECT r.id_reunion AS id, r.fecha, TIME_FORMAT(r.hora, '%H:%i') AS hora, r.titulo AS texto
             FROM reuniones r
             WHERE r.estatus = 'Programada' AND r.fecha IN (?, ?) AND ({$condicion})"
        );
        $st->bind_param('ssii', $hoy, $manana, $id, $id);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
            $eventos[] = ['reu', $f['id'], $f['fecha'], $f['hora'], 'Reunión: ' . $f['texto'], 'reunion', 'view-calendario'];
        }

        if ($tipo === 'empleado' && tieneModulo($sesion, MOD_RH)) {
            // 2. Entrevistas de RH
            $res = $c->query(
                "SELECT a.id_agenda AS id, a.fecha_entrevista AS fecha, TIME_FORMAT(a.hora_entrevista, '%H:%i') AS hora,
                        CONCAT('Entrevista con ', COALESCE(CONCAT_WS(' ', p.nombre, p.apellido_paterno, p.apellido_materno), 'un candidato'),
                               ' (', ct.nombre, ', filtro ', a.numero_filtro, ')') AS texto
                 FROM entrevistas_personal a
                 INNER JOIN personal p ON p.id_personal = a.id_personal
                 INNER JOIN cat_tipos_personal ct ON ct.id_tipo_personal = p.id_tipo_personal
                 WHERE a.estatus = 'Programada' AND a.fecha_entrevista IN ('{$hoy}', '{$manana}')"
            );
            foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
                $eventos[] = ['ent', $f['id'], $f['fecha'], $f['hora'], $f['texto'], 'entrevista', 'view-rh-entrevistas'];
            }
        }

        if ($tipo === 'empleado' && tieneModulo($sesion, MOD_COMERCIAL)) {
            // 3. Reuniones comerciales
            $st = $c->prepare(
                "SELECT r.id_reunion AS id, r.fecha, TIME_FORMAT(r.hora_inicio, '%H:%i') AS hora,
                        CONCAT('Reunión comercial: ', r.titulo, ' · ', COALESCE(cc.empresa, ca.empresa, '')) AS texto
                 FROM reuniones_comerciales r
                 LEFT JOIN cartera_clientes cc ON cc.id_cartera_cliente = r.id_cartera_cliente
                 LEFT JOIN cartera_alianzas ca ON ca.id_cartera_alianza = r.id_cartera_alianza
                 WHERE r.estatus IN ('Programada', 'Reprogramada') AND r.fecha IN (?, ?)
                   AND (r.id_usuario_responsable = ? OR r.id_usuario_registro = ?)"
            );
            $st->bind_param('ssii', $hoy, $manana, $id, $id);
            $st->execute();
            foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
                $eventos[] = ['com', $f['id'], $f['fecha'], $f['hora'], $f['texto'], 'reunion', 'view-com-calendario'];
            }
        }

        if ($eventos === []) {
            return;
        }

        // INSERT IGNORE + clave única: si el recordatorio ya existe (aunque ya se haya leído) no se vuelve a crear
        $ins = $c->prepare(
            "INSERT IGNORE INTO notificaciones_ticket
                (id_empleado_destino, id_cliente_destino, tipo_notificacion, titulo, mensaje, vista, clave, estado_envio)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'pendiente')"
        );
        $idEmpleado = $tipo === 'empleado' ? $id : null;
        $idCliente = $tipo === 'cliente' ? $id : null;
        foreach ($eventos as [$origen, $idEvento, $fecha, $hora, $texto, $tipoAviso, $vista]) {
            $esHoy = $fecha === $hoy;
            $titulo = $esHoy ? 'Recordatorio: hoy' : 'Recordatorio: mañana';
            $mensaje = mb_substr($texto, 0, 400) . ($hora ? " a las {$hora}" : '') . ($esHoy ? ' (hoy)' : ' (mañana)');
            $clave = sprintf('%s%d|%s%d|%s|%s', $tipo === 'cliente' ? 'C' : 'E', $id, $origen, (int)$idEvento, $fecha, $esHoy ? 'hoy' : 'man');
            $ins->bind_param('iisssss', $idEmpleado, $idCliente, $tipoAviso, $titulo, $mensaje, $vista, $clave);
            $ins->execute();
        }
    } catch (Throwable $e) {
        error_log('[Innology] Recordatorios no generados: ' . $e->getMessage());
    }
}
