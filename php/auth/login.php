<?php
declare(strict_types=1);

/**
 * POST /php/auth/login.php
 * Cuerpo (JSON): { "correo": "...", "password": "..." }
 *
 * Busca primero en `empleados` y, si no existe, en `clientes`.
 * La contraseña se verifica SOLO aquí; el navegador nunca recibe contraseñas.
 * Los módulos a los que puede entrar el empleado los decide la base de datos (ver _auth.php).
 */

require_once __DIR__ . '/../_auth.php';

const ERROR_CREDENCIALES = 'Correo o contraseña incorrectos.';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $in = leerJson();
    $correo = trim((string)($in['correo'] ?? ''));
    $claveIngresada = (string)($in['password'] ?? '');

    if ($correo === '' || $claveIngresada === '') {
        throw new InvalidArgumentException('Escribe tu correo y tu contraseña.');
    }

    /* ---------- 1. Buscar al usuario: primero empleado, luego cliente ---------- */
    $tipo = 'empleado';
    $st = $conexion->prepare('SELECT id_empleado AS id, password, estatus FROM empleados WHERE LOWER(TRIM(correo)) = LOWER(?) LIMIT 1');
    $st->bind_param('s', $correo);
    $st->execute();
    $fila = $st->get_result()->fetch_assoc();

    if (!$fila) {
        $tipo = 'cliente';
        $st = $conexion->prepare('SELECT id_cliente AS id, password, estatus FROM clientes WHERE LOWER(TRIM(correo)) = LOWER(?) LIMIT 1');
        $st->bind_param('s', $correo);
        $st->execute();
        $fila = $st->get_result()->fetch_assoc();
    }

    /* ---------- 2. Validar contraseña y estatus ---------- */
    $migrar = false;
    $formato = '';
    $claveOk = $fila ? verificarPassword($claveIngresada, (string)$fila['password'], $migrar, $formato) : false;
    if (!$fila || !$claveOk) {
        $payload = ['ok' => false, 'error' => ERROR_CREDENCIALES];
        if (defined('APP_DEBUG') && APP_DEBUG === true) {
            // Solo en desarrollo: dice cuál de las dos cosas falló (en producción no se distingue a propósito)
            $payload['detalle'] = !$fila
                ? 'No existe ningún empleado ni cliente con ese correo en la base «' . $base . '».'
                : 'El correo existe (' . $tipo . '), pero la contraseña no coincide. Formato guardado: ' . $formato . '.';
        }
        responder(401, $payload);
    }
    if (!cuentaActiva($fila['estatus'])) {
        $payload = ['ok' => false, 'error' => 'Tu cuenta está desactivada. Contacta al administrador.'];
        if (defined('APP_DEBUG') && APP_DEBUG === true) {
            $payload['detalle'] = 'El estatus guardado es «' . $fila['estatus'] . '» y el código solo acepta: ' . implode(', ', ESTATUS_ACTIVOS) . '.';
        }
        responder(403, $payload);
    }

    $id = (int)$fila['id'];

    /* ---------- 3. Pasos secundarios: si fallan, el acceso no se bloquea ---------- */
    try {
        if ($migrar && passwordCabeHash($conexion, $tipo === 'empleado' ? 'empleados' : 'clientes')) {
            $nuevoHash = password_hash($claveIngresada, PASSWORD_BCRYPT);
            $st = $conexion->prepare(
                $tipo === 'empleado'
                    ? 'UPDATE empleados SET password = ? WHERE id_empleado = ?'
                    : 'UPDATE clientes SET password = ? WHERE id_cliente = ?'
            );
            $st->bind_param('si', $nuevoHash, $id);
            $st->execute();
        }
        if ($tipo === 'empleado') {
            $st = $conexion->prepare('UPDATE empleados SET ultimo_login = NOW() WHERE id_empleado = ?');
            $st->bind_param('i', $id);
            $st->execute();
        }
    } catch (Throwable $e) {
        error_log('[Innology] login.php (paso secundario): ' . $e->getMessage());
    }

    /* ---------- 4. Armar el usuario con sus módulos (sin contraseña) ---------- */
    $usuario = cargarUsuario($conexion, $tipo, $id);
    if ($usuario === null) {
        responder(403, ['ok' => false, 'error' => 'Tu cuenta está desactivada. Contacta al administrador.']);
    }
    if ($tipo === 'empleado' && count($usuario['modulos']) === 0) {
        $payload = [
            'ok' => false,
            'error' => 'Tu rol todavía no tiene módulos asignados. Pide al administrador que te dé acceso.',
        ];
        if (defined('APP_DEBUG') && APP_DEBUG === true) {
            $payload['detalle'] = 'Rol del usuario: «' . $usuario['rol'] . '». No tiene filas en roles_modulos (ejecuta sql/005_permisos_base.sql y revisa que el nombre del rol coincida) ni permisos propios en usuario_permisos.';
        }
        responder(403, $payload);
    }

    /* ---------- 5. Abrir la sesión ---------- */
    iniciarSesion();
    session_regenerate_id(true);   // evita fijación de sesión
    $_SESSION['usuario'] = $usuario;

    if ($tipo === 'empleado') {
        bitacoraSistema($conexion, 'empleados', $id, 'LOGIN', 'Inicio de sesión', $id);
    }

    responder(200, ['ok' => true, 'data' => ['usuario' => $usuario]]);

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    errorInterno($e, 'login.php');
}
