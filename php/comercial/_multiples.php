<?php
declare(strict_types=1);

/* Datos de clientes y alianzas que pueden tener varias opciones de un catálogo:
   redes sociales (sql/015) y países (sql/016). Todos los nombres de tablas son fijos: nunca vienen del usuario. */

/* tipo de cartera => [tabla, columna del registro]. La tabla de relación es "{tabla}_{campo}". */
const CARTERAS_MULTIPLES = [
    'cliente' => ['cartera_clientes', 'id_cartera_cliente'],
    'alianza' => ['cartera_alianzas', 'id_cartera_alianza'],
];

/* campo del formulario => [catálogo, columna, campo de texto para mostrar, mensaje si ya no existe] */
const CAMPOS_MULTIPLES = [
    'redes'  => ['cat_redes_sociales', 'id_red_social', 'red_social', 'Una de las redes sociales ya no existe.'],
    'paises' => ['cat_paises', 'id_pais', 'pais', 'Uno de los países ya no existe.'],
];

/**
 * Agrega a cada registro sus opciones: 'redes' => [{id, nombre}, ...] y 'red_social' => "Facebook, WhatsApp" (para mostrar).
 * Lo mismo con 'paises' y 'pais'.
 */
function agregarMultiples(mysqli $c, string $tipo, array $filas): array
{
    [$cartera, $pk] = CARTERAS_MULTIPLES[$tipo];
    foreach (CAMPOS_MULTIPLES as $campo => [$catalogo, $col, $texto]) {
        $opciones = [];
        foreach ($c->query(
            "SELECT x.{$pk} AS registro, o.{$col} AS id, o.nombre
             FROM {$cartera}_{$campo} x INNER JOIN {$catalogo} o ON o.{$col} = x.{$col}
             ORDER BY o.nombre"
        ) as $f) {
            $opciones[(int)$f['registro']][] = ['id' => (int)$f['id'], 'nombre' => $f['nombre']];
        }
        foreach ($filas as &$fila) {
            $fila[$campo] = $opciones[(int)$fila['id']] ?? [];
            $fila[$texto] = $fila[$campo] !== [] ? implode(', ', array_column($fila[$campo], 'nombre')) : null;
        }
        unset($fila);
    }
    return $filas;
}

/**
 * Opciones elegidas en el formulario: ['redes' => [ids], 'paises' => [ids]], sin repetir y que existen en el catálogo.
 * Un campo que el formulario no mandó no aparece (y entonces no se modifica).
 */
function leerMultiples(mysqli $c, array $in): array
{
    $elegidas = [];
    foreach (CAMPOS_MULTIPLES as $campo => [$catalogo, $col, , $error]) {
        if (!array_key_exists($campo, $in)) {
            continue;
        }
        $ids = [];
        foreach (is_array($in[$campo]) ? $in[$campo] : [] as $v) {
            $n = is_scalar($v) ? (int)$v : 0;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
        if ($ids !== []) {
            $lista = implode(',', $ids);   // solo enteros
            $existentes = (int)$c->query("SELECT COUNT(*) FROM {$catalogo} WHERE {$col} IN ({$lista})")->fetch_row()[0];
            if ($existentes !== count($ids)) {
                throw new InvalidArgumentException($error . ' Recarga la página e intenta de nuevo.');
            }
        }
        $elegidas[$campo] = array_values($ids);
    }
    return $elegidas;
}

/** Guarda lo que devolvió leerMultiples(). Va dentro de la transacción del registro. */
function guardarMultiples(mysqli $c, string $tipo, int $id, array $elegidas): void
{
    [$cartera, $pk] = CARTERAS_MULTIPLES[$tipo];
    foreach ($elegidas as $campo => $ids) {
        $col = CAMPOS_MULTIPLES[$campo][1];
        $st = $c->prepare("DELETE FROM {$cartera}_{$campo} WHERE {$pk} = ?");
        $st->bind_param('i', $id);
        $st->execute();
        $st = $c->prepare("INSERT INTO {$cartera}_{$campo} ({$pk}, {$col}) VALUES (?, ?)");
        foreach ($ids as $opcion) {
            $st->bind_param('ii', $id, $opcion);
            $st->execute();
        }
    }
}
