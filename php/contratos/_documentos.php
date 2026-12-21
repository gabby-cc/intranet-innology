<?php
declare(strict_types=1);

/**
 * Documentos de los contratos (tabla `documentos`): dónde se guardan, cómo se leen y quién los puede eliminar.
 *
 * Con Google Drive configurado, el archivo se sube a Drive y en el hosting no queda copia. Sin configurar, se queda
 * en /storage/contratos como siempre (estado 'Local'). Lo incluye _contratos.php.
 */

require_once __DIR__ . '/_drive.php';

const DOC_LOCAL      = 'Local';
const DOC_ALMACENADO = 'Almacenado';
const DOC_ELIMINADO  = 'Eliminado';

const TIPO_CONTRATO   = 'Contrato';
const TIPO_FIRMADO    = 'Contrato firmado';
const TIPO_CONSTANCIA = 'Constancia de firma';
const TIPO_ANEXO      = 'Anexo';

const EXT_ANEXOS = ['pdf', 'doc', 'docx', 'xlsx', 'png', 'jpg', 'jpeg'];

/**
 * Deja el archivo en su lugar definitivo. $rutaLocal = ruta en /storage donde ya está guardado y validado.
 * Con Drive: lo sube a Principal/Cliente/Año. Si la subida falla lanza ErrorDrive y no queda nada en Drive.
 */
function almacenarDocumento(mysqli $c, string $rutaLocal, string $nombreEnDrive, int $idCliente, int $anio): array
{
    $ruta = rutaSegura($rutaLocal);
    if ($ruta === null) {
        throw new RuntimeException('No se encontró el archivo que se iba a guardar.');
    }
    $datos = [
        'estado'    => DOC_LOCAL,
        'ruta'      => $rutaLocal,
        'temporal'  => null,                         // copia en el hosting que sobra cuando ya está en Drive
        'extension' => strtolower(pathinfo($ruta, PATHINFO_EXTENSION)),
        'mime'      => mimeDeArchivo($ruta),
        'tamano'    => (int)filesize($ruta),
        'sha256'    => (string)hash_file('sha256', $ruta),
        'driveId'   => null,
        'carpetaId' => null,
    ];
    $drive = driveContratos($c);
    if ($drive === null) {
        return $datos;
    }
    $carpeta = $drive->carpetaDe($idCliente, $anio);
    $id = $drive->subir($ruta, $nombreEnDrive, $datos['mime'], $carpeta);
    return ['estado' => DOC_ALMACENADO, 'ruta' => null, 'temporal' => $rutaLocal, 'driveId' => $id, 'carpetaId' => $carpeta] + $datos;
}

/** Registra en la base un documento ya almacenado. Devuelve su id. */
function registrarDocumento(mysqli $c, int $idContrato, int $idCliente, string $tipo, string $nombre, array $alm, array $sesion): int
{
    $quien = ($sesion['tipo'] ?? '') === 'cliente' ? 'cliente' : 'empleado';
    $idQuien = (int)$sesion['id'];
    $st = $c->prepare(
        'INSERT INTO documentos (id_contrato, id_cliente, nombre_archivo, tipo_documento, extension, mime, tamano_bytes, sha256,
                                 ruta_local, drive_id, drive_carpeta_id, fecha_subida, subido_por_tipo, subido_por_id, estado)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)'
    );
    $st->bind_param('iissssisssssis', $idContrato, $idCliente, $nombre, $tipo, $alm['extension'], $alm['mime'], $alm['tamano'],
        $alm['sha256'], $alm['ruta'], $alm['driveId'], $alm['carpetaId'], $quien, $idQuien, $alm['estado']);
    $st->execute();
    return (int)$c->insert_id;
}

/**
 * El registro en la base falló después de subir: se borra de Drive para no dejar un archivo huérfano.
 * Antes se confirma que de verdad no quedó registrado; si la base no responde, no se borra nada
 * (lo detecta después php/cron/drive_huerfanos.php).
 */
function deshacerEnDrive(mysqli $c, ?array $alm): void
{
    if ($alm === null || $alm['driveId'] === null) {
        return;
    }
    try {
        $st = $c->prepare('SELECT 1 FROM documentos WHERE drive_id = ? LIMIT 1');
        $st->bind_param('s', $alm['driveId']);
        $st->execute();
        if ($st->get_result()->num_rows === 0) {
            driveContratos($c)?->borrarSinAvisar($alm['driveId']);
        }
    } catch (Throwable $e) {
        error_log("[Innology] Drive: el archivo {$alm['driveId']} pudo quedar sin registrar: " . $e->getMessage());
    }
}

