<?php
declare(strict_types=1);

/**
 * Sesión y control de acceso.
 *
 * QUIÉN PUEDE QUÉ LO DECIDE LA BASE DE DATOS, el código solo comprueba:
 *   - roles_modulos     → qué módulos tiene cada rol (se pueden crear roles nuevos sin tocar el código)
 *   - usuario_permisos  → excepciones por persona (puede_ver = 1 concede el módulo, puede_ver = 0 lo quita)
 *   - modulos           → catálogo de módulos (Tickets, RH, Administración...)
 *
 * Uso en cualquier endpoint:
 *   require_once __DIR__ . '/../_auth.php';
 *   $usuario = requerirSesion();                 // cualquier usuario con sesión
 *   $usuario = requerirModulo(MOD_RH);           // solo quien tenga acceso a ese módulo
 *   $usuario['id'] → id del empleado (o del cliente si 'tipo' = 'cliente')
 *
 * El usuario se guarda en $_SESSION['usuario'] al iniciar sesión (login.php) y se vuelve a leer de la
 * base cada vez que se abre la intranet (sesion.php), así un cambio de rol o de permisos se nota al recargar.
 */

require_once __DIR__ . '/_comun.php';

// Valores de `estatus` que significan "cuenta activa" (en minúsculas). En la base: enum('activo','inactivo').
const ESTATUS_ACTIVOS = ['activo', 'activa', 'active', '1'];

// Nombres de la columna `modulos.nombre` que el código necesita comprobar.
const MOD_TICKETS = 'Tickets';          // atender tickets (ver y trabajar los asignados)
const MOD_ADMIN   = 'Administración';   // ver todos los tickets, asignar, cerrar, usuarios, horas y reportes
const MOD_RH      = 'RH';               // módulo de Recursos Humanos
const MOD_COMERCIAL = 'Comercial';      // panel de Gestión Comercial (clientes, alianzas, reuniones...)
const MOD_NOTICIAS  = 'Noticias';       // crear, editar, publicar y eliminar las noticias del Inicio (sql/008)
const MOD_CONTRATOS = 'Contratos';      // crear, enviar y cancelar contratos (los clientes firman los suyos sin este módulo)

// Empresa del personal (empleados). También es la empresa de los tickets internos (sin cliente, ver sql/009).
const EMPRESA_INNOLOGY = 'Innology Services';

/** Días que una solicitud de "¿Olvidaste tu contraseña?" sigue pendiente para el administrador. */
const DIAS_VIGENCIA_RECUPERACION = 7;

// Los clientes no tienen rol: su acceso es siempre su área de tickets.
const MODULOS_CLIENTE = [MOD_TICKETS];

/* ------------------------------------------------------------------ sesión */

function iniciarSesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    // Duración de la sesión inactiva: 8 horas
    ini_set('session.gc_maxlifetime', '28800');

    // Nombre propio para no chocar con las sesiones de otros proyectos del mismo dominio
    session_name('INNOLOGY_SESION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,     // solo por HTTPS cuando el sitio lo use
        'httponly' => true,       // JavaScript no puede leer la cookie
        'samesite' => 'Lax',
    ]);
    session_start();
}

function usuarioActual(): ?array
{
    iniciarSesion();
    return (isset($_SESSION['usuario']) && is_array($_SESSION['usuario'])) ? $_SESSION['usuario'] : null;
}

function requerirSesion(): array
{
    $usuario = usuarioActual();
    if ($usuario === null) {
        responder(401, ['ok' => false, 'error' => 'Tu sesión expiró. Inicia sesión de nuevo.']);
    }
    return $usuario;
}

/* ------------------------------------------------------------------ permisos */

function tieneModulo(array $usuario, string $modulo): bool
{
    return in_array($modulo, $usuario['modulos'] ?? [], true);
}

/** Deja pasar si el usuario tiene acceso a ALGUNO de los módulos indicados. */
function requerirModulo(string ...$modulos): array
{
    $usuario = requerirSesion();
    foreach ($modulos as $modulo) {
        if (tieneModulo($usuario, $modulo)) {
            return $usuario;
        }
    }
    responder(403, ['ok' => false, 'error' => 'No tienes acceso a esta sección.']);
}

/**
 * Qué papel juega el usuario dentro de Tickets, según los módulos que la base le da:
 *   'cliente'   → es un cliente: ve y crea sus propios tickets
 *   'admin'     → tiene el módulo Administración: ve todos, asigna, escala y cierra
 *   'consultor' → tiene el módulo Tickets: ve y trabaja los tickets que le asignaron
 *   null        → no tiene acceso a Tickets
 */
function nivelTickets(array $usuario): ?string
{
    if (($usuario['tipo'] ?? '') === 'cliente') {
        return 'cliente';
    }
    if (tieneModulo($usuario, MOD_ADMIN)) {
        return 'admin';
    }
    if (tieneModulo($usuario, MOD_TICKETS)) {
        return 'consultor';
    }
    return null;
}

