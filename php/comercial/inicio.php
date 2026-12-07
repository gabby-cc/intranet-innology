<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';

/* Datos del tablero de Inicio: tarjetas, próximas reuniones, seguimientos recientes,
   empresas con seguimiento pendiente y notificaciones.
   Todo se calcula con la hora del servidor de base de datos (NOW()), para que coincida con las reuniones guardadas. */

const DIAS_SIN_SEGUIMIENTO = 7;                          // una empresa "requiere seguimiento" si pasan 7 días sin contacto
const ESTADOS_CERRADOS = ['Efectivo', 'No efectivo'];    // y su estado comercial aún no está cerrado
const DIAS_PROXIMAS = 7;                                 // la tarjeta "Reuniones próximas" cuenta los próximos 7 días
const MINUTOS_AVISO = 60;                                // "comienza pronto": falta una hora o menos
const HORAS_AVISOS = 48;                                 // reprogramadas, canceladas y asignadas: últimas 48 h

function escalar(mysqli $c, string $sql): int
{
    return (int)$c->query($sql)->fetch_row()[0];
}

/* "Cliente" / "Alianza" y la empresa de una reunión, usando los alias r, c y a */
const UNION_EMPRESA = "
    LEFT JOIN cartera_clientes c ON c.id_cartera_cliente = r.id_cartera_cliente
    LEFT JOIN cartera_alianzas a ON a.id_cartera_alianza = r.id_cartera_alianza";

