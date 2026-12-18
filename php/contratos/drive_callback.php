<?php
declare(strict_types=1);

/**
 * GET /php/contratos/drive_callback.php   (URI de redirección registrada en Google Cloud)
 * Google regresa aquí después de autorizar. Solo sirve para el administrador que inició la autorización en esta
 * misma sesión (state de un solo uso, 10 minutos).
 */

require_once __DIR__ . '/_contratos.php';

function paginaDrive(bool $bien, string $mensaje): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($bien ? 200 : 400);
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');   // la dirección de esta página trae el código de Google
    $titulo = $bien ? 'Google Drive conectado' : 'No se pudo conectar Google Drive';
    $color = $bien ? '#047857' : '#B91C1C';
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
        . $titulo . '</title></head><body style="font-family: system-ui, sans-serif; background: #F9FAFB; padding: 40px 16px;">'
        . '<div style="max-width: 520px; margin: auto; background: #fff; border: 1px solid #E5E7EB; border-radius: 8px; padding: 28px;">'
        . '<h1 style="font-size: 1.3rem; color: ' . $color . '; margin: 0 0 12px;">' . $titulo . '</h1><p style="color: #374151; line-height: 1.5;">'
        . htmlspecialchars($mensaje, ENT_QUOTES) . '</p><a href="../../intranet.html#contratos-panel" style="color: #C8102E; font-weight: 600;">Volver al Panel de contratos</a></div></body></html>';
    exit;
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = usuarioActual();
    if ($sesion === null || nivelContratos($sesion) !== 'admin' || !tieneModulo($sesion, MOD_ADMIN)) {
        paginaDrive(false, 'Entra a la intranet como administrador y vuelve a iniciar la autorización desde el Panel de contratos.');
    }
    $espera = $_SESSION['drive_oauth'] ?? null;
    unset($_SESSION['drive_oauth']);
    $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    if (!is_array($espera) || $espera['vence'] < time() || !hash_equals((string)$espera['state'], $state)) {
        paginaDrive(false, 'La autorización venció o no se inició desde esta sesión. Vuelve a intentarlo desde el Panel de contratos.');
    }
    $codigo = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
    if ($codigo === '') {
        paginaDrive(false, 'No se dio el permiso en Google. La intranet no puede guardar contratos en Drive sin él.');
    }
    $drive = driveContratos($conexion) ?? throw new ErrorDrive('La configuración de Google Drive ya no está completa.');
    $cuenta = $drive->autorizar($codigo, (string)$espera['verificador']);
    bitacoraSistema($conexion, 'documentos', 0, 'UPDATE', "Google Drive conectado con {$cuenta}", (int)$sesion['id']);
    paginaDrive(true, "Los documentos de contratos se guardarán en el Drive de {$cuenta}.");
} catch (ErrorDrive $e) {
    paginaDrive(false, $e->getMessage());
} catch (Throwable $e) {
    error_log('[Innology] contratos/drive_callback.php: ' . $e->getMessage());
    paginaDrive(false, 'Ocurrió un error inesperado. Revisa el log de PHP.');
}
