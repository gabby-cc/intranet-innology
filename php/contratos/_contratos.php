<?php
declare(strict_types=1);

/**
 * Funciones compartidas del módulo Contratos (php/contratos/).
 *
 * Usa las tablas que ya existían en la base: contratos, estados_contrato, documentos, firmas e historial_contratos.
 *
 * Flujo:  Borrador → Enviado → Visto → Firmado por el cliente → Firmado     (y Cancelado desde cualquiera menos Firmado)
 *   - Quien tiene el módulo Contratos (Administrador y Jurídico) crea el contrato con su PDF, lo envía y lo cancela.
 *   - El cliente ve los suyos (nunca los borradores). Al abrir uno "Enviado" pasa a "Visto"; lo firma dibujando su firma.
 *   - Después firma Innology Services: solo un administrador (módulo Contratos + módulo Administración).
 *   - Cada firma genera una copia del PDF con la hoja de firmas al final (el PDF original no se toca) y se avisa
 *     por la campana y por correo. Una firma confirmada ya no se cambia.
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
const ESTADO_FIRMA_CLIENTE = 'Firmado por el cliente';   // falta la firma de Innology (sql/031)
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

/** Firma por Innology Services: solo un administrador (además del módulo Contratos, el módulo Administración). */
function puedeFirmarInnology(array $sesion): bool
{
    return nivelContratos($sesion) === 'admin' && tieneModulo($sesion, MOD_ADMIN);
}

/** ¿Le toca firmar este contrato al usuario? Al cliente, cuando se lo enviaron; a Innology, cuando ya firmó el cliente. */
function puedeFirmar(array $sesion, array $contrato): bool
{
    return nivelContratos($sesion) === 'cliente' ? $contrato['pendiente'] : ($contrato['faltaInnology'] && puedeFirmarInnology($sesion));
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
        'pendiente'      => $pendiente,                              // falta la firma del cliente
        'faltaInnology'  => $estado === ESTADO_FIRMA_CLIENTE,       // ya firmó el cliente; falta Innology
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

/**
 * Firmas del contrato: ['cliente' => ..., 'innology' => ...] (null la que falta). La imagen va como data URL, solo si
 * es un PNG válido; en la de Innology va también el nombre de quien firmó.
 */
function firmasContrato(mysqli $c, int $idContrato): array
{
    $st = $c->prepare(
        'SELECT f.firmante, f.firma_digital, f.fecha_firma, f.ip_firma, e.nombre, e.apellido_paterno, e.apellido_materno
         FROM firmas f LEFT JOIN empleados e ON e.id_empleado = f.id_empleado
         WHERE f.id_contrato = ? ORDER BY f.fecha_firma DESC, f.id_firma DESC'
    );
    $st->bind_param('i', $idContrato);
    $st->execute();
    $firmas = ['cliente' => null, 'innology' => null];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $quien = $f['firmante'] === 'innology' ? 'innology' : 'cliente';
        if ($firmas[$quien] !== null) {
            continue;   // la más reciente
        }
        $imagen = (string)$f['firma_digital'];
        $firmas[$quien] = [
            'fecha'  => (string)$f['fecha_firma'],
            'ip'     => (string)($f['ip_firma'] ?? ''),
            'imagen' => preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $imagen) ? $imagen : null,
            'nombre' => $quien === 'innology' ? (nombreEmpleado($f['nombre'] ?? null, $f['apellido_paterno'] ?? null, $f['apellido_materno'] ?? null) ?: '—') : '',
        ];
    }
    return $firmas;
}

