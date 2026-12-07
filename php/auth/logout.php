<?php
declare(strict_types=1);

/**
 * POST /php/auth/logout.php
 * Destruye la sesión del servidor y borra la cookie.
 */

require_once __DIR__ . '/../_auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$usuario = usuarioActual();

// Constancia en la bitácora. Si la base no responde, de todos modos se cierra la sesión.
if ($usuario !== null && ($usuario['tipo'] ?? '') === 'empleado') {
    define('SIN_SALIDA_JSON', true);
    require_once __DIR__ . '/../conexion.php';
    if (!isset($errorConexion) && isset($conexion)) {
        bitacoraSistema($conexion, 'empleados', (int)$usuario['id'], 'LOGOUT', 'Cierre de sesión', (int)$usuario['id']);
    }
}

iniciarSesion();
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $p['path'],
        'domain'   => $p['domain'],
        'secure'   => $p['secure'],
        'httponly' => $p['httponly'],
        'samesite' => 'Lax',
    ]);
}

session_destroy();

responder(200, ['ok' => true, 'data' => new stdClass()]);
