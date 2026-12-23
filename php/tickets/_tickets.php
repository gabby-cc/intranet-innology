<?php
declare(strict_types=1);

/**
 * Funciones compartidas por los endpoints de php/tickets/.
 *
 * Usa la estructura real de la base: tickets (descripcion_breve, id_estado_ticket, id_consultor_actual,
 * modulo_afectado...), cat_estados_ticket, cat_prioridades_ticket, cat_tipos_ticket, cat_paises,
 * comentarios_ticket (es_interno), actividades_ticket (horas_trabajadas), historial_ticket,
 * asignaciones_ticket y escalamientos_ticket.
 *
 * Quién hace qué NO se decide por nombre de rol, sino por los módulos que la base le da a cada persona
 * (ver php/_auth.php): cliente → sus tickets · Tickets → los que le asignaron · Administración → todos.
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';
require_once __DIR__ . '/../rh/_storage.php';   // guardar y leer archivos adjuntos en /storage

// Texto que se guarda cuando alguien registra horas sin escribir una nota
const NOTA_HORAS_VACIA = 'Registro de horas';

// Los dos tipos de ticket (sql/026). Cada uno pide sus propios datos (ver crear.php).
const TIPO_TICKET_TECNICO = 'Técnico';
const TIPO_TICKET_FUNCIONAL = 'Funcional';
// Ticket técnico: en qué ambiente ocurre y qué tipo de falla es
const AMBIENTES_TICKET = ['Producción', 'Pruebas'];
const TIPOS_FALLA_TICKET = [
    'Error o mensaje en pantalla',
    'El sistema no carga o no responde',
    'Lentitud',
    'Acceso, usuario o contraseña',
    'Datos incorrectos o faltantes',
    'Integración o interfaz entre sistemas',
    'Otra',
];

/** Estado de la base → texto en pantalla. Los estados finales (es_final = 1) se muestran como "Resuelto". */
function estadoEnPantalla(string $nombre, bool $esFinal): string
{
    if ($esFinal) {
        return 'Resuelto';
    }
    return match ($nombre) {
        'Abierto'                => 'En espera',     // todavía sin consultor
        'Asignado', 'En proceso' => 'En atención',
        default                  => $nombre,         // "En espera" y cualquier estado nuevo que se agregue a la base
    };
}

/** Deja un ticket de la base en el formato que usa la interfaz. */
function ticketParaFrontend(array $f): array
{
    $responsable = nombreEmpleado($f['cons_nombre'] ?? null, $f['cons_ap'] ?? null, $f['cons_am'] ?? null);
    $sinAsignar = $f['id_responsable'] === null || $responsable === '';

    return [
        'idTicket'           => (int)$f['id_ticket'],
        'folio'              => (string)$f['folio'],
        'titulo'             => (string)$f['titulo'],
        'descripcion'        => (string)$f['descripcion'],
        'estadoBD'           => (string)$f['estado'],
        'esFinal'            => (bool)$f['es_final'],
        'estado'             => estadoEnPantalla((string)$f['estado'], (bool)$f['es_final']),
        'prioridad'          => (string)$f['prioridad'],
        'tipoTicket'         => (string)$f['tipo'],
        'pais'               => (string)($f['pais'] ?? ''),
        'sistema'            => (string)($f['sistema'] ?? ''),
        'ambiente'           => (string)($f['ambiente'] ?? ''),
        'modulo'             => (string)($f['modulo'] ?? ''),
        // Técnico: tipo de falla y mensaje de error · Funcional: funcionalidad y resultado esperado (sql/026)
        'tipoFalla'          => (string)($f['tipo_falla'] ?? ''),
        'mensajeError'       => (string)($f['mensaje_error'] ?? ''),
        'funcionalidad'      => (string)($f['funcionalidad'] ?? ''),
        'resultadoEsperado'  => (string)($f['resultado_esperado'] ?? ''),
        // Quien pidió el ticket (sql/009); los tickets anteriores no lo tienen y muestran al contacto del cliente
        'solicitante'        => trim((string)($f['solicitante_nombre'] ?? '')) !== '' ? (string)$f['solicitante_nombre'] : (string)($f['nombre_contacto'] ?? ''),
        // Ticket interno (sin cliente, sql/009): la empresa es Innology
        'empresa'            => $f['nombre_empresa'] !== null ? (string)$f['nombre_empresa'] : EMPRESA_INNOLOGY,
        'interno'            => $f['nombre_empresa'] === null,
        'responsable'        => $sinAsignar ? 'Sin asignar' : $responsable,
        'idResponsable'      => $sinAsignar ? null : (int)$f['id_responsable'],
        'fechaCreacion'      => (string)$f['fecha_creacion'],
        'fechaActualizacion' => (string)$f['fecha_actualizacion'],
        'fechaCierre'        => $f['fecha_cierre'],
        'actividades'        => [],
    ];
}

