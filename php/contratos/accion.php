<?php
declare(strict_types=1);

/**
 * POST /php/contratos/accion.php   (JSON, solo el módulo Contratos)
 *   { id, accion: 'enviar' }              Borrador → Enviado: el cliente ya lo ve y puede firmarlo (aviso + correo)
 *   { id, accion: 'reenviar' }            vuelve a mandar el correo al cliente (Enviado o Visto)
 *   { id, accion: 'cancelar', motivo? }   cualquier estado menos Firmado → Cancelado
 *
 * Responde el contrato actualizado y, si hubo correo, ['correo' => ['estado' => 'enviado'|'fallido', 'error' => ?]].
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin');

    $datos = leerJson();
    $idContrato = (int)($datos['id'] ?? 0);
    $accion = (string)($datos['accion'] ?? '');
    $motivo = trim((string)($datos['motivo'] ?? ''));
    if (!in_array($accion, ['enviar', 'reenviar', 'cancelar'], true)) {
        throw new InvalidArgumentException('Acción no válida.');
    }
    if (mb_strlen($motivo) > 500) {
        throw new InvalidArgumentException('El motivo es muy largo (máximo 500 caracteres).');
    }
    contratoOFalla($conexion, $sesion, $idContrato);

    $conexion->begin_transaction();
    try {
        // Se bloquea el contrato y se vuelve a leer: si el cliente lo firma en este momento, no se pisa
        $st = $conexion->prepare('SELECT id_contrato FROM contratos WHERE id_contrato = ? FOR UPDATE');
        $st->bind_param('i', $idContrato);
        $st->execute();
        $st->get_result()->free();   // hay que leer el resultado antes de la siguiente consulta
        $contrato = contratoOFalla($conexion, $sesion, $idContrato);
        $estado = $contrato['estado'];

        if ($accion === 'enviar') {
            if ($estado !== ESTADO_BORRADOR) {
                throw new LogicException("Este contrato ya está «{$estado}»: solo se envía un contrato en borrador.");
            }
            if (documentoPrincipal($conexion, $idContrato) === null) {
                throw new LogicException('El contrato no tiene su PDF: no se puede enviar.');
            }
            $st = $conexion->prepare('SELECT estatus FROM clientes WHERE id_cliente = ?');
            $st->bind_param('i', $contrato['idCliente']);
            $st->execute();
            if (!cuentaActiva($st->get_result()->fetch_assoc()['estatus'] ?? '')) {
                throw new LogicException('La cuenta del cliente está inactiva: no podría entrar a firmarlo. Actívala en Gestión de Usuarios.');
            }
            cambiarEstadoContrato($conexion, $contrato, ESTADO_ENVIADO, "Enviado al cliente para firma por {$sesion['nombre']}.");
        } elseif ($accion === 'reenviar') {
            if (!in_array($estado, [ESTADO_ENVIADO, ESTADO_VISTO], true)) {
                throw new LogicException('Solo se reenvía el correo de un contrato que está esperando la firma.');
            }
        } else {
            if (in_array($estado, [ESTADO_FIRMADO, ESTADO_CANCELADO], true)) {
                throw new LogicException("Este contrato ya está «{$estado}»: no se puede cancelar.");
            }
            cambiarEstadoContrato($conexion, $contrato, ESTADO_CANCELADO,
                "Cancelado por {$sesion['nombre']}." . ($motivo !== '' ? " Motivo: {$motivo}" : ''));
        }
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    $cliente = ['cliente', $contrato['idCliente']];
    $correo = null;

    if ($accion === 'enviar' || $accion === 'reenviar') {
        if ($accion === 'enviar') {
            notificar($conexion, [$cliente], 'contrato', 'Contrato por firmar',
                "Tienes el contrato {$contrato['folio']} «{$contrato['titulo']}» listo para revisar y firmar.");
        }
        $limite = $contrato['fechaLimite'] !== null ? ' a más tardar el ' . date('d/m/Y', strtotime($contrato['fechaLimite'])) : '';
        $error = enviarCorreoContrato(
            $conexion, $contrato['correoCliente'], 'contrato_enviado', $contrato['contacto'],
            "Contrato {$contrato['folio']} listo para firmar",
            "Innology Services te compartió un contrato para que lo revises y lo firmes{$limite}. "
                . 'Entra a la intranet con tu usuario, abre el contrato y fírmalo desde ahí.',
            filasCorreoContrato($contrato), 'Revisar y firmar el contrato', enlaceContrato($conexion, $contrato['folio']),
            "Contrato {$contrato['folio']} por firmar: {$contrato['titulo']}"
        );
        $correo = ['estado' => $error === null ? 'enviado' : 'fallido', 'error' => $error, 'para' => $contrato['correoCliente']];
    } elseif ($estado !== ESTADO_BORRADOR) {
        // Cancelado un contrato que el cliente ya veía: se le avisa por la campana
        notificar($conexion, [$cliente], 'contrato', 'Contrato cancelado',
            "El contrato {$contrato['folio']} «{$contrato['titulo']}» fue cancelado." . ($motivo !== '' ? " Motivo: {$motivo}" : ''));
    }

    responder(200, ['ok' => true, 'data' => ['contrato' => $contrato, 'correo' => $correo]]);

} catch (InvalidArgumentException $e) {
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (LogicException $e) {
    responder(409, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    errorInterno($e, 'contratos/accion.php');
}
