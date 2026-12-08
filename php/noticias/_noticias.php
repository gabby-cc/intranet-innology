<?php
declare(strict_types=1);

/**
 * Noticias del Inicio (tablas de sql/008_noticias.sql).
 *
 * QUIÉN LAS VE (solo publicadas, no eliminadas y vigentes: fecha_publicacion <= ahora <= fecha_expiracion):
 *   - es_general = 1                → todos (empleados y clientes)
 *   - es_general = 0                → empleados que tengan ALGUNO de los módulos de noticia_modulos
 *                                      o ALGUNO de los roles de noticia_roles
 *   Se usa EXISTS, así una noticia que coincide con varios módulos/roles del usuario aparece una sola vez.
 *   Los clientes solo ven las generales (no tienen rol y su acceso a Tickets es como solicitantes).
 *
 * QUIÉN LAS ADMINISTRA: quien tenga el módulo "Noticias" (roles_modulos / usuario_permisos), ver requerirModulo(MOD_NOTICIAS).
 */

require_once __DIR__ . '/../_notificaciones.php';   // incluye _auth.php y _comun.php
require_once __DIR__ . '/../rh/_storage.php';       // guardarArchivo(), enviarArchivo(), borrarArchivo()

const NOTICIA_EXT_IMAGEN = ['png', 'jpg', 'jpeg'];
const NOTICIA_MAX_IMAGEN = 5 * 1024 * 1024;   // 5 MB

/** Condición SQL de "se puede mostrar en el Inicio" (sin el filtro de destinatarios). */
const SQL_NOTICIA_VIGENTE = "n.eliminada = 0 AND n.estatus = 'publicada' AND n.fecha_publicacion <= NOW()
                             AND (n.fecha_expiracion IS NULL OR n.fecha_expiracion >= NOW())";

/**
 * Condición SQL de destinatarios para el usuario con sesión. Devuelve [sql, tipos, parámetros].
 * Los módulos se toman de la sesión, que sesion.php vuelve a leer de la base en cada carga de la intranet.
 */
function condicionDestinatarios(array $sesion): array
{
    if (($sesion['tipo'] ?? '') !== 'empleado') {
        return ['n.es_general = 1', '', []];
    }
    $sql = 'n.es_general = 1';
    $tipos = '';
    $params = [];

    $modulos = array_values(array_filter(array_map('strval', $sesion['modulos'] ?? [])));
    if ($modulos !== []) {
        $marcas = implode(', ', array_fill(0, count($modulos), '?'));
        $sql .= " OR EXISTS (SELECT 1 FROM noticia_modulos nm INNER JOIN modulos m ON m.id_modulo = nm.id_modulo
                             WHERE nm.id_noticia = n.id_noticia AND m.nombre IN ({$marcas}))";
        $tipos .= str_repeat('s', count($modulos));
        array_push($params, ...$modulos);
    }
    if (!empty($sesion['id_rol'])) {
        $sql .= ' OR EXISTS (SELECT 1 FROM noticia_roles nr WHERE nr.id_noticia = n.id_noticia AND nr.id_rol = ?)';
        $tipos .= 'i';
        $params[] = (int)$sesion['id_rol'];
    }
    return ["({$sql})", $tipos, $params];
}

