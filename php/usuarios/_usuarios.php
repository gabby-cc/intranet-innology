<?php
declare(strict_types=1);

/**
 * Funciones compartidas por los endpoints de php/usuarios/ (Gestión de Usuarios).
 *
 * Los usuarios viven en dos tablas: `empleados` (cada uno con un rol de la tabla `roles`) y `clientes`
 * (rol "Solicitante", que no es un rol de la base). En pantalla cada usuario lleva un id compuesto:
 * "E-12" (empleado 12) o "C-5" (cliente 5), porque los ids de las dos tablas se repiten.
 */

require_once __DIR__ . '/../_notificaciones.php';   // avisos en la campana
require_once __DIR__ . '/../_auth.php';
require_once __DIR__ . '/../_duplicados.php';       // aviso "Ya existe un registro con estos mismos datos"

const ROL_CLIENTE = 'Solicitante';
const CLAVE_MINIMA = 8;
const PERFILES_CONSULTOR = ['Técnico', 'Funcional', 'PM', 'Arquitecto de soluciones'];
const MODULOS_ERP = ['Ventas', 'Compras', 'Contabilidad', 'Inventario'];   // módulos del ERP que atiende un consultor

function usrExisteTabla(mysqli $c, string $tabla): bool
{
    $st = $c->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->bind_param('s', $tabla);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

function usrExisteColumna(mysqli $c, string $tabla, string $columna): bool
{
    $st = $c->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->bind_param('ss', $tabla, $columna);
    $st->execute();
    return $st->get_result()->num_rows > 0;
}

/** "E-12" → ['empleado', 12] · "C-5" → ['cliente', 5] */
function parsearIdUsuario(string $id): array
{
    if (!preg_match('/^([EC])-(\d+)$/', $id, $m)) {
        throw new InvalidArgumentException('Identificador de usuario no válido.');
    }
    return [$m[1] === 'E' ? 'empleado' : 'cliente', (int)$m[2]];
}

function idUsuarioPantalla(string $tipo, int $id): string
{
    return ($tipo === 'empleado' ? 'E-' : 'C-') . $id;
}

/**
 * Usuarios en el formato de la pantalla. Con $completo (solo administración) incluye inactivos y los datos extra
 * de consultores; sin él, solo un directorio de cuentas activas. $soloTipo / $soloId limitan a un registro.
 */
function consultarUsuarios(mysqli $c, bool $completo, ?string $soloTipo = null, ?int $soloId = null): array
{
    $usuarios = [];

    // ---------------------------------------------------------------- empleados
    if ($soloTipo === null || $soloTipo === 'empleado') {
        $colPerfil = usrExisteColumna($c, 'empleados', 'perfil_profesional') ? 'e.perfil_profesional' : 'NULL';
        $cond = [];
        if (!$completo) {
            $cond[] = "LOWER(TRIM(e.estatus)) IN ('activo', 'activa', 'active', '1')";
        }
        if ($soloTipo === 'empleado' && $soloId !== null) {
            $cond[] = 'e.id_empleado = ' . (int)$soloId;
        }
        $filas = $c->query(
            "SELECT e.id_empleado, e.nombre, e.apellido_paterno, e.apellido_materno, e.correo, e.id_rol,
                    r.nombre AS rol, e.estatus, e.fecha_creacion, e.fecha_actualizacion, e.telefono, {$colPerfil} AS perfil
             FROM empleados e
             LEFT JOIN roles r ON r.id_rol = e.id_rol"
             . (count($cond) ? ' WHERE ' . implode(' AND ', $cond) : '')
        )->fetch_all(MYSQLI_ASSOC);

        $modulosPorEmpleado = [];
        $paisesPorEmpleado = [];
        if ($completo && usrExisteTabla($c, 'consultor_modulos_erp')) {
            foreach ($c->query('SELECT id_empleado, modulo FROM consultor_modulos_erp ORDER BY modulo')->fetch_all(MYSQLI_ASSOC) as $f) {
                $modulosPorEmpleado[(int)$f['id_empleado']][] = $f['modulo'];
            }
        }
        if ($completo && usrExisteTabla($c, 'consultor_paises')) {
            foreach ($c->query(
                'SELECT cp.id_empleado, p.nombre FROM consultor_paises cp INNER JOIN cat_paises p ON p.id_pais = cp.id_pais ORDER BY p.nombre'
            )->fetch_all(MYSQLI_ASSOC) as $f) {
                $paisesPorEmpleado[(int)$f['id_empleado']][] = $f['nombre'];
            }
        }

        // Módulos de la intranet que tiene cada quien: los de su rol más sus permisos propios (usuario_permisos)
        $accesosPorEmpleado = [];
        if ($completo) {
            foreach ($c->query(
                'SELECT e.id_empleado, m.nombre FROM empleados e INNER JOIN modulos m ON m.activo = 1
                 WHERE ' . sqlEmpleadoTieneModulo('e', 'm') . ' ORDER BY m.nombre'
            )->fetch_all(MYSQLI_ASSOC) as $f) {
                $accesosPorEmpleado[(int)$f['id_empleado']][] = $f['nombre'];
            }
        }

        foreach ($filas as $f) {
            $id = (int)$f['id_empleado'];
            $usuarios[] = [
                'id'              => idUsuarioPantalla('empleado', $id),
                'tipo'            => 'empleado',
                'idRol'           => $f['id_rol'] !== null ? (int)$f['id_rol'] : null,
                'rol'             => (string)($f['rol'] ?? 'Sin rol'),
                'nombre'          => nombreEmpleado($f['nombre'], $f['apellido_paterno'], $f['apellido_materno']),
                'nombrePila'      => (string)$f['nombre'],
                'apellidoPaterno' => (string)$f['apellido_paterno'],
                'apellidoMaterno' => (string)($f['apellido_materno'] ?? ''),
                'correo'          => (string)$f['correo'],
                'estado'          => cuentaActiva($f['estatus']) ? 'Activo' : 'Inactivo',
                'fechaAlta'       => substr((string)$f['fecha_creacion'], 0, 10),
                'perfil'          => (string)($f['perfil'] ?? ''),
                'modulos'         => $modulosPorEmpleado[$id] ?? [],
                'accesos'         => $accesosPorEmpleado[$id] ?? [],
                'paises'          => $paisesPorEmpleado[$id] ?? [],
                'empresa'         => '',
                'paisSolicitante' => '',
                // Datos de contacto y fechas: solo para administración (el directorio general no los necesita)
                'telefono'        => $completo ? (string)($f['telefono'] ?? '') : '',
                'direccion'       => '',
                'fechaCreacion'   => $completo ? (string)$f['fecha_creacion'] : '',
                'fechaActualizacion' => $completo ? (string)($f['fecha_actualizacion'] ?? '') : '',
            ];
        }
    }

    // ---------------------------------------------------------------- clientes
    if ($soloTipo === null || $soloTipo === 'cliente') {
        $tienePais = usrExisteColumna($c, 'clientes', 'id_pais');
        $cond = [];
        if (!$completo) {
            $cond[] = "LOWER(TRIM(c.estatus)) IN ('activo', 'activa', 'active', '1')";
        }
        if ($soloTipo === 'cliente' && $soloId !== null) {
            $cond[] = 'c.id_cliente = ' . (int)$soloId;
        }
        $filas = $c->query(
            'SELECT c.id_cliente, c.nombre_empresa, c.nombre_contacto, c.correo, c.estatus, c.fecha_registro,
                    c.fecha_actualizacion, c.telefono, c.direccion, '
            . ($tienePais ? 'p.nombre' : 'NULL') . ' AS pais
             FROM clientes c'
             . ($tienePais ? ' LEFT JOIN cat_paises p ON p.id_pais = c.id_pais' : '')
             . (count($cond) ? ' WHERE ' . implode(' AND ', $cond) : '')
        )->fetch_all(MYSQLI_ASSOC);

        // Contratos de cada cliente: los que ya ve en "Mis contratos" y los borradores que todavía no se le envían
        $contratosPorCliente = [];
        if ($completo && usrExisteTabla($c, 'contratos')) {
            foreach ($c->query(
                "SELECT ct.id_cliente, SUM(ec.nombre <> 'Borrador') AS visibles, SUM(ec.nombre = 'Borrador') AS borradores
                 FROM contratos ct INNER JOIN estados_contrato ec ON ec.id_estado = ct.id_estado GROUP BY ct.id_cliente"
            )->fetch_all(MYSQLI_ASSOC) as $f) {
                $contratosPorCliente[(int)$f['id_cliente']] = ['visibles' => (int)$f['visibles'], 'borradores' => (int)$f['borradores']];
            }
        }

        foreach ($filas as $f) {
            $usuarios[] = [
                'id'              => idUsuarioPantalla('cliente', (int)$f['id_cliente']),
                'contratos'       => $contratosPorCliente[(int)$f['id_cliente']] ?? ['visibles' => 0, 'borradores' => 0],
                'tipo'            => 'cliente',
                'idRol'           => null,
                'rol'             => ROL_CLIENTE,
                'nombre'          => (string)$f['nombre_contacto'],
                'nombrePila'      => (string)$f['nombre_contacto'],
                'apellidoPaterno' => '',
                'apellidoMaterno' => '',
                'correo'          => (string)$f['correo'],
                'estado'          => cuentaActiva($f['estatus']) ? 'Activo' : 'Inactivo',
                'fechaAlta'       => substr((string)$f['fecha_registro'], 0, 10),
                'perfil'          => '',
                'modulos'         => [],
                'accesos'         => [],
                'paises'          => [],
                'empresa'         => (string)$f['nombre_empresa'],
                'paisSolicitante' => (string)($f['pais'] ?? ''),
                'telefono'        => $completo ? (string)($f['telefono'] ?? '') : '',
                'direccion'       => $completo ? (string)($f['direccion'] ?? '') : '',
                'fechaCreacion'   => $completo ? (string)$f['fecha_registro'] : '',
                'fechaActualizacion' => $completo ? (string)($f['fecha_actualizacion'] ?? '') : '',
            ];
        }
    }

    // Solicitudes de "¿Olvidaste tu contraseña?" sin atender (solo para administración)
    if ($completo && usrExisteTabla($c, 'recuperacion_password')) {
        $pendientes = [];
        foreach ($c->query(
            'SELECT tipo_usuario, LOWER(correo) AS correo,
                    MAX(fecha_expiracion) - INTERVAL ' . DIAS_VIGENCIA_RECUPERACION . ' DAY AS fecha
             FROM recuperacion_password
             WHERE utilizado = 0 AND fecha_expiracion > NOW()
             GROUP BY tipo_usuario, LOWER(correo)'
        )->fetch_all(MYSQLI_ASSOC) as $f) {
            $pendientes[$f['tipo_usuario'] . '|' . $f['correo']] = (string)$f['fecha'];
        }
        foreach ($usuarios as &$u) {
            $u['solicitudClave'] = $pendientes[$u['tipo'] . '|' . mb_strtolower(trim($u['correo']))] ?? '';
        }
        unset($u);
    }

    usort($usuarios, static fn(array $a, array $b): int => strcasecmp($a['nombre'], $b['nombre']));
    return $usuarios;
}

/**
 * Nombre de quien ya tiene ese correo en empleados o en clientes, o null si está libre
 * (el login busca en las dos tablas, no puede repetirse).
 */
function correoEnUso(mysqli $c, string $correo, ?string $tipoExcluir = null, ?int $idExcluir = null): ?string
{
    foreach ([
        'empleado' => ['empleados', 'id_empleado', "CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno)"],
        'cliente'  => ['clientes', 'id_cliente', "CONCAT(nombre_contacto, ' (', nombre_empresa, ')')"],
    ] as $tipo => [$tabla, $pk, $nombre]) {
        $excluir = $tipo === $tipoExcluir && $idExcluir !== null;
        $st = $c->prepare("SELECT {$nombre} FROM {$tabla} WHERE correo = ?" . ($excluir ? " AND {$pk} <> ?" : '') . ' LIMIT 1');
        if ($excluir) {
            $st->bind_param('si', $correo, $idExcluir);
        } else {
            $st->bind_param('s', $correo);
        }
        $st->execute();
        $fila = $st->get_result()->fetch_row();
        if ($fila) {
            return (string)$fila[0];
        }
    }
    return null;
}

/** Otro empleado con el mismo nombre completo o teléfono (para el aviso de php/_duplicados.php); null si no hay. */
function empleadoDuplicado(mysqli $c, string $nombreCompleto, string $telefono, int $idExcluir = 0): ?array
{
    $st = $c->prepare("SELECT CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nombre, telefono, estatus
                       FROM empleados WHERE id_empleado <> ?");
    $st->bind_param('i', $idExcluir);
    $st->execute();
    $registros = array_map(
        static fn(array $f): array => $f + ['mostrar' => $f['nombre'] . (cuentaActiva($f['estatus']) ? '' : ' (inactivo)')],
        $st->get_result()->fetch_all(MYSQLI_ASSOC)
    );
    return buscarDuplicado($registros, ['nombre' => $nombreCompleto, 'telefono' => $telefono]);
}

/** Evita quedarse sin nadie que administre: no se puede quitar el acceso al último empleado con el módulo Administración. */
function exigirQueQuedeAdmin(mysqli $c, int $idEmpleado): void
{
    // Una revisión a la vez: si dos administradores se desactivan uno al otro al mismo tiempo, el segundo espera
    // a que se guarde el primero y ya lo ve. El candado se suelta solo al terminar la petición (se cierra la conexión).
    if ((int)$c->query("SELECT GET_LOCK('innology_ultimo_admin', 10)")->fetch_row()[0] !== 1) {
        throw new RuntimeException('No se pudo revisar a los administradores; intenta de nuevo.');
    }
    $admins = empleadosConModulo($c, MOD_ADMIN);
    $ids = array_map(static fn(array $f): int => (int)$f['id_empleado'], $admins);
    if (!in_array($idEmpleado, $ids, true)) {
        return;   // esta persona no administraba, no hay problema
    }
    if (count(array_diff($ids, [$idEmpleado])) === 0) {
        throw new InvalidArgumentException('Debe quedar al menos un usuario activo con el módulo Administración.');
    }
}

/**
 * Módulos del ERP y países que atiende un consultor. Se ignora lo que la base todavía no tenga (ver sql/004).
 * El perfil profesional ya no se guarda aquí: ahora es un dato de todos los empleados (lo guarda guardar.php).
 */
function guardarExtrasConsultor(mysqli $c, int $idEmpleado, array $modulos, array $paises): void
{
    if (usrExisteTabla($c, 'consultor_modulos_erp')) {
        $st = $c->prepare('DELETE FROM consultor_modulos_erp WHERE id_empleado = ?');
        $st->bind_param('i', $idEmpleado);
        $st->execute();
        $st = $c->prepare('INSERT IGNORE INTO consultor_modulos_erp (id_empleado, modulo) VALUES (?, ?)');
        foreach ($modulos as $modulo) {
            if (in_array($modulo, MODULOS_ERP, true)) {
                $st->bind_param('is', $idEmpleado, $modulo);
                $st->execute();
            }
        }
    }

    if (usrExisteTabla($c, 'consultor_paises')) {
        $st = $c->prepare('DELETE FROM consultor_paises WHERE id_empleado = ?');
        $st->bind_param('i', $idEmpleado);
        $st->execute();
        $st = $c->prepare('INSERT IGNORE INTO consultor_paises (id_empleado, id_pais) SELECT ?, p.id_pais FROM cat_paises p WHERE p.nombre = ?');
        foreach ($paises as $pais) {
            $st->bind_param('is', $idEmpleado, $pais);
            $st->execute();
        }
    }
}

/** Módulos activos de la intranet: [id_modulo => nombre]. */
function modulosIntranet(mysqli $c): array
{
    return array_column($c->query('SELECT id_modulo, nombre FROM modulos WHERE activo = 1 ORDER BY nombre')->fetch_all(MYSQLI_ASSOC), 'nombre', 'id_modulo');
}

/** Nombres de los módulos activos que concede un rol. */
function modulosDeRol(mysqli $c, int $idRol): array
{
    $st = $c->prepare('SELECT m.nombre FROM roles_modulos rm INNER JOIN modulos m ON m.id_modulo = rm.id_modulo WHERE rm.id_rol = ? AND m.activo = 1');
    $st->bind_param('i', $idRol);
    $st->execute();
    return array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'nombre');
}

/**
 * Deja al empleado exactamente con los módulos $accesos. En usuario_permisos solo se guarda la diferencia con su rol
 * (1 = adicional, 0 = quitado): así, si después cambian los módulos del rol, los demás le siguen llegando.
 */
function guardarAccesos(mysqli $c, int $idEmpleado, int $idRol, array $accesos): void
{
    $delRol = modulosDeRol($c, $idRol);
    $borrar = $c->prepare('DELETE FROM usuario_permisos WHERE id_empleado = ? AND id_modulo = ?');
    $poner = $c->prepare('INSERT INTO usuario_permisos (id_empleado, id_modulo, puede_ver) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE puede_ver = VALUES(puede_ver)');
    foreach (modulosIntranet($c) as $idModulo => $nombre) {
        $quiere = in_array($nombre, $accesos, true);
        if ($quiere === in_array($nombre, $delRol, true)) {
            $borrar->bind_param('ii', $idEmpleado, $idModulo);
            $borrar->execute();
        } else {
            $puede = (int)$quiere;
            $poner->bind_param('iii', $idEmpleado, $idModulo, $puede);
            $poner->execute();
        }
    }
}

function errorValidacionUsuarios(InvalidArgumentException $e): never
{
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
}
