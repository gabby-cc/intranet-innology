<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';

/* Historial de seguimiento (comentarios) de una empresa de Clientes o de Alianzas.
   GET  ?tipo=cliente|alianza&id=N   -> lista de comentarios (del más antiguo al más reciente)
   POST {accion:'agregar', tipo, id, comentario, id_intento?, id_status_comercial?} */

const TIPOS = [
    'cliente' => ['tabla' => 'cartera_clientes', 'pk' => 'id_cartera_cliente'],
    'alianza' => ['tabla' => 'cartera_alianzas', 'pk' => 'id_cartera_alianza'],
];

try {
    $usuario = usuarioComercial($conexion);
    $metodo = $_SERVER['REQUEST_METHOD'];

    $in = $metodo === 'POST' ? leerJson() : [];
    $tipo = (string)($metodo === 'GET' ? ($_GET['tipo'] ?? '') : ($in['tipo'] ?? ''));
    if (!isset(TIPOS[$tipo])) {
        responder(400, ['ok' => false, 'error' => 'Tipo de cartera no válido.']);
    }
    $tabla = TIPOS[$tipo]['tabla'];
    $pk = TIPOS[$tipo]['pk'];

    /* ---------- LISTAR ---------- */
    if ($metodo === 'GET') {
        $id = (int)($_GET['id'] ?? 0);
        $st = $conexion->prepare(
            "SELECT m.id_comentario_comercial AS id, m.comentario, m.fecha_comentario,
                    i.nombre AS intento, CONCAT(u.nombre, ' ', u.apellido_paterno) AS usuario
             FROM comentarios_comerciales m
             LEFT JOIN cat_intentos_contacto i ON i.id_intento = m.id_intento
             LEFT JOIN empleados u ON u.id_empleado = m.id_usuario
             WHERE m.$pk = ?
             ORDER BY m.fecha_comentario ASC, m.id_comentario_comercial ASC"
        );
        $st->bind_param('i', $id);
        $st->execute();
        responder(200, ['ok' => true, 'data' => $st->get_result()->fetch_all(MYSQLI_ASSOC)]);
    }

    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }
    if (($in['accion'] ?? '') !== 'agregar') {
        responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

    $id = (int)($in['id'] ?? 0);
    $comentario = texto($in, 'comentario', 5000);
    $intento = entero($in, 'id_intento');
    $status = entero($in, 'id_status_comercial');

    if ($comentario === null) {
        throw new InvalidArgumentException('Escribe el comentario de seguimiento.');
    }
    $st = $conexion->prepare("SELECT 1 FROM $tabla WHERE $pk = ?");
    $st->bind_param('i', $id);
    $st->execute();
    if ($st->get_result()->num_rows === 0) {
        responder(404, ['ok' => false, 'error' => 'La empresa no existe.']);
    }

    $conexion->begin_transaction();
    $st = $conexion->prepare("INSERT INTO comentarios_comerciales ($pk, comentario, id_intento, id_usuario) VALUES (?, ?, ?, ?)");
    $uid = $usuario['id_empleado'];
    $st->bind_param('isii', $id, $comentario, $intento, $uid);
    $st->execute();
    $nuevo = (int)$conexion->insert_id;

    // El intento de contacto actual de la empresa es el del último comentario que lo indica
    if ($intento !== null) {
        $st = $conexion->prepare("UPDATE $tabla SET id_intento = ? WHERE $pk = ?");
        $st->bind_param('ii', $intento, $id);
        $st->execute();
    }
    // Solo el Administrador puede cambiar el estado comercial desde aquí
    if ($status !== null && $usuario['esAdmin']) {
        $st = $conexion->prepare("UPDATE $tabla SET id_status_comercial = ? WHERE $pk = ?");
        $st->bind_param('ii', $status, $id);
        $st->execute();
    }
    $conexion->commit();

    bitacora($conexion, 'comentarios_comerciales', 'INSERT', $nuevo, "Seguimiento agregado ($tipo #$id)", $uid);
    responder(201, ['ok' => true, 'data' => ['id' => $nuevo]]);

} catch (InvalidArgumentException $e) {
    if (isset($conexion)) { @$conexion->rollback(); }
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($conexion)) { @$conexion->rollback(); }
    error_log('[Innology] seguimiento.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