/** Destinatarios de varias noticias: [id => ['general' => bool, 'modulos' => [...], 'roles' => [...]]] */
function destinatariosDeNoticias(mysqli $c, array $filas): array
{
    $dest = [];
    foreach ($filas as $f) {
        $dest[(int)$f['id_noticia']] = ['general' => (int)$f['es_general'] === 1, 'modulos' => [], 'roles' => []];
    }
    if ($dest === []) {
        return [];
    }
    $ids = implode(',', array_map('intval', array_keys($dest)));   // enteros: seguros para el IN
    foreach ($c->query("SELECT nm.id_noticia, m.id_modulo, m.nombre FROM noticia_modulos nm
                        INNER JOIN modulos m ON m.id_modulo = nm.id_modulo
                        WHERE nm.id_noticia IN ({$ids}) ORDER BY m.nombre")->fetch_all(MYSQLI_ASSOC) as $m) {
        $dest[(int)$m['id_noticia']]['modulos'][] = ['id' => (int)$m['id_modulo'], 'nombre' => (string)$m['nombre']];
    }
    foreach ($c->query("SELECT nr.id_noticia, r.id_rol, r.nombre FROM noticia_roles nr
                        INNER JOIN roles r ON r.id_rol = nr.id_rol
                        WHERE nr.id_noticia IN ({$ids}) ORDER BY r.nombre")->fetch_all(MYSQLI_ASSOC) as $r) {
        $dest[(int)$r['id_noticia']]['roles'][] = ['id' => (int)$r['id_rol'], 'nombre' => (string)$r['nombre']];
    }
    return $dest;
}

/** Texto corto de los destinatarios: "General" o "RH, Tickets · Rol: Administrador" */
function etiquetaDestinatarios(array $d): string
{
    if ($d['general']) {
        return 'General';
    }
    $partes = [];
    if ($d['modulos'] !== []) {
        $partes[] = implode(', ', array_column($d['modulos'], 'nombre'));
    }
    if ($d['roles'] !== []) {
        $partes[] = 'Rol: ' . implode(', ', array_column($d['roles'], 'nombre'));
    }
    return implode(' · ', $partes) ?: 'Sin destinatarios';
}

/** Estado que ve el administrador: borrador | programada | publicada | vencida */
function estadoNoticia(array $f): string
{
    if ($f['estatus'] !== 'publicada') {
        return 'borrador';
    }
    $ahora = date('Y-m-d H:i:s');
    if ($f['fecha_publicacion'] > $ahora) {
        return 'programada';
    }
    if ($f['fecha_expiracion'] !== null && $f['fecha_expiracion'] < $ahora) {
        return 'vencida';
    }
    return 'publicada';
}

function urlImagenNoticia(array $f): ?string
{
    if (empty($f['imagen_ruta'])) {
        return null;
    }
    // ?v= cambia cuando se edita la noticia, así el navegador no muestra una imagen vieja
    return 'php/noticias/imagen.php?id=' . (int)$f['id_noticia'] . '&v=' . rawurlencode((string)($f['fecha_actualizacion'] ?? $f['fecha_registro']));
}

const SQL_NOTICIA_CAMPOS = "n.id_noticia, n.titulo, n.descripcion, n.contenido, n.imagen_ruta, n.imagen_nombre,
       n.fecha_publicacion, n.fecha_expiracion, n.estatus, n.es_general, n.fecha_registro, n.fecha_actualizacion,
       TRIM(CONCAT(COALESCE(e.nombre, ''), ' ', COALESCE(e.apellido_paterno, ''))) AS autor";

/**
 * Noticias que el usuario con sesión puede ver en el Inicio, de la más reciente a la más antigua.
 * Con $id devuelve solo esa (o [] si no le corresponde). $conContenido incluye el texto completo.
 */
function noticiasVisibles(mysqli $c, array $sesion, ?int $id = null, bool $conContenido = false, int $limite = 30): array
{
    [$condicion, $tipos, $params] = condicionDestinatarios($sesion);
    [$tipoLector, $idLector] = destinoDeSesion($sesion);
    $lector = ($tipoLector === 'cliente' ? 'C' : 'E') . $idLector;

    $sql = 'SELECT ' . SQL_NOTICIA_CAMPOS . ",
                   EXISTS (SELECT 1 FROM noticia_lecturas l WHERE l.id_noticia = n.id_noticia AND l.lector = ?) AS leida
            FROM noticias n
            LEFT JOIN empleados e ON e.id_empleado = n.id_empleado_autor
            WHERE " . SQL_NOTICIA_VIGENTE . " AND {$condicion}";
    $tipos = 's' . $tipos;
    array_unshift($params, $lector);
    if ($id !== null) {
        $sql .= ' AND n.id_noticia = ?';
        $tipos .= 'i';
        $params[] = $id;
    }
    $sql .= ' ORDER BY n.fecha_publicacion DESC, n.id_noticia DESC LIMIT ' . max(1, min(100, $limite));

    $st = $c->prepare($sql);
    $st->bind_param($tipos, ...$params);
    $st->execute();
    $filas = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $dest = destinatariosDeNoticias($c, $filas);

    return array_map(static function (array $f) use ($dest, $conContenido): array {
        $d = $dest[(int)$f['id_noticia']];
        $n = [
            'id'               => (int)$f['id_noticia'],
            'titulo'           => (string)$f['titulo'],
            'descripcion'      => (string)$f['descripcion'],
            'imagen'           => urlImagenNoticia($f),
            'fechaPublicacion' => (string)$f['fecha_publicacion'],
            'autor'            => (string)$f['autor'],
            'destinatarios'    => etiquetaDestinatarios($d),
            'leida'            => (bool)$f['leida'],
        ];
        if ($conContenido) {
            $n['contenido'] = (string)$f['contenido'];
        }
        return $n;
    }, $filas);
}

/** Todas las noticias no eliminadas, para la pantalla de administración (con $id: solo esa). */
function noticiasAdministracion(mysqli $c, ?int $id = null): array
{
    $sql = 'SELECT ' . SQL_NOTICIA_CAMPOS . ',
                   (SELECT COUNT(*) FROM noticia_lecturas l WHERE l.id_noticia = n.id_noticia) AS lecturas
            FROM noticias n
            LEFT JOIN empleados e ON e.id_empleado = n.id_empleado_autor
            WHERE n.eliminada = 0' . ($id !== null ? ' AND n.id_noticia = ' . (int)$id : '') . '
            ORDER BY n.fecha_publicacion DESC, n.id_noticia DESC';
    $filas = $c->query($sql)->fetch_all(MYSQLI_ASSOC);
    $dest = destinatariosDeNoticias($c, $filas);

    return array_map(static function (array $f) use ($dest): array {
        $d = $dest[(int)$f['id_noticia']];
        return [
            'id'               => (int)$f['id_noticia'],
            'titulo'           => (string)$f['titulo'],
            'descripcion'      => (string)$f['descripcion'],
            'contenido'        => (string)$f['contenido'],
            'imagen'           => urlImagenNoticia($f),
            'imagenNombre'     => (string)($f['imagen_nombre'] ?? ''),
            'fechaPublicacion' => (string)$f['fecha_publicacion'],
            'fechaExpiracion'  => $f['fecha_expiracion'] !== null ? (string)$f['fecha_expiracion'] : null,
            'estatus'          => (string)$f['estatus'],
            'estado'           => estadoNoticia($f),
            'esGeneral'        => $d['general'],
            'modulos'          => $d['modulos'],
            'roles'            => $d['roles'],
            'destinatarios'    => etiquetaDestinatarios($d),
            'autor'            => (string)$f['autor'],
            'lecturas'         => (int)$f['lecturas'],
            'fechaActualizacion' => (string)($f['fecha_actualizacion'] ?? $f['fecha_registro']),
        ];
    }, $filas);
}

/** "2026-12-08T09:30" o "2026-12-08 09:30[:00]" → "2026-12-08 09:30:00" (o null si no es válida). */
function fechaHoraNoticia(?string $valor): ?string
{
    $valor = trim(str_replace('T', ' ', (string)$valor));
    if ($valor === '') {
        return null;
    }
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $formato) {
        $d = DateTime::createFromFormat('!' . $formato, $valor);
        if ($d && $d->format($formato) === $valor) {
            return $d->format('Y-m-d H:i:s');
        }
    }
    return null;
}

/** Ids enteros positivos y únicos de una lista que llega del formulario. */
function idsDeLista(mixed $valor): array
{
    if (!is_array($valor)) {
        $valor = $valor === null || $valor === '' ? [] : explode(',', (string)$valor);
    }
    return array_values(array_unique(array_filter(array_map('intval', $valor), static fn(int $n): bool => $n > 0)));
}

/** De una lista de ids deja solo los que existen en la tabla indicada (modulos activos / roles). */
function idsExistentes(mysqli $c, string $tabla, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $lista = implode(',', array_map('intval', $ids));
    $sql = $tabla === 'modulos'
        ? "SELECT id_modulo AS id FROM modulos WHERE activo = 1 AND id_modulo IN ({$lista})"
        : "SELECT id_rol AS id FROM roles WHERE id_rol IN ({$lista})";
    return array_map('intval', array_column($c->query($sql)->fetch_all(MYSQLI_ASSOC), 'id'));
}