/** Documento vigente por id (sin revisar permisos), o null. */
function documentoPorId(mysqli $c, int $id, bool $bloquear = false): ?array
{
    $st = $c->prepare("SELECT * FROM documentos WHERE id_documento = ? AND estado <> 'Eliminado'" . ($bloquear ? ' FOR UPDATE' : ''));
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** El PDF que se firma: la versión más reciente del contrato (sin anexos ni copias firmadas). */
function documentoPrincipal(mysqli $c, int $idContrato): ?array
{
    $st = $c->prepare(
        "SELECT * FROM documentos WHERE id_contrato = ? AND tipo_documento = 'Contrato' AND estado <> 'Eliminado'
         ORDER BY fecha_subida DESC, id_documento DESC LIMIT 1"
    );
    $st->bind_param('i', $idContrato);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/** Contenido del documento, venga de donde venga. null = estaba en el hosting y su archivo ya no existe. */
function contenidoDocumento(mysqli $c, array $doc): ?string
{
    if ($doc['estado'] === DOC_ALMACENADO) {
        $drive = driveContratos($c);
        if ($drive === null) {
            throw new ErrorDrive('Este documento está en Google Drive y la conexión no está configurada. Avisa al administrador.');
        }
        $bytes = $drive->descargar((string)$doc['drive_id']);
        if ((string)$doc['sha256'] !== '' && !hash_equals((string)$doc['sha256'], hash('sha256', $bytes))) {
            error_log("[Innology] Drive: el documento {$doc['id_documento']} no coincide con su huella.");
            throw new ErrorDrive('El archivo en Google Drive no es el mismo que se guardó desde la intranet (alguien lo cambió). Avisa al administrador.');
        }
        return $bytes;
    }
    $ruta = rutaSegura(rutaDocumentoContrato((string)$doc['ruta_local']));
    $bytes = $ruta !== null && is_file($ruta) ? file_get_contents($ruta) : false;
    return $bytes === false ? null : $bytes;
}

/**
 * Con un contrato firmado (aunque sea solo por el cliente) no se elimina nada: es evidencia. Antes de firmarse, los anexos se pueden quitar siempre,
 * y el PDF del contrato solo en Borrador o Cancelado (si el cliente ya lo está viendo, se cancela).
 */
function puedeEliminarDocumento(array $contrato, string $tipo): bool
{
    return match ($contrato['estado']) {
        ESTADO_BORRADOR, ESTADO_CANCELADO => true,
        ESTADO_FIRMADO, ESTADO_FIRMA_CLIENTE => false,
        default => $tipo === TIPO_ANEXO,
    };
}

/** Quién subió el documento, para la pantalla de detalles. */
function nombreDeQuienSubio(mysqli $c, array $doc): string
{
    if ($doc['subido_por_tipo'] === null || $doc['subido_por_id'] === null) {
        return '—';   // documentos anteriores a sql/030: no se registraba
    }
    $id = (int)$doc['subido_por_id'];
    if ($doc['subido_por_tipo'] === 'cliente') {
        $st = $c->prepare('SELECT nombre_contacto AS n, NULL AS p, NULL AS m FROM clientes WHERE id_cliente = ?');
    } else {
        $st = $c->prepare('SELECT nombre AS n, apellido_paterno AS p, apellido_materno AS m FROM empleados WHERE id_empleado = ?');
    }
    $st->bind_param('i', $id);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    return $f ? nombreEmpleado($f['n'], $f['p'], $f['m']) . ($doc['subido_por_tipo'] === 'cliente' ? ' (cliente)' : '') : '—';
}

/** Documentos que siguen en el hosting y cuyo archivo existe (los que se pueden pasar a Drive). */
function documentosPorPasar(mysqli $c): array
{
    $filas = $c->query(
        "SELECT d.*, c.folio, YEAR(c.fecha_creacion) AS anio, c.id_cliente AS cliente
         FROM documentos d INNER JOIN contratos c ON c.id_contrato = d.id_contrato
         WHERE d.estado = 'Local' ORDER BY d.id_documento"
    )->fetch_all(MYSQLI_ASSOC);
    return array_values(array_filter($filas, static function (array $d): bool {
        $ruta = rutaSegura(rutaDocumentoContrato((string)$d['ruta_local']));
        return $ruta !== null && is_file($ruta);
    }));
}