/** Horas registradas de varios tickets: [idTicket => [ {autor, minutos, nota, fechaTrabajo, fechaRegistro} ]] */
function actividadesDeTickets(mysqli $c, array $ids): array
{
    if (count($ids) === 0) {
        return [];
    }
    $lista = implode(',', array_map('intval', $ids));
    $res = $c->query(
        "SELECT a.id_ticket, a.horas_trabajadas, a.descripcion, a.fecha_registro,
                e.nombre, e.apellido_paterno, e.apellido_materno
         FROM actividades_ticket a
         LEFT JOIN empleados e ON e.id_empleado = a.id_consultor
         WHERE a.id_ticket IN ($lista)
         ORDER BY a.fecha_registro, a.id_actividad_ticket"
    );

    $porTicket = [];
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
        $nota = (string)$f['descripcion'];
        $porTicket[(int)$f['id_ticket']][] = [
            'autor'         => nombreEmpleado($f['nombre'], $f['apellido_paterno'], $f['apellido_materno']),
            'minutos'       => (int)round(((float)$f['horas_trabajadas']) * 60),
            'nota'          => $nota === NOTA_HORAS_VACIA ? '' : $nota,
            'fechaTrabajo'  => substr((string)$f['fecha_registro'], 0, 10),
            'fechaRegistro' => (string)$f['fecha_registro'],
        ];
    }
    return $porTicket;
}

/**
 * Tickets que el usuario puede ver. El filtro se aplica AQUÍ, en el servidor:
 *   cliente → los que él creó · consultor (módulo Tickets) → los que le asignaron · admin (módulo Administración) → todos
 */
function consultarTickets(mysqli $c, array $usuario, ?int $idTicket = null): array
{
    $nivel = nivelTickets($usuario);
    if ($nivel === null) {
        responder(403, ['ok' => false, 'error' => 'Tu usuario no tiene acceso al módulo de tickets.']);
    }

    $where = [];
    $tipos = '';
    $params = [];
    if ($nivel === 'cliente') {
        $where[] = 't.id_cliente = ?';
        $tipos .= 'i';
        $params[] = (int)$usuario['id'];
    } elseif ($nivel === 'consultor') {
        $where[] = 't.id_consultor_actual = ?';
        $tipos .= 'i';
        $params[] = (int)$usuario['id'];
    }
    if ($idTicket !== null) {
        $where[] = 't.id_ticket = ?';
        $tipos .= 'i';
        $params[] = $idTicket;
    }

    // LEFT JOIN con clientes: los tickets internos (sql/009) no tienen cliente
    $sql = 'SELECT t.id_ticket, t.folio, t.titulo, t.descripcion_breve AS descripcion, t.sistema, t.ambiente,
                   t.modulo_afectado AS modulo, t.tipo_falla, t.mensaje_error, t.funcionalidad, t.resultado_esperado,
                   t.fecha_creacion, t.fecha_actualizacion, t.fecha_cierre,
                   e.nombre AS estado, e.es_final, p.nombre AS prioridad, tt.nombre AS tipo, pa.nombre AS pais,
                   c.nombre_empresa, c.nombre_contacto, t.solicitante_nombre,
                   emp.id_empleado AS id_responsable, emp.nombre AS cons_nombre,
                   emp.apellido_paterno AS cons_ap, emp.apellido_materno AS cons_am
            FROM tickets t
            INNER JOIN cat_estados_ticket e ON e.id_estado_ticket = t.id_estado_ticket
            INNER JOIN cat_prioridades_ticket p ON p.id_prioridad = t.id_prioridad
            INNER JOIN cat_tipos_ticket tt ON tt.id_tipo_ticket = t.id_tipo_ticket
            LEFT JOIN clientes c ON c.id_cliente = t.id_cliente
            LEFT JOIN cat_paises pa ON pa.id_pais = t.id_pais
            LEFT JOIN empleados emp ON emp.id_empleado = t.id_consultor_actual'
         . (count($where) ? ' WHERE ' . implode(' AND ', $where) : '')
         . ' ORDER BY t.fecha_actualizacion DESC, t.id_ticket DESC';

    $st = $c->prepare($sql);
    if (count($params) > 0) {
        $st->bind_param($tipos, ...$params);
    }
    $st->execute();
    $tickets = array_map('ticketParaFrontend', $st->get_result()->fetch_all(MYSQLI_ASSOC));

    // Horas: el cliente no las ve (ni con el ticket cerrado); solo el personal
    if ($nivel !== 'cliente') {
        $actividades = actividadesDeTickets($c, array_column($tickets, 'idTicket'));
        foreach ($tickets as &$t) {
            $t['actividades'] = $actividades[$t['idTicket']] ?? [];
        }
        unset($t);
    }

    return $tickets;
}

