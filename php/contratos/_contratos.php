<?php
declare(strict_types=1);

/**
 * Funciones compartidas del módulo Contratos (php/contratos/).
 *
 * Usa las tablas que ya existían en la base: contratos, estados_contrato, documentos, firmas e historial_contratos.
 *
 * Flujo:  Borrador → Enviado → Visto → Firmado        (y Cancelado desde cualquiera menos Firmado)
 *   - Quien tiene el módulo Contratos (hoy solo el rol Administrador) crea el contrato con su PDF, lo envía y lo cancela.
 *   - El cliente ve los suyos (nunca los borradores). Al abrir uno "Enviado" pasa a "Visto"; lo firma dibujando su firma.
 *   - Al firmar se genera una copia del PDF con una hoja de firma al final (el PDF original no se toca) y se avisa
 *     por la campana y por correo.
 *
 * Los documentos viven en Google Drive (ver _drive.php y _documentos.php) o, si este entorno no lo tiene configurado, en
 * /storage/contratos. El navegador nunca los abre directo: pasan por archivo.php, que revisa el permiso.
 * Los contratos del sistema anterior guardaban la ruta "uploads/contratos/<archivo>": se buscan en /storage/contratos.
 */

require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_notificaciones.php';
require_once __DIR__ . '/../rh/_storage.php';                 // guardar y entregar archivos de /storage
require_once __DIR__ . '/../tickets/_correo_tickets.php';     // urlIntranet() y la plantilla de correo
require_once __DIR__ . '/_documentos.php';                    // dónde se guardan los documentos (Google Drive)

const ESTADO_BORRADOR  = 'Borrador';
const ESTADO_ENVIADO   = 'Enviado';
const ESTADO_VISTO     = 'Visto';
const ESTADO_FIRMADO   = 'Firmado';
const ESTADO_CANCELADO = 'Cancelado';

const CARPETA_CONTRATOS = 'contratos';             // dentro de /storage
const MAX_PDF_CONTRATO  = 10 * 1024 * 1024;        // 10 MB
const MAX_FIRMA_BYTES   = 512 * 1024;              // la imagen de una firma pesa unos pocos KB

/* ------------------------------------------------------------------ permisos */

/**
 * Papel del usuario en Contratos:
 *   'admin'   → tiene el módulo Contratos: ve todos, crea, envía y cancela
 *   'cliente' → ve y firma los suyos
 *   null      → sin acceso
 */
function nivelContratos(array $sesion): ?string
{
    if (($sesion['tipo'] ?? '') === 'cliente') {
        return 'cliente';
    }
    return tieneModulo($sesion, MOD_CONTRATOS) ? 'admin' : null;
}

function exigirNivelContratos(array $sesion, string ...$niveles): string
{
    $nivel = nivelContratos($sesion);
    if ($nivel === null || !in_array($nivel, $niveles, true)) {
        responder(403, ['ok' => false, 'error' => 'No tienes permiso para esta acción.']);
    }
    return $nivel;
}

/** Respuesta de error de los endpoints de Contratos: datos mal (422), no se puede en ese estado (409), Drive (503). */
function responderErrorContratos(Throwable $e, string $contexto): never
{
    $codigo = match (true) {
        $e instanceof InvalidArgumentException => 422,
        $e instanceof LogicException           => 409,
        $e instanceof ErrorDrive               => 503,
        default                                => null,
    };
    if ($codigo === null) {
        errorInterno($e, $contexto);
    }
    responder($codigo, ['ok' => false, 'error' => $e->getMessage()]);
}

/* ------------------------------------------------------------------ consultas */

function idEstadoContrato(mysqli $c, string $nombre): int
{
    $st = $c->prepare('SELECT id_estado FROM estados_contrato WHERE nombre = ? LIMIT 1');
    $st->bind_param('s', $nombre);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    if (!$f) {
        throw new RuntimeException("Falta el estado de contrato «{$nombre}» en la tabla estados_contrato.");
    }
    return (int)$f['id_estado'];
}

