<?php
declare(strict_types=1);

/* Utilidades compartidas por todos los archivos de php/comercial/
   responder() y leerJson() vienen de php/_comun.php (a través de _auth.php), igual que en el resto de la intranet. */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana

header('Content-Type: application/json; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * Usuario que está usando el panel Comercial: el que inició sesión en la intranet.
 * Solo entra quien tenga el módulo "Comercial" (por su rol o por un permiso propio, según la base).
 * esAdmin = tiene el módulo "Administración" (puede editar, eliminar y administrar catálogos).
 */
function usuarioComercial(mysqli $c): array
{
    $sesion = requerirModulo(MOD_COMERCIAL);
    if (($sesion['tipo'] ?? '') !== 'empleado') {
        responder(403, ['ok' => false, 'error' => 'No tienes acceso a esta sección.']);
    }

    $id = (int)$sesion['id'];
    $st = $c->prepare(
        "SELECT e.id_empleado, CONCAT(e.nombre, ' ', e.apellido_paterno) AS nombre, e.id_rol, e.estatus, r.nombre AS rol
         FROM empleados e LEFT JOIN roles r ON r.id_rol = e.id_rol
         WHERE e.id_empleado = ?"
    );
    $st->bind_param('i', $id);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    if (!$u || !cuentaActiva($u['estatus'])) {
        responder(401, ['ok' => false, 'error' => 'Tu sesión expiró. Inicia sesión de nuevo.']);
    }
    unset($u['estatus']);
    $u['id_empleado'] = (int)$u['id_empleado'];
    $u['id_rol'] = (int)$u['id_rol'];
    $u['rol'] = (string)($u['rol'] ?? 'Sin rol');
    $u['esAdmin'] = tieneModulo($sesion, MOD_ADMIN);
    return $u;
}

/* Solo el Administrador puede editar o eliminar (los usuarios comerciales agregan y consultan) */
function exigirAdmin(array $usuario): void
{
    if (!$usuario['esAdmin']) {
        responder(403, ['ok' => false, 'error' => 'No tienes permiso para realizar esta acción.']);
    }
}

function bitacora(mysqli $c, string $tabla, string $accion, int $id, string $descripcion, ?int $idUsuario): void
{
    try {
        $st = $c->prepare('INSERT INTO bitacora (tabla_afectada, id_registro, accion, descripcion, id_usuario) VALUES (?, ?, ?, ?, ?)');
        $st->bind_param('sissi', $tabla, $id, $accion, $descripcion, $idUsuario);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora: ' . $e->getMessage());
    }
    // Todo movimiento de Comercial le llega también a Administración (php/_notificaciones.php)
    avisarMovimientoBitacora($c, 'Comercial', $tabla, $descripcion);
}

/* ---------- Limpieza de datos ---------- */
function texto(array $in, string $k, int $max = 255): ?string
{
    $v = trim((string)($in[$k] ?? ''));
    if ($v === '') return null;
    return mb_substr($v, 0, $max);
}

function entero(array $in, string $k): ?int
{
    $v = trim((string)($in[$k] ?? ''));
    return ctype_digit($v) && (int)$v > 0 ? (int)$v : null;
}

function fechaValida(?string $f): bool
{
    if ($f === null) return false;
    $d = DateTime::createFromFormat('Y-m-d', $f);
    return $d && $d->format('Y-m-d') === $f;
}

/* Si escriben "empresa.com" se guarda como "https://empresa.com"; si no parece una URL, error */
function urlOpcional(?string $u): ?string
{
    if ($u === null) return null;
    if (!preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
    if (!filter_var($u, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('El sitio web no es válido.');
    }
    return mb_substr($u, 0, 500);
}
