<?php
declare(strict_types=1);

/**
 * POST /php/usuarios/estado.php  (módulo Administración; con el módulo Contratos, solo clientes)
 * Cuerpo (JSON): { id }   → activa al usuario si estaba inactivo, o lo desactiva si estaba activo.
 */

require_once __DIR__ . '/_usuarios.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    // Administración activa/desactiva a todos; el módulo Contratos solo a los clientes (Contratos → Clientes)
    $sesion = requerirModulo(MOD_ADMIN, MOD_CONTRATOS);

    $in = leerJson();
    [$tipo, $idReg] = parsearIdUsuario(trim((string)($in['id'] ?? '')));
    if ($tipo !== 'cliente' && !tieneModulo($sesion, MOD_ADMIN)) {
        responder(403, ['ok' => false, 'error' => 'No tienes acceso a esta sección.']);
    }

    $tabla = $tipo === 'empleado' ? 'empleados' : 'clientes';
    $pk = $tipo === 'empleado' ? 'id_empleado' : 'id_cliente';

    $st = $conexion->prepare("SELECT estatus, correo FROM {$tabla} WHERE {$pk} = ?");
    $st->bind_param('i', $idReg);
    $st->execute();
    $actual = $st->get_result()->fetch_assoc();
    if (!$actual) {
        throw new InvalidArgumentException('El usuario ya no existe.');
    }

    $estabaActivo = cuentaActiva($actual['estatus']);
    if ($estabaActivo && $tipo === 'empleado') {
        if ($idReg === (int)$sesion['id']) {
            throw new InvalidArgumentException('No puedes desactivar tu propia cuenta.');
        }
        exigirQueQuedeAdmin($conexion, $idReg);
    }

    $nuevo = $estabaActivo ? 'inactivo' : 'activo';
    $st = $conexion->prepare("UPDATE {$tabla} SET estatus = ?, fecha_actualizacion = NOW() WHERE {$pk} = ?");
    $st->bind_param('si', $nuevo, $idReg);
    $st->execute();

    bitacoraSistema($conexion, $tabla, $idReg, 'UPDATE', ($estabaActivo ? 'Usuario desactivado: ' : 'Usuario activado: ') . $actual['correo'], (int)$sesion['id']);

    avisarMovimiento($conexion, 'Usuarios', ($estabaActivo ? 'Desactivó al usuario ' : 'Activó al usuario ') . $actual['correo'] . '.', 'view-usuarios', 'usuario');

    responder(200, ['ok' => true, 'data' => ['usuario' => consultarUsuarios($conexion, true, $tipo, $idReg)[0]]]);

} catch (InvalidArgumentException $e) {
    errorValidacionUsuarios($e);
} catch (Throwable $e) {
    errorInterno($e, 'usuarios/estado.php');
}
