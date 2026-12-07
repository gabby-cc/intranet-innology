<?php
declare(strict_types=1);

/**
 * Funciones compartidas del módulo Documentos.
 *
 * Hay dos clases de documento:
 *   - los que se suben desde el módulo Documentos  → tabla documentos_intranet (id en pantalla "D-12")
 *   - los adjuntos de tickets                       → tabla adjuntos_ticket     (id en pantalla "A-5")
 *
 * Quién ve qué (se decide AQUÍ, en el servidor):
 *   - Personal (empleados): todos los del módulo Documentos + los adjuntos de los tickets que puede ver
 *     (Administración: todos los tickets; Tickets: los que tiene asignados).
 *   - Cliente: solo lo que él subió + los adjuntos de sus propios tickets.
 */

require_once __DIR__ . '/../tickets/_tickets.php';   // consultarTickets, notificaciones y almacenamiento

const CARPETAS_DOCUMENTOS = ['Proyectos', 'Manuales', 'Reportes'];

function tipoPorNombre(string $nombre): string
{
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    return match (true) {
        $ext === 'pdf'                              => 'pdf',
        in_array($ext, ['xls', 'xlsx', 'csv'], true) => 'excel',
        in_array($ext, ['doc', 'docx'], true)        => 'word',
        default                                     => 'default',
    };
}

/** Documentos visibles para el usuario, ya en el formato de la pantalla. */
function documentosVisibles(mysqli $c, array $sesion): array
{
    $esCliente = ($sesion['tipo'] ?? '') === 'cliente';
    $idUsuario = (int)$sesion['id'];
    $docs = [];

    // ---- Módulo Documentos
    $sql = 'SELECT d.id_documento, d.nombre, d.carpeta, d.nombre_archivo, d.tamano_bytes, d.fecha_carga,
                   d.id_empleado_carga, d.id_cliente_carga,
                   e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am,
                   cl.nombre_contacto AS c_nombre
            FROM documentos_intranet d
            LEFT JOIN empleados e ON e.id_empleado = d.id_empleado_carga
            LEFT JOIN clientes cl ON cl.id_cliente = d.id_cliente_carga'
         . ($esCliente ? ' WHERE d.id_cliente_carga = ' . $idUsuario : '')
         . ' ORDER BY d.fecha_carga DESC, d.id_documento DESC';
    foreach ($c->query($sql)->fetch_all(MYSQLI_ASSOC) as $f) {
        $esMio = $esCliente
            ? (int)($f['id_cliente_carga'] ?? 0) === $idUsuario
            : (int)($f['id_empleado_carga'] ?? 0) === $idUsuario;
        $docs[] = [
            'id'       => 'D-' . (int)$f['id_documento'],
            'name'     => (string)$f['nombre'],
            'archivo'  => (string)$f['nombre_archivo'],
            'folder'   => (string)$f['carpeta'],
            'author'   => autorDe($f) ?: 'Usuario',
            'fecha'    => (string)$f['fecha_carga'],
            'bytes'    => (int)($f['tamano_bytes'] ?? 0),
            'type'     => tipoPorNombre((string)$f['nombre_archivo']),
            'origin'   => $esMio ? 'Subido por ti' : 'Compartido contigo',
            'ticketId' => null,
            'url'      => 'php/documentos/descargar.php?id=' . (int)$f['id_documento'],
        ];
    }

    // ---- Adjuntos de los tickets que puede ver (consultarTickets ya filtra por cliente / consultor / admin)
    if (nivelTickets($sesion) !== null) {
        $folios = [];
        foreach (consultarTickets($c, $sesion) as $t) {
            $folios[(int)$t['idTicket']] = $t['folio'];
        }
        if (count($folios) > 0) {
            $lista = implode(',', array_map('intval', array_keys($folios)));
            $res = $c->query(
                "SELECT a.id_adjunto, a.id_ticket, a.nombre_archivo, a.tamano_bytes, a.fecha_carga,
                        a.id_empleado_carga, a.id_cliente_carga,
                        e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am,
                        cl.nombre_contacto AS c_nombre
                 FROM adjuntos_ticket a
                 LEFT JOIN empleados e ON e.id_empleado = a.id_empleado_carga
                 LEFT JOIN clientes cl ON cl.id_cliente = a.id_cliente_carga
                 WHERE a.id_ticket IN ($lista)
                 ORDER BY a.fecha_carga DESC, a.id_adjunto DESC"
            );
            foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
                $folio = $folios[(int)$f['id_ticket']];
                $docs[] = [
                    'id'       => 'A-' . (int)$f['id_adjunto'],
                    'name'     => (string)$f['nombre_archivo'],
                    'archivo'  => (string)$f['nombre_archivo'],
                    'folder'   => 'Tickets',
                    'author'   => autorDe($f) ?: 'Usuario',
                    'fecha'    => (string)$f['fecha_carga'],
                    'bytes'    => (int)($f['tamano_bytes'] ?? 0),
                    'type'     => tipoPorNombre((string)$f['nombre_archivo']),
                    'origin'   => "Adjunto en ticket {$folio}",
                    'ticketId' => $folio,
                    'url'      => 'php/tickets/adjunto.php?id=' . (int)$f['id_adjunto'],
                ];
            }
        }
    }

    usort($docs, static fn(array $a, array $b): int => strcmp($b['fecha'], $a['fecha']));
    return $docs;
}
