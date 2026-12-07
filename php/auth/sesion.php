<?php
declare(strict_types=1);

/**
 * GET /php/auth/sesion.php
 * Devuelve el usuario de la sesión activa, o 401 si no hay sesión.
 *
 * Cada vez que se abre la intranet se vuelve a leer al usuario de la base de datos: si cambiaron su rol o sus
 * permisos se nota al recargar, y si desactivaron su cuenta o dejó de tener módulos, la sesión se cierra.
 */

require_once __DIR__ . '/../_auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

$sesion = requerirSesion();

try {
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $usuario = cargarUsuario($conexion, (string)$sesion['tipo'], (int)$sesion['id']);

    if ($usuario === null || ($usuario['tipo'] === 'empleado' && count($usuario['modulos']) === 0)) {
        $_SESSION = [];
        session_destroy();
        responder(401, ['ok' => false, 'error' => 'Tu acceso ya no está disponible. Inicia sesión de nuevo.']);
    }

    $_SESSION['usuario'] = $usuario;
    responder(200, ['ok' => true, 'data' => ['usuario' => $usuario]]);

} catch (Throwable $e) {
    errorInterno($e, 'sesion.php');
}
