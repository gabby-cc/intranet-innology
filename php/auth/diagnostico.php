<?php
declare(strict_types=1);

/**
 * Diagnóstico de la intranet (SOLO DESARROLLO).
 *
 * Abrir en el navegador:  http://localhost/intranet-innology/php/auth/diagnostico.php
 *
 * Revisa en un solo lugar lo que normalmente hace fallar la intranet: PHP, sesiones, conexión, tablas y columnas,
 * roles y módulos (permisos que salen de la base), usuarios, y los módulos de RH y Tickets.
 * No muestra contraseñas y enmascara los correos.
 *
 * Solo responde desde la propia computadora y con APP_DEBUG = true.
 * ⚠️ Bórralo antes de publicar el sitio.
 */

ini_set('display_errors', '0');

$remoto = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remoto, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Esta página solo está disponible desde la propia computadora.');
}

define('SIN_SALIDA_JSON', true);
require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../conexion.php';

if (!defined('APP_DEBUG') || APP_DEBUG !== true) {
    http_response_code(403);
    exit('Diagnóstico desactivado: APP_DEBUG debe ser true en conexion.php.');
}

$resultados = [];

function anotar(string $titulo, string $estado, string $detalle = ''): void
{
    global $resultados;
    $resultados[] = [$titulo, $estado, $detalle];   // estado: ok | error | aviso
}

function enmascarar(string $correo): string
{
    $partes = explode('@', $correo, 2);
    if (count($partes) !== 2) {
        return '***';
    }
    return mb_substr($partes[0], 0, 2) . '***@' . $partes[1];
}

/** Tablas que faltan de una lista. */
function tablasFaltantes(mysqli $c, array $tablas): array
{
    $faltan = [];
    $st = $c->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    foreach ($tablas as $tabla) {
        $st->bind_param('s', $tabla);
        $st->execute();
        if ($st->get_result()->num_rows === 0) {
            $faltan[] = $tabla;
        }
    }
    return $faltan;
}

/** Columnas que faltan de una tabla (null si la tabla no existe). */
function columnasFaltantes(mysqli $c, string $tabla, array $columnas): ?array
{
    $st = $c->prepare('SELECT COLUMN_NAME AS nombre FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->bind_param('s', $tabla);
    $st->execute();
    $existentes = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'nombre');
    return count($existentes) === 0 ? null : array_values(array_diff($columnas, $existentes));
}

/* ---------- 1. Entorno de PHP ---------- */
anotar('Versión de PHP', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'error',
    'Tienes ' . PHP_VERSION . '. El código del proyecto necesita 8.1 o superior.');

foreach (['mysqli', 'mysqlnd', 'json', 'mbstring', 'fileinfo'] as $extension) {
    $cargada = extension_loaded($extension);
    anotar('Extensión ' . $extension, $cargada ? 'ok' : 'error', $cargada ? '' : 'Actívala en php.ini y reinicia Apache.');
}

/* ---------- 2. Sesiones ---------- */
$rutaSesion = session_save_path();
if ($rutaSesion === '') {
    $rutaSesion = sys_get_temp_dir();
}
anotar('Carpeta de sesiones escribible', is_writable($rutaSesion) ? 'ok' : 'error', $rutaSesion);

try {
    iniciarSesion();
    anotar('Sesión de PHP', session_status() === PHP_SESSION_ACTIVE ? 'ok' : 'error', 'La sesión se pudo iniciar.');
} catch (Throwable $e) {
    anotar('Sesión de PHP', 'error', $e->getMessage());
}

