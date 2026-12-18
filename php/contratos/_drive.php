<?php
declare(strict_types=1);

/**
 * Google Drive para los documentos de contratos (Drive API v3, OAuth 2.0 con una cuenta de la empresa).
 *
 *   Carpeta principal / Cliente / Año / archivo
 *
 * - Configuración y token: carpeta "innology-privado", fuera de la carpeta pública (ver php/google_drive.example.php).
 * - Permiso que se pide a Google: drive.file → la intranet solo ve lo que ella misma creó, no el resto del Drive.
 * - Las carpetas se identifican por ID (tabla drive_carpetas) y llevan una marca privada (appProperties) para volver a
 *   encontrarlas si la base no alcanzó a guardar el ID. Un candado evita crear la misma carpeta dos veces.
 * - Nunca se crean permisos ni enlaces públicos, y los ID de Drive no se mandan al navegador.
 */

/** Error de Drive con un mensaje que se le puede mostrar al usuario (el detalle técnico va al log). */
final class ErrorDrive extends RuntimeException
{
}

const CARPETA_PRIVADA = 'innology-privado';
const MIME_CARPETA_DRIVE = 'application/vnd.google-apps.folder';

/* ------------------------------------------------------------------ configuración */

/** ¿La ruta está dentro de lo que publica el servidor web? */
function rutaEsPublica(string $ruta): bool
{
    $normal = static fn(string $r): string => rtrim(strtolower(str_replace('\\', '/', $r)), '/') . '/';
    if (preg_match('#/(htdocs|public_html)/#', $normal($ruta)) === 1) {
        return true;
    }
    $raizWeb = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    $raizWeb = $raizWeb !== '' ? (realpath($raizWeb) ?: $raizWeb) : '';
    return $raizWeb !== '' && str_starts_with($normal($ruta), $normal($raizWeb));
}

/**
 * Carpeta privada del entorno, o null si no existe. Se busca "innology-privado" subiendo desde el proyecto, saltando
 * lo que sea público. Si hiciera falta otra ruta, se define en php/conexion.php:  const RUTA_PRIVADA = '...';
 */
function carpetaPrivada(): ?string
{
    if (defined('RUTA_PRIVADA')) {
        $ruta = realpath((string)constant('RUTA_PRIVADA'));
        return $ruta !== false && !rutaEsPublica($ruta) ? $ruta : null;
    }
    $dir = dirname(__DIR__, 2);
    for ($i = 0; $i < 6 && dirname($dir) !== $dir; $i++) {
        $dir = dirname($dir);
        $ruta = @is_dir($dir . '/' . CARPETA_PRIVADA) ? realpath($dir . '/' . CARPETA_PRIVADA) : false;
        if ($ruta !== false && !rutaEsPublica($ruta)) {
            return $ruta;
        }
    }
    return null;
}

/** Datos de google_drive.php y lo que le falta para poder usarse. ['conf' => ?array, 'dir' => ?string, 'falta' => string[]] */
function configuracionDrive(): array
{
    $dir = carpetaPrivada();
    $archivo = $dir !== null ? $dir . '/google_drive.php' : '';
    if ($archivo === '' || !is_file($archivo)) {
        return ['conf' => null, 'dir' => $dir, 'falta' => ['google_drive.php']];
    }
    $conf = (static fn(): mixed => include $archivo)();
    $conf = is_array($conf) ? array_map(static fn(mixed $v): string => trim((string)$v), $conf) : [];
    $conf += ['entorno' => 'local', 'carpeta_principal' => '', 'carpeta_principal_id' => ''];
    if ($conf['carpeta_principal'] === '') {
        $conf['carpeta_principal'] = 'Contratos Innology';
    }
    $falta = array_values(array_filter(
        ['client_id', 'client_secret', 'redirect_uri', 'cuenta_empresa'],
        static fn(string $k): bool => ($conf[$k] ?? '') === ''
    ));
    return ['conf' => $conf, 'dir' => $dir, 'falta' => $falta];
}

/** Drive listo para usarse, o null si este entorno no lo tiene configurado (los archivos se guardan en el hosting). */
function driveContratos(mysqli $c): ?DriveContratos
{
    $d = configuracionDrive();
    if ($d['conf'] === null || $d['falta'] !== []) {
        return null;
    }
    return new DriveContratos($c, $d['conf'], (string)$d['dir']);
}

