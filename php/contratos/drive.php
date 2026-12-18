<?php
declare(strict_types=1);

/**
 * Conexión con Google Drive (tarjeta del Panel de contratos).
 *   GET                              estado de la conexión (módulo Contratos)
 *   POST { accion: 'conectar' }      → { url } de Google para autorizar la cuenta de la empresa
 *   POST { accion: 'probar' }        sube, consulta, descarga y borra un archivo de prueba
 *   POST { accion: 'pasar' }         sube a Drive hasta 5 documentos que siguen en el hosting → { pasados, pendientes }
 *   POST { accion: 'desconectar' }   quita la autorización (los archivos se quedan en Drive)
 * Los POST son solo del Administrador (módulos Contratos y Administración).
 */

require_once __DIR__ . '/_contratos.php';

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivelContratos($sesion, 'admin');
    $esAdmin = tieneModulo($sesion, MOD_ADMIN);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $d = configuracionDrive();
        $drive = driveContratos($conexion);
        $data = $drive?->resumen() ?? ['autorizado' => false];
        $data['configurado'] = $drive !== null;
        $data['puedeAdministrar'] = $esAdmin;
        $data['porPasar'] = count(documentosPorPasar($conexion));
        if ($esAdmin && $drive === null) {
            $data['falta'] = $d['dir'] === null ? ['la carpeta ' . CARPETA_PRIVADA . ' fuera de la carpeta pública'] : $d['falta'];
        }
        responder(200, ['ok' => true, 'data' => $data]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }
    if (!$esAdmin) {
        responder(403, ['ok' => false, 'error' => 'Solo el administrador puede cambiar la conexión con Google Drive.']);
    }
    set_time_limit(300);
    $drive = driveContratos($conexion) ?? throw new LogicException('Primero completa google_drive.php en la carpeta ' . CARPETA_PRIVADA . '.');

    switch ((string)(leerJson()['accion'] ?? '')) {
        case 'conectar':
            $state = bin2hex(random_bytes(24));
            $verificador = '';
            $url = $drive->urlAutorizacion($state, $verificador);
            $_SESSION['drive_oauth'] = ['state' => $state, 'verificador' => $verificador, 'vence' => time() + 600];
            responder(200, ['ok' => true, 'data' => ['url' => $url]]);

        case 'probar':
            session_write_close();
            $drive->probar();
            responder(200, ['ok' => true, 'data' => true]);

        case 'pasar':
            session_write_close();
            $pasados = 0;
            foreach (array_slice(documentosPorPasar($conexion), 0, 5) as $doc) {
                $idDoc = (int)$doc['id_documento'];
                $alm = almacenarDocumento($conexion, rutaDocumentoContrato((string)$doc['ruta_local']),
                    "{$doc['folio']} - {$doc['nombre_archivo']}", (int)$doc['cliente'], (int)$doc['anio']);
                try {
                    // La copia del hosting no se borra: ruta_local se conserva como respaldo
                    $st = $conexion->prepare(
                        "UPDATE documentos SET estado = 'Almacenado', drive_id = ?, drive_carpeta_id = ?, extension = ?, mime = ?, tamano_bytes = ?, sha256 = ?
                         WHERE id_documento = ? AND estado = 'Local'"
                    );
                    $st->bind_param('ssssisi', $alm['driveId'], $alm['carpetaId'], $alm['extension'], $alm['mime'], $alm['tamano'], $alm['sha256'], $idDoc);
                    $st->execute();
                    if ($st->affected_rows !== 1) {
                        throw new LogicException('Otra persona está pasando o eliminó uno de estos documentos. Actualiza la página.');
                    }
                } catch (Throwable $e) {
                    deshacerEnDrive($conexion, $alm);
                    throw $e;
                }
                $pasados++;
            }
            responder(200, ['ok' => true, 'data' => ['pasados' => $pasados, 'pendientes' => count(documentosPorPasar($conexion))]]);

        case 'desconectar':
            $drive->desconectar();
            bitacoraSistema($conexion, 'documentos', 0, 'UPDATE', 'Google Drive desconectado', (int)$sesion['id']);
            responder(200, ['ok' => true, 'data' => true]);
    }
    throw new InvalidArgumentException('Acción no válida.');

} catch (Throwable $e) {
    responderErrorContratos($e, 'contratos/drive.php');
}
