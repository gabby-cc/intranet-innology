<?php
declare(strict_types=1);

/* Utilidades compartidas para guardar y leer archivos (CV y plantillas).
   Los archivos viven en la carpeta /storage, que el navegador NO puede abrir directamente. */

const RAIZ_STORAGE = __DIR__ . '/../../storage';

const MIMES_PERMITIDOS = [
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'txt'  => ['text/plain'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    // Documentos de la intranet y adjuntos de tickets (cada módulo indica cuáles acepta)
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage'],
    'csv'  => ['text/plain', 'text/csv', 'application/csv', 'text/x-csv'],
    'png'  => ['image/png'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'zip'  => ['application/zip', 'application/x-zip-compressed'],
];

// Extensiones que aceptan el módulo Documentos y los adjuntos de tickets
const EXT_ARCHIVOS_GENERALES = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'pptx', 'png', 'jpg', 'jpeg', 'zip'];
const MAX_ARCHIVO_GENERAL = 10 * 1024 * 1024;   // 10 MB

/** Convierte la lista de $_FILES['campo'] (varios archivos) en una lista de archivos sueltos. */
function archivosDeCampo(string $campo): array
{
    if (!isset($_FILES[$campo])) {
        return [];
    }
    $f = $_FILES[$campo];
    if (!is_array($f['name'])) {
        return [$f];
    }
    $lista = [];
    foreach (array_keys($f['name']) as $i) {
        $lista[] = [
            'name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i],
            'error' => $f['error'][$i], 'size' => $f['size'][$i],
        ];
    }
    return $lista;
}

/** Tipo MIME real de un archivo ya guardado (para enviarlo al descargar). */
function mimeDeArchivo(string $rutaCompleta): string
{
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($rutaCompleta);
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }
    return 'application/octet-stream';
}

/** Envía un archivo de /storage al navegador. $enLinea = true para verlo en el navegador (PDF, imágenes). */
function enviarArchivo(string $rutaRelativa, string $nombreDescarga, bool $enLinea = false): never
{
    $ruta = rutaSegura($rutaRelativa);
    if ($ruta === null || !is_file($ruta)) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'El archivo ya no está disponible en el servidor.';
        exit;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $mime = mimeDeArchivo($ruta);
    $seguroEnLinea = $enLinea && in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'text/plain'], true);
    $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $nombreDescarga) ?: 'archivo';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($ruta));
    header('X-Content-Type-Options: nosniff');
    header(sprintf(
        'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
        $seguroEnLinea ? 'inline' : 'attachment', $ascii, rawurlencode($nombreDescarga)
    ));
    readfile($ruta);
    exit;
}

/* Crea /storage/<subcarpeta> si no existe y se asegura de que el acceso directo esté bloqueado */
function carpetaStorage(string $subcarpeta): string
{
    if (!is_dir(RAIZ_STORAGE) && !mkdir(RAIZ_STORAGE, 0775, true) && !is_dir(RAIZ_STORAGE)) {
        throw new RuntimeException('No se pudo crear la carpeta de almacenamiento.');
    }
    $bloqueo = RAIZ_STORAGE . '/.htaccess';
    if (!is_file($bloqueo)) {
        file_put_contents($bloqueo, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
    }
    $dir = RAIZ_STORAGE . '/' . $subcarpeta;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('No se pudo crear la carpeta ' . $subcarpeta . '.');
    }
    return $dir;
}

/* Devuelve la ruta real del archivo solo si está dentro de /storage; si no, null */
function rutaSegura(string $rutaRelativa): ?string
{
    $base = realpath(RAIZ_STORAGE);
    $completa = realpath(RAIZ_STORAGE . '/' . $rutaRelativa);
    if ($base === false || $completa === false || strpos($completa, $base . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    return $completa;
}

function borrarArchivo(string $rutaRelativa): void
{
    $ruta = rutaSegura($rutaRelativa);
    if ($ruta !== null && is_file($ruta)) {
        @unlink($ruta);
    }
}

/**
 * Valida y guarda un archivo subido. Devuelve ['ruta' => ..., 'nombre' => ..., 'ext' => ...].
 * Lanza InvalidArgumentException con un mensaje claro si algo no cumple.
 */
function guardarArchivo(?array $archivo, array $extensiones, int $maxBytes, string $subcarpeta): array
{
    if ($archivo === null || !isset($archivo['error']) || is_array($archivo['error'])) {
        throw new InvalidArgumentException('Selecciona un archivo.');
    }
    switch ($archivo['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            throw new InvalidArgumentException('Selecciona un archivo.');
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            throw new InvalidArgumentException('El archivo es más grande de lo que permite el servidor.');
        default:
            throw new InvalidArgumentException('No se pudo subir el archivo. Intenta de nuevo.');
    }
    if ($archivo['size'] <= 0) {
        throw new InvalidArgumentException('El archivo está vacío.');
    }
    if ($archivo['size'] > $maxBytes) {
        throw new InvalidArgumentException('El archivo pesa más de ' . intdiv($maxBytes, 1048576) . ' MB.');
    }

    $nombreOriginal = basename(str_replace('\\', '/', (string)$archivo['name']));
    $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
    if (!in_array($ext, $extensiones, true)) {
        throw new InvalidArgumentException('Formato no permitido. Solo se aceptan: .' . implode(', .', $extensiones));
    }

    // Se revisa el tipo REAL del archivo, no solo su extensión
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
        if (!in_array($mime, MIMES_PERMITIDOS[$ext] ?? [], true)) {
            throw new InvalidArgumentException('El contenido del archivo no corresponde a un .' . $ext . ' válido.');
        }
    }

    $dir = carpetaStorage($subcarpeta);
    $nuevoNombre = bin2hex(random_bytes(16)) . '.' . $ext;     // nombre aleatorio en el disco
    if (!move_uploaded_file($archivo['tmp_name'], $dir . '/' . $nuevoNombre)) {
        throw new RuntimeException('No se pudo guardar el archivo en el servidor.');
    }

    return [
        'ruta'   => $subcarpeta . '/' . $nuevoNombre,
        'nombre' => mb_substr($nombreOriginal, 0, 255),
        'ext'    => $ext,
    ];
}