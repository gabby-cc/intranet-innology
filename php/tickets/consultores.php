<?php
declare(strict_types=1);

/**
 * GET /php/tickets/consultores.php
 * A quién se puede asignar un ticket: los empleados activos que tienen acceso al módulo Tickets
 * (por su rol o por un permiso propio). Si se crea un rol nuevo con ese módulo, aparece solo.
 * Solo para quien tiene el módulo Administración.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivel($sesion, 'admin');

    $consultores = array_map(static fn(array $f): array => [
        'id'     => (int)$f['id_empleado'],
        'nombre' => nombreEmpleado($f['nombre'], $f['apellido_paterno'], $f['apellido_materno']),
    ], empleadosConModulo($conexion, MOD_TICKETS));

    responder(200, ['ok' => true, 'data' => ['consultores' => $consultores]]);

} catch (Throwable $e) {
    errorInterno($e, 'tickets/consultores.php');
}