/* ---------- 3. Conexión ---------- */
if (isset($errorConexion)) {
    anotar('Conexión a la base', 'error', $errorConexion);
} else {
    anotar('Conexión a la base', 'ok', 'Base conectada: ' . $base);

    /* ---------- 4. Tablas y columnas que usan el login y los permisos ---------- */
    $requeridas = [
        'empleados'        => ['id_empleado', 'nombre', 'apellido_paterno', 'apellido_materno', 'correo', 'password', 'id_rol', 'foto', 'estatus', 'ultimo_login'],
        'clientes'         => ['id_cliente', 'nombre_empresa', 'nombre_contacto', 'correo', 'password', 'foto', 'estatus'],
        'roles'            => ['id_rol', 'nombre'],
        'modulos'          => ['id_modulo', 'nombre', 'activo'],
        'roles_modulos'    => ['id_rol', 'id_modulo'],
        'usuario_permisos' => ['id_empleado', 'id_modulo', 'puede_ver'],
        'bitacora'         => ['id_bitacora', 'tabla_afectada', 'id_registro', 'accion', 'descripcion', 'id_usuario'],
    ];
    $tablasOk = true;
    foreach ($requeridas as $tabla => $columnas) {
        try {
            $faltan = columnasFaltantes($conexion, $tabla, $columnas);
            if ($faltan === null) {
                $tablasOk = false;
                anotar('Tabla ' . $tabla, 'error', 'No existe en la base ' . $base . '. Importa tu base completa en phpMyAdmin.');
            } elseif (count($faltan) > 0) {
                $tablasOk = false;
                anotar('Tabla ' . $tabla, 'error', 'Faltan columnas: ' . implode(', ', $faltan));
            } else {
                anotar('Tabla ' . $tabla, 'ok', 'Tiene las columnas que usa el código.');
            }
        } catch (Throwable $e) {
            $tablasOk = false;
            anotar('Tabla ' . $tabla, 'error', $e->getMessage());
        }
    }

    if ($tablasOk) {
        /* ---------- 5. Roles y módulos: lo que decide quién entra a qué ---------- */
        try {
            $modulos = array_column($conexion->query('SELECT nombre FROM modulos WHERE activo = 1 ORDER BY nombre')->fetch_all(MYSQLI_ASSOC), 'nombre');
            anotar('Módulos activos', count($modulos) > 0 ? 'ok' : 'error', implode(' · ', $modulos));
            foreach ([MOD_TICKETS, MOD_ADMIN, MOD_RH] as $necesario) {
                $existe = in_array($necesario, $modulos, true);
                anotar('Módulo «' . $necesario . '»', $existe ? 'ok' : 'error',
                    $existe ? '' : 'El código lo necesita. Ejecuta sql/005_permisos_base.sql.');
            }
            // Acentos dañados ("Administraci?n"): el código no reconoce el módulo y nadie tendría permisos de administrador
            $danados = array_values(array_filter($modulos, static fn(string $m): bool => str_contains($m, '?')));
            if (count($danados) > 0) {
                anotar('Nombres de módulos con acentos dañados', 'error',
                    implode(', ', $danados) . '. Ejecuta sql/006_modulos_restantes.sql (los corrige).');
            }

            $filas = $conexion->query(
                'SELECT r.nombre AS rol, GROUP_CONCAT(m.nombre ORDER BY m.nombre SEPARATOR \', \') AS modulos
                 FROM roles r
                 LEFT JOIN roles_modulos rm ON rm.id_rol = r.id_rol
                 LEFT JOIN modulos m ON m.id_modulo = rm.id_modulo AND m.activo = 1
                 GROUP BY r.id_rol, r.nombre ORDER BY r.nombre'
            )->fetch_all(MYSQLI_ASSOC);
            $partes = [];
            $sinModulos = [];
            foreach ($filas as $f) {
                $partes[] = $f['rol'] . ' → ' . ($f['modulos'] !== null ? $f['modulos'] : '(ninguno)');
                if ($f['modulos'] === null) {
                    $sinModulos[] = $f['rol'];
                }
            }
            anotar('Módulos por rol', count($sinModulos) === count($filas) ? 'error' : 'ok',
                implode(' · ', $partes) . (count($sinModulos) === count($filas)
                    ? '. Ningún rol tiene módulos: nadie podría iniciar sesión. Ejecuta sql/005_permisos_base.sql.' : ''));
            if (count($sinModulos) > 0 && count($sinModulos) < count($filas)) {
                anotar('Roles sin módulos', 'aviso', implode(', ', $sinModulos) . ': sus usuarios no pueden entrar a la intranet hasta que se les asignen módulos en roles_modulos.');
            }

            $admins = empleadosConModulo($conexion, MOD_ADMIN);
            anotar('Empleados activos con «' . MOD_ADMIN . '»', count($admins) > 0 ? 'ok' : 'error',
                count($admins) . ' persona(s)' . (count($admins) > 0 ? '' : '. Sin ellos nadie puede asignar tickets ni gestionar usuarios.'));
            $consultores = empleadosConModulo($conexion, MOD_TICKETS);
            anotar('Empleados activos con «' . MOD_TICKETS . '» (asignables)', count($consultores) > 0 ? 'ok' : 'aviso',
                count($consultores) . ' persona(s)' . (count($consultores) > 0 ? '' : '. No habrá a quién asignar tickets.'));
        } catch (Throwable $e) {
            anotar('Roles y módulos', 'error', $e->getMessage());
        }

        /* ---------- 6. Usuarios: contraseñas, estatus y cuentas de ejemplo ---------- */
        foreach (['empleados', 'clientes'] as $tabla) {
            try {
                $fila = $conexion->query('SELECT COUNT(*) AS total, SUM(password REGEXP \'^[$]2[abxy][$]\') AS con_hash FROM ' . $tabla)->fetch_assoc();
                $total = (int)$fila['total'];
                $conHash = (int)($fila['con_hash'] ?? 0);
                anotar('Usuarios en ' . $tabla, $total > 0 ? 'ok' : 'error',
                    $total . ' registro(s): ' . $conHash . ' con contraseña en hash, ' . ($total - $conHash) . ' sin hash bcrypt (texto plano, MD5, SHA…: se convierten solas al iniciar sesión).');

                $partes = [];
                $hayActivos = false;
                foreach ($conexion->query('SELECT estatus, COUNT(*) AS n FROM ' . $tabla . ' GROUP BY estatus')->fetch_all(MYSQLI_ASSOC) as $f) {
                    $valor = (string)$f['estatus'];
                    $activo = cuentaActiva($valor);
                    $hayActivos = $hayActivos || $activo;
                    $partes[] = '"' . $valor . '" × ' . $f['n'] . ($activo ? ' (permite entrar)' : ' (NO permite entrar)');
                }
                anotar('Valores de estatus en ' . $tabla, ($hayActivos || $total === 0) ? 'ok' : 'error', implode(' · ', $partes));

                $ejemplos = [];
                foreach ($conexion->query('SELECT correo, estatus FROM ' . $tabla . ' LIMIT 5')->fetch_all(MYSQLI_ASSOC) as $f) {
                    $ejemplos[] = enmascarar((string)$f['correo']) . ' (' . $f['estatus'] . ')';
                }
                anotar('Cuentas de ejemplo en ' . $tabla, 'ok', implode(' · ', $ejemplos));
            } catch (Throwable $e) {
                anotar('Usuarios en ' . $tabla, 'error', $e->getMessage());
            }
        }

        try {
            $fila = $conexion->query('SELECT COUNT(*) AS n FROM empleados e INNER JOIN clientes c ON c.correo = e.correo')->fetch_assoc();
            anotar('Correos repetidos entre empleados y clientes', (int)$fila['n'] === 0 ? 'ok' : 'error',
                (int)$fila['n'] === 0 ? 'Ninguno.' : $fila['n'] . ' correo(s) en las dos tablas: el login entra siempre como empleado.');
        } catch (Throwable $e) {
            anotar('Correos repetidos', 'error', $e->getMessage());
        }
    }

    /* ---------- 7. Campos extra de Gestión de Usuarios (sql/004) ---------- */
    try {
        $extra = [];
        if (columnasFaltantes($conexion, 'empleados', ['perfil_profesional']) !== []) { $extra[] = 'empleados.perfil_profesional'; }
        if (columnasFaltantes($conexion, 'clientes', ['id_pais']) !== []) { $extra[] = 'clientes.id_pais'; }
        foreach (tablasFaltantes($conexion, ['consultor_modulos_erp', 'consultor_paises']) as $tabla) { $extra[] = $tabla; }
        anotar('Campos extra de usuarios (sql/004)', count($extra) === 0 ? 'ok' : 'aviso',
            count($extra) === 0 ? 'Perfil, módulos y países del consultor, y país del cliente, se guardan.'
                : 'Faltan: ' . implode(', ', $extra) . '. La pantalla funciona, pero esos datos no se guardan hasta ejecutar sql/004_usuarios_campos.sql.');
    } catch (Throwable $e) {
        anotar('Campos extra de usuarios', 'error', $e->getMessage());
    }

    /* ---------- 8. Módulo RH ---------- */
    try {
        $faltanRH = tablasFaltantes($conexion, ['cat_tipos_personal', 'personal', 'personal_trainee', 'personal_jcf', 'personal_interno', 'personal_externo',
                                                'horas_personal', 'asistencia_personal', 'entrevistas_personal', 'documentos_personal',
                                                'horarios_turno', 'plantillas_documento']);
        if ($faltanRH === [] && columnasFaltantes($conexion, 'horarios_turno', ['horas_dia']) !== []) {
            anotar('Horas por turno', 'aviso', 'Falta horarios_turno.horas_dia: ejecuta sql/029_horas_por_turno.sql (mientras, se usan 9 h tiempo completo y 4 h medio tiempo).');
        }
        anotar('Tablas del módulo RH', count($faltanRH) === 0 ? 'ok' : 'aviso',
            count($faltanRH) === 0 ? 'Están todas las que usa php/rh/.' : 'No están en esta base: ' . implode(', ', $faltanRH) . '. Ejecuta en orden sql/022 a sql/025.');
    } catch (Throwable $e) {
        anotar('Módulo RH', 'error', $e->getMessage());
    }

    /* ---------- 8b. Notificaciones, calendario, documentos y reportes (sql/006) ---------- */
    try {
        $faltan006 = tablasFaltantes($conexion, ['reuniones', 'reunion_participantes', 'documentos_intranet', 'reportes_generados']);
        $colsAvisos = columnasFaltantes($conexion, 'notificaciones_ticket', ['titulo', 'vista']);
        if ($colsAvisos === null) {
            $faltan006[] = 'notificaciones_ticket';
        } elseif ($colsAvisos !== []) {
            $faltan006[] = 'notificaciones_ticket.' . implode(', notificaciones_ticket.', $colsAvisos);
        }
        anotar('Notificaciones, calendario, documentos y reportes (sql/006)', count($faltan006) === 0 ? 'ok' : 'error',
            count($faltan006) === 0 ? 'Están las tablas y columnas que usan.'
                : 'Faltan: ' . implode(', ', $faltan006) . '. Ejecuta sql/006_modulos_restantes.sql.');

        $colsClave = columnasFaltantes($conexion, 'notificaciones_ticket', ['clave']);
        if ($colsClave !== null) {
            anotar('Recordatorios de reuniones (sql/007)', $colsClave === [] ? 'ok' : 'aviso',
                $colsClave === [] ? 'Columna notificaciones_ticket.clave lista.'
                    : 'Falta notificaciones_ticket.clave: los recordatorios de hoy/mañana no se crean. Ejecuta sql/007_notificaciones_recordatorios.sql.');
        }

        $colsSolicitante = columnasFaltantes($conexion, 'tickets', ['solicitante_nombre', 'id_empleado_solicitante']);
        if ($colsSolicitante !== null) {
            anotar('Solicitante del ticket (sql/009)', $colsSolicitante === [] ? 'ok' : 'error',
                $colsSolicitante === [] ? 'Columnas tickets.solicitante_nombre e id_empleado_solicitante listas.'
                    : 'Faltan: tickets.' . implode(', tickets.', $colsSolicitante) . '. No se pueden crear tickets hasta ejecutar sql/009_tickets_solicitante.sql.');
        }

        $faltan008 = tablasFaltantes($conexion, ['noticias', 'noticia_modulos', 'noticia_roles', 'noticia_lecturas']);
        $moduloNoticias = (int)$conexion->query("SELECT COUNT(*) FROM modulos WHERE nombre = 'Noticias'")->fetch_row()[0] > 0;
        if (!$moduloNoticias) {
            $faltan008[] = 'módulo "Noticias" en la tabla modulos';
        }
        anotar('Noticias del Inicio (sql/008)', count($faltan008) === 0 ? 'ok' : 'aviso',
            count($faltan008) === 0 ? 'Tablas de noticias y módulo "Noticias" listos.'
                : 'Faltan: ' . implode(', ', $faltan008) . '. Ejecuta sql/008_noticias.sql (sin esto el Inicio no muestra noticias).');

        $raizStorage = __DIR__ . '/../../storage';
        $escribible = is_dir($raizStorage) ? is_writable($raizStorage) : is_writable(dirname($raizStorage));
        anotar('Carpeta /storage (adjuntos y documentos)', $escribible ? 'ok' : 'error',
            $escribible ? 'PHP puede guardar archivos.' : 'PHP no puede escribir en /storage: revisa los permisos de la carpeta.');
        anotar('Tamaño máximo de subida (php.ini)', 'ok',
            'upload_max_filesize = ' . ini_get('upload_max_filesize') . ' · post_max_size = ' . ini_get('post_max_size')
            . ' (la intranet acepta hasta 10 MB por archivo)');
    } catch (Throwable $e) {
        anotar('Tablas de sql/006', 'error', $e->getMessage());
    }

    /* ---------- 9. Módulo de tickets ---------- */
    try {
        $faltanTK = tablasFaltantes($conexion, ['tickets', 'cat_tipos_ticket', 'cat_prioridades_ticket', 'cat_estados_ticket', 'cat_paises',
                                                'asignaciones_ticket', 'comentarios_ticket', 'adjuntos_ticket', 'actividades_ticket',
                                                'historial_ticket', 'escalamientos_ticket']);
        anotar('Tablas del módulo de tickets', count($faltanTK) === 0 ? 'ok' : 'error',
            count($faltanTK) === 0 ? 'Están todas.' : 'Faltan: ' . implode(', ', $faltanTK));

        if (count($faltanTK) === 0) {
            $columnasTK = columnasFaltantes($conexion, 'tickets', ['folio', 'titulo', 'descripcion_breve', 'id_cliente', 'id_tipo_ticket',
                'id_prioridad', 'id_estado_ticket', 'id_pais', 'sistema', 'ambiente', 'modulo_afectado', 'id_consultor_actual',
                'tipo_falla', 'mensaje_error', 'funcionalidad', 'resultado_esperado',   // sql/026
                'contexto_solucion', 'fecha_creacion', 'fecha_actualizacion', 'fecha_cierre']);
            anotar('Columnas de tickets', $columnasTK === [] ? 'ok' : 'error', $columnasTK === [] ? 'Coinciden con lo que usa el código.' : 'Faltan: ' . implode(', ', (array)$columnasTK));

            foreach (['cat_tipos_ticket', 'cat_prioridades_ticket', 'cat_estados_ticket', 'cat_paises'] as $catalogo) {
                $n = (int)$conexion->query('SELECT COUNT(*) AS n FROM ' . $catalogo . ' WHERE activo = 1')->fetch_assoc()['n'];
                anotar('Catálogo ' . $catalogo, $n > 0 ? 'ok' : 'error', $n . ' registro(s) activo(s)');
            }

            // El código usa estos estados por nombre
            $estados = array_column($conexion->query('SELECT nombre FROM cat_estados_ticket WHERE activo = 1')->fetch_all(MYSQLI_ASSOC), 'nombre');
            $faltanEstados = array_diff(['Abierto', 'Asignado', 'En proceso', 'Cerrado'], $estados);
            anotar('Estados que usa el código', count($faltanEstados) === 0 ? 'ok' : 'error',
                count($faltanEstados) === 0 ? 'Abierto, Asignado, En proceso y Cerrado existen.' : 'Faltan en cat_estados_ticket: ' . implode(', ', $faltanEstados));
        }

        // Historial en PDF con huella SHA-256: tabla (sql/027) y librería Dompdf (carpeta vendor/, de Composer)
        $faltanPdf = tablasFaltantes($conexion, ['bitacora_correos_tickets', 'huellas_pdf_tickets']);
        $hayDompdf = is_file(__DIR__ . '/../../vendor/autoload.php');
        anotar('Historial de tickets en PDF', ($faltanPdf === [] && $hayDompdf) ? 'ok' : 'aviso',
            ($faltanPdf === [] ? '' : 'Faltan: ' . implode(', ', $faltanPdf) . ' (ejecuta sql/020 y sql/027). ')
            . ($hayDompdf ? '' : 'Falta la carpeta vendor/ (Dompdf): súbela junto con el proyecto o ejecuta "composer install". ')
            . (($faltanPdf === [] && $hayDompdf) ? 'Tabla de huellas y librería de PDF listas.' : ''));
    } catch (Throwable $e) {
        anotar('Módulo de tickets', 'error', $e->getMessage());
    }
}

