<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';

try {
    $u = usuarioComercial($conexion);
    responder(200, ['ok' => true, 'data' => [
        'id' => $u['id_empleado'], 'nombre' => $u['nombre'], 'rol' => $u['rol'], 'esAdmin' => $u['esAdmin'],
    ]]);
} catch (Throwable $e) {
    error_log('[Innology] sesion.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
