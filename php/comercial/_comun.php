<?php
declare(strict_types=1);

/* Utilidades compartidas por todos los archivos de php/comercial/ */

header('Content-Type: application/json; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function responder(int $codigo, array $payload): never
{
    http_response_code($codigo);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Usuario que está usando el panel.
 * TEMPORAL: mientras no esté conectado el inicio de sesión real (PHP + sesiones),
 * se usa el empleado 1 (Administrador). Cuando se junten los módulos, solo hay que
 * guardar $_SESSION['id_empleado'] al hacer login y esta función ya lo toma.
 */
function usuarioActual(mysqli $c): array
{
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $id = (int)($_SESSION['id_empleado'] ?? 1);

    $st = $c->prepare(
        "SELECT e.id_empleado, CONCAT(e.nombre, ' ', e.apellido_paterno) AS nombre, e.id_rol, r.nombre AS rol
         FROM empleados e JOIN roles r ON r.id_rol = e.id_rol
         WHERE e.id_empleado = ? AND e.estatus = 'activo'"
    );
    $st->bind_param('i', $id);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    if (!$u) {
        responder(401, ['ok' => false, 'error' => 'Sesión no válida.']);
    }
    $u['id_empleado'] = (int)$u['id_empleado'];
    $u['id_rol'] = (int)$u['id_rol'];
    $u['esAdmin'] = $u['id_rol'] === 1;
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

function leerJson(): array
{
    $in = json_decode(file_get_contents('php://input') ?: '[]', true);
    if (!is_array($in)) {
        responder(400, ['ok' => false, 'error' => 'Datos inválidos.']);
    }
    return $in;
}