/* ---------- Contratos: tablas, estados, librería FPDI y PDF de contratos anteriores ---------- */
if (!isset($errorConexion) && isset($conexion)) {
    try {
        $faltanCt = tablasFaltantes($conexion, ['contratos', 'estados_contrato', 'documentos', 'firmas', 'historial_contratos']);
        if ($faltanCt !== []) {
            anotar('Contratos', 'error', 'Faltan tablas: ' . implode(', ', $faltanCt));
        } else {
            $estadosCt = array_column($conexion->query('SELECT nombre FROM estados_contrato')->fetch_all(MYSQLI_ASSOC), 'nombre');
            $faltanEstadosCt = array_diff(['Borrador', 'Enviado', 'Visto', 'Firmado por el cliente', 'Firmado', 'Cancelado'], $estadosCt);
            // Firma de Innology (sql/031): sin estas columnas no se pueden ver ni firmar los contratos
            if (columnasFaltantes($conexion, 'firmas', ['firmante', 'id_empleado']) !== [] || in_array('Firmado por el cliente', $faltanEstadosCt, true)) {
                anotar('Firma de contratos', 'error', 'Ejecuta sql/031_contratos_firma_innology.sql: sin él no se abren ni se firman los contratos.');
            }
            // Firmas dentro del PDF (sql/032): sin la tabla, solo se agrega la hoja de firmas al final
            if (tablasFaltantes($conexion, ['contrato_ubicacion_firmas']) !== []) {
                anotar('Firmas dentro del contrato', 'aviso', 'Ejecuta sql/032_contratos_ubicacion_firmas.sql para poder ubicar las firmas y la fecha dentro del PDF.');
            }
            $hayFpdi = is_file(__DIR__ . '/../../vendor/setasign/fpdi/src/Fpdi.php');
            // PDF registrados que no están en /storage (p. ej. los del sistema anterior que no se han copiado)
            $sinArchivo = 0;
            $faltaDrive = columnasFaltantes($conexion, 'documentos', ['estado', 'tipo_documento', 'sha256', 'drive_carpeta_id']);
            if ($faltaDrive !== []) {
                anotar('Documentos de contratos', 'error', 'Ejecuta sql/030_contratos_google_drive.sql: sin él no se abren los contratos.');
            }
            $soloHosting = $faltaDrive === [] ? " WHERE estado = 'Local'" : '';   // los demás están en Google Drive
            foreach ($conexion->query('SELECT ruta_local FROM documentos' . $soloHosting)->fetch_all(MYSQLI_ASSOC) as $doc) {
                $ruta = str_replace('\\', '/', (string)$doc['ruta_local']);
                $ruta = str_starts_with($ruta, 'contratos/') ? $ruta : 'contratos/' . basename($ruta);
                if (!is_file(__DIR__ . '/../../storage/' . $ruta)) {
                    $sinArchivo++;
                }
            }
            // Permisos (sql/028): el módulo Contratos solo para Administrador y Jurídico
            $rolesCt = array_column($conexion->query(
                "SELECT r.nombre FROM roles_modulos rm
                 INNER JOIN roles r ON r.id_rol = rm.id_rol
                 INNER JOIN modulos m ON m.id_modulo = rm.id_modulo AND m.nombre = 'Contratos'"
            )->fetch_all(MYSQLI_ASSOC), 'nombre');
            sort($rolesCt);
            $permisosCt = $rolesCt === ['Administrador', 'Jurídico'];
            $bien = $faltanEstadosCt === [] && $hayFpdi && $sinArchivo === 0 && $permisosCt;
            anotar('Contratos', $faltanEstadosCt !== [] ? 'error' : ($bien ? 'ok' : 'aviso'),
                ($faltanEstadosCt === [] ? '' : 'Faltan en estados_contrato: ' . implode(', ', $faltanEstadosCt) . '. ')
                . ($permisosCt ? '' : 'El módulo lo tienen: ' . ($rolesCt === [] ? 'ningún rol' : implode(', ', $rolesCt))
                    . ' (debe ser solo Administrador y Jurídico: ejecuta sql/028_contratos_juridico.sql). ')
                . ($hayFpdi ? '' : 'Falta la librería FPDI en vendor/ (súbela o ejecuta "composer install"). ')
                . ($sinArchivo === 0 ? '' : "{$sinArchivo} PDF de contratos no están en storage/contratos (copia ahí los de uploads/contratos del sistema anterior). ")
                . ($bien ? 'Tablas, estados, librería y archivos listos.' : ''));
        }
    } catch (Throwable $e) {
        anotar('Contratos', 'error', $e->getMessage());
    }
}