try {
    $usuario = usuarioComercial($conexion);
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }
    $uid = $usuario['id_empleado'];
    $ahora = new DateTime((string)$conexion->query('SELECT NOW()')->fetch_row()[0]);
    $hoy = $ahora->format('Y-m-d');
    $manana = (clone $ahora)->modify('+1 day')->format('Y-m-d');

    /* ---------- Tarjetas ---------- */
    $cerrados = "'" . implode("','", ESTADOS_CERRADOS) . "'";
    $dias = DIAS_SIN_SEGUIMIENTO;
    $proximasSql = "(r.estatus IN ('Programada','Reprogramada') AND TIMESTAMP(r.fecha, COALESCE(r.hora_fin, r.hora_inicio)) >= NOW())";

    $pendientesSql = "
        SELECT t.* FROM (
            SELECT 'Cliente' AS tipo_cartera, c.id_cartera_cliente AS id, c.empresa, c.numero_registro, s.nombre AS status,
                   COALESCE((SELECT MAX(m.fecha_comentario) FROM comentarios_comerciales m WHERE m.id_cartera_cliente = c.id_cartera_cliente), c.fecha_registro) AS ultimo
            FROM cartera_clientes c LEFT JOIN cat_status_comercial s ON s.id_status_comercial = c.id_status_comercial
            UNION ALL
            SELECT 'Alianza', a.id_cartera_alianza, a.empresa, a.numero_registro, s.nombre,
                   COALESCE((SELECT MAX(m.fecha_comentario) FROM comentarios_comerciales m WHERE m.id_cartera_alianza = a.id_cartera_alianza), a.fecha_registro)
            FROM cartera_alianzas a LEFT JOIN cat_status_comercial s ON s.id_status_comercial = a.id_status_comercial
        ) t
        WHERE (t.status IS NULL OR t.status NOT IN ($cerrados)) AND DATEDIFF(CURDATE(), DATE(t.ultimo)) >= $dias
        ORDER BY t.ultimo ASC";
    $pendientes = array_map(static function (array $f): array {
        $f['id'] = (int)$f['id'];
        return $f;
    }, $conexion->query($pendientesSql)->fetch_all(MYSQLI_ASSOC));
    // días sin contacto, con la misma fecha del servidor de base de datos
    foreach ($pendientes as &$p) {
        $p['dias'] = (int)(new DateTime(substr($p['ultimo'], 0, 10)))->diff(new DateTime($hoy))->days;
    }
    unset($p);

    $resumen = [
        'clientes'      => escalar($conexion, 'SELECT COUNT(*) FROM cartera_clientes'),
        'alianzas'      => escalar($conexion, 'SELECT COUNT(*) FROM cartera_alianzas'),
        'pendientes'    => count($pendientes),
        'reuniones'     => escalar($conexion, "SELECT COUNT(*) FROM reuniones_comerciales r WHERE $proximasSql AND r.fecha <= DATE_ADD(CURDATE(), INTERVAL " . DIAS_PROXIMAS . ' DAY)'),
        'documentos'    => escalar($conexion, 'SELECT COUNT(*) FROM documentos_comerciales'),
        'dias_sin_seguimiento' => DIAS_SIN_SEGUIMIENTO,
        'dias_proximas' => DIAS_PROXIMAS,
    ];

    /* ---------- Próximas reuniones ---------- */
    $proximas = array_map(static function (array $f): array {
        $f['id'] = (int)$f['id'];
        return $f;
    }, $conexion->query(
        "SELECT r.id_reunion AS id, IF(r.id_cartera_cliente IS NOT NULL, 'Cliente', 'Alianza') AS tipo_cartera,
                COALESCE(c.empresa, a.empresa) AS empresa, r.titulo, r.fecha,
                TIME_FORMAT(r.hora_inicio, '%H:%i') AS hora_inicio, TIME_FORMAT(r.hora_fin, '%H:%i') AS hora_fin,
                r.liga_meet, r.estatus, CONCAT(e.nombre, ' ', e.apellido_paterno) AS responsable
         FROM reuniones_comerciales r " . UNION_EMPRESA . "
         JOIN empleados e ON e.id_empleado = r.id_usuario_responsable
         WHERE $proximasSql
         ORDER BY r.fecha ASC, r.hora_inicio ASC LIMIT 6"
    )->fetch_all(MYSQLI_ASSOC));

    /* ---------- Seguimientos recientes (últimos comentarios de ambas carteras) ---------- */
    $seguimientos = array_map(static function (array $f): array {
        $f['id'] = (int)$f['id'];
        return $f;
    }, $conexion->query(
        "SELECT m.id_comentario_comercial AS clave,
                IF(m.id_cartera_cliente IS NOT NULL, 'Cliente', 'Alianza') AS tipo_cartera,
                COALESCE(m.id_cartera_cliente, m.id_cartera_alianza) AS id,
                COALESCE(c.empresa, a.empresa) AS empresa, m.comentario, m.fecha_comentario,
                CONCAT(u.nombre, ' ', u.apellido_paterno) AS usuario
         FROM comentarios_comerciales m
         LEFT JOIN cartera_clientes c ON c.id_cartera_cliente = m.id_cartera_cliente
         LEFT JOIN cartera_alianzas a ON a.id_cartera_alianza = m.id_cartera_alianza
         JOIN empleados u ON u.id_empleado = m.id_usuario
         ORDER BY m.fecha_comentario DESC, m.id_comentario_comercial DESC LIMIT 6"
    )->fetch_all(MYSQLI_ASSOC));

    /* ---------- Notificaciones ----------
       El Administrador recibe las de todas las reuniones; un usuario Comercial solo las de las reuniones
       que tiene a cargo o que registró. */
    $alcance = $usuario['esAdmin'] ? '' : " AND (r.id_usuario_responsable = $uid OR r.id_usuario_registro = $uid)";
    $notif = [];

    // a) vencidas, de hoy, próximas a comenzar y de mañana
    $res = $conexion->query(
        "SELECT r.id_reunion AS id, r.titulo, r.fecha, TIME_FORMAT(r.hora_inicio, '%H:%i') AS hi, r.hora_inicio,
                TIME_FORMAT(r.hora_fin, '%H:%i') AS hf, r.hora_fin, COALESCE(c.empresa, a.empresa) AS empresa
         FROM reuniones_comerciales r " . UNION_EMPRESA . "
         WHERE r.estatus IN ('Programada','Reprogramada') AND r.fecha <= '$manana' $alcance
         ORDER BY r.fecha ASC, r.hora_inicio ASC LIMIT 40"
    );
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
        $inicio = new DateTime("{$r['fecha']} {$r['hora_inicio']}");
        $fin = new DateTime($r['fecha'] . ' ' . ($r['hora_fin'] ?? $r['hora_inicio']));
        $detalle = "{$r['titulo']} · {$r['empresa']}";
        if ($fin < $ahora) {
            $notif[] = ['clave' => "v:{$r['id']}:{$r['fecha']}", 'tipo' => 'vencida', 'orden' => 1, 'momento' => $inicio->format('Y-m-d H:i:s'), 'id_reunion' => (int)$r['id'],
                'titulo' => 'Reunión vencida: falta actualizar su estado', 'detalle' => "$detalle · {$r['fecha']} {$r['hi']}"];
        } elseif ($r['fecha'] === $hoy) {
            $segundos = $inicio->getTimestamp() - $ahora->getTimestamp();
            $faltan = (int)ceil($segundos / 60);
            if ($segundos >= 0 && $faltan <= MINUTOS_AVISO) {
                $notif[] = ['clave' => "p:{$r['id']}:{$r['fecha']}", 'tipo' => 'pronto', 'orden' => 2, 'momento' => $inicio->format('Y-m-d H:i:s'), 'id_reunion' => (int)$r['id'],
                    'titulo' => $faltan === 0 ? 'Una reunión comienza ahora' : "Una reunión comienza en $faltan min", 'detalle' => "$detalle · {$r['hi']}"];
            } else {
                $notif[] = ['clave' => "h:{$r['id']}:{$r['fecha']}", 'tipo' => 'hoy', 'orden' => 3, 'momento' => $inicio->format('Y-m-d H:i:s'), 'id_reunion' => (int)$r['id'],
                    'titulo' => "Reunión hoy a las {$r['hi']}", 'detalle' => $detalle];
            }
        } else {
            $notif[] = ['clave' => "m:{$r['id']}:{$r['fecha']}", 'tipo' => 'manana', 'orden' => 4, 'momento' => $inicio->format('Y-m-d H:i:s'), 'id_reunion' => (int)$r['id'],
                'titulo' => "Reunión programada para mañana a las {$r['hi']}", 'detalle' => $detalle];
        }
    }

    // b) reprogramadas / canceladas / asignadas a mí por otra persona (últimas 48 h, según la bitácora)
    $horas = HORAS_AVISOS;
    $res = $conexion->query(
        "SELECT b.id_bitacora, b.id_registro AS id, b.accion, b.descripcion, b.fecha_hora, b.id_usuario,
                r.titulo, r.fecha, TIME_FORMAT(r.hora_inicio, '%H:%i') AS hi, r.id_usuario_responsable,
                COALESCE(c.empresa, a.empresa) AS empresa
         FROM bitacora b
         JOIN reuniones_comerciales r ON r.id_reunion = b.id_registro " . UNION_EMPRESA . "
         WHERE b.tabla_afectada = 'reuniones_comerciales' AND b.fecha_hora >= DATE_SUB(NOW(), INTERVAL $horas HOUR)
           AND (b.descripcion LIKE 'Reunión reprogramada:%' OR b.descripcion LIKE 'Reunión cancelada:%' OR b.accion = 'INSERT')
           $alcance
         ORDER BY b.fecha_hora DESC LIMIT 40"
    );
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $b) {
        $detalle = "{$b['titulo']} · {$b['empresa']} · {$b['fecha']} {$b['hi']}";
        if ($b['accion'] === 'INSERT') {
            if ((int)$b['id_usuario_responsable'] === $uid && (int)$b['id_usuario'] !== $uid) {
                $notif[] = ['clave' => "a:{$b['id_bitacora']}", 'tipo' => 'asignada', 'orden' => 5, 'momento' => $b['fecha_hora'], 'id_reunion' => (int)$b['id'],
                    'titulo' => 'Se te asignó una reunión', 'detalle' => $detalle];
            }
        } elseif (str_starts_with($b['descripcion'], 'Reunión cancelada')) {
            $notif[] = ['clave' => "c:{$b['id_bitacora']}", 'tipo' => 'cancelada', 'orden' => 6, 'momento' => $b['fecha_hora'], 'id_reunion' => (int)$b['id'],
                'titulo' => 'Reunión cancelada', 'detalle' => $detalle];
        } else {
            $notif[] = ['clave' => "r:{$b['id_bitacora']}", 'tipo' => 'reprogramada', 'orden' => 5, 'momento' => $b['fecha_hora'], 'id_reunion' => (int)$b['id'],
                'titulo' => 'Reunión reprogramada', 'detalle' => $detalle];
        }
    }
    usort($notif, static fn (array $x, array $y): int => [$x['orden'], $x['momento']] <=> [$y['orden'], $y['momento']]);

    responder(200, ['ok' => true, 'data' => [
        'resumen' => $resumen,
        'proximas' => $proximas,
        'seguimientos' => $seguimientos,
        'pendientes' => $pendientes,
        'notificaciones' => array_slice($notif, 0, 30),
    ]]);

} catch (Throwable $e) {
    error_log('[Innology] inicio.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
