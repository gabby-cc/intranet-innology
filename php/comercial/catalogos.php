<?php
declare(strict_types=1);
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/_comun.php';

/* Catálogos comerciales.
   GET  -> todos los catálogos (para llenar formularios y para la pantalla de administración)
   POST -> solo Administrador: crear, actualizar, cambiar_activo
   Nunca se elimina una opción: se desactiva, para no perder el historial de los registros que ya la usan.

   fijo => [aplica a Clientes, aplica a Alianzas] cuando el catálogo es de una sola cartera.
   Si no tiene "fijo", la opción puede aplicar a una, otra o ambas carteras (columnas aplica_clientes / aplica_alianzas). */
const CATALOGOS = [
    'giros' => [
        'tabla' => 'cat_giros', 'pk' => 'id_giro', 'max' => 120, 'fijo' => [1, 0],
        'usos' => [['cartera_clientes', 'id_giro']],
    ],
    'tipos_alianza' => [
        'tabla' => 'cat_tipos_alianza', 'pk' => 'id_tipo_alianza', 'max' => 100, 'fijo' => [0, 1],
        'usos' => [['cartera_alianzas', 'id_tipo_alianza']],
    ],
    'paises' => [
        'tabla' => 'cat_paises', 'pk' => 'id_pais', 'max' => 100, 'iso' => true,
        'usos' => [['cartera_clientes_paises', 'id_pais'], ['cartera_alianzas_paises', 'id_pais'], ['tickets', 'id_pais']],
    ],
    'erp' => [
        'tabla' => 'cat_erp', 'pk' => 'id_erp', 'max' => 100, 'fijo' => [1, 0],
        'usos' => [['cartera_clientes', 'id_erp']],
    ],
    'redes' => [
        'tabla' => 'cat_redes_sociales', 'pk' => 'id_red_social', 'max' => 80,
        'usos' => [['cartera_clientes_redes', 'id_red_social'], ['cartera_alianzas_redes', 'id_red_social']],
    ],
    'status' => [
        'tabla' => 'cat_status_comercial', 'pk' => 'id_status_comercial', 'max' => 100,
        'usos' => [['cartera_clientes', 'id_status_comercial'], ['cartera_alianzas', 'id_status_comercial']],
    ],
    'intentos' => [
        'tabla' => 'cat_intentos_contacto', 'pk' => 'id_intento', 'max' => 60,
        'usos' => [['cartera_clientes', 'id_intento'], ['cartera_alianzas', 'id_intento'], ['comentarios_comerciales', 'id_intento']],
    ],
];

/* ¿La tabla ya tiene las columnas aplica_clientes / aplica_alianzas? (se agregan con un ALTER TABLE) */
function tieneCartera(mysqli $c, string $tabla): bool
{
    $st = $c->prepare(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'aplica_clientes'"
    );
    $st->bind_param('s', $tabla);
    $st->execute();
    return (int)$st->get_result()->fetch_row()[0] > 0;
}

function listarCatalogo(mysqli $c, array $def): array
{
    $pk = $def['pk'];
    $t = $def['tabla'];
    if (isset($def['fijo'])) {
        $flags = $def['fijo'][0] . ' AS aplica_clientes, ' . $def['fijo'][1] . ' AS aplica_alianzas';
    } elseif (tieneCartera($c, $t)) {
        $flags = 'x.aplica_clientes, x.aplica_alianzas';
    } else {
        $flags = '1 AS aplica_clientes, 1 AS aplica_alianzas';
    }
    $iso = isset($def['iso']) ? ', x.codigo_iso AS iso' : ', NULL AS iso';
    $usos = implode(' + ', array_map(
        static fn (array $u): string => "(SELECT COUNT(*) FROM {$u[0]} WHERE {$u[1]} = x.$pk)",
        $def['usos']
    ));
    $orden = in_array($t, ['cat_status_comercial', 'cat_intentos_contacto'], true) ? "x.$pk" : 'x.nombre';

    $res = $c->query("SELECT x.$pk AS id, x.nombre, x.activo$iso, $flags, ($usos) AS en_uso FROM $t x ORDER BY $orden");
    return array_map(static function (array $f): array {
        foreach (['id', 'activo', 'aplica_clientes', 'aplica_alianzas', 'en_uso'] as $k) $f[$k] = (int)$f[$k];
        return $f;
    }, $res->fetch_all(MYSQLI_ASSOC));
}

function definicion(array $in): array
{
    $clave = (string)($in['catalogo'] ?? '');
    if (!isset(CATALOGOS[$clave])) {
        throw new InvalidArgumentException('Catálogo no válido.');
    }
    return CATALOGOS[$clave];
}

/* Valida y devuelve nombre, código ISO y las carteras a las que aplica la opción */
function limpiarOpcion(mysqli $c, array $def, array $in): array
{
    $nombre = texto($in, 'nombre', $def['max']);
    if ($nombre === null) {
        throw new InvalidArgumentException('El nombre es obligatorio.');
    }
    $d = ['nombre' => $nombre, 'iso' => null, 'cli' => 1, 'ali' => 1, 'usa_flags' => false];

    if (isset($def['iso'])) {
        $iso = strtoupper((string)($in['iso'] ?? ''));
        if ($iso !== '' && !preg_match('/^[A-Z]{2}$/', $iso)) {
            throw new InvalidArgumentException('El código ISO debe tener 2 letras (ej. MX).');
        }
        $d['iso'] = $iso === '' ? null : $iso;
    }
    if (!isset($def['fijo']) && tieneCartera($c, $def['tabla'])) {
        $d['cli'] = (int)($in['aplica_clientes'] ?? 1) === 1 ? 1 : 0;
        $d['ali'] = (int)($in['aplica_alianzas'] ?? 1) === 1 ? 1 : 0;
        if ($d['cli'] + $d['ali'] === 0) {
            throw new InvalidArgumentException('Selecciona al menos una cartera (Clientes o Alianzas).');
        }
        $d['usa_flags'] = true;
    }
    return $d;
}