/* ---------- 10. Probar un inicio de sesión (dice exactamente por qué entra o no) ---------- */
$pruebaLogin = null;
if (!isset($errorConexion) && isset($conexion) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $correoPrueba = trim((string)($_POST['correo'] ?? ''));
    $clavePrueba  = (string)($_POST['password'] ?? '');
    $pasos = [];
    try {
        $tipoPrueba = 'empleado';
        $st = $conexion->prepare('SELECT id_empleado AS id, password, estatus, id_rol FROM empleados WHERE LOWER(TRIM(correo)) = LOWER(?) LIMIT 1');
        $st->bind_param('s', $correoPrueba);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f) {
            $tipoPrueba = 'cliente';
            $st = $conexion->prepare('SELECT id_cliente AS id, password, estatus FROM clientes WHERE LOWER(TRIM(correo)) = LOWER(?) LIMIT 1');
            $st->bind_param('s', $correoPrueba);
            $st->execute();
            $f = $st->get_result()->fetch_assoc();
        }
        if (!$f) {
            $pasos[] = ['error', 'El correo no existe ni en empleados ni en clientes de la base «' . $base . '». Revisa que sea la misma base que ves en phpMyAdmin y que el correo esté escrito igual.'];
        } else {
            $pasos[] = ['ok', 'El correo existe en la tabla ' . ($tipoPrueba === 'empleado' ? 'empleados' : 'clientes') . '.'];
            $migrarPrueba = false;
            $formatoPrueba = '';
            $okClave = verificarPassword($clavePrueba, (string)$f['password'], $migrarPrueba, $formatoPrueba);
            $pasos[] = [$okClave ? 'ok' : 'error', 'Formato de la contraseña guardada: ' . $formatoPrueba . ' (' . strlen((string)$f['password']) . ' caracteres). '
                . ($okClave ? 'La contraseña escrita coincide.' : 'La contraseña escrita NO coincide.')];
            if ($okClave && $migrarPrueba && !passwordCabeHash($conexion, $tipoPrueba === 'empleado' ? 'empleados' : 'clientes')) {
                $pasos[] = ['aviso', 'La columna password mide menos de 60 caracteres: no se puede guardar el hash bcrypt. Ejecuta: ALTER TABLE ' . ($tipoPrueba === 'empleado' ? 'empleados' : 'clientes') . ' MODIFY password VARCHAR(255) NOT NULL;'];
            }
            $activa = cuentaActiva($f['estatus']);
            $pasos[] = [$activa ? 'ok' : 'error', 'Estatus guardado: «' . $f['estatus'] . '» → ' . ($activa ? 'cuenta activa.' : 'NO permite entrar (debe ser «activo»).')];
            if ($tipoPrueba === 'empleado') {
                $rolOk = $f['id_rol'] !== null && $conexion->query('SELECT 1 FROM roles WHERE id_rol = ' . (int)$f['id_rol'])->num_rows > 0;
                $pasos[] = [$rolOk ? 'ok' : 'error', $rolOk ? 'Tiene un rol válido.' : 'Su id_rol (' . var_export($f['id_rol'], true) . ') no existe en la tabla roles. Asígnale un rol en phpMyAdmin.'];
                $mods = modulosDeEmpleado($conexion, (int)$f['id']);
                $pasos[] = [count($mods) > 0 ? 'ok' : 'error', count($mods) > 0 ? 'Módulos con acceso: ' . implode(', ', $mods) . '.' : 'No tiene ningún módulo (ni por rol ni por usuario_permisos): no puede entrar. Ejecuta sql/005_permisos_base.sql o revisa que el nombre del rol coincida con el que usa ese script.'];
            }
        }
    } catch (Throwable $e) {
        $pasos[] = ['error', 'Falló la prueba: ' . $e->getMessage()];
    }
    $pruebaLogin = $pasos;
}