/** Contratos que puede ver el usuario (o solo uno con $idContrato), ya en el formato de la pantalla. */
function consultarContratos(mysqli $c, array $sesion, ?int $idContrato = null): array
{
    $sql = 'SELECT c.id_contrato, c.folio, c.id_cliente, c.titulo, c.descripcion, c.observaciones,
                   c.fecha_creacion, c.fecha_actualizacion, c.fecha_limite, c.fecha_firma,
                   ec.nombre AS estado, ec.color,
                   cl.nombre_empresa, cl.nombre_contacto, cl.correo AS correo_cliente, cl.telefono AS telefono_cliente,
                   e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am
            FROM contratos c
            INNER JOIN estados_contrato ec ON ec.id_estado = c.id_estado
            INNER JOIN clientes cl ON cl.id_cliente = c.id_cliente
            LEFT JOIN empleados e ON e.id_empleado = c.id_empleado
            WHERE 1 = 1';
    $tipos = '';
    $valores = [];
    if (nivelContratos($sesion) === 'cliente') {
        // El cliente solo ve los suyos y nunca los borradores
        $sql .= ' AND c.id_cliente = ? AND ec.nombre <> ?';
        $tipos .= 'is';
        $valores[] = (int)$sesion['id'];
        $valores[] = ESTADO_BORRADOR;
    }
    if ($idContrato !== null) {
        $sql .= ' AND c.id_contrato = ?';
        $tipos .= 'i';
        $valores[] = $idContrato;
    }
    $sql .= ' ORDER BY c.fecha_creacion DESC, c.id_contrato DESC';

    $st = $c->prepare($sql);
    if ($tipos !== '') {
        $st->bind_param($tipos, ...$valores);
    }
    $st->execute();
    return array_map('contratoParaPantalla', $st->get_result()->fetch_all(MYSQLI_ASSOC));
}

function contratoParaPantalla(array $f): array
{
    $estado = (string)$f['estado'];
    $limite = $f['fecha_limite'] !== null ? (string)$f['fecha_limite'] : null;
    $pendiente = in_array($estado, [ESTADO_ENVIADO, ESTADO_VISTO], true);
    return [
        'id'             => (int)$f['id_contrato'],
        'folio'          => (string)$f['folio'],
        'titulo'         => (string)$f['titulo'],
        'descripcion'    => (string)($f['descripcion'] ?? ''),
        'observaciones'  => (string)($f['observaciones'] ?? ''),
        'estado'         => $estado,
        'color'          => preg_match('/^#[0-9A-Fa-f]{6}$/', (string)$f['color']) ? (string)$f['color'] : '#6B7280',
        'idCliente'      => (int)$f['id_cliente'],
        'empresa'        => (string)$f['nombre_empresa'],
        'contacto'       => (string)$f['nombre_contacto'],
        'correoCliente'  => (string)$f['correo_cliente'],
        'telefono'       => (string)($f['telefono_cliente'] ?? ''),
        'creadoPor'      => nombreEmpleado($f['e_n'] ?? null, $f['e_ap'] ?? null, $f['e_am'] ?? null) ?: '—',
        'fechaCreacion'  => (string)$f['fecha_creacion'],
        'fechaLimite'    => $limite,
        'fechaFirma'     => $f['fecha_firma'] !== null ? (string)$f['fecha_firma'] : null,
        // Sigue sin firmarse y ya pasó la fecha límite
        'vencido'        => $pendiente && $limite !== null && $limite < date('Y-m-d'),
        'pendiente'      => $pendiente,
    ];
}

/** El contrato, si el usuario puede verlo; si no, responde 404 (no se revela si existe). */
function contratoOFalla(mysqli $c, array $sesion, int $idContrato): array
{
    $lista = $idContrato > 0 ? consultarContratos($c, $sesion, $idContrato) : [];
    if ($lista === []) {
        responder(404, ['ok' => false, 'error' => 'El contrato no existe o no tienes acceso a él.']);
    }
    return $lista[0];
}

function registrarHistorialContrato(mysqli $c, int $idContrato, ?string $anterior, string $nuevo, string $comentario): void
{
    $st = $c->prepare(
        'INSERT INTO historial_contratos (id_contrato, estado_anterior, estado_nuevo, comentario, fecha_cambio)
         VALUES (?, ?, ?, ?, NOW())'
    );
    $st->bind_param('isss', $idContrato, $anterior, $nuevo, $comentario);
    $st->execute();
}

/** Cambia el estado y deja el movimiento en el historial. */
function cambiarEstadoContrato(mysqli $c, array $contrato, string $nuevo, string $comentario): void
{
    $idEstado = idEstadoContrato($c, $nuevo);
    $st = $c->prepare('UPDATE contratos SET id_estado = ?, fecha_actualizacion = NOW() WHERE id_contrato = ?');
    $st->bind_param('ii', $idEstado, $contrato['id']);
    $st->execute();
    registrarHistorialContrato($c, (int)$contrato['id'], $contrato['estado'], $nuevo, $comentario);
}

