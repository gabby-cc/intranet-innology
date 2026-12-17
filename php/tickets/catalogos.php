<?php
declare(strict_types=1);

/**
 * GET /php/tickets/catalogos.php
 * Opciones para los formularios, tal como están en la base de datos (tipos, prioridades, estados y países),
 * más los ambientes y tipos de falla del ticket técnico.
 * Si se agrega un valor al catálogo, aparece solo en la pantalla: no hay que tocar el código.
 */

require_once __DIR__ . '/_tickets.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    requerirSesion();

    $nombres = static function (string $sql) use ($conexion): array {
        return array_column($conexion->query($sql)->fetch_all(MYSQLI_ASSOC), 'nombre');
    };

    responder(200, ['ok' => true, 'data' => [
        'tipos'       => $nombres('SELECT nombre FROM cat_tipos_ticket WHERE activo = 1 ORDER BY id_tipo_ticket'),
        'prioridades' => $nombres('SELECT nombre FROM cat_prioridades_ticket WHERE activo = 1 ORDER BY nivel'),
        'estados'     => $nombres('SELECT nombre FROM cat_estados_ticket WHERE activo = 1 ORDER BY id_estado_ticket'),
        'paises'      => $nombres('SELECT nombre FROM cat_paises WHERE activo = 1 ORDER BY nombre'),
        // Ticket técnico (php/tickets/_tickets.php): las mismas listas con las que valida crear.php
        'ambientes'   => AMBIENTES_TICKET,
        'tiposFalla'  => TIPOS_FALLA_TICKET,
    ]]);

} catch (Throwable $e) {
    errorInterno($e, 'tickets/catalogos.php');
}
