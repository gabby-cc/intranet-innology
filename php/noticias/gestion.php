<?php
declare(strict_types=1);

/**
 * GET /php/noticias/gestion.php
 * Pantalla "Gestión de Noticias": todas las noticias no eliminadas (borradores, programadas, publicadas y vencidas)
 * y los catálogos para elegir destinatarios (módulos activos y roles, tal como están en la base).
 * Solo para quien tenga el módulo "Noticias".
 */

require_once __DIR__ . '/_noticias.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    requerirModulo(MOD_NOTICIAS);
    require_once __DIR__ . '/../conexion.php';

    $modulos = array_map(
        static fn(array $f): array => ['id' => (int)$f['id_modulo'], 'nombre' => (string)$f['nombre']],
        $conexion->query('SELECT id_modulo, nombre FROM modulos WHERE activo = 1 ORDER BY nombre')->fetch_all(MYSQLI_ASSOC)
    );
    $roles = array_map(
        static fn(array $f): array => ['id' => (int)$f['id_rol'], 'nombre' => (string)$f['nombre']],
        $conexion->query('SELECT id_rol, nombre FROM roles ORDER BY nombre')->fetch_all(MYSQLI_ASSOC)
    );

    responder(200, ['ok' => true, 'data' => [
        'noticias' => noticiasAdministracion($conexion),
        'modulos'  => $modulos,
        'roles'    => $roles,
    ]]);
} catch (Throwable $e) {
    errorInterno($e, 'noticias/gestion.php');
}