/** Lo que necesita la pantalla del detalle de un contrato (lo devuelven detalle, adjuntar, documento, firmar y ubicacion). */
function datosDetalleContrato(mysqli $c, array $sesion, array $contrato): array
{
    $datos = [
        'contrato'    => $contrato,
        'documentos'  => documentosContrato($c, $sesion, $contrato),
        'firmas'      => firmasContrato($c, (int)$contrato['id']),
        'historial'   => historialContrato($c, (int)$contrato['id']),
        'puedeFirmar' => puedeFirmar($sesion, $contrato),
    ];
    if (nivelContratos($sesion) === 'admin') {
        $doc = documentoPrincipal($c, (int)$contrato['id']);
        $datos['ubicacion'] = [
            'documento' => $doc !== null ? (int)$doc['id_documento'] : null,
            'campos'    => $doc !== null ? ubicacionFirmas($c, (int)$doc['id_documento']) : [],
            'editable'  => $doc !== null && ubicacionEditable($contrato),
        ];
    }
    return $datos;
}

/* ------------------------------------------------------------------ firmas dentro del PDF (sql/032) */

const CAMPOS_UBICACION = ['firma_cliente', 'firma_innology', 'fecha'];

/**
 * Dónde van la firma del cliente, la de Innology y la fecha dentro del PDF $idDocumento:
 * ['firma_cliente' => ['pagina' => 2, 'x' => 0.1, 'y' => 0.2, 'ancho' => 0.3, 'alto' => 0.08], ...] (fracciones de la
 * página desde arriba a la izquierda). Sin sql/032 o sin ubicar, [] (solo se agrega la hoja de firmas).
 */
function ubicacionFirmas(mysqli $c, int $idDocumento): array
{
    try {
        $st = $c->prepare('SELECT campo, pagina, x, y, ancho, alto FROM contrato_ubicacion_firmas WHERE id_documento = ?');
        $st->bind_param('i', $idDocumento);
        $st->execute();
        $filas = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $e) {
        error_log('[Innology] Ubicación de firmas: ' . $e->getMessage() . ' (¿falta ejecutar sql/032?)');
        return [];
    }
    $campos = [];
    foreach ($filas as $f) {
        $campos[(string)$f['campo']] = [
            'pagina' => (int)$f['pagina'], 'x' => (float)$f['x'], 'y' => (float)$f['y'],
            'ancho'  => (float)$f['ancho'], 'alto' => (float)$f['alto'],
        ];
    }
    return $campos;
}

/** Se puede cambiar dónde van las firmas mientras nadie haya firmado. */
function ubicacionEditable(array $contrato): bool
{
    return in_array($contrato['estado'], [ESTADO_BORRADOR, ESTADO_ENVIADO, ESTADO_VISTO], true);
}