function errorDuplicado(Throwable $e): InvalidArgumentException
{
    return new InvalidArgumentException(
        stripos($e->getMessage(), 'iso') !== false
            ? 'Ya existe un país con ese código ISO.'
            : 'Ya existe una opción con ese nombre.'
    );
}

try {
    $usuario = usuarioComercial($conexion);
    $metodo = $_SERVER['REQUEST_METHOD'];

    if ($metodo === 'GET') {
        $data = [];
        foreach (CATALOGOS as $clave => $def) {
            $data[$clave] = listarCatalogo($conexion, $def);
        }
        $data['meta'] = ['cartera_por_opcion' => tieneCartera($conexion, 'cat_paises')];
        responder(200, ['ok' => true, 'data' => $data]);
    }
    if ($metodo !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }

    exigirAdmin($usuario);
    $in = leerJson();
    $accion = $in['accion'] ?? '';
    $def = definicion($in);
    $t = $def['tabla'];
    $pk = $def['pk'];

    switch ($accion) {

        case 'crear':
            $d = limpiarOpcion($conexion, $def, $in);
            try {
                if (isset($def['iso'])) {
                    $sql = "INSERT INTO $t (nombre, codigo_iso" . ($d['usa_flags'] ? ', aplica_clientes, aplica_alianzas' : '') . ') VALUES (?, ?' . ($d['usa_flags'] ? ', ?, ?' : '') . ')';
                    $st = $conexion->prepare($sql);
                    $d['usa_flags'] ? $st->bind_param('ssii', $d['nombre'], $d['iso'], $d['cli'], $d['ali']) : $st->bind_param('ss', $d['nombre'], $d['iso']);
                } else {
                    $sql = "INSERT INTO $t (nombre" . ($d['usa_flags'] ? ', aplica_clientes, aplica_alianzas' : '') . ') VALUES (?' . ($d['usa_flags'] ? ', ?, ?' : '') . ')';
                    $st = $conexion->prepare($sql);
                    $d['usa_flags'] ? $st->bind_param('sii', $d['nombre'], $d['cli'], $d['ali']) : $st->bind_param('s', $d['nombre']);
                }
                $st->execute();
            } catch (mysqli_sql_exception $e) {
                throw $e->getCode() === 1062 ? errorDuplicado($e) : $e;
            }
            $id = (int)$conexion->insert_id;
            bitacora($conexion, $t, 'INSERT', $id, "Opción agregada: {$d['nombre']}", $usuario['id_empleado']);
            responder(201, ['ok' => true, 'data' => ['id' => $id]]);

        case 'actualizar':
            $id = (int)($in['id'] ?? 0);
            $d = limpiarOpcion($conexion, $def, $in);
            try {
                $set = 'nombre = ?';
                $tipos = 's';
                $vals = [$d['nombre']];
                if (isset($def['iso'])) { $set .= ', codigo_iso = ?'; $tipos .= 's'; $vals[] = $d['iso']; }
                if ($d['usa_flags']) { $set .= ', aplica_clientes = ?, aplica_alianzas = ?'; $tipos .= 'ii'; $vals[] = $d['cli']; $vals[] = $d['ali']; }
                $tipos .= 'i'; $vals[] = $id;
                $st = $conexion->prepare("UPDATE $t SET $set WHERE $pk = ?");
                $st->bind_param($tipos, ...$vals);
                $st->execute();
            } catch (mysqli_sql_exception $e) {
                throw $e->getCode() === 1062 ? errorDuplicado($e) : $e;
            }
            $chk = $conexion->prepare("SELECT 1 FROM $t WHERE $pk = ?");
            $chk->bind_param('i', $id);
            $chk->execute();
            if ($chk->get_result()->num_rows === 0) {
                responder(404, ['ok' => false, 'error' => 'La opción no existe.']);
            }
            bitacora($conexion, $t, 'UPDATE', $id, "Opción modificada: {$d['nombre']}", $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        case 'cambiar_activo':
            $id = (int)($in['id'] ?? 0);
            $activo = (int)($in['activo'] ?? 0) === 1 ? 1 : 0;
            $st = $conexion->prepare("UPDATE $t SET activo = ? WHERE $pk = ?");
            $st->bind_param('ii', $activo, $id);
            $st->execute();
            $chk = $conexion->prepare("SELECT 1 FROM $t WHERE $pk = ?");
            $chk->bind_param('i', $id);
            $chk->execute();
            if ($chk->get_result()->num_rows === 0) {
                responder(404, ['ok' => false, 'error' => 'La opción no existe.']);
            }
            bitacora($conexion, $t, 'UPDATE', $id, $activo ? 'Opción activada' : 'Opción desactivada', $usuario['id_empleado']);
            responder(200, ['ok' => true, 'data' => ['id' => $id]]);

        default:
            responder(400, ['ok' => false, 'error' => 'Acción no reconocida.']);
    }

} catch (InvalidArgumentException $e) {
    responder(400, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[Innology] catalogos.php: ' . $e->getMessage());
    responder(500, ['ok' => false, 'error' => 'Error interno del servidor.']);
}
