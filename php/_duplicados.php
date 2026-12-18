<?php
declare(strict_types=1);

/**
 * Aviso de registros duplicados. Lo usan php/usuarios/guardar.php, php/rh/personal.php, php/comercial/clientes.php
 * y php/comercial/alianzas.php antes de guardar.
 *
 * Compara sin importar mayúsculas, acentos ni espacios de más. Si hay coincidencia responde 409 con
 *   { ok: false, error: "Ya existe un registro…", duplicado: { nombre, coincide: ['nombre', 'teléfono'], permitir } }
 * y la pantalla muestra la advertencia en el formulario (js/avisoDuplicado.js). "permitir" = se puede guardar de todos
 * modos: la pantalla vuelve a enviar lo mismo con guardarDuplicado: true.
 */

require_once __DIR__ . '/_comun.php';

/** "  MARÍA   José " → "maria jose". La ñ se respeta: "Peña" y "Pena" son distintos. */
function textoComparable(?string $texto): string
{
    $t = mb_strtolower(trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$texto)));
    $t = str_replace("n\u{0303}", 'ñ', $t);                  // ñ escrita como n + tilde
    $t = (string)preg_replace('/\p{Mn}+/u', '', $t);         // acentos escritos por separado
    return strtr($t, [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ç' => 'c',
    ]);
}

/** Solo los números y, si trae lada de país, los últimos 10: "+52 246 123 4567" = "2461234567". */
function telefonoComparable(?string $telefono): string
{
    $numeros = (string)preg_replace('/\D+/', '', (string)$telefono);
    return strlen($numeros) >= 7 ? substr($numeros, -10) : '';
}

/**
 * Busca entre los registros existentes uno que coincida en cualquiera de los datos (los vacíos no cuentan).
 * Si varios coinciden, devuelve el que más se parece.
 *
 * @param array $registros filas con 'mostrar' (nombre que se enseña) y los mismos campos que $datos
 * @param array $datos     campo => valor nuevo. Campos: 'nombre', 'empresa', 'telefono', 'correo'
 * @return array|null      ['nombre' => …, 'coincide' => [etiquetas]]
 */
function buscarDuplicado(array $registros, array $datos): ?array
{
    $etiquetas = ['nombre' => 'nombre', 'empresa' => 'nombre de la empresa', 'telefono' => 'teléfono', 'correo' => 'correo'];
    $comparable = static fn(string $campo, ?string $v): string => $campo === 'telefono' ? telefonoComparable($v) : textoComparable($v);

    $buscados = [];
    foreach ($datos as $campo => $valor) {
        $v = $comparable($campo, $valor);
        if ($v !== '') {
            $buscados[$campo] = $v;
        }
    }

    $mejor = null;
    foreach ($registros as $r) {
        $coincide = [];
        foreach ($buscados as $campo => $v) {
            if ($comparable($campo, $r[$campo] ?? null) === $v) {
                $coincide[] = $etiquetas[$campo];
            }
        }
        if ($coincide !== [] && ($mejor === null || count($coincide) > count($mejor['coincide']))) {
            $mejor = ['nombre' => trim((string)$r['mostrar']), 'coincide' => $coincide];
        }
    }
    return $mejor;
}

/** Responde la advertencia y termina. $permitir = false cuando no se puede guardar de ningún modo (correo de una cuenta). */
function responderDuplicado(array $duplicado, bool $permitir = true): never
{
    responder(409, [
        'ok'        => false,
        'error'     => 'Ya existe un registro con estos mismos datos: ' . $duplicado['nombre'],
        'duplicado' => $duplicado + ['permitir' => $permitir],
    ]);
}

/** ¿La persona ya vio la advertencia y eligió "Guardar de todos modos"? */
function aceptaDuplicado(array $in): bool
{
    return ($in['guardarDuplicado'] ?? false) === true;
}