/* ---------- Salida ---------- */
$colores = ['ok' => '#15803d', 'error' => '#b91c1c', 'aviso' => '#b45309'];
$iconos  = ['ok' => '✔', 'error' => '✖', 'aviso' => '⚠'];
$hayErrores = false;
foreach ($resultados as $r) {
    if ($r[1] === 'error') {
        $hayErrores = true;
    }
}

header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Diagnóstico de la intranet</title>';
echo '<style>body{font-family:system-ui,sans-serif;max-width:960px;margin:30px auto;padding:0 16px;color:#111}';
echo 'table{border-collapse:collapse;width:100%}td{border-bottom:1px solid #e5e7eb;padding:8px;vertical-align:top}';
echo '.t{white-space:nowrap;font-weight:600}.aviso{background:#f3f4f6;padding:12px;border-radius:8px;margin-top:20px}</style></head><body>';
echo '<h1>Diagnóstico de la intranet</h1>';
echo '<p>' . ($hayErrores
    ? 'Hay puntos en rojo. Corrige el primero de la lista y vuelve a recargar esta página.'
    : 'Todo en orden. Si algo aún falla, revisa la pestaña Network del navegador (la petición que falla y su respuesta).') . '</p>';
echo '<table>';
foreach ($resultados as $r) {
    echo '<tr><td style="color:' . $colores[$r[1]] . ';font-size:1.2em;width:30px">' . $iconos[$r[1]] . '</td>';
    echo '<td class="t">' . htmlspecialchars($r[0]) . '</td>';
    echo '<td>' . htmlspecialchars($r[2]) . '</td></tr>';
}
echo '</table>';

if (!isset($errorConexion)) {
    echo '<h2>Probar un inicio de sesión</h2>';
    echo '<form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">';
    echo '<input name="correo" type="text" placeholder="correo" required style="padding:8px;flex:1;min-width:220px" value="' . htmlspecialchars((string)($_POST['correo'] ?? '')) . '">';
    echo '<input name="password" type="password" placeholder="contraseña" required style="padding:8px;flex:1;min-width:180px">';
    echo '<button type="submit" style="padding:8px 16px">Probar</button></form>';
    if ($pruebaLogin !== null) {
        echo '<table>';
        foreach ($pruebaLogin as [$estado, $texto]) {
            echo '<tr><td style="color:' . $colores[$estado] . ';font-size:1.2em;width:30px">' . $iconos[$estado] . '</td><td>' . htmlspecialchars($texto) . '</td></tr>';
        }
        echo '</table>';
    }
}
echo '<p class="aviso">⚠️ Esta página es solo para desarrollo. Bórrala (php/auth/diagnostico.php) antes de publicar el sitio.</p>';
echo '</body></html>';
