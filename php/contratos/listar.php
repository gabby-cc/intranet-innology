<?php
declare(strict_types=1);

/**
 * GET /php/contratos/listar.php
 * Contratos que puede ver el usuario y su resumen por estado.
 *   - Módulo Contratos: todos, más todos los clientes con cuántos contratos tienen (Panel, Clientes y "Nuevo contrato").
 *   - Cliente: los suyos (sin borradores).
 */

require_once __DIR__ . '/_contratos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    $nivel = exigirNivelContratos($sesion, 'admin', 'cliente');

    $contratos = consultarContratos($conexion, $sesion);

    $resumen = ['total' => count($contratos), 'pendientes' => 0, 'faltaInnology' => 0, 'firmados' => 0, 'borradores' => 0, 'cancelados' => 0, 'vencidos' => 0];
    foreach ($contratos as $ct) {
        match ($ct['estado']) {
            ESTADO_FIRMADO   => $resumen['firmados']++,
            ESTADO_FIRMA_CLIENTE => $resumen['faltaInnology']++,   // el cliente ya firmó: ya no es "por firmar" para él
            ESTADO_BORRADOR  => $resumen['borradores']++,
            ESTADO_CANCELADO => $resumen['cancelados']++,
            default          => $resumen['pendientes']++,
        };
        if ($ct['vencido']) {
            $resumen['vencidos']++;
        }
    }

    $data = ['nivel' => $nivel, 'contratos' => $contratos, 'resumen' => $resumen];

    if ($nivel === 'admin') {
        // Todos los clientes (Contratos → Clientes y Panel); el formulario de "Nuevo contrato" ofrece solo los activos
        $porCliente = [];
        foreach ($contratos as $ct) {
            $porCliente[$ct['idCliente']] ??= ['total' => 0, 'pendientes' => 0, 'firmados' => 0];
            $porCliente[$ct['idCliente']]['total']++;
            if ($ct['pendiente']) {
                $porCliente[$ct['idCliente']]['pendientes']++;
            }
            if ($ct['estado'] === ESTADO_FIRMADO) {
                $porCliente[$ct['idCliente']]['firmados']++;
            }
        }
        $res = $conexion->query(
            'SELECT cl.id_cliente, cl.nombre_empresa, cl.nombre_contacto, cl.correo, cl.telefono, cl.direccion, cl.estatus,
                    cl.fecha_registro, p.nombre AS pais
             FROM clientes cl
             LEFT JOIN cat_paises p ON p.id_pais = cl.id_pais
             ORDER BY cl.fecha_registro DESC, cl.id_cliente DESC'
        );
        $data['clientes'] = array_map(static fn(array $f): array => [
            'id'            => (int)$f['id_cliente'],
            'empresa'       => (string)$f['nombre_empresa'],
            'contacto'      => (string)$f['nombre_contacto'],
            'correo'        => (string)$f['correo'],
            'telefono'      => (string)($f['telefono'] ?? ''),
            'direccion'     => (string)($f['direccion'] ?? ''),
            'pais'          => (string)($f['pais'] ?? ''),   // se conserva al editar (php/usuarios/guardar.php lo pide)
            'activo'        => cuentaActiva($f['estatus']),
            'fechaRegistro' => (string)$f['fecha_registro'],
            'contratos'     => $porCliente[(int)$f['id_cliente']] ?? ['total' => 0, 'pendientes' => 0, 'firmados' => 0],
        ], $res->fetch_all(MYSQLI_ASSOC));
    }

    responder(200, ['ok' => true, 'data' => $data]);

} catch (Throwable $e) {
    errorInterno($e, 'contratos/listar.php');
}