/** Documentos vigentes del contrato: primero el contrato (el más reciente: si ya se firmó, la copia firmada) y luego los anexos. */
function documentosContrato(mysqli $c, array $sesion, array $contrato): array
{
    $esAdmin = nivelContratos($sesion) === 'admin';
    $st = $c->prepare(
        "SELECT id_documento, nombre_archivo, tipo_documento, extension, tamano_bytes, fecha_subida FROM documentos
         WHERE id_contrato = ? AND estado <> 'Eliminado'
         ORDER BY tipo_documento = 'Anexo', fecha_subida DESC, id_documento DESC"
    );
    $st->bind_param('i', $contrato['id']);
    $st->execute();
    return array_map(static fn(array $f): array => [
        'id'            => (int)$f['id_documento'],
        'nombre'        => (string)$f['nombre_archivo'],
        'tipo'          => (string)$f['tipo_documento'],
        'tamano'        => $f['tamano_bytes'] !== null ? (int)$f['tamano_bytes'] : null,
        'fecha'         => (string)$f['fecha_subida'],
        'url'           => 'php/contratos/archivo.php?id=' . (int)$f['id_documento'],
        'seVe'          => in_array($f['extension'], ['pdf', 'png', 'jpg', 'jpeg'], true),   // el navegador lo puede mostrar
        'puedeEliminar' => $esAdmin && puedeEliminarDocumento($contrato, (string)$f['tipo_documento']),
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));
}

/** Firma registrada del contrato (la imagen va como data URL, solo si es un PNG válido). */
function firmaContrato(mysqli $c, int $idContrato): ?array
{
    $st = $c->prepare('SELECT firma_digital, fecha_firma, ip_firma FROM firmas WHERE id_contrato = ? ORDER BY fecha_firma DESC, id_firma DESC LIMIT 1');
    $st->bind_param('i', $idContrato);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    if (!$f) {
        return null;
    }
    $imagen = (string)$f['firma_digital'];
    return [
        'fecha'  => (string)$f['fecha_firma'],
        'ip'     => (string)($f['ip_firma'] ?? ''),
        'imagen' => preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $imagen) ? $imagen : null,
    ];
}

function historialContrato(mysqli $c, int $idContrato): array
{
    $st = $c->prepare(
        'SELECT estado_anterior, estado_nuevo, comentario, fecha_cambio FROM historial_contratos
         WHERE id_contrato = ? ORDER BY fecha_cambio DESC, id_historial DESC'
    );
    $st->bind_param('i', $idContrato);
    $st->execute();
    return array_map(static fn(array $f): array => [
        'anterior'   => (string)($f['estado_anterior'] ?? ''),
        'estado'     => (string)$f['estado_nuevo'],
        'comentario' => (string)($f['comentario'] ?? ''),
        'fecha'      => (string)$f['fecha_cambio'],
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));
}

/* ------------------------------------------------------------------ archivos */

/**
 * Ruta dentro de /storage de un documento. Los del sistema anterior ("uploads/contratos/x.pdf") se buscan
 * en /storage/contratos con el mismo nombre de archivo.
 */
function rutaDocumentoContrato(string $rutaLocal): string
{
    $rutaLocal = str_replace('\\', '/', $rutaLocal);
    if (str_starts_with($rutaLocal, CARPETA_CONTRATOS . '/')) {
        return $rutaLocal;
    }
    return CARPETA_CONTRATOS . '/' . basename($rutaLocal);
}

/**
 * Valida la firma que dibujó el cliente (data URL de un PNG) y devuelve los bytes del PNG.
 * Lanza InvalidArgumentException si no es una imagen PNG razonable.
 */
function bytesDeFirma(string $dataUrl): string
{
    if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        throw new InvalidArgumentException('La firma no tiene un formato válido. Vuelve a dibujarla.');
    }
    $bytes = base64_decode($m[1], true);
    if ($bytes === false || strlen($bytes) < 67 || strlen($bytes) > MAX_FIRMA_BYTES) {
        throw new InvalidArgumentException('La firma no tiene un formato válido. Vuelve a dibujarla.');
    }
    // Firma PNG + bloque IHDR con un tamaño de imagen razonable
    if (substr($bytes, 0, 8) !== "\x89PNG\r\n\x1a\n" || substr($bytes, 12, 4) !== 'IHDR') {
        throw new InvalidArgumentException('La firma no tiene un formato válido. Vuelve a dibujarla.');
    }
    $dim = unpack('Nancho/Nalto', substr($bytes, 16, 8));
    if ($dim['ancho'] < 50 || $dim['alto'] < 20 || $dim['ancho'] > 3000 || $dim['alto'] > 2000) {
        throw new InvalidArgumentException('La firma no tiene un tamaño válido. Vuelve a dibujarla.');
    }
    return $bytes;
}

