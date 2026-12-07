<?php
declare(strict_types=1);


const APP_DEBUG = true;

$host     = 'localhost';
$usuario  = 'root';
$password = '';
$base     = 'innology_prueba1';   // el nombre exacto que ves en phpMyAdmin

// Los errores de MySQL se lanzan como excepciones (así trabajan los try/catch de los endpoints)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conexion = new mysqli($host, $usuario, $password, $base);
    $conexion->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    error_log('[Innology] Conexión a la base: ' . $e->getMessage());

    // diagnostico.php necesita seguir ejecutándose para mostrar el problema
    if (defined('SIN_SALIDA_JSON')) {
        $errorConexion = $e->getMessage();
        return;
    }

    $payload = ['ok' => false, 'error' => 'No se pudo conectar con la base de datos.'];
    if (APP_DEBUG) {
        $payload['detalle'] = $e->getMessage();
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

date_default_timezone_set('America/Mexico_City');
