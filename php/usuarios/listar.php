<?php
declare(strict_types=1);

/**
 * GET /php/usuarios/listar.php
 *
 *  - Con el módulo Administración: todos los usuarios (activos e inactivos) con sus datos completos, más los
 *    catálogos que necesita el formulario (roles con sus módulos, países, perfiles y módulos del ERP).
 *  - Cualquier otro usuario: solo un directorio de cuentas activas (nombre, correo y rol), para elegir
 *    participantes de una reunión. Un cliente solo ve al personal, no a otros clientes.
 */

require_once __DIR__ . '/_usuarios.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    if (!tieneModulo($sesion, MOD_ADMIN)) {
        $soloPersonal = $sesion['tipo'] === 'cliente' ? 'empleado' : null;
        responder(200, ['ok' => true, 'data' => ['usuarios' => consultarUsuarios($conexion, false, $soloPersonal)]]);
    }

    // Roles de la base con los módulos que cada uno concede
    $roles = [];
    foreach ($conexion->query('SELECT id_rol, nombre, descripcion FROM roles ORDER BY nombre')->fetch_all(MYSQLI_ASSOC) as $r) {
        $roles[(int)$r['id_rol']] = [
            'id' => (int)$r['id_rol'], 'nombre' => (string)$r['nombre'], 'descripcion' => (string)($r['descripcion'] ?? ''), 'modulos' => [],
        ];
    }
    foreach ($conexion->query(
        'SELECT rm.id_rol, m.nombre FROM roles_modulos rm INNER JOIN modulos m ON m.id_modulo = rm.id_modulo
         WHERE m.activo = 1 ORDER BY m.nombre'
    )->fetch_all(MYSQLI_ASSOC) as $f) {
        if (isset($roles[(int)$f['id_rol']])) {
            $roles[(int)$f['id_rol']]['modulos'][] = $f['nombre'];
        }
    }

    responder(200, ['ok' => true, 'data' => [
        'usuarios'   => consultarUsuarios($conexion, true),
        'roles'      => array_values($roles),
        'rolCliente' => ROL_CLIENTE,
        'modulosIntranet' => array_values(modulosIntranet($conexion)),
        'paises'     => array_column($conexion->query('SELECT nombre FROM cat_paises WHERE activo = 1 ORDER BY nombre')->fetch_all(MYSQLI_ASSOC), 'nombre'),
        'perfiles'   => PERFILES_CONSULTOR,
        'modulosErp' => MODULOS_ERP,
    ]]);

} catch (Throwable $e) {
    errorInterno($e, 'usuarios/listar.php');
}
