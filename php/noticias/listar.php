<?php
declare(strict_types=1);

/**
 * GET /php/noticias/listar.php
 * Noticias del Inicio para el usuario con sesión: publicadas, vigentes y que le corresponden
 * (generales + las de sus módulos o su rol), de la más reciente a la más antigua.
 */

require_once __DIR__ . '/_noticias.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    responder(200, ['ok' => true, 'data' => ['noticias' => noticiasVisibles($conexion, $sesion)]]);
} catch (Throwable $e) {
    errorInterno($e, 'noticias/listar.php');
}
