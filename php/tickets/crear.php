<?php
declare(strict_types=1);

/**
 * POST /php/tickets/crear.php
 * Cuerpo (JSON): { titulo, descripcion, prioridad, tipoTicket, pais?, sistema?, ambiente?, modulo?,
 *                  aNombreDeCliente?, empresa?, solicitante? }   (los tres últimos solo los usa Administración)
 * Por defecto el solicitante y la empresa son los del usuario con sesión activa (columnas de sql/009).
 *
 * Lo pueden usar un cliente (el ticket queda a su nombre) o quien tenga el módulo Administración
 * (debe indicar la empresa del cliente, tal como está registrada).
 * Prioridad, tipo y país se validan contra los catálogos de la base de datos.
 * Avisa a los administradores en la campana y por correo (php/tickets/_correo_tickets.php), con un enlace al ticket.
 */

require_once __DIR__ . '/_tickets.php';
require_once __DIR__ . '/_correo_tickets.php';   // correo a los administradores

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';   // define $conexion (y $usuario = usuario de MySQL)
    $sesion = requerirSesion();
    exigirNivel($sesion, 'cliente', 'admin');

    $in = leerJson();
    $texto = static fn(string $clave): string => trim((string)($in[$clave] ?? ''));

    $titulo = $texto('titulo');
    $descripcion = $texto('descripcion');
    $sistema = $texto('sistema');
    $ambiente = $texto('ambiente');
    $modulo = $texto('modulo');

    if ($titulo === '' || mb_strlen($titulo) > 180) {
        throw new InvalidArgumentException('El asunto es obligatorio (máximo 180 caracteres).');
    }
    if ($descripcion === '' || mb_strlen($descripcion) > 5000) {
        throw new InvalidArgumentException('La descripción es obligatoria (máximo 5000 caracteres).');
    }
    if (mb_strlen($sistema) > 150 || mb_strlen($ambiente) > 100 || mb_strlen($modulo) > 150) {
        throw new InvalidArgumentException('Sistema, ambiente o módulo exceden la longitud permitida.');
    }

    $idPrioridad = idDeCatalogo($conexion, 'cat_prioridades_ticket', 'id_prioridad', $texto('prioridad'), 'prioridades');
    $idTipo = idDeCatalogo($conexion, 'cat_tipos_ticket', 'id_tipo_ticket', $texto('tipoTicket'), 'tipos de ticket');
    $idPais = $texto('pais') !== '' ? idDeCatalogo($conexion, 'cat_paises', 'id_pais', $texto('pais'), 'países') : null;
    $idEstado = idEstadoPorNombre($conexion, 'Abierto');

    /*
     * Solicitante y empresa (ver sql/009):
     *   - Cliente                      → él mismo y su empresa (no se pueden cambiar)
     *   - Admin, ticket propio         → su nombre y Innology Services; ticket interno, sin cliente (id_cliente NULL)
     *   - Admin, "a nombre de cliente" → la empresa elegida (cliente activo registrado) y quien solicitó
     *                                     (si va vacío, el contacto registrado de ese cliente)
     */
    $esClienteSesion = nivelTickets($sesion) === 'cliente';
    $aNombreDeCliente = !$esClienteSesion && !empty($in['aNombreDeCliente']);
    $idEmpleadoSolicitante = ($sesion['tipo'] ?? '') === 'empleado' ? (int)$sesion['id'] : null;   // quién lo registró
    $solicitante = trim((string)($sesion['nombre'] ?? ''));
    $idCliente = null;

    if ($esClienteSesion) {
        $idCliente = (int)$sesion['id'];
    } elseif ($aNombreDeCliente) {
        $empresa = $texto('empresa');
        if ($empresa === '') {
            throw new InvalidArgumentException('Elige la empresa del cliente.');
        }
        $st = $conexion->prepare('SELECT id_cliente, nombre_contacto FROM clientes WHERE nombre_empresa = ? AND estatus = \'activo\' ORDER BY id_cliente LIMIT 1');
        $st->bind_param('s', $empresa);
        $st->execute();
        $cliente = $st->get_result()->fetch_assoc();
        if (!$cliente) {
            throw new InvalidArgumentException("No hay un cliente activo registrado con la empresa «{$empresa}». Elígela de la lista.");
        }
        $idCliente = (int)$cliente['id_cliente'];
        $solicitante = $texto('solicitante') !== '' ? $texto('solicitante') : (string)$cliente['nombre_contacto'];
    }
    if ($solicitante === '' || mb_strlen($solicitante) > 150) {
        throw new InvalidArgumentException('Indica quién solicita el ticket (máximo 150 caracteres).');
    }

    $conexion->begin_transaction();
    try {
        // El folio (TK-0001) se arma con el id: primero se inserta con uno temporal y luego se corrige
        $folioTemporal = 'TMP-' . bin2hex(random_bytes(6));
        $st = $conexion->prepare(
            'INSERT INTO tickets
                (folio, titulo, descripcion_breve, id_cliente, solicitante_nombre, id_empleado_solicitante,
                 id_tipo_ticket, id_prioridad, id_estado_ticket, id_pais, sistema, ambiente, modulo_afectado)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->bind_param(
            'sssisiiiiisss',
            $folioTemporal, $titulo, $descripcion, $idCliente, $solicitante, $idEmpleadoSolicitante,
            $idTipo, $idPrioridad, $idEstado, $idPais, $sistema, $ambiente, $modulo
        );
        $st->execute();
        $idTicket = (int)$conexion->insert_id;

        $folio = 'TK-' . str_pad((string)$idTicket, 4, '0', STR_PAD_LEFT);
        $st = $conexion->prepare('UPDATE tickets SET folio = ? WHERE id_ticket = ?');
        $st->bind_param('si', $folio, $idTicket);
        $st->execute();

        registrarHistorial($conexion, $idTicket, $sesion, 'creacion', null, null, 'Ticket creado');
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Avisos: confirmación al cliente (si el ticket tiene cliente) y aviso a quienes administran (menos a quien lo creó)
    $actor = destinoDeSesion($sesion);
    if ($idCliente !== null) {
        notificar($conexion, [['cliente', $idCliente]], 'ticket', 'Ticket registrado',
            "Tu ticket {$folio} «{$titulo}» quedó registrado. Te avisaremos cuando un consultor lo atienda.", $idTicket);
    }
    notificar($conexion, destinosAdministracion($conexion), 'ticket', 'Nuevo ticket',
        "Se creó el ticket {$folio}: «{$titulo}». Está en espera de asignación.", $idTicket, $actor);

    $creado = consultarTickets($conexion, $sesion, $idTicket);

    // Primero se contesta (quien crea el ticket no espera) y después sale el correo a los administradores
    responderYSeguir(201, ['ok' => true, 'data' => ['ticket' => $creado[0]]]);
    try {
        correoTicketNuevo($conexion, $creado[0], $actor);
    } catch (Throwable $e) {
        error_log('[Innology] tickets/crear.php, correo a administradores: ' . $e->getMessage());
    }
    exit;

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/crear.php');
}