/** El ticket, si el usuario puede verlo; si no, responde 404 (no se revela si existe). */
function ticketOFalla(mysqli $c, array $usuario, int $idTicket): array
{
    $tickets = consultarTickets($c, $usuario, $idTicket);
    if (count($tickets) === 0) {
        responder(404, ['ok' => false, 'error' => 'El ticket no existe o no tienes acceso a él.']);
    }
    return $tickets[0];
}

/** Corta la petición si el usuario no tiene alguno de los niveles indicados: 'cliente' | 'consultor' | 'admin'. */
function exigirNivel(array $usuario, string ...$niveles): void
{
    if (!in_array(nivelTickets($usuario), $niveles, true)) {
        responder(403, ['ok' => false, 'error' => 'No tienes permiso para realizar esta acción.']);
    }
}

function exigirAbierto(array $ticket): void
{
    if ($ticket['esFinal']) {
        responder(409, ['ok' => false, 'error' => 'El ticket está cerrado y ya no admite cambios.']);
    }
}

/** id de un catálogo a partir del nombre que eligió el usuario. */
function idDeCatalogo(mysqli $c, string $tabla, string $columnaId, string $nombre, string $etiqueta): int
{
    $st = $c->prepare("SELECT {$columnaId} AS id FROM {$tabla} WHERE nombre = ? AND activo = 1 LIMIT 1");
    $st->bind_param('s', $nombre);
    $st->execute();
    $fila = $st->get_result()->fetch_assoc();
    if (!$fila) {
        throw new InvalidArgumentException("El valor «{$nombre}» no existe en el catálogo de {$etiqueta}.");
    }
    return (int)$fila['id'];
}

function idEstadoPorNombre(mysqli $c, string $nombre): int
{
    $st = $c->prepare('SELECT id_estado_ticket AS id FROM cat_estados_ticket WHERE nombre = ? AND activo = 1 LIMIT 1');
    $st->bind_param('s', $nombre);
    $st->execute();
    $fila = $st->get_result()->fetch_assoc();
    if (!$fila) {
        throw new RuntimeException("El estado «{$nombre}» no existe en cat_estados_ticket.");
    }
    return (int)$fila['id'];
}

/** Cambia el estado del ticket; con $cerrando también guarda la fecha de cierre. */
function cambiarEstado(mysqli $c, int $idTicket, string $nombreEstado, bool $cerrando = false): void
{
    $idEstado = idEstadoPorNombre($c, $nombreEstado);
    $st = $c->prepare(
        'UPDATE tickets SET id_estado_ticket = ?, fecha_actualizacion = NOW()'
        . ($cerrando ? ', fecha_cierre = NOW()' : '')
        . ' WHERE id_ticket = ?'
    );
    $st->bind_param('ii', $idEstado, $idTicket);
    $st->execute();
}

