<?php
declare(strict_types=1);

/**
 * GET /php/contratos/detalle.php?id=<id_contrato>
 * Datos del contrato, sus documentos, la firma (si ya se firmó) y el historial.
 * Cuando el cliente abre un contrato "Enviado", pasa a "Visto".
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $nivel = exigirNivelContratos($sesion, 'admin', 'cliente');

    $idContrato = (int)($_GET['id'] ?? 0);
    $contrato = contratoOFalla($conexion, $sesion, $idContrato);

    if ($nivel === 'cliente' && $contrato['estado'] === ESTADO_ENVIADO) {
        // Solo si sigue "Enviado" en este momento (dos pestañas abiertas no lo registran dos veces)
        $idEnviado = idEstadoContrato($conexion, ESTADO_ENVIADO);
        $idVisto = idEstadoContrato($conexion, ESTADO_VISTO);
        $st = $conexion->prepare('UPDATE contratos SET id_estado = ?, fecha_actualizacion = NOW() WHERE id_contrato = ? AND id_estado = ?');
        $st->bind_param('iii', $idVisto, $idContrato, $idEnviado);
        $st->execute();
        if ($st->affected_rows === 1) {
            registrarHistorialContrato($conexion, $idContrato, ESTADO_ENVIADO, ESTADO_VISTO, "{$sesion['nombre']} abrió el contrato.");
        }
        $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    }

    responder(200, ['ok' => true, 'data' => [
        'contrato'   => $contrato,
        'documentos' => documentosContrato($conexion, $sesion, $contrato),
        'firma'      => firmaContrato($conexion, $idContrato),
        'historial'  => historialContrato($conexion, $idContrato),
    ]]);

} catch (Throwable $e) {
    errorInterno($e, 'contratos/detalle.php');
}
