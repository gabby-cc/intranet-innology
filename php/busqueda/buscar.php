<?php
declare(strict_types=1);

/**
 * GET /php/busqueda/buscar.php?q=texto
 * Buscador global de la barra superior: busca en TODOS los módulos a los que el usuario tiene acceso.
 *
 * Cada módulo reutiliza la misma regla de visibilidad que su propia pantalla:
 *   - Tickets        → consultarTickets()      (cliente: los suyos; consultor: asignados; Administración: todos)
 *   - Documentos     → documentosVisibles()
 *   - Noticias       → noticiasVisibles()      (solo publicadas, vigentes y dirigidas a él)
 *   - Reuniones      → consultarReuniones()    (las suyas; Administración: todas)
 *   - Usuarios       → solo Administración
 *   - RH             → solo con el módulo RH
 *   - Comercial      → solo empleados con el módulo Comercial
 *
 * Cada resultado dice a qué pantalla ir (vista) y, si aplica, qué texto poner en el filtro de esa pantalla
 * (filtro = [id del campo, valor]) para que el registro quede a la vista. Tickets y noticias se abren directo.
 */

require_once __DIR__ . '/../documentos/_documentos.php';   // incluye tickets, _auth y _comun
require_once __DIR__ . '/../noticias/_noticias.php';
require_once __DIR__ . '/../reuniones/_reuniones.php';

const MAX_POR_GRUPO = 6;

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

/** ¿Alguno de los textos contiene el término? (sin distinguir mayúsculas ni acentos) */
function coincide(string $termino, ?string ...$textos): bool
{
    foreach ($textos as $t) {
        if ($t !== null && $t !== '' && str_contains(normalizar($t), $termino)) {
            return true;
        }
    }
    return false;
}

function normalizar(string $t): string
{
    $t = mb_strtolower(trim($t), 'UTF-8');
    return strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
}

/** Patrón LIKE seguro (escapa % y _) para las búsquedas hechas directamente en SQL. */
function patronLike(string $q): string
{
    return '%' . addcslashes($q, '%_\\') . '%';
}

