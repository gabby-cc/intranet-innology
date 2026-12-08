<?php
declare(strict_types=1);

/**
 * POST /php/auth/recuperar.php   (público: se usa desde el login, sin sesión)
 * Cuerpo (JSON): { "correo": "..." }
 *
 * "¿Olvidaste tu contraseña?": NO cambia la contraseña. Registra la solicitud en `recuperacion_password`
 * y avisa a los administradores (campana de la intranet y, si hay SMTP configurado, por correo)
 * para que ellos asignen una nueva desde Usuarios. Al guardar la nueva contraseña la solicitud queda atendida.
 *
 * La respuesta es la misma exista o no el correo, para que nadie pueda averiguar qué correos están registrados.
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';
require_once __DIR__ . '/../_correo.php';

const RESPUESTA_RECUPERAR = 'Listo. Si el correo está registrado, el administrador recibirá tu solicitud y se pondrá en contacto contigo con tu nueva contraseña.';
const DIAS_VIGENCIA_SOLICITUD = DIAS_VIGENCIA_RECUPERACION;
const MAX_SOLICITUDES_POR_HORA = 30;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';   // define $conexion

    $correo = trim((string)(leerJson()['correo'] ?? ''));
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || mb_strlen($correo) > 150) {
        throw new InvalidArgumentException('Escribe un correo válido.');
    }

    // Freno contra abusos: demasiadas solicitudes en la última hora (de cualquier correo)
    $recientes = (int)$conexion->query(
        'SELECT COUNT(*) FROM recuperacion_password WHERE fecha_expiracion > NOW() + INTERVAL ' . (DIAS_VIGENCIA_SOLICITUD * 24 - 1) . ' HOUR'
    )->fetch_row()[0];
    if ($recientes >= MAX_SOLICITUDES_POR_HORA) {
        responder(429, ['ok' => false, 'error' => 'Hay demasiadas solicitudes en este momento. Intenta más tarde o contacta al administrador.']);
    }

    /* ---------- Buscar la cuenta (empleado primero, luego cliente), solo activas ---------- */
    $cuenta = null;
    foreach ([
        'empleado' => "SELECT id_empleado AS id, CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nombre, NULL AS empresa, correo, estatus
                       FROM empleados WHERE LOWER(TRIM(correo)) = LOWER(?) LIMIT 1",
        'cliente'  => 'SELECT id_cliente AS id, nombre_contacto AS nombre, nombre_empresa AS empresa, correo, estatus
                       FROM clientes WHERE LOWER(TRIM(correo)) = LOWER(?) LIMIT 1',
    ] as $tipo => $sql) {
        $st = $conexion->prepare($sql);
        $st->bind_param('s', $correo);
        $st->execute();
        $fila = $st->get_result()->fetch_assoc();
        if ($fila) {
            $cuenta = $fila + ['tipo' => $tipo];
            break;
        }
    }

    if ($cuenta === null || !cuentaActiva($cuenta['estatus'])) {
        responder(200, ['ok' => true, 'mensaje' => RESPUESTA_RECUPERAR]);
    }

    $correoCuenta = (string)$cuenta['correo'];
    $tipo = $cuenta['tipo'];

    // Si ya tiene una solicitud pendiente, no se repite el aviso (evita llenar la campana del admin)
    $st = $conexion->prepare(
        'SELECT 1 FROM recuperacion_password
         WHERE tipo_usuario = ? AND LOWER(correo) = LOWER(?) AND utilizado = 0 AND fecha_expiracion > NOW() LIMIT 1'
    );
    $st->bind_param('ss', $tipo, $correoCuenta);
    $st->execute();
    if ($st->get_result()->fetch_row()) {
        responder(200, ['ok' => true, 'mensaje' => RESPUESTA_RECUPERAR]);
    }

    /* ---------- Registrar la solicitud ---------- */
    // El token no se usa para cambiar la contraseña (eso lo hace el admin); identifica la solicitud de forma única.
    $token = hash('sha256', random_bytes(32));
    $st = $conexion->prepare(
        'INSERT INTO recuperacion_password (correo, token, fecha_expiracion, utilizado, tipo_usuario)
         VALUES (?, ?, NOW() + INTERVAL ' . DIAS_VIGENCIA_SOLICITUD . ' DAY, 0, ?)'
    );
    $st->bind_param('sss', $correoCuenta, $token, $tipo);
    $st->execute();

    $quien = trim((string)$cuenta['nombre']) . ($cuenta['empresa'] ? ' (' . $cuenta['empresa'] . ')' : '');
    bitacoraSistema(
        $conexion, $tipo === 'empleado' ? 'empleados' : 'clientes', (int)$cuenta['id'], 'OTRO',
        'Solicitó recuperar su contraseña: ' . $correoCuenta, $tipo === 'empleado' ? (int)$cuenta['id'] : null
    );

    /* ---------- Avisar a los administradores ---------- */
    $admins = empleadosConModulo($conexion, MOD_ADMIN);
    $mensaje = "{$quien} — {$correoCuenta} — olvidó su contraseña. Asígnale una nueva desde Usuarios (editar usuario) y compártesela.";
    notificar(
        $conexion,
        array_map(static fn(array $a): array => ['empleado', (int)$a['id_empleado']], $admins),
        'usuario', 'Solicitud de nueva contraseña', $mensaje, null, null, 'view-usuarios'
    );

    enviarCorreo(
        $conexion,
        array_column($admins, 'correo'),
        'Solicitud de nueva contraseña — ' . trim((string)$cuenta['nombre']),
        "Hola:\n\n"
        . "{$quien} ({$correoCuenta}) solicitó recuperar su contraseña de la intranet el " . date('d/m/Y \a \l\a\s H:i') . ".\n\n"
        . "Para atenderla, entra a la intranet > Usuarios, edita a este usuario, escribe una contraseña nueva y compártesela por un medio seguro.\n"
        . "La solicitud se marcará como atendida al guardar.\n\n"
        . "Si esta persona no reconoce la solicitud, puedes ignorarla: su contraseña actual no cambia.\n"
    );

    responder(200, ['ok' => true, 'mensaje' => RESPUESTA_RECUPERAR]);

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    errorInterno($e, 'recuperar.php');
}
