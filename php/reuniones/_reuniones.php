<?php
declare(strict_types=1);

/**
 * Funciones compartidas del calendario de reuniones (tablas reuniones y reunion_participantes, ver sql/006).
 *
 * Quién ve qué:
 *   - Administración: todas las reuniones.
 *   - Los demás (empleados y clientes): las que crearon y aquellas a las que los invitaron.
 * Quién edita: quien la creó o Administración.
 *
 * Los participantes viajan con el id de pantalla de usuarios: "E-12" (empleado) o "C-5" (cliente).
 */

require_once __DIR__ . '/../_notificaciones.php';
require_once __DIR__ . '/../_invitaciones.php';   // correo a los participantes

const ESTATUS_REUNION = ['Programada', 'En proceso', 'Completada', 'Cancelada'];
const MODALIDADES_REUNION = ['Online', 'Presencial'];

/** Condición SQL "la reunión r es del usuario (la creó o está invitado)". */
function sqlReunionDelUsuario(array $sesion): string
{
    $id = (int)$sesion['id'];
    if (($sesion['tipo'] ?? '') === 'cliente') {
        return "(r.id_cliente_creador = {$id} OR EXISTS (SELECT 1 FROM reunion_participantes p WHERE p.id_reunion = r.id_reunion AND p.id_cliente = {$id}))";
    }
    return "(r.id_empleado_creador = {$id} OR EXISTS (SELECT 1 FROM reunion_participantes p WHERE p.id_reunion = r.id_reunion AND p.id_empleado = {$id}))";
}

/** Id del empleado que hace la petición (null si es un cliente). */
function idEmpleadoDeSesion(array $sesion): ?int
{
    return ($sesion['tipo'] ?? '') === 'cliente' ? null : (int)$sesion['id'];
}

function esCreadorDe(array $sesion, array $fila): bool
{
    return ($sesion['tipo'] ?? '') === 'cliente'
        ? (int)($fila['id_cliente_creador'] ?? 0) === (int)$sesion['id']
        : (int)($fila['id_empleado_creador'] ?? 0) === (int)$sesion['id'];
}