/** Condición SQL que dice si un empleado tiene un módulo: por su rol o por un permiso propio. */
function sqlEmpleadoTieneModulo(string $alias = 'e', string $aliasModulo = 'm'): string
{
    return "(
        (EXISTS (SELECT 1 FROM roles_modulos rm WHERE rm.id_rol = {$alias}.id_rol AND rm.id_modulo = {$aliasModulo}.id_modulo)
         AND NOT EXISTS (SELECT 1 FROM usuario_permisos up
                         WHERE up.id_empleado = {$alias}.id_empleado AND up.id_modulo = {$aliasModulo}.id_modulo AND up.puede_ver = 0))
        OR EXISTS (SELECT 1 FROM usuario_permisos up2
                   WHERE up2.id_empleado = {$alias}.id_empleado AND up2.id_modulo = {$aliasModulo}.id_modulo AND up2.puede_ver = 1)
    )";
}

/** Nombres de los módulos a los que tiene acceso un empleado. */
function modulosDeEmpleado(mysqli $c, int $idEmpleado): array
{
    $st = $c->prepare(
        'SELECT m.nombre
         FROM empleados e
         INNER JOIN modulos m ON m.activo = 1
         WHERE e.id_empleado = ? AND ' . sqlEmpleadoTieneModulo('e', 'm') . '
         ORDER BY m.nombre'
    );
    $st->bind_param('i', $idEmpleado);
    $st->execute();
    return array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'nombre');
}

/**
 * Empleados activos con acceso a un módulo (por su rol o por un permiso propio).
 * Con $idEmpleado devuelve solo a esa persona (sirve para validar una selección).
 */
function empleadosConModulo(mysqli $c, string $modulo, ?int $idEmpleado = null): array
{
    $sql = 'SELECT e.id_empleado, e.nombre, e.apellido_paterno, e.apellido_materno, e.correo
            FROM empleados e
            INNER JOIN modulos m ON m.nombre = ? AND m.activo = 1
            WHERE LOWER(TRIM(e.estatus)) IN (\'activo\', \'activa\', \'active\', \'1\') AND ' . sqlEmpleadoTieneModulo('e', 'm');
    if ($idEmpleado !== null) {
        $sql .= ' AND e.id_empleado = ?';
    }
    $sql .= ' ORDER BY e.nombre, e.apellido_paterno';

    $st = $c->prepare($sql);
    if ($idEmpleado !== null) {
        $st->bind_param('si', $modulo, $idEmpleado);
    } else {
        $st->bind_param('s', $modulo);
    }
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/* ------------------------------------------------------------------ usuarios */

function cuentaActiva(mixed $estatus): bool
{
    return in_array(strtolower(trim((string)$estatus)), ESTATUS_ACTIVOS, true);
}

function nombreEmpleado(?string $nombre, ?string $paterno, ?string $materno): string
{
    return trim((string)preg_replace('/\s+/', ' ', ($nombre ?? '') . ' ' . ($paterno ?? '') . ' ' . ($materno ?? '')));
}

/**
 * Lee de la base al usuario (empleado o cliente) y arma el arreglo que viaja a la sesión y al navegador.
 * Devuelve null si ya no existe o su cuenta está inactiva. Nunca incluye la contraseña.
 */
function cargarUsuario(mysqli $c, string $tipo, int $id): ?array
{
    if ($tipo === 'empleado') {
        $st = $c->prepare(
            'SELECT e.id_empleado AS id, e.nombre, e.apellido_paterno, e.apellido_materno, e.correo,
                    e.id_rol, e.foto, e.estatus, r.nombre AS rol
             FROM empleados e
             LEFT JOIN roles r ON r.id_rol = e.id_rol
             WHERE e.id_empleado = ?
             LIMIT 1'
        );
        $st->bind_param('i', $id);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f || !cuentaActiva($f['estatus'])) {
            return null;
        }
        $usuario = [
            'id'         => (int)$f['id'],
            'tipo'       => 'empleado',
            'id_rol'     => $f['id_rol'] !== null ? (int)$f['id_rol'] : null,
            'rol'        => (string)($f['rol'] ?? 'Sin rol'),
            'nombre'     => nombreEmpleado($f['nombre'], $f['apellido_paterno'], $f['apellido_materno']),
            'nombrePila' => trim((string)$f['nombre']),   // para el saludo: "Buenas tardes, Juan Carlos"
            'correo'     => (string)$f['correo'],
            'empresa'    => EMPRESA_INNOLOGY,
            'foto'       => (string)($f['foto'] ?? ''),
            'estado'     => 'Activo',
            'modulos'    => modulosDeEmpleado($c, (int)$f['id']),
        ];
    } else {
        $st = $c->prepare(
            'SELECT id_cliente AS id, nombre_empresa, nombre_contacto, correo, foto, estatus
             FROM clientes
             WHERE id_cliente = ?
             LIMIT 1'
        );
        $st->bind_param('i', $id);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f || !cuentaActiva($f['estatus'])) {
            return null;
        }
        $contacto = trim((string)$f['nombre_contacto']);
        $usuario = [
            'id'         => (int)$f['id'],
            'tipo'       => 'cliente',
            'id_rol'     => null,
            'rol'        => 'Solicitante',
            'nombre'     => $contacto,
            'nombrePila' => explode(' ', $contacto)[0],
            'correo'     => (string)$f['correo'],
            'empresa'    => (string)$f['nombre_empresa'],
            'foto'       => (string)($f['foto'] ?? ''),
            'estado'     => 'Activo',
            'modulos'    => MODULOS_CLIENTE,
        ];
    }

    $usuario['nivel'] = nivelTickets($usuario);   // 'admin' | 'consultor' | 'cliente' | null
    return $usuario;
}

