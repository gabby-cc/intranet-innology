<?php
declare(strict_types=1);

/**
 * POST /php/contratos/ubicacion.php   (JSON, solo el módulo Contratos)
 *   { id, campos: { firma_cliente: {pagina, x, y, ancho, alto} | null, firma_innology: ... | null, fecha: ... | null } }
 *
 * Guarda dónde van, dentro del PDF vigente del contrato, la firma del cliente, la de Innology y la fecha (sql/032).
 * x, y, ancho y alto son fracciones de la página (0 a 1) desde la esquina de arriba a la izquierda. Un campo en null
 * (o que no viene) se quita: esa firma solo va en la hoja de firmas. Se puede cambiar mientras nadie haya firmado.
 * Responde lo mismo que detalle.php.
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
    $contrato = contratoOFalla($conexion, $sesion, $idContrato);
    if (!ubicacionEditable($contrato)) {
        throw new LogicException("Este contrato está «{$contrato['estado']}»: ya no se puede cambiar dónde van las firmas.");
    }
    $doc = documentoPrincipal($conexion, $idContrato);
    if ($doc === null) {
        throw new LogicException('El contrato no tiene su PDF.');
    }

    // Validación: página entera y recuadro dentro de la hoja, con un tamaño mínimo
    $recibidos = is_array($datos['campos'] ?? null) ? $datos['campos'] : [];
    $campos = [];
    foreach (CAMPOS_UBICACION as $campo) {
        $u = $recibidos[$campo] ?? null;
        if ($u === null) {
            continue;
        }
        if (!is_array($u)) {
            throw new InvalidArgumentException('Uno de los recuadros no es válido. Vuelve a colocarlo dentro de la hoja.');
        }
        $num = static fn(string $k): float => is_numeric($u[$k] ?? null) ? (float)$u[$k] : -1.0;
        $pagina = filter_var($u['pagina'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000]]);
        [$x, $y, $ancho, $alto] = [$num('x'), $num('y'), $num('ancho'), $num('alto')];
        if ($pagina === false || $x < 0 || $y < 0 || $ancho < 0.02 || $alto < 0.01
            || $x + $ancho > 1.0005 || $y + $alto > 1.0005) {
            throw new InvalidArgumentException('Uno de los recuadros no es válido. Vuelve a colocarlo dentro de la hoja.');
        }
        $campos[$campo] = [$pagina, round($x, 6), round($y, 6), round(min($ancho, 1 - $x), 6), round(min($alto, 1 - $y), 6)];
    }

    $idDocumento = (int)$doc['id_documento'];
    $idEmpleado = (int)$sesion['id'];
    $conexion->begin_transaction();
    try {
        // Se bloquea el contrato y se vuelve a revisar: si el cliente firmó hace un instante, ya no se cambia
        $st = $conexion->prepare('SELECT id_contrato FROM contratos WHERE id_contrato = ? FOR UPDATE');
        $st->bind_param('i', $idContrato);
        $st->execute();
        $st->get_result()->free();
        $contrato = contratoOFalla($conexion, $sesion, $idContrato);
        if (!ubicacionEditable($contrato)) {
            throw new LogicException("Este contrato está «{$contrato['estado']}»: ya no se puede cambiar dónde van las firmas.");
        }

        $st = $conexion->prepare('DELETE FROM contrato_ubicacion_firmas WHERE id_documento = ?');
        $st->bind_param('i', $idDocumento);
        $st->execute();
        $st = $conexion->prepare(
            'INSERT INTO contrato_ubicacion_firmas (id_documento, campo, pagina, x, y, ancho, alto, id_empleado) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($campos as $campo => [$pagina, $x, $y, $ancho, $alto]) {
            $st->bind_param('isiddddi', $idDocumento, $campo, $pagina, $x, $y, $ancho, $alto, $idEmpleado);
            $st->execute();
        }
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    responder(200, ['ok' => true, 'data' => datosDetalleContrato($conexion, $sesion, $contrato)]);

} catch (Throwable $e) {
    responderErrorContratos($e, 'contratos/ubicacion.php');
}