/* ------------------------------------------------------------------ conexión */

final class DriveContratos
{
    private ?\Google\Client $cliente = null;
    private ?\Google\Service\Drive $servicio = null;
    private string $instancia;

    public function __construct(private mysqli $c, private array $conf, private string $dir)
    {
        $autoload = __DIR__ . '/../../vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new ErrorDrive('Falta la carpeta vendor/ en el servidor. Avisa al administrador.');
        }
        require_once $autoload;
        // Marca de lo que crea ESTE entorno: local y producción nunca tocan los archivos del otro
        $base = (string)$c->query('SELECT DATABASE() AS b')->fetch_assoc()['b'];
        $this->instancia = substr(hash('sha256', $conf['entorno'] . '|' . $base), 0, 16);
    }

    /* ---------- token (archivo cifrado en la carpeta privada) */

    private function clave(): string
    {
        return hash_hkdf('sha256', $this->conf['client_secret'], 32, 'innology-drive-token');
    }

    /** ['token' => ?array, 'cuenta' => ?string, 'carpeta' => ?['id','nombre'], 'autorizado' => ?fecha] */
    private function leerEstado(): array
    {
        $vacio = ['token' => null, 'cuenta' => null, 'carpeta' => null, 'autorizado' => null];
        $crudo = @file_get_contents($this->dir . '/google_drive_token.dat');
        $caja = $crudo !== false ? json_decode($crudo, true) : null;
        if (!is_array($caja) || !isset($caja['iv'], $caja['sello'], $caja['datos'])) {
            return $vacio;
        }
        $texto = openssl_decrypt(
            (string)base64_decode((string)$caja['datos']), 'aes-256-gcm', $this->clave(), OPENSSL_RAW_DATA,
            (string)base64_decode((string)$caja['iv']), (string)base64_decode((string)$caja['sello']), $this->conf['client_id']
        );
        $estado = $texto !== false ? json_decode($texto, true) : null;
        return is_array($estado) ? $estado + $vacio : $vacio;   // otro client_id/secret → hay que volver a autorizar
    }

    private function guardarEstado(array $estado): void
    {
        $iv = random_bytes(12);
        $sello = '';
        $datos = openssl_encrypt((string)json_encode($estado), 'aes-256-gcm', $this->clave(), OPENSSL_RAW_DATA, $iv, $sello, $this->conf['client_id']);
        $caja = json_encode(['iv' => base64_encode($iv), 'sello' => base64_encode($sello), 'datos' => base64_encode((string)$datos)]);
        $archivo = $this->dir . '/google_drive_token.dat';
        $tmp = $archivo . '.' . bin2hex(random_bytes(4)) . '.tmp';
        // Se escribe aparte y se cambia de golpe: nunca queda un token a medias
        if ($datos === false || @file_put_contents($tmp, $caja) === false) {
            throw new ErrorDrive('No se pudo guardar la autorización de Google Drive: revisa que PHP pueda escribir en la carpeta ' . CARPETA_PRIVADA . '.');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $archivo)) {
            @unlink($tmp);
            throw new ErrorDrive('No se pudo guardar la autorización de Google Drive. Intenta de nuevo.');
        }
    }

    /** Solo un proceso a la vez lee, renueva o cambia el token. */
    private function conCandadoToken(callable $f): mixed
    {
        $candado = @fopen($this->dir . '/google_drive_token.lock', 'c');
        if ($candado === false || !flock($candado, LOCK_EX)) {
            throw new ErrorDrive('PHP no puede escribir en la carpeta ' . CARPETA_PRIVADA . '. Avisa al administrador.');
        }
        try {
            return $f();
        } finally {
            flock($candado, LOCK_UN);
            fclose($candado);
        }
    }

    private function clienteGoogle(): \Google\Client
    {
        $g = new \Google\Client(['retry' => ['retries' => 2, 'initial_delay' => 1, 'max_delay' => 4]]);
        $g->setApplicationName('Intranet Innology');
        $g->setClientId($this->conf['client_id']);
        $g->setClientSecret($this->conf['client_secret']);
        $g->setRedirectUri($this->conf['redirect_uri']);
        $g->setScopes([\Google\Service\Drive::DRIVE_FILE]);
        $g->setAccessType('offline');
        $g->setPrompt('consent');
        $g->setHttpClient(new \GuzzleHttp\Client([
            'base_uri' => 'https://www.googleapis.com', 'http_errors' => false, 'connect_timeout' => 10, 'timeout' => 90,
        ]));
        return $g;
    }

    /** Pone un token vigente en el cliente; si venció (o $forzar), lo renueva y lo guarda. */
    private function conectar(bool $forzar = false): void
    {
        $this->conCandadoToken(function () use ($forzar): void {
            $estado = $this->leerEstado();
            $token = $estado['token'];
            if (!is_array($token) || empty($token['refresh_token'])) {
                throw new ErrorDrive('Falta autorizar la cuenta de Google Drive de la empresa. Avisa al administrador.');
            }
            $this->cliente ??= $this->clienteGoogle();
            $vence = (int)($token['created'] ?? 0) + (int)($token['expires_in'] ?? 0);
            if ($forzar || $vence - 300 < time()) {
                try {
                    $nuevo = $this->cliente->fetchAccessTokenWithRefreshToken($token['refresh_token']);
                } catch (Throwable $e) {
                    error_log('[Innology] Drive, renovar token: ' . $e->getMessage());
                    throw new ErrorDrive('No se pudo conectar con Google Drive. Intenta de nuevo en un momento.');
                }
                if (empty($nuevo['access_token'])) {
                    $motivo = (string)($nuevo['error'] ?? 'sin respuesta');
                    error_log('[Innology] Drive, renovar token: ' . $motivo);
                    throw new ErrorDrive($motivo === 'invalid_grant'
                        ? 'Google retiró la autorización de la cuenta de Drive. El administrador debe autorizarla de nuevo en el Panel de contratos.'
                        : 'No se pudo renovar la conexión con Google Drive. Avisa al administrador.');
                }
                $token = $nuevo + ['refresh_token' => $token['refresh_token']];
                $estado['token'] = $token;
                $this->guardarEstado($estado);
            }
            $this->cliente->setAccessToken($token);
            $this->servicio = new \Google\Service\Drive($this->cliente);
        });
    }

    /** Ejecuta una llamada a Drive. $f recibe el servicio. Los 404 y 409 se relanzan para que decida quien llama. */
    private function llamar(callable $f): mixed
    {
        if ($this->servicio === null) {
            $this->conectar();
        }
        for ($intento = 1; ; $intento++) {
            try {
                return $f($this->servicio);
            } catch (\Google\Service\Exception $e) {
                if ($e->getCode() === 401 && $intento === 1) {
                    $this->conectar(true);   // el token dejó de servir antes de tiempo
                    continue;
                }
                if (in_array($e->getCode(), [404, 409], true)) {
                    throw $e;
                }
                $razones = array_column($e->getErrors() ?? [], 'reason');
                error_log('[Innology] Drive (' . $e->getCode() . '): ' . implode(', ', $razones) . ' ' . $e->getMessage());
                throw new ErrorDrive(match (true) {
                    in_array('storageQuotaExceeded', $razones, true) => 'La cuenta de Google Drive de la empresa ya no tiene espacio.',
                    in_array('accessNotConfigured', $razones, true)  => 'Falta habilitar Google Drive API en el proyecto de Google Cloud.',
                    default => 'Google Drive no aceptó la operación. Intenta de nuevo; si sigue igual, avisa al administrador.',
                });
            } catch (\GuzzleHttp\Exception\GuzzleException $e) {
                error_log('[Innology] Drive, conexión: ' . $e->getMessage());
                throw new ErrorDrive('No se pudo conectar con Google Drive. Intenta de nuevo en un momento.');
            }
        }
    }

    /* ---------- autorización OAuth (solo el administrador) */

    public function urlAutorizacion(string $state, string &$verificador): string
    {
        $g = $this->clienteGoogle();
        $verificador = $g->getOAuth2Service()->generateCodeVerifier();   // PKCE
        $g->setState($state);
        $g->setLoginHint($this->conf['cuenta_empresa']);
        return $g->createAuthUrl();
    }

    /** Cambia el código de Google por los tokens, comprueba que sea la cuenta de la empresa y los guarda. Devuelve el correo. */
    public function autorizar(string $codigo, string $verificador): string
    {
        $g = $this->clienteGoogle();
        try {
            $token = $g->fetchAccessTokenWithAuthCode($codigo, $verificador);
        } catch (Throwable $e) {
            error_log('[Innology] Drive, autorizar: ' . $e->getMessage());
            throw new ErrorDrive('No se pudo conectar con Google. Intenta de nuevo.');
        }
        if (empty($token['access_token'])) {
            error_log('[Innology] Drive, autorizar: ' . (string)($token['error'] ?? 'sin token'));
            throw new ErrorDrive('Google no aceptó la autorización. Revisa client_id, client_secret y redirect_uri, e intenta de nuevo.');
        }
        $rechazar = static function (string $mensaje) use ($g, $token): never {
            try {
                $g->revokeToken($token);
            } catch (Throwable) {
                // da igual: ese token no se guarda
            }
            throw new ErrorDrive($mensaje);
        };
        if (empty($token['refresh_token']) || !str_contains((string)($token['scope'] ?? ''), \Google\Service\Drive::DRIVE_FILE)) {
            $rechazar('Google no dio el permiso completo. Vuelve a autorizar y marca la casilla de acceso a Google Drive.');
        }
        $this->cliente = $g;
        $g->setAccessToken($token);
        $this->servicio = new \Google\Service\Drive($g);
        $correo = (string)$this->llamar(static fn($s) => $s->about->get(['fields' => 'user(emailAddress)']))->getUser()->getEmailAddress();
        if (strcasecmp($correo, $this->conf['cuenta_empresa']) !== 0) {
            $rechazar("Entraste a Google con {$correo}, pero la cuenta configurada es {$this->conf['cuenta_empresa']}. Vuelve a intentar con esa cuenta.");
        }
        $this->conCandadoToken(function () use ($token, $correo): void {
            $estado = $this->leerEstado();
            $this->guardarEstado(['token' => $token, 'cuenta' => $correo, 'autorizado' => date('Y-m-d H:i:s')] + $estado);
        });
        $this->carpetaPrincipal();
        return $correo;
    }

    /** Quita la autorización. Los archivos se quedan en Drive y se vuelven a ver al autorizar otra vez. */
    public function desconectar(): void
    {
        $this->conCandadoToken(function (): void {
            $estado = $this->leerEstado();
            if (is_array($estado['token'])) {
                try {
                    $this->clienteGoogle()->revokeToken($estado['token']);
                } catch (Throwable $e) {
                    error_log('[Innology] Drive, revocar: ' . $e->getMessage());
                }
            }
            $this->guardarEstado(['token' => null, 'autorizado' => null] + $estado);
        });
        $this->servicio = $this->cliente = null;
    }

    /** Para la pantalla: sin llamar a Google y sin datos sensibles. */
    public function resumen(): array
    {
        $estado = $this->leerEstado();
        return [
            'autorizado' => is_array($estado['token']),
            'cuenta'     => $estado['cuenta'] ?? $this->conf['cuenta_empresa'],
            'desde'      => $estado['autorizado'],
            'carpeta'    => $this->conf['carpeta_principal'],
            'entorno'    => $this->conf['entorno'],
        ];
    }

    /* ---------- carpetas */

    private function conCandadoCarpetas(callable $f): mixed
    {
        // El nombre incluye la instancia: GET_LOCK es de todo el servidor MySQL, que en un hosting se comparte
        $nombre = 'innology_drive_' . $this->instancia;
        $st = $this->c->prepare('SELECT GET_LOCK(?, 60) AS ok');
        $st->bind_param('s', $nombre);
        $st->execute();
        if ((int)($st->get_result()->fetch_assoc()['ok'] ?? 0) !== 1) {
            throw new ErrorDrive('Google Drive está ocupado con otra subida. Intenta de nuevo en un momento.');
        }
        try {
            return $f();
        } finally {
            $st = $this->c->prepare('DO RELEASE_LOCK(?)');
            $st->bind_param('s', $nombre);
            $st->execute();
        }
    }

    /** true = existe y se puede usar; false = ya no existe. Si está en la papelera, se detiene: no se crea otra encima. */
    private function carpetaSirve(string $id, string $descripcion): bool
    {
        try {
            $f = $this->llamar(static fn($s) => $s->files->get($id, ['fields' => 'id,mimeType,trashed', 'supportsAllDrives' => true]));
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                return false;
            }
            throw $e;
        }
        if ($f->getTrashed()) {
            throw new ErrorDrive("La carpeta {$descripcion} está en la papelera de Google Drive. Restáurala y vuelve a intentar.");
        }
        return $f->getMimeType() === MIME_CARPETA_DRIVE;
    }

    /** La busca por su marca privada; si no está, la crea. Devuelve el ID. */
    private function buscarOCrearCarpeta(string $nombre, array $marca, ?string $padre): string
    {
        $marca += ['innology_instancia' => $this->instancia];
        $q = ["mimeType = '" . MIME_CARPETA_DRIVE . "'", 'trashed = false'];
        foreach ($marca as $k => $v) {
            $q[] = "appProperties has { key='{$k}' and value='{$v}' }";
        }
        if ($padre !== null) {
            $q[] = "'{$padre}' in parents";
        }
        $lista = $this->llamar(static fn($s) => $s->files->listFiles([
            'q' => implode(' and ', $q), 'fields' => 'files(id)', 'orderBy' => 'createdTime', 'pageSize' => 1,
            'supportsAllDrives' => true, 'includeItemsFromAllDrives' => true,
        ]));
        if (count($lista->getFiles()) > 0) {
            return (string)$lista->getFiles()[0]->getId();
        }
        $meta = new \Google\Service\Drive\DriveFile(['name' => $nombre, 'mimeType' => MIME_CARPETA_DRIVE, 'appProperties' => $marca]);
        if ($padre !== null) {
            $meta->setParents([$padre]);
        }
        return (string)$this->llamar(static fn($s) => $s->files->create($meta, ['fields' => 'id', 'supportsAllDrives' => true]))->getId();
    }

    private function renombrar(string $id, string $nombre): void
    {
        $this->llamar(static fn($s) => $s->files->update($id, new \Google\Service\Drive\DriveFile(['name' => $nombre]), ['fields' => 'id', 'supportsAllDrives' => true]));
    }

    public function carpetaPrincipal(): string
    {
        $fija = $this->conf['carpeta_principal_id'];
        if ($fija !== '') {
            if (!$this->carpetaSirve($fija, 'principal')) {
                throw new ErrorDrive('La carpeta principal configurada no existe o la intranet no tiene acceso a ella. Deja carpeta_principal_id vacío para que se cree sola.');
            }
            return $fija;
        }
        $nombre = $this->conf['carpeta_principal'];
        return $this->conCandadoCarpetas(function () use ($nombre): string {
            $guardada = $this->leerEstado()['carpeta'];
            $id = null;
            if (is_array($guardada) && $this->carpetaSirve((string)$guardada['id'], "«{$guardada['nombre']}»")) {
                if ($guardada['nombre'] === $nombre) {
                    return (string)$guardada['id'];
                }
                $id = (string)$guardada['id'];
                $this->renombrar($id, $nombre);
            }
            $id ??= $this->buscarOCrearCarpeta($nombre, ['innology_tipo' => 'raiz'], null);
            $this->conCandadoToken(fn() => $this->guardarEstado(['carpeta' => ['id' => $id, 'nombre' => $nombre]] + $this->leerEstado()));
            return $id;
        });
    }

    /** Carpeta del cliente ($anio = 0) o del año dentro de la del cliente. */
    private function subcarpeta(int $idCliente, int $anio, string $padre, string $nombre): string
    {
        $st = $this->c->prepare('SELECT drive_id, nombre FROM drive_carpetas WHERE padre_drive_id = ? AND id_cliente = ? AND anio = ?');
        $st->bind_param('sii', $padre, $idCliente, $anio);
        $st->execute();
        $fila = $st->get_result()->fetch_assoc();
        $id = null;
        if ($fila && $this->carpetaSirve((string)$fila['drive_id'], "«{$fila['nombre']}»")) {
            if ($fila['nombre'] === $nombre) {
                return (string)$fila['drive_id'];
            }
            $id = (string)$fila['drive_id'];   // al cliente le cambiaron el nombre: misma carpeta, nombre nuevo
            $this->renombrar($id, $nombre);
        }
        $marca = ['innology_tipo' => $anio === 0 ? 'cliente' : 'anio', 'innology_cliente' => (string)$idCliente];
        $id ??= $this->buscarOCrearCarpeta($nombre, $anio === 0 ? $marca : $marca + ['innology_anio' => (string)$anio], $padre);
        $st = $this->c->prepare(
            'INSERT INTO drive_carpetas (id_cliente, anio, padre_drive_id, drive_id, nombre) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE drive_id = VALUES(drive_id), nombre = VALUES(nombre)'
        );
        $st->bind_param('iisss', $idCliente, $anio, $padre, $id, $nombre);
        $st->execute();
        return $id;
    }

    private function nombreCarpetaCliente(int $idCliente): string
    {
        $st = $this->c->prepare(
            'SELECT nombre_empresa, (SELECT COUNT(*) FROM clientes o WHERE o.nombre_empresa = c.nombre_empresa) AS iguales
             FROM clientes c WHERE id_cliente = ?'
        );
        $st->bind_param('i', $idCliente);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f) {
            throw new InvalidArgumentException('El cliente del contrato no existe.');
        }
        $nombre = trim((string)preg_replace('#[\x00-\x1F/\\\\]+#u', ' ', (string)$f['nombre_empresa'])) ?: 'Cliente';
        // Dos clientes con la misma empresa: se distinguen por su número
        return (int)$f['iguales'] > 1 ? "{$nombre} (cliente {$idCliente})" : $nombre;
    }

    /** ID de la carpeta Principal / Cliente / Año (crea lo que falte). */
    public function carpetaDe(int $idCliente, int $anio): string
    {
        $nombre = $this->nombreCarpetaCliente($idCliente);
        $raiz = $this->carpetaPrincipal();
        return $this->conCandadoCarpetas(function () use ($idCliente, $anio, $nombre, $raiz): string {
            $delCliente = $this->subcarpeta($idCliente, 0, $raiz, $nombre);
            return $this->subcarpeta($idCliente, $anio, $delCliente, (string)$anio);
        });
    }

    /* ---------- archivos */

    /**
     * Sube un archivo y comprueba que llegó completo y que no quedó público. Devuelve su ID de Drive.
     * El ID se pide antes de subir: si algo falla a medias (incluso sin respuesta de Google), se sabe qué borrar.
     */
    public function subir(string $ruta, string $nombre, string $mime, string $carpeta): string
    {
        $bytes = file_get_contents($ruta);
        if ($bytes === false) {
            throw new RuntimeException('No se pudo leer el archivo por subir.');
        }
        $id = (string)$this->llamar(static fn($s) => $s->files->generateIds(['count' => 1, 'space' => 'drive', 'type' => 'files']))->getIds()[0];
        $campos = 'id,size,md5Checksum,permissions(type)';
        try {
            $meta = new \Google\Service\Drive\DriveFile([
                'id' => $id, 'name' => $nombre, 'mimeType' => $mime, 'parents' => [$carpeta],
                'appProperties' => ['innology_tipo' => 'documento', 'innology_instancia' => $this->instancia],
            ]);
            try {
                $f = $this->llamar(static fn($s) => $s->files->create($meta, [
                    'data' => $bytes, 'mimeType' => $mime, 'uploadType' => 'multipart', 'fields' => $campos, 'supportsAllDrives' => true,
                ]));
            } catch (\Google\Service\Exception $e) {
                if ($e->getCode() !== 409) {
                    throw $e;
                }
                // 409: un reintento encontró que el primer envío sí había llegado
                $f = $this->llamar(static fn($s) => $s->files->get($id, ['fields' => $campos, 'supportsAllDrives' => true]));
            }
            if ((int)$f->getSize() !== strlen($bytes) || !hash_equals(md5($bytes), (string)$f->getMd5Checksum())) {
                throw new ErrorDrive('El archivo no llegó completo a Google Drive. Intenta de nuevo.');
            }
            foreach ($f->getPermissions() ?? [] as $p) {
                if ($p->getType() === 'anyone') {
                    throw new ErrorDrive('La carpeta de Google Drive está compartida con cualquiera que tenga el enlace. Quítale ese acceso antes de guardar contratos.');
                }
            }
            return $id;
        } catch (Throwable $e) {
            $this->borrarSinAvisar($id);
            if ($e instanceof \Google\Service\Exception) {
                error_log('[Innology] Drive, subir: ' . $e->getMessage());
                throw new ErrorDrive('Google Drive no aceptó el archivo. Intenta de nuevo.');
            }
            throw $e;
        }
    }

    /** Borra definitivamente un archivo que no llegó a registrarse. Si no se puede, lo recoge php/cron/drive_huerfanos.php. */
    public function borrarSinAvisar(string $id): void
    {
        try {
            $this->llamar(static fn($s) => $s->files->delete($id, ['supportsAllDrives' => true]));
        } catch (Throwable $e) {
            if ($e->getCode() !== 404) {
                error_log("[Innology] Drive: quedó sin registrar el archivo {$id}: " . $e->getMessage());
            }
        }
    }

    /** Contenido de un archivo. */
    public function descargar(string $id): string
    {
        try {
            $r = $this->llamar(static fn($s) => $s->files->get($id, ['alt' => 'media', 'supportsAllDrives' => true]));
            return (string)$r->getBody();
        } catch (\Google\Service\Exception $e) {
            error_log("[Innology] Drive, descargar {$id}: " . $e->getMessage());
            throw new ErrorDrive('El documento ya no está en Google Drive. Avisa al administrador.');
        }
    }

    /** Datos actuales del archivo en Drive, o null si ya no existe. */
    public function informacion(string $id): ?array
    {
        try {
            $f = $this->llamar(static fn($s) => $s->files->get($id, ['fields' => 'name,size,modifiedTime,trashed', 'supportsAllDrives' => true]));
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw new ErrorDrive('No se pudo consultar el documento en Google Drive.');
        }
        return ['nombre' => (string)$f->getName(), 'tamano' => (int)$f->getSize(), 'modificado' => (string)$f->getModifiedTime(), 'papelera' => (bool)$f->getTrashed()];
    }

    /** Manda a la papelera de Drive (30 días para recuperarlo) o lo saca de ella. Si ya no existe, no es error al eliminar. */
    public function papelera(string $id, bool $mandar = true): void
    {
        $meta = new \Google\Service\Drive\DriveFile();
        $meta->setTrashed($mandar);
        try {
            $this->llamar(static fn($s) => $s->files->update($id, $meta, ['fields' => 'id', 'supportsAllDrives' => true]));
        } catch (\Google\Service\Exception $e) {
            if ($e->getCode() !== 404 || !$mandar) {
                throw new ErrorDrive('Google Drive no pudo eliminar el documento. Intenta de nuevo.');
            }
        }
    }

    /** Archivos que subió este entorno hace más de $horas: [['id', 'nombre', 'creado'], ...] */
    public function archivosSubidos(int $horas): array
    {
        $q = "appProperties has { key='innology_tipo' and value='documento' } and appProperties has { key='innology_instancia' and value='{$this->instancia}' }"
            . " and trashed = false and createdTime < '" . gmdate('Y-m-d\TH:i:s', time() - $horas * 3600) . "'";
        $todos = [];
        $pagina = null;
        do {
            $p = ['q' => $q, 'fields' => 'nextPageToken,files(id,name,createdTime)', 'pageSize' => 200, 'supportsAllDrives' => true, 'includeItemsFromAllDrives' => true];
            if ($pagina !== null) {
                $p['pageToken'] = $pagina;
            }
            $r = $this->llamar(static fn($s) => $s->files->listFiles($p));
            foreach ($r->getFiles() as $f) {
                $todos[] = ['id' => (string)$f->getId(), 'nombre' => (string)$f->getName(), 'creado' => (string)$f->getCreatedTime()];
            }
            $pagina = $r->getNextPageToken() ?: null;
        } while ($pagina !== null);
        return $todos;
    }

    /** Sube, consulta, descarga y borra un archivo de prueba en la carpeta principal. Lanza ErrorDrive si algo falla. */
    public function probar(): void
    {
        $tmp = (string)tempnam(sys_get_temp_dir(), 'drive');
        $id = null;
        try {
            $texto = 'Prueba de la intranet ' . bin2hex(random_bytes(8));
            file_put_contents($tmp, $texto);
            $id = $this->subir($tmp, 'Prueba de conexion.txt', 'text/plain', $this->carpetaPrincipal());
            if ($this->informacion($id) === null || $this->descargar($id) !== $texto) {
                throw new ErrorDrive('El archivo de prueba no se pudo leer de vuelta.');
            }
            $this->llamar(static fn($s) => $s->files->delete($id, ['supportsAllDrives' => true]));
            $id = null;
        } catch (\Google\Service\Exception $e) {
            error_log('[Innology] Drive, probar: ' . $e->getMessage());
            throw new ErrorDrive('La prueba con Google Drive falló. Revisa el log de PHP.');
        } finally {
            @unlink($tmp);
            if ($id !== null) {
                $this->borrarSinAvisar($id);
            }
        }
    }
}
