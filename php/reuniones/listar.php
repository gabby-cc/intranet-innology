<?php
declare(strict_types=1);

/**
 * GET /php/reuniones/listar.php
 * Reuniones que el usuario puede ver (Administración: todas; los demás: las suyas y a las que lo invitaron).
 */

require_once __DIR__ . '/_reuniones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    responder(200, ['ok' => true, 'data' => ['reuniones' => consultarReuniones($conexion, $sesion), 'direccion' => direccionEmpresa($conexion) ?? '']]);
} catch (Throwable $e) {
    errorInterno($e, 'reuniones/listar.php');
}