/** "2026-12-22 10:15:00" → "22 de diciembre de 2026" */
function fechaLargaContrato(string $fecha): string
{
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $ts = strtotime($fecha);
    return (int)date('j', $ts) . ' de ' . $meses[(int)date('n', $ts) - 1] . ' de ' . date('Y', $ts);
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
 * Genera la copia firmada: todas las páginas del PDF original + la hoja de firmas electrónicas al final.
 * Si el PDF original no se puede leer (algunos PDF modernos usan una compresión que FPDI no abre), se genera
 * solo la hoja de firmas como "constancia". El PDF original nunca se modifica.
 *
 * $rutaOriginal = archivo en disco del PDF original (null si ya no existe).
 * $firmas = bloques de la hoja, en orden:
 *     ['titulo' => 'Firma del cliente', 'filas' => ['Firmante:' => ..., ...], 'png' => bytes de la imagen]
 *     ['titulo' => 'Firma de Innology Services', 'pendiente' => 'texto']   ← la que todavía falta
 *   Con 'campo' => 'firma_cliente' / 'firma_innology', la firma también se dibuja dentro del contrato si $ubicacion dice dónde.
 * $final = true cuando ya firmaron las dos partes (cambia el nombre del archivo).
 * $ubicacion = ubicacionFirmas() del PDF original; $fechaContrato = con qué fecha se llena el recuadro "fecha" (null: se deja).
 * Devuelve ['ruta' => ruta en /storage, 'nombre' => nombre para descargar, 'completo' => bool, 'hash' => sha256].
 * Lanza excepción si no se pudo generar nada (la firma igual queda registrada).
 */
function generarPdfFirmado(array $contrato, ?array $docOriginal, ?string $rutaOriginal, array $firmas, bool $final,
    array $ubicacion = [], ?string $fechaContrato = null): array
{
    require_once __DIR__ . '/../../vendor/autoload.php';

    $hashOriginal = $rutaOriginal !== null && is_file($rutaOriginal) ? hash_file('sha256', $rutaOriginal) : '';

    $temporales = [];
    try {
        // Cada firma se acomoda en un recuadro de 84 × 28 mm sin deformarla
        foreach ($firmas as $i => $f) {
            if (!isset($f['png'])) {
                continue;
            }
            $tmp = (string)tempnam(sys_get_temp_dir(), 'firma');
            file_put_contents($tmp, $f['png']);
            $temporales[] = $tmp;
            $dim = unpack('Nancho/Nalto', substr($f['png'], 16, 8));
            $escala = min(84 / $dim['ancho'], 28 / $dim['alto']);
            $firmas[$i] += ['archivo' => $tmp, 'ancho' => $dim['ancho'] * $escala, 'alto' => $dim['alto'] * $escala,
                            'px' => [$dim['ancho'], $dim['alto']]];
        }

        // Firmas y fecha dentro de una página del contrato, en los recuadros que se ubicaron (mm de la página importada)
        $dentroDelContrato = static function (\setasign\Fpdi\Fpdi $pdf, int $pagina, array $tam) use ($ubicacion, $firmas, $fechaContrato): void {
            foreach ($ubicacion as $campo => $u) {
                if ($u['pagina'] !== $pagina) {
                    continue;
                }
                $x = $u['x'] * $tam['width'];
                $y = $u['y'] * $tam['height'];
                $w = $u['ancho'] * $tam['width'];
                $h = $u['alto'] * $tam['height'];
                if ($campo === 'fecha') {
                    if ($fechaContrato === null) {
                        continue;
                    }
                    // Tapa las rayas "____ de ______ de 20__" y escribe la fecha, del tamaño que quepa
                    $texto = textoPdf(fechaLargaContrato($fechaContrato));
                    $puntos = max(6, min(12, $h * 2.83 * 0.8));
                    $pdf->SetFont('Helvetica', '', $puntos);
                    while ($puntos > 6 && $pdf->GetStringWidth($texto) > $w - 1) {
                        $puntos -= 0.5;
                        $pdf->SetFontSize($puntos);
                    }
                    $pdf->SetFillColor(255, 255, 255);
                    $pdf->Rect($x, $y, $w, $h, 'F');
                    $pdf->SetTextColor(0, 0, 0);
                    $pdf->SetXY($x, $y);
                    $pdf->Cell($w, $h, $texto, 0, 0, 'L');
                    continue;
                }
                foreach ($firmas as $f) {
                    if (($f['campo'] ?? null) !== $campo || !isset($f['archivo'])) {
                        continue;
                    }
                    // La firma, sin deformarla, centrada en su recuadro
                    $escala = min($w / $f['px'][0], $h / $f['px'][1]);
                    $iw = $f['px'][0] * $escala;
                    $ih = $f['px'][1] * $escala;
                    $pdf->Image($f['archivo'], $x + ($w - $iw) / 2, $y + ($h - $ih) / 2, $iw, $ih, 'PNG');
                }
            }
        };

        $hoja = static function (\setasign\Fpdi\Fpdi $pdf) use ($contrato, $firmas, $hashOriginal): void {
            $pdf->AddPage('P', 'Letter');
            $pdf->SetMargins(20, 20, 20);
            $pdf->SetAutoPageBreak(true, 18);
            $pdf->SetFillColor(200, 16, 46);
            $pdf->Rect(0, 0, 216, 4, 'F');
            $pdf->SetXY(20, 18);
            $pdf->SetTextColor(17, 24, 39);
            $pdf->SetFont('Helvetica', 'B', 17);
            $pdf->Cell(0, 9, textoPdf('Hoja de firmas electrónicas'), 0, 1);
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->SetTextColor(107, 114, 128);
            $pdf->Cell(0, 6, textoPdf('Innology Services · Contrato ' . $contrato['folio']), 0, 1);
            $pdf->Ln(4);

            $fila = static function (string $etiqueta, string $valor) use ($pdf): void {
                $pdf->SetFont('Helvetica', 'B', 10);
                $pdf->SetTextColor(75, 85, 99);
                $pdf->Cell(44, 6, textoPdf($etiqueta), 0, 0);
                $pdf->SetFont('Helvetica', '', 10);
                $pdf->SetTextColor(17, 24, 39);
                $pdf->MultiCell(0, 6, textoPdf($valor), 0, 'L');
            };
            $fila('Folio:', $contrato['folio']);
            $fila('Contrato:', $contrato['titulo']);
            $fila('Empresa:', $contrato['empresa']);

            foreach ($firmas as $f) {
                if ($pdf->GetY() > 190) {
                    $pdf->AddPage('P', 'Letter');   // que el recuadro de la firma no se parta entre dos hojas
                }
                $pdf->Ln(4);
                $pdf->SetDrawColor(229, 231, 235);
                $pdf->Line(20, $pdf->GetY(), 196, $pdf->GetY());
                $pdf->Ln(2);
                $pdf->SetFont('Helvetica', 'B', 12);
                $pdf->SetTextColor(17, 24, 39);
                $pdf->Cell(0, 8, textoPdf($f['titulo']), 0, 1);
                if (isset($f['pendiente'])) {
                    $pdf->SetFont('Helvetica', '', 10);
                    $pdf->SetTextColor(107, 114, 128);
                    $pdf->MultiCell(0, 6, textoPdf($f['pendiente']), 0, 'L');
                    continue;
                }
                foreach ($f['filas'] as $etiqueta => $valor) {
                    $fila($etiqueta, (string)$valor);
                }
                $y = $pdf->GetY() + 2;
                $pdf->SetDrawColor(209, 213, 219);
                $pdf->Rect(20, $y, 92, 32);
                $pdf->Image($f['archivo'], 24 + (84 - $f['ancho']) / 2, $y + 2 + (28 - $f['alto']) / 2, $f['ancho'], $f['alto'], 'PNG');
                $pdf->SetXY(20, $y + 34);
            }
            $pdf->Ln(4);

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
                'Cada firmante declaró haber leído, comprendido y aceptado el contenido del contrato al firmarlo '
                . 'electrónicamente desde la intranet de Innology Services con su usuario y contraseña.'
            ), 0, 'L');
        };

        $completo = false;
        $pdf = null;
        if ($rutaOriginal !== null && is_file($rutaOriginal)) {
            try {
                $pdf = new \setasign\Fpdi\Fpdi();
                $pdf->SetAutoPageBreak(false);   // lo que se escribe en las páginas del contrato no debe abrir hojas nuevas
                $paginas = $pdf->setSourceFile($rutaOriginal);
                for ($i = 1; $i <= $paginas; $i++) {
                    $tpl = $pdf->importPage($i);
                    $tam = $pdf->getTemplateSize($tpl);
                    $pdf->AddPage($tam['orientation'], [$tam['width'], $tam['height']]);
                    $pdf->useTemplate($tpl, 0, 0, $tam['width'], $tam['height']);
                    $dentroDelContrato($pdf, $i, $tam);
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
        foreach ($temporales as $tmp) {
            @unlink($tmp);
        }
    }

    $base = $docOriginal !== null ? pathinfo((string)$docOriginal['nombre_archivo'], PATHINFO_FILENAME) : $contrato['folio'];
    $nombre = $completo
        ? ($final ? "{$base} (firmado).pdf" : "{$base} (firmado por el cliente).pdf")
        : ($final ? "Constancia de firmas {$contrato['folio']}.pdf" : "Constancia de firma del cliente {$contrato['folio']}.pdf");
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
