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

/** Vista de la intranet a la que lleva cada tipo de aviso. */
const VISTA_POR_TIPO = [
    'ticket'    => 'view-tickets',
    'reunion'   => 'view-calendario',
    'documento' => 'view-documentos',
];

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
    ?int $idTicket = null, ?array $excluir = null
): void {
    try {
        $vista = VISTA_POR_TIPO[$tipo] ?? null;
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