/** Reuniones visibles para el usuario (o solo una, con $idReunion), en el formato de la pantalla. */
function consultarReuniones(mysqli $c, array $sesion, ?int $idReunion = null): array
{
    $esAdmin = tieneModulo($sesion, MOD_ADMIN);
    $where = [];
    if (!$esAdmin) {
        $where[] = sqlReunionDelUsuario($sesion);
    }
    if ($idReunion !== null) {
        $where[] = 'r.id_reunion = ' . (int)$idReunion;
    }

    $filas = $c->query(
        'SELECT r.id_reunion, r.titulo, r.fecha, TIME_FORMAT(r.hora, \'%H:%i\') AS hora, r.modalidad, r.enlace, r.ubicacion, r.indicaciones, r.correos_externos, r.estatus,
                r.id_empleado_creador, r.id_cliente_creador,
                e.nombre AS e_n, e.apellido_paterno AS e_ap, e.apellido_materno AS e_am, cl.nombre_contacto AS c_nombre
         FROM reuniones r
         LEFT JOIN empleados e ON e.id_empleado = r.id_empleado_creador
         LEFT JOIN clientes cl ON cl.id_cliente = r.id_cliente_creador'
        . (count($where) ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY r.fecha, r.hora'
    )->fetch_all(MYSQLI_ASSOC);

    if (count($filas) === 0) {
        return [];
    }

    // Participantes de todas las reuniones de una vez
    $ids = implode(',', array_map(static fn(array $f): int => (int)$f['id_reunion'], $filas));
    $participantes = [];
    foreach ($c->query(
        "SELECT p.id_reunion, p.id_empleado, p.id_cliente,
                e.nombre, e.apellido_paterno, e.apellido_materno, e.correo AS e_correo,
                cl.nombre_contacto, cl.correo AS c_correo
         FROM reunion_participantes p
         LEFT JOIN empleados e ON e.id_empleado = p.id_empleado
         LEFT JOIN clientes cl ON cl.id_cliente = p.id_cliente
         WHERE p.id_reunion IN ($ids)"
    )->fetch_all(MYSQLI_ASSOC) as $p) {
        $esEmp = $p['id_empleado'] !== null;
        $participantes[(int)$p['id_reunion']][] = [
            'id'     => $esEmp ? 'E-' . (int)$p['id_empleado'] : 'C-' . (int)$p['id_cliente'],
            'nombre' => $esEmp ? nombreEmpleado($p['nombre'], $p['apellido_paterno'], $p['apellido_materno']) : (string)$p['nombre_contacto'],
            'correo' => (string)($esEmp ? $p['e_correo'] : $p['c_correo']),
        ];
    }

    $envios = resumenEnviosCalendario($c);
    return array_map(static function (array $f) use ($sesion, $esAdmin, $participantes, $envios): array {
        $creador = nombreEmpleado($f['e_n'], $f['e_ap'], $f['e_am']);
        return [
            'id'            => (int)$f['id_reunion'],
            'title'         => (string)$f['titulo'],
            'date'          => (string)$f['fecha'],
            'time'          => (string)$f['hora'],
            'type'          => 'reunion',
            'estado'        => (string)$f['estatus'],
            'modalidad'     => (string)$f['modalidad'],
            'enlace'        => (string)($f['enlace'] ?? ''),
            'ubicacion'     => (string)($f['ubicacion'] ?? ''),
            'indicaciones'  => (string)($f['indicaciones'] ?? ''),
            'correosExternos' => $esAdmin || esCreadorDe($sesion, $f) ? listaDeCorreos($f['correos_externos']) : [],
            'envios'        => $envios[(int)$f['id_reunion']] ?? null,   // correos: ['enviados' => n, 'errores' => n]
            'creador'       => $creador !== '' ? $creador : (string)($f['c_nombre'] ?? ''),
            'participantes' => $participantes[(int)$f['id_reunion']] ?? [],
            'puedeEditar'   => $esAdmin || esCreadorDe($sesion, $f),
        ];
    }, $filas);
}

/** Separa los correos guardados o escritos en el formulario (coma, punto y coma, espacio o salto de línea), sin repetir. */
function listaDeCorreos(?string $texto): array
{
    $lista = [];
    foreach (preg_split('/[\s,;]+/', (string)$texto, -1, PREG_SPLIT_NO_EMPTY) as $correo) {
        $lista[mb_strtolower($correo)] ??= $correo;
    }
    return array_values($lista);
}

/** Correos de invitados que no son usuarios de la intranet, ya validados. */
function correosExternosValidos(string $texto): array
{
    $lista = listaDeCorreos($texto);
    if (count($lista) > 20) {
        throw new InvalidArgumentException('Puedes escribir hasta 20 correos de otras personas.');
    }
    foreach ($lista as $correo) {
        if (mb_strlen($correo) > 150 || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("El correo «{$correo}» no es válido.");
        }
    }
    return $lista;
}

/**
 * Valida la lista de invitados ("E-12", "C-5") y devuelve destinos [['empleado', 12], ['cliente', 5]].
 * Solo cuentas activas. Un cliente solo puede invitar a personal de Innology.
 */
function participantesValidos(mysqli $c, array $sesion, array $ids): array
{
    $destinos = [];
    $esCliente = ($sesion['tipo'] ?? '') === 'cliente';
    foreach (array_unique(array_map('strval', $ids)) as $id) {
        if (!preg_match('/^([EC])-(\d+)$/', $id, $m)) {
            throw new InvalidArgumentException('Hay un participante no válido.');
        }
        $tipo = $m[1] === 'E' ? 'empleado' : 'cliente';
        $num = (int)$m[2];
        if ($tipo === 'cliente' && $esCliente) {
            throw new InvalidArgumentException('Solo puedes invitar a personal de Innology.');
        }
        [$tabla, $pk] = $tipo === 'empleado' ? ['empleados', 'id_empleado'] : ['clientes', 'id_cliente'];
        $st = $c->prepare("SELECT estatus FROM {$tabla} WHERE {$pk} = ?");
        $st->bind_param('i', $num);
        $st->execute();
        $f = $st->get_result()->fetch_assoc();
        if (!$f || !cuentaActiva($f['estatus'])) {
            throw new InvalidArgumentException('Uno de los participantes no existe o su cuenta está inactiva.');
        }
        $destinos[] = [$tipo, $num];
    }
    return $destinos;
}