/** Texto UTF-8 → Latin-1 para FPDF (lo que no exista en Latin-1 sale como "?"). */
function textoPdf(string $t): string
{
    return mb_convert_encoding($t, 'ISO-8859-1', 'UTF-8');
}

/**
 * Genera la copia firmada: todas las páginas del PDF original + una hoja de firma electrónica al final.
 * Si el PDF original no se puede leer (algunos PDF modernos usan una compresión que FPDI no abre), se genera
 * solo la hoja de firma como "constancia". El PDF original nunca se modifica.
 *
 * $rutaOriginal = archivo en disco del PDF original (null si ya no existe).
 * Devuelve ['ruta' => ruta en /storage, 'nombre' => nombre para descargar, 'completo' => bool, 'hash' => sha256].
 * Lanza excepción si no se pudo generar nada (la firma igual queda registrada).
 */
function generarPdfFirmado(array $contrato, ?array $docOriginal, ?string $rutaOriginal, string $png, string $ip, string $fechaFirma): array
{
    require_once __DIR__ . '/../../vendor/autoload.php';

    $hashOriginal = $rutaOriginal !== null && is_file($rutaOriginal) ? hash_file('sha256', $rutaOriginal) : '';

    // La firma se acomoda en un recuadro de 102 × 40 mm sin deformarla
    $dim = unpack('Nancho/Nalto', substr($png, 16, 8));
    $escala = min(102 / $dim['ancho'], 40 / $dim['alto']);
    $anchoFirma = $dim['ancho'] * $escala;
    $altoFirma = $dim['alto'] * $escala;

    $tmpFirma = tempnam(sys_get_temp_dir(), 'firma');
    file_put_contents($tmpFirma, $png);
    try {
        $hoja = static function (\setasign\Fpdi\Fpdi $pdf) use ($contrato, $tmpFirma, $ip, $fechaFirma, $hashOriginal, $anchoFirma, $altoFirma): void {
            $pdf->AddPage('P', 'Letter');
            $pdf->SetMargins(20, 20, 20);
            $pdf->SetAutoPageBreak(true, 18);
            $pdf->SetFillColor(200, 16, 46);
            $pdf->Rect(0, 0, 216, 4, 'F');
            $pdf->SetXY(20, 18);
            $pdf->SetTextColor(17, 24, 39);
            $pdf->SetFont('Helvetica', 'B', 17);
            $pdf->Cell(0, 9, textoPdf('Hoja de firma electrónica'), 0, 1);
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->SetTextColor(107, 114, 128);
            $pdf->Cell(0, 6, textoPdf('Innology Services · Contrato ' . $contrato['folio']), 0, 1);
            $pdf->Ln(6);

            $fila = static function (string $etiqueta, string $valor) use ($pdf): void {
                $pdf->SetFont('Helvetica', 'B', 10);
                $pdf->SetTextColor(75, 85, 99);
                $pdf->Cell(42, 7, textoPdf($etiqueta), 0, 0);
                $pdf->SetFont('Helvetica', '', 10);
                $pdf->SetTextColor(17, 24, 39);
                $pdf->MultiCell(0, 7, textoPdf($valor), 0, 'L');
            };
            $fila('Folio:', $contrato['folio']);
            $fila('Contrato:', $contrato['titulo']);
            $fila('Empresa:', $contrato['empresa']);
            $fila('Firmante:', $contrato['contacto']);
            $fila('Correo:', $contrato['correoCliente']);
            $fila('Fecha y hora:', date('d/m/Y H:i:s', strtotime($fechaFirma)) . ' (hora del centro de México)');
            $fila('Dirección IP:', $ip !== '' ? $ip : 'No disponible');
            $pdf->Ln(6);

            $pdf->SetFont('Helvetica', 'B', 10);
            $pdf->SetTextColor(75, 85, 99);
            $pdf->Cell(0, 7, 'Firma:', 0, 1);
            $y = $pdf->GetY() + 2;
            $pdf->SetDrawColor(209, 213, 219);
            $pdf->Rect(20, $y, 110, 46);
            $pdf->Image($tmpFirma, 24 + (102 - $anchoFirma) / 2, $y + 3 + (40 - $altoFirma) / 2, $anchoFirma, $altoFirma, 'PNG');
            $pdf->SetXY(20, $y + 50);

            if ($hashOriginal !== '') {
                $pdf->SetFont('Helvetica', 'B', 9);
                $pdf->SetTextColor(75, 85, 99);
                $pdf->Cell(0, 6, textoPdf('Huella SHA-256 del documento que se firmó:'), 0, 1);
                $pdf->SetFont('Courier', '', 9);
                $pdf->SetTextColor(17, 24, 39);
                $pdf->Cell(0, 5, $hashOriginal, 0, 1);
                $pdf->Ln(2);
            }
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetTextColor(107, 114, 128);
            $pdf->MultiCell(0, 5, textoPdf(
                'El firmante declaró haber leído, comprendido y aceptado el contenido del contrato al firmarlo '
                . 'electrónicamente desde la intranet de Innology Services con su usuario y contraseña.'
            ), 0, 'L');
        };

        $completo = false;
        $pdf = null;
        if ($rutaOriginal !== null && is_file($rutaOriginal)) {
            try {
                $pdf = new \setasign\Fpdi\Fpdi();
                $paginas = $pdf->setSourceFile($rutaOriginal);
                for ($i = 1; $i <= $paginas; $i++) {
                    $tpl = $pdf->importPage($i);
                    $tam = $pdf->getTemplateSize($tpl);
                    $pdf->AddPage($tam['orientation'], [$tam['width'], $tam['height']]);
                    $pdf->useTemplate($tpl, 0, 0, $tam['width'], $tam['height']);
                }
                $completo = true;
            } catch (Throwable $e) {
                error_log('[Innology] Contrato ' . $contrato['folio'] . ': no se pudo leer el PDF original (' . $e->getMessage() . '). Se genera solo la constancia de firma.');
                $pdf = null;
            }
        }
        $pdf ??= new \setasign\Fpdi\Fpdi();
        $pdf->SetTitle(textoPdf('Contrato ' . $contrato['folio'] . ' firmado'));
        $pdf->SetAuthor('Innology Services');
        $hoja($pdf);

        $dir = carpetaStorage(CARPETA_CONTRATOS);
        $archivo = bin2hex(random_bytes(16)) . '.pdf';
        $pdf->Output('F', $dir . '/' . $archivo);
    } finally {
        @unlink($tmpFirma);
    }

    $base = $docOriginal !== null ? pathinfo((string)$docOriginal['nombre_archivo'], PATHINFO_FILENAME) : $contrato['folio'];
    $nombre = $completo ? "{$base} (firmado).pdf" : "Constancia de firma {$contrato['folio']}.pdf";
    return [
        'ruta'     => CARPETA_CONTRATOS . '/' . $archivo,
        'nombre'   => mb_substr($nombre, 0, 255),
        'completo' => $completo,
        'hash'     => hash_file('sha256', $dir . '/' . $archivo),
    ];
}