/** Ejecuta un SELECT con el mismo patrón LIKE repetido en cada "?" de la consulta. */
function filasLike(mysqli $c, string $sql, string $patron): array
{
    $n = substr_count($sql, '?');
    $st = $c->prepare($sql);
    $st->bind_param(str_repeat('s', $n), ...array_fill(0, $n, $patron));
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

function fechaCorta(?string $f): string
{
    if (!$f) {
        return '';
    }
    $ts = strtotime($f);
    return $ts ? date('d/m/Y', $ts) : '';
}

try {
    require_once __DIR__ . '/../conexion.php';   // define $conexion (y $usuario para MySQL: la sesión va en $sesion)
    $sesion = requerirSesion();

    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        responder(200, ['ok' => true, 'data' => ['grupos' => []]]);
    }
    $q = mb_substr($q, 0, 100);
    $termino = normalizar($q);
    $patron = patronLike($q);

    $esEmpleado = ($sesion['tipo'] ?? '') === 'empleado';
    $grupos = [];
    $agregar = static function (string $nombre, array $items) use (&$grupos): void {
        if ($items !== []) {
            $grupos[] = ['nombre' => $nombre, 'total' => count($items), 'items' => array_slice($items, 0, MAX_POR_GRUPO)];
        }
    };

    // ---------------------------------------------------------------- Tickets
    if (nivelTickets($sesion) !== null) {
        $items = [];
        foreach (consultarTickets($conexion, $sesion) as $t) {
            if (coincide($termino, $t['folio'], $t['titulo'], $t['descripcion'], $t['empresa'], $t['solicitante'], $t['responsable'], $t['modulo'])) {
                $items[] = [
                    'icono'   => 'TK',
                    'titulo'  => $t['folio'] . ' · ' . $t['titulo'],
                    'detalle' => $t['estado'] . ' · ' . $t['empresa'],
                    'vista'   => 'view-tickets',
                    'ticket'  => $t['folio'],
                ];
            }
        }
        $agregar('Tickets', $items);
    }

    // Documentos y Reuniones están en el menú Gestión de Soporte (módulo Tickets): sin él no se buscan
    $conSoporte = nivelTickets($sesion) !== null;

    // ---------------------------------------------------------------- Documentos
    $items = [];
    foreach ($conSoporte ? documentosVisibles($conexion, $sesion) : [] as $d) {
        if (coincide($termino, $d['name'], $d['folder'], $d['author'], $d['ticketId'])) {
            $items[] = [
                'icono'   => match ($d['type']) { 'excel' => 'XL', 'word' => 'DOC', 'pdf' => 'PDF', default => 'DOC' },
                'titulo'  => $d['name'],
                'detalle' => $d['folder'] . ' · ' . $d['author'],
                'vista'   => 'view-documentos',
                'filtro'  => ['filter-docs', $d['name']],
            ];
        }
    }
    $agregar('Documentos', $items);

    // ---------------------------------------------------------------- Noticias
    $items = [];
    foreach (noticiasVisibles($conexion, $sesion, null, true, 100) as $n) {
        if (coincide($termino, $n['titulo'], $n['descripcion'], strip_tags($n['contenido'] ?? ''), $n['autor'])) {
            $items[] = [
                'icono'   => 'NT',
                'titulo'  => $n['titulo'],
                'detalle' => 'Publicada el ' . fechaCorta($n['fechaPublicacion']) . ($n['autor'] !== '' ? ' · ' . $n['autor'] : ''),
                'vista'   => 'view-inicio',
                'noticia' => $n['id'],
            ];
        }
    }
    $agregar('Noticias', $items);

    // ---------------------------------------------------------------- Reuniones (Calendario)
    $items = [];
    foreach ($conSoporte ? array_reverse(consultarReuniones($conexion, $sesion)) : [] as $r) {
        $nombres = implode(' ', array_column($r['participantes'], 'nombre'));
        if (coincide($termino, $r['title'], $r['creador'], $nombres, $r['modalidad'])) {
            $items[] = [
                'icono'   => 'CAL',
                'titulo'  => $r['title'],
                'detalle' => fechaCorta($r['date']) . ' ' . $r['time'] . ' · ' . $r['estado'],
                'vista'   => 'view-calendario',
            ];
        }
    }
    $agregar('Reuniones', $items);

    // ---------------------------------------------------------------- Usuarios (solo Administración)
    if (tieneModulo($sesion, MOD_ADMIN)) {
        $items = [];
        foreach (filasLike($conexion,
            "SELECT e.nombre, e.apellido_paterno, e.apellido_materno, e.correo, e.estatus, r.nombre AS rol
             FROM empleados e LEFT JOIN roles r ON r.id_rol = e.id_rol
             WHERE CONCAT_WS(' ', e.nombre, e.apellido_paterno, e.apellido_materno) LIKE ? OR e.correo LIKE ? OR r.nombre LIKE ?
             ORDER BY e.nombre LIMIT 20", $patron) as $f) {
            $items[] = [
                'icono'   => 'US',
                'titulo'  => nombreEmpleado($f['nombre'], $f['apellido_paterno'], $f['apellido_materno']),
                'detalle' => ($f['rol'] ?? 'Sin rol') . ' · ' . $f['correo'] . (cuentaActiva($f['estatus']) ? '' : ' · Inactivo'),
                'vista'   => 'view-usuarios',
                'filtro'  => ['filter-user-text', (string)$f['correo']],
            ];
        }
        foreach (filasLike($conexion,
            'SELECT nombre_empresa, nombre_contacto, correo, estatus FROM clientes
             WHERE nombre_empresa LIKE ? OR nombre_contacto LIKE ? OR correo LIKE ?
             ORDER BY nombre_empresa LIMIT 20', $patron) as $f) {
            $items[] = [
                'icono'   => 'CL',
                'titulo'  => trim((string)$f['nombre_contacto']) . ' (' . $f['nombre_empresa'] . ')',
                'detalle' => 'Cliente · ' . $f['correo'] . (cuentaActiva($f['estatus']) ? '' : ' · Inactivo'),
                'vista'   => 'view-usuarios',
                'filtro'  => ['filter-user-text', (string)$f['correo']],
            ];
        }
        $agregar('Usuarios', $items);
    }

    // ---------------------------------------------------------------- Recursos Humanos
    if ($esEmpleado && tieneModulo($sesion, MOD_RH)) {
        $items = [];
        // Personal (sql/022): Trainees, JCF, internos y externos
        foreach (filasLike($conexion,
            "SELECT CONCAT_WS(' ', p.nombre, p.apellido_paterno, p.apellido_materno) AS nombre, ct.nombre AS tipo, p.activo,
                    COALESCE(t.estatus, j.estatus) AS estatus, COALESCE(t.carrera, j.tipo_profesion, i.tipo_profesion, x.tipo_profesion) AS detalle
             FROM personal p
             INNER JOIN cat_tipos_personal ct ON ct.id_tipo_personal = p.id_tipo_personal
             LEFT JOIN personal_trainee t ON t.id_personal = p.id_personal
             LEFT JOIN personal_jcf j ON j.id_personal = p.id_personal
             LEFT JOIN personal_interno i ON i.id_personal = p.id_personal
             LEFT JOIN personal_externo x ON x.id_personal = p.id_personal
             WHERE CONCAT_WS(' ', p.nombre, p.apellido_paterno, p.apellido_materno) LIKE ? OR t.universidad LIKE ? OR t.carrera LIKE ?
                OR t.id_checador LIKE ? OR COALESCE(j.tipo_profesion, i.tipo_profesion, x.tipo_profesion) LIKE ?
                OR COALESCE(j.tipo_experiencia, i.tipo_experiencia, x.tipo_experiencia) LIKE ?
             ORDER BY p.activo DESC, p.nombre LIMIT 20", $patron) as $f) {
            $inactivo = (int)$f['activo'] === 0;
            $items[] = [
                'icono'   => ['Trainee' => 'TR', 'JCF' => 'JC', 'Interno' => 'IN', 'Externo' => 'EX'][$f['tipo']] ?? 'PE',
                'titulo'  => $f['nombre'],
                'detalle' => implode(' · ', array_filter([$f['tipo'], $f['detalle'], $f['estatus'], $inactivo ? 'Inactivo' : null])),
                'vista'   => 'view-rh-personal',
                'filtro'  => ['filter-personal-text', $f['nombre']],
                // la tabla solo muestra activos: para un inactivo se cambia también ese filtro
                'filtroExtra' => $inactivo ? ['filter-personal-activo', 'todos'] : null,
            ];
        }
        foreach (filasLike($conexion,
            "SELECT a.fecha_entrevista, a.estatus, a.numero_filtro,
                    CONCAT_WS(' ', p.nombre, p.apellido_paterno, p.apellido_materno) AS candidato, p.activo
             FROM entrevistas_personal a
             INNER JOIN personal p ON p.id_personal = a.id_personal
             WHERE CONCAT_WS(' ', p.nombre, p.apellido_paterno, p.apellido_materno) LIKE ?
             ORDER BY a.fecha_entrevista DESC LIMIT 20", $patron) as $f) {
            $items[] = [
                'icono'   => 'EN',
                'titulo'  => 'Entrevista: ' . $f['candidato'],
                'detalle' => 'Filtro ' . (int)$f['numero_filtro'] . ' · ' . fechaCorta($f['fecha_entrevista']) . ' · ' . $f['estatus']
                             . ((int)$f['activo'] === 0 ? ' · Candidato inactivo' : ''),
                'vista'   => 'view-rh-entrevistas',
                'filtro'  => ['filter-entrevista-nombre', (string)$f['candidato']],
                'filtroExtra' => (int)$f['activo'] === 0 ? ['filter-entrevista-activo', 'todos'] : null,
            ];
        }
        foreach (filasLike($conexion,
            'SELECT nombre_plantilla, tipo_documento FROM plantillas_documento
             WHERE nombre_plantilla LIKE ? OR descripcion LIKE ? OR nombre_archivo LIKE ?
             ORDER BY nombre_plantilla LIMIT 20', $patron) as $f) {
            $items[] = [
                'icono'   => 'DOC',
                'titulo'  => $f['nombre_plantilla'],
                'detalle' => 'Plantilla de RH · ' . $f['tipo_documento'],
                'vista'   => 'view-rh-documentos',
                'filtro'  => ['filter-doc-text', (string)$f['nombre_plantilla']],
            ];
        }
        $agregar('Recursos Humanos', $items);
    }

    // ---------------------------------------------------------------- Comercial
    if ($esEmpleado && tieneModulo($sesion, MOD_COMERCIAL)) {
        $items = [];
        foreach (filasLike($conexion,
            'SELECT empresa, contacto_nombre, cargo FROM cartera_clientes
             WHERE empresa LIKE ? OR contacto_nombre LIKE ? OR numero_registro LIKE ?
             ORDER BY empresa LIMIT 20', $patron) as $f) {
            $items[] = [
                'icono'   => 'CC',
                'titulo'  => $f['empresa'],
                'detalle' => 'Cartera de Clientes' . ($f['contacto_nombre'] ? ' · ' . $f['contacto_nombre'] : ''),
                'vista'   => 'view-com-clientes',
                'filtro'  => ['filter-cliente-texto', (string)$f['empresa']],
            ];
        }
        foreach (filasLike($conexion,
            'SELECT empresa, contacto_nombre FROM cartera_alianzas
             WHERE empresa LIKE ? OR contacto_nombre LIKE ? OR numero_registro LIKE ?
             ORDER BY empresa LIMIT 20', $patron) as $f) {
            $items[] = [
                'icono'   => 'AL',
                'titulo'  => $f['empresa'],
                'detalle' => 'Cartera de Alianzas' . ($f['contacto_nombre'] ? ' · ' . $f['contacto_nombre'] : ''),
                'vista'   => 'view-com-alianzas',
                'filtro'  => ['filter-alianza-texto', (string)$f['empresa']],
            ];
        }
        foreach (filasLike($conexion,
            'SELECT r.titulo, r.fecha, r.estatus, COALESCE(cc.empresa, ca.empresa) AS empresa
             FROM reuniones_comerciales r
             LEFT JOIN cartera_clientes cc ON cc.id_cartera_cliente = r.id_cartera_cliente
             LEFT JOIN cartera_alianzas ca ON ca.id_cartera_alianza = r.id_cartera_alianza
             WHERE r.titulo LIKE ? OR cc.empresa LIKE ? OR ca.empresa LIKE ?
             ORDER BY r.fecha DESC LIMIT 20', $patron) as $f) {
            $items[] = [
                'icono'   => 'CAL',
                'titulo'  => $f['titulo'],
                'detalle' => 'Calendario comercial · ' . ($f['empresa'] ?? '') . ' · ' . fechaCorta($f['fecha']) . ' · ' . $f['estatus'],
                'vista'   => 'view-com-calendario',
                'filtro'  => ['filter-reunion-texto', (string)$f['titulo']],
            ];
        }
        foreach (filasLike($conexion,
            'SELECT d.nombre_archivo, d.tipo_documento, COALESCE(cc.empresa, ca.empresa) AS empresa
             FROM documentos_comerciales d
             LEFT JOIN cartera_clientes cc ON cc.id_cartera_cliente = d.id_cartera_cliente
             LEFT JOIN cartera_alianzas ca ON ca.id_cartera_alianza = d.id_cartera_alianza
             WHERE d.nombre_archivo LIKE ? OR d.tipo_documento LIKE ? OR cc.empresa LIKE ? OR ca.empresa LIKE ?
             ORDER BY d.fecha_carga DESC LIMIT 20', $patron) as $f) {
            $items[] = [
                'icono'   => 'DOC',
                'titulo'  => $f['nombre_archivo'],
                'detalle' => 'Documento comercial · ' . ($f['empresa'] ?? '') . ($f['tipo_documento'] ? ' · ' . $f['tipo_documento'] : ''),
                'vista'   => 'view-com-documentos',
                'filtro'  => ['filter-doc-texto', (string)$f['nombre_archivo']],
            ];
        }
        $agregar('Comercial', $items);
    }

    responder(200, ['ok' => true, 'data' => ['grupos' => $grupos]]);

} catch (Throwable $e) {
    errorInterno($e, 'busqueda/buscar.php');
}