function tocarTicket(mysqli $c, int $idTicket): void
{
    $st = $c->prepare('UPDATE tickets SET fecha_actualizacion = NOW() WHERE id_ticket = ?');
    $st->bind_param('i', $idTicket);
    $st->execute();
}

/** Una línea en historial_ticket (quién, cuándo y qué pasó). */
function registrarHistorial(
    mysqli $c, int $idTicket, array $usuario, string $tipoEvento,
    ?string $anterior, ?string $nuevo, ?string $descripcion
): void {
    $esEmpleado = ($usuario['tipo'] ?? '') === 'empleado';
    $idEmpleado = $esEmpleado ? (int)$usuario['id'] : null;
    $idCliente = $esEmpleado ? null : (int)$usuario['id'];

    $st = $c->prepare(
        'INSERT INTO historial_ticket
            (id_ticket, id_empleado, id_cliente, tipo_evento, valor_anterior, valor_nuevo, descripcion, fecha_evento)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    $st->bind_param('iiissss', $idTicket, $idEmpleado, $idCliente, $tipoEvento, $anterior, $nuevo, $descripcion);
    $st->execute();
}

/** Empleado que puede recibir tickets (activo y con el módulo Tickets). Si no, error de validación. */
function consultorParaTicket(mysqli $c, int $idConsultor): array
{
    $fila = empleadosConModulo($c, MOD_TICKETS, $idConsultor);
    if (count($fila) === 0) {
        throw new InvalidArgumentException('Esa persona no puede atender tickets (está inactiva o no tiene acceso al módulo Tickets).');
    }
    return $fila[0];
}

/**
 * Pasa el ticket a $idConsultor. Se llama DENTRO de la transacción de quien la usa (asignar.php / escalar.php).
 * Guarda la fecha y hora de asignación y reinicia el conteo de recordatorios: desde aquí, los avisos
 * del ticket son solo para el consultor nuevo (todos salen de tickets.id_consultor_actual).
 * Devuelve el id de la fila nueva de asignaciones_ticket.
 */
function aplicarAsignacion(
    mysqli $c, array $sesion, array $ticket, int $idConsultor, string $nombreNuevo,
    ?string $observaciones, bool $porEscalamiento = false
): int {
    $idTicket = (int)$ticket['idTicket'];
    $st = $c->prepare(
        'UPDATE tickets SET id_consultor_actual = ?, fecha_asignacion = NOW(), recordatorios_enviados = 0,
                fecha_ultimo_recordatorio = NULL, fecha_actualizacion = NOW()
         WHERE id_ticket = ?'
    );
    $st->bind_param('ii', $idConsultor, $idTicket);
    $st->execute();

    $idAsignador = (int)$sesion['id'];
    $st = $c->prepare(
        'INSERT INTO asignaciones_ticket (id_ticket, id_consultor, id_asignador, fecha_asignacion, observaciones)
         VALUES (?, ?, ?, NOW(), ?)'
    );
    $st->bind_param('iiis', $idTicket, $idConsultor, $idAsignador, $observaciones);
    $st->execute();
    $idAsignacion = (int)$c->insert_id;

    // Un ticket recién abierto pasa a "Asignado"; si ya estaba en trabajo, conserva su estado
    if ($ticket['estadoBD'] === 'Abierto') {
        cambiarEstado($c, $idTicket, 'Asignado');
    }

    $anterior = $ticket['responsable'] !== 'Sin asignar' ? $ticket['responsable'] : null;
    if ($porEscalamiento) {
        $texto = $anterior === null ? "Ticket escalado a {$nombreNuevo}" : "Ticket escalado de {$anterior} a {$nombreNuevo}";
    } else {
        $texto = $anterior === null ? "Ticket asignado a {$nombreNuevo}" : "Ticket reasignado de {$anterior} a {$nombreNuevo}";
    }
    registrarHistorial($c, $idTicket, $sesion, $anterior === null ? 'asignacion' : 'reasignacion', $anterior, $nombreNuevo, $texto);
    return $idAsignacion;
}

/** Avisos de la campana después de aplicarAsignacion(): al consultor nuevo, al anterior (si había) y al cliente. */
function avisarAsignacion(mysqli $c, array $sesion, array $ticket, int $idConsultor, string $nombreNuevo): void
{
    $idTicket = (int)$ticket['idTicket'];
    $folio = $ticket['folio'];
    $actor = destinoDeSesion($sesion);
    notificar($c, [['empleado', $idConsultor]], 'ticket', 'Ticket asignado',
        "Se te asignó el ticket {$folio}: «{$ticket['titulo']}».", $idTicket, $actor);
    $idAnterior = $ticket['idResponsable'] ?? null;
    if ($idAnterior !== null && $idAnterior !== $idConsultor) {
        notificar($c, [['empleado', (int)$idAnterior]], 'ticket', 'Ticket reasignado',
            "El ticket {$folio} se reasignó a {$nombreNuevo}.", $idTicket, $actor);
    }
    $involucrados = involucradosTicket($c, $idTicket);
    if ($involucrados['cliente'] !== null) {
        notificar($c, [['cliente', $involucrados['cliente']]], 'ticket', 'Ticket en atención',
            "Tu ticket {$folio} ya tiene un consultor asignado: {$nombreNuevo}.", $idTicket);
    }
}

/** Autor de un registro: el empleado o, si no hay, el cliente. */
function autorDe(array $f, string $prefEmpleado = 'e', string $colCliente = 'c_nombre'): string
{
    $empleado = nombreEmpleado($f[$prefEmpleado . '_n'] ?? null, $f[$prefEmpleado . '_ap'] ?? null, $f[$prefEmpleado . '_am'] ?? null);
    return $empleado !== '' ? $empleado : (string)($f[$colCliente] ?? '');
}

/** Ticket + comentarios + soluciones + historial. El cliente no ve las notas internas. */
function detalleTicket(mysqli $c, array $usuario, array $ticket): array
{
    $idTicket = (int)$ticket['idTicket'];
    $esCliente = nivelTickets($usuario) === 'cliente';

    // Comentarios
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
        if ($esCliente && (int)$f['es_interno'] === 1) {
            continue;
        }
        $comentarios[] = ['autor' => autorDe($f), 'texto' => (string)$f['comentario'], 'fecha' => (string)$f['fecha_comentario']];
    }

    // Historial: los eventos "solucion" son las soluciones documentadas; el resto es el historial del ticket
    $st = $c->prepare(
        'SELECT h.tipo_evento, h.descripcion, h.fecha_evento,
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
    $soluciones = [];
    $historial = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $linea = ['autor' => autorDe($f), 'texto' => (string)$f['descripcion'], 'fecha' => (string)$f['fecha_evento']];
        if ($f['tipo_evento'] === 'solucion') {
            $soluciones[] = $linea;
        } else {
            $historial[] = $linea + ['tipo' => (string)$f['tipo_evento']];
        }
    }

    return [
        'ticket' => $ticket, 'comentarios' => $comentarios, 'soluciones' => $soluciones, 'historial' => $historial,
        'adjuntos' => adjuntosDeTicket($c, $idTicket),
    ];
}

/** Archivos adjuntos de un ticket (tabla adjuntos_ticket). */
function adjuntosDeTicket(mysqli $c, int $idTicket): array
{
    $st = $c->prepare(
        'SELECT a.id_adjunto, a.nombre_archivo, a.tamano_bytes, a.fecha_carga,
                e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am,
                cl.nombre_contacto AS c_nombre
         FROM adjuntos_ticket a
         LEFT JOIN empleados e ON e.id_empleado = a.id_empleado_carga
         LEFT JOIN clientes cl ON cl.id_cliente = a.id_cliente_carga
         WHERE a.id_ticket = ?
         ORDER BY a.fecha_carga, a.id_adjunto'
    );
    $st->bind_param('i', $idTicket);
    $st->execute();
    return array_map(static fn(array $f): array => [
        'id'     => (int)$f['id_adjunto'],
        'nombre' => (string)$f['nombre_archivo'],
        'bytes'  => (int)($f['tamano_bytes'] ?? 0),
        'autor'  => autorDe($f),
        'fecha'  => (string)$f['fecha_carga'],
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));
}

/** Estructura de las respuestas de error de validación. */
function errorValidacion(InvalidArgumentException $e): never
{
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
}