/* ------------------------------------------------------------------ contraseñas */

/**
 * Compara la contraseña ingresada con la guardada.
 * $migrar queda en true cuando hay que volver a guardarla con hash bcrypt ($2y$).
 *
 * Formatos que reconoce (así no importa cómo se guardaron las contraseñas al crear la base):
 *   - bcrypt de PHP ($2y$) y bcrypt de otras herramientas ($2a$, $2b$, $2x$) → password_verify
 *   - hashes antiguos MD5 (32 hex), SHA-1 (40 hex) y SHA-256 (64 hex)
 *   - texto plano (con o sin espacios sobrantes al final)
 */
function verificarPassword(string $ingresada, string $guardada, bool &$migrar, string &$formato = ''): bool
{
    $migrar = false;
    $guardada = trim($guardada);
    $formato = 'vacía';

    if ($guardada === '') {
        return false;
    }

    // bcrypt (cualquier variante)
    if (preg_match('/^\$2[abxy]\$\d{2}\$/', $guardada) === 1) {
        $formato = 'bcrypt ' . substr($guardada, 0, 4);
        // PHP solo entiende $2y$; las variantes $2a$/$2b$ son compatibles cambiando el prefijo
        $paraVerificar = '$2y$' . substr($guardada, 4);
        if (!password_verify($ingresada, $paraVerificar)) {
            return false;
        }
        $migrar = !str_starts_with($guardada, '$2y$') || password_needs_rehash($paraVerificar, PASSWORD_BCRYPT);
        return true;
    }

    // Hashes antiguos sin sal (MD5, SHA-1, SHA-256)
    if (ctype_xdigit($guardada)) {
        $algoritmo = match (strlen($guardada)) {
            32 => 'md5',
            40 => 'sha1',
            64 => 'sha256',
            default => null,
        };
        if ($algoritmo !== null) {
            $formato = strtoupper($algoritmo);
            if (hash_equals(strtolower($guardada), hash($algoritmo, $ingresada))) {
                $migrar = true;
                return true;
            }
            return false;
        }
    }

    // Contraseña antigua guardada sin hash: se acepta y se convierte a hash en este inicio de sesión.
    // Cuando ya no quede ninguna así, se puede borrar este bloque.
    $formato = 'texto plano';
    if (hash_equals($guardada, $ingresada) || hash_equals($guardada, trim($ingresada))) {
        $migrar = true;
        return true;
    }

    return false;
}

/**
 * ¿La columna `password` aguanta un hash bcrypt (60 caracteres)? Si es más corta, guardar el hash lo cortaría
 * y la cuenta quedaría bloqueada, así que en ese caso la contraseña NO se migra.
 */
function passwordCabeHash(mysqli $c, string $tabla): bool
{
    $st = $c->prepare(
        'SELECT CHARACTER_MAXIMUM_LENGTH AS largo FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = \'password\''
    );
    $st->bind_param('s', $tabla);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    return $f === null || $f['largo'] === null || (int)$f['largo'] >= 60;
}

/** Deja constancia en la bitácora (inicio de sesión, cambios de usuarios...). No debe romper la operación si falla. */
function bitacoraSistema(mysqli $c, string $tabla, int $idRegistro, string $accion, string $descripcion, ?int $idUsuario): void
{
    try {
        $st = $c->prepare(
            'INSERT INTO bitacora (tabla_afectada, id_registro, accion, descripcion, id_usuario) VALUES (?, ?, ?, ?, ?)'
        );
        $st->bind_param('sissi', $tabla, $idRegistro, $accion, $descripcion, $idUsuario);
        $st->execute();
    } catch (Throwable $e) {
        error_log('[Innology] Bitácora: ' . $e->getMessage());
    }
}