/* ------------------------------------------------------------------ correos */

function enlaceContrato(mysqli $c, string $folio): string
{
    return urlIntranet($c) . '/intranet.html#contrato=' . rawurlencode($folio);
}

function filasCorreoContrato(array $contrato): array
{
    $filas = [
        'Folio'    => $contrato['folio'],
        'Contrato' => $contrato['titulo'],
        'Empresa'  => $contrato['empresa'],
    ];
    if ($contrato['fechaLimite'] !== null) {
        $filas['Fecha límite'] = date('d/m/Y', strtotime($contrato['fechaLimite']));
    }
    $descripcion = trim($contrato['descripcion']);
    if ($descripcion !== '') {
        $filas['Descripción'] = mb_strlen($descripcion) > 400 ? rtrim(mb_substr($descripcion, 0, 400)) . '…' : $descripcion;
    }
    return $filas;
}

/** Arma y envía un correo de contrato. Devuelve null si salió, o el motivo por el que no. Nunca lanza excepciones. */
function enviarCorreoContrato(
    mysqli $c, string $destinatario, string $tipo, string $nombre, string $titulo, string $intro, array $filas,
    string $boton, string $url, string $asunto, array $adjuntos = []
): ?string {
    try {
        [$texto, $html] = plantillaCorreoTicket([
            'tipo'    => $tipo,
            'empresa' => (configuracionCorreo($c)['empresa'] ?? '') ?: EMPRESA_INNOLOGY,
            'seccion' => 'Contratos',
            'titulo'  => $titulo,
            'nombre'  => $nombre,
            'intro'   => $intro,
            'filas'   => $filas,
            'boton'   => $boton,
            'url'     => $url,
        ]);
        $error = intentarCorreo($c, [$destinatario], $asunto, $texto, $html, null, $adjuntos);
    } catch (Throwable $e) {
        $error = 'Error inesperado al enviar: ' . $e->getMessage();
    }
    if ($error !== null) {
        error_log("[Innology] Correo de contrato ({$tipo}) a {$destinatario}: {$error}");
    }
    return $error;
}
