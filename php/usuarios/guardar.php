<?php
declare(strict_types=1);

/**
 * POST /php/usuarios/guardar.php  (módulo Administración; con el módulo Contratos, solo clientes)
 *
 * Crea o edita un usuario. Con "id" (E-12 / C-5) edita; sin "id" crea.
 * El tipo decide la tabla y los campos:
 *
 *   tipo = "empleado" → tabla `empleados`
 *       { nombre, apellidoPaterno, apellidoMaterno?, correo, password, rol (de la tabla `roles`),
 *         perfil?, telefono?, estado, accesos?[],
 *         modulos?[], paises?[] }      (módulos del ERP y países: solo si tiene el módulo Tickets)
 *       accesos = módulos de la intranet que podrá usar. Si no llega, conserva los de su rol y sus permisos propios.
 *
 *   tipo = "cliente"  → tabla `clientes`
 *       { empresa, contacto, correo, password, telefono?, direccion?, paisSolicitante?, estado }
 *
 * Las fechas no se envían: la de creación/registro la pone la base al insertar (DEFAULT CURRENT_TIMESTAMP)
 * y la de actualización se pone aquí con NOW() en cada edición (y en estado.php al activar/desactivar).
 * No se usa ON UPDATE en la base porque el login actualiza ultimo_login y eso no es "editar al usuario".
 *
 * La contraseña se guarda con hash; al editar, si va vacía se conserva la actual.
 * Duplicados (php/_duplicados.php): un correo repetido nunca se guarda, porque con él se inicia sesión. Si otro empleado
 * tiene el mismo nombre completo o teléfono se advierte, y con guardarDuplicado: true se guarda de todos modos.
 * Compatibilidad: si no llega "tipo", se deduce del rol ("Solicitante" = cliente), como antes.
 */

require_once __DIR__ . '/_usuarios.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

const TELEFONO_MAX = 20;
const PERFIL_MAX = 40;

try {
    require_once __DIR__ . '/../conexion.php';
    // Administración gestiona a todos; el módulo Contratos solo a los clientes (Contratos → Clientes)
    $sesion = requerirModulo(MOD_ADMIN, MOD_CONTRATOS);

    $in = leerJson();
    $txt = static fn(string $clave): string => trim((string)($in[$clave] ?? ''));
    $lista = static fn(string $clave): array => array_values(array_unique(array_filter(
        array_map(static fn($v): string => trim((string)$v), (array)($in[$clave] ?? [])),
        static fn(string $v): bool => $v !== ''
    )));

    $idRaw = $txt('id');
    $editando = $idRaw !== '';
    $rolNombre = $txt('rol');
    $tipo = in_array($txt('tipo'), ['empleado', 'cliente'], true)
        ? $txt('tipo')
        : ($rolNombre === ROL_CLIENTE ? 'cliente' : 'empleado');
    if ($tipo !== 'cliente' && !tieneModulo($sesion, MOD_ADMIN)) {
        responder(403, ['ok' => false, 'error' => 'No tienes acceso a esta sección.']);
    }

    $correo = $txt('correo');
    $claveNueva = (string)($in['password'] ?? '');
    $estadoTxt = $txt('estado') !== '' ? $txt('estado') : 'Activo';
    $telefono = $txt('telefono');

    /* ---------- Validaciones comunes ---------- */
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || mb_strlen($correo) > 150) {
        throw new InvalidArgumentException('El correo no es válido.');
    }
    if (!in_array($estadoTxt, ['Activo', 'Inactivo'], true)) {
        throw new InvalidArgumentException('El estado no es válido.');
    }
    if ($claveNueva === '' && !$editando) {
        throw new InvalidArgumentException('La contraseña es obligatoria.');
    }
    if ($claveNueva !== '' && mb_strlen($claveNueva) < CLAVE_MINIMA) {
        throw new InvalidArgumentException('La contraseña debe tener al menos ' . CLAVE_MINIMA . ' caracteres.');
    }
    if ($telefono !== '' && (mb_strlen($telefono) > TELEFONO_MAX || !preg_match('/^\+?[0-9 ()\-.]{7,}$/', $telefono))) {
        throw new InvalidArgumentException('El teléfono no es válido (solo números, espacios, +, -, paréntesis; máximo ' . TELEFONO_MAX . ').');
    }
    $estatus = $estadoTxt === 'Activo' ? 'activo' : 'inactivo';
    $tel = $telefono !== '' ? $telefono : null;

    /* ---------- Validaciones por tipo ---------- */
    $idRol = null;
    if ($tipo === 'empleado') {
        $nombre = $txt('nombre');
        $paterno = $txt('apellidoPaterno');
        $materno = $txt('apellidoMaterno');
        $perfil = $txt('perfil');
        if ($nombre === '' || mb_strlen($nombre) > 100) {
            throw new InvalidArgumentException('El nombre es obligatorio (máximo 100 caracteres).');
        }
        if ($paterno === '' || mb_strlen($paterno) > 100) {
            throw new InvalidArgumentException('El apellido paterno es obligatorio (máximo 100 caracteres).');
        }
        if (mb_strlen($materno) > 100) {
            throw new InvalidArgumentException('El apellido materno no puede pasar de 100 caracteres.');
        }
        if (mb_strlen($perfil) > PERFIL_MAX) {
            throw new InvalidArgumentException('El perfil profesional admite máximo ' . PERFIL_MAX . ' caracteres.');
        }
        $st = $conexion->prepare('SELECT id_rol FROM roles WHERE nombre = ? LIMIT 1');
        $st->bind_param('s', $rolNombre);
        $st->execute();
        $fila = $st->get_result()->fetch_assoc();
        if (!$fila) {
            throw new InvalidArgumentException('Selecciona un rol válido.');
        }
        $idRol = (int)$fila['id_rol'];

        $accesos = array_key_exists('accesos', $in) ? $lista('accesos') : null;
        if ($accesos !== null) {
            if (array_diff($accesos, modulosIntranet($conexion)) !== []) {
                throw new InvalidArgumentException('Uno de los módulos ya no existe. Recarga la página e intenta de nuevo.');
            }
            if ($accesos === []) {
                throw new InvalidArgumentException('Marca al menos un módulo: sin módulos no podría entrar a la intranet.');
            }
        }
    } else {
        $empresa = $txt('empresa');
        // "contacto" es el campo nuevo; "nombre" se acepta por compatibilidad con la versión anterior
        $contacto = $txt('contacto') !== '' ? $txt('contacto') : $txt('nombre');
        $direccion = $txt('direccion');
        $paisSolicitante = $txt('paisSolicitante');
        if ($empresa === '' || mb_strlen($empresa) > 150) {
            throw new InvalidArgumentException('El nombre de la empresa es obligatorio (máximo 150 caracteres).');
        }
        if ($contacto === '' || mb_strlen($contacto) > 150) {
            throw new InvalidArgumentException('El nombre del contacto es obligatorio (máximo 150 caracteres).');
        }
        if (mb_strlen($direccion) > 1000) {
            throw new InvalidArgumentException('La dirección es demasiado larga (máximo 1000 caracteres).');
        }
        $idPais = null;
        if ($paisSolicitante !== '') {
            $st = $conexion->prepare('SELECT id_pais FROM cat_paises WHERE nombre = ? LIMIT 1');
            $st->bind_param('s', $paisSolicitante);
            $st->execute();
            $fila = $st->get_result()->fetch_assoc();
            if (!$fila) {
                throw new InvalidArgumentException('Selecciona un país de la lista.');
            }
            $idPais = (int)$fila['id_pais'];
        }
    }

    $idReg = null;
    if ($editando) {
        [$tipoActual, $idReg] = parsearIdUsuario($idRaw);
        if ($tipoActual !== $tipo) {
            throw new InvalidArgumentException('No se puede cambiar un usuario entre empleado y cliente: crea uno nuevo.');
        }
    }

    $duenoCorreo = correoEnUso($conexion, $correo, $editando ? $tipo : null, $idReg);
    if ($duenoCorreo !== null) {
        responderDuplicado(['nombre' => $duenoCorreo, 'coincide' => ['correo']], false);
    }

    /* ---------- Protecciones al editar a un empleado ---------- */
    if ($editando && $tipo === 'empleado') {
        $st = $conexion->prepare('SELECT id_rol, estatus FROM empleados WHERE id_empleado = ?');
        $st->bind_param('i', $idReg);
        $st->execute();
        $actual = $st->get_result()->fetch_assoc();
        if (!$actual) {
            throw new InvalidArgumentException('El usuario ya no existe.');
        }
        $cambiaRol = (int)$actual['id_rol'] !== $idRol;
        $desactiva = $estatus === 'inactivo' && cuentaActiva($actual['estatus']);

        if ($idReg === (int)$sesion['id']) {
            if ($desactiva) {
                throw new InvalidArgumentException('No puedes desactivar tu propia cuenta.');
            }
            if ($cambiaRol) {
                throw new InvalidArgumentException('No puedes cambiar tu propio rol.');
            }
            if ($accesos !== null && !in_array(MOD_ADMIN, $accesos, true)) {
                throw new InvalidArgumentException('No puedes quitarte a ti mismo el módulo Administración.');
            }
        }
        if ($desactiva || ($accesos !== null ? !in_array(MOD_ADMIN, $accesos, true) : $cambiaRol)) {
            exigirQueQuedeAdmin($conexion, $idReg);
        }
    }

    /* ---------- Aviso: otro empleado con el mismo nombre o teléfono ---------- */
    if ($tipo === 'empleado' && !aceptaDuplicado($in)) {
        $duplicado = empleadoDuplicado($conexion, "{$nombre} {$paterno} {$materno}", $telefono, $idReg ?? 0);
        if ($duplicado !== null) {
            responderDuplicado($duplicado);
        }
    }

    // Correo antes del cambio (para marcar como atendida su solicitud de nueva contraseña aunque el admin cambie el correo)
    $correoAnterior = $correo;
    if ($editando) {
        $st = $conexion->prepare($tipo === 'empleado'
            ? 'SELECT correo FROM empleados WHERE id_empleado = ?'
            : 'SELECT correo FROM clientes WHERE id_cliente = ?');
        $st->bind_param('i', $idReg);
        $st->execute();
        $correoAnterior = (string)($st->get_result()->fetch_row()[0] ?? $correo);
    }

    /* ---------- Guardar ---------- */
    $conexion->begin_transaction();
    try {
        if ($tipo === 'empleado') {
            $mat = $materno !== '' ? $materno : null;
            $perf = $perfil !== '' ? $perfil : null;

            if (!$editando) {
                // fecha_creacion: la pone la base (DEFAULT CURRENT_TIMESTAMP)
                $hash = password_hash($claveNueva, PASSWORD_BCRYPT);
                $st = $conexion->prepare(
                    'INSERT INTO empleados (nombre, apellido_paterno, apellido_materno, correo, password, id_rol,
                                            perfil_profesional, telefono, estatus)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $st->bind_param('sssssisss', $nombre, $paterno, $mat, $correo, $hash, $idRol, $perf, $tel, $estatus);
                $st->execute();
                $idReg = (int)$conexion->insert_id;
            } else {
                $sql = 'UPDATE empleados SET nombre = ?, apellido_paterno = ?, apellido_materno = ?, correo = ?, id_rol = ?,
                               perfil_profesional = ?, telefono = ?, estatus = ?, fecha_actualizacion = NOW()';
                $tipos = 'ssssisss';
                $params = [$nombre, $paterno, $mat, $correo, $idRol, $perf, $tel, $estatus];
                if ($claveNueva !== '') {
                    $sql .= ', password = ?';
                    $tipos .= 's';
                    $params[] = password_hash($claveNueva, PASSWORD_BCRYPT);
                }
                $sql .= ' WHERE id_empleado = ?';
                $tipos .= 'i';
                $params[] = $idReg;
                $st = $conexion->prepare($sql);
                $st->bind_param($tipos, ...$params);
                $st->execute();
            }

            if ($accesos !== null) {
                guardarAccesos($conexion, $idReg, $idRol, $accesos);
            }

            // Módulos del ERP y países: solo para quien atiende tickets (por su rol o por permiso propio); a los demás se les limpian
            $atiendeTickets = in_array(MOD_TICKETS, modulosDeEmpleado($conexion, $idReg), true);
            guardarExtrasConsultor($conexion, $idReg, $atiendeTickets ? $lista('modulos') : [], $atiendeTickets ? $lista('paises') : []);

        } else {
            $dir = $direccion !== '' ? $direccion : null;

            if (!$editando) {
                // fecha_registro: la pone la base (DEFAULT CURRENT_TIMESTAMP)
                $hash = password_hash($claveNueva, PASSWORD_BCRYPT);
                $st = $conexion->prepare(
                    'INSERT INTO clientes (nombre_empresa, nombre_contacto, correo, password, telefono, direccion, id_pais, estatus)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $st->bind_param('ssssssis', $empresa, $contacto, $correo, $hash, $tel, $dir, $idPais, $estatus);
                $st->execute();
                $idReg = (int)$conexion->insert_id;
            } else {
                $sql = 'UPDATE clientes SET nombre_empresa = ?, nombre_contacto = ?, correo = ?, telefono = ?, direccion = ?,
                               id_pais = ?, estatus = ?, fecha_actualizacion = NOW()';
                $tipos = 'sssssis';
                $params = [$empresa, $contacto, $correo, $tel, $dir, $idPais, $estatus];
                if ($claveNueva !== '') {
                    $sql .= ', password = ?';
                    $tipos .= 's';
                    $params[] = password_hash($claveNueva, PASSWORD_BCRYPT);
                }
                $sql .= ' WHERE id_cliente = ?';
                $tipos .= 'i';
                $params[] = $idReg;
                $st = $conexion->prepare($sql);
                $st->bind_param($tipos, ...$params);
                $st->execute();
            }
        }

        // Si el admin le asignó una contraseña nueva, sus solicitudes de "¿Olvidaste tu contraseña?" quedan atendidas
        $solicitudesAtendidas = 0;
        if ($editando && $claveNueva !== '') {
            $st = $conexion->prepare(
                'UPDATE recuperacion_password SET utilizado = 1
                 WHERE utilizado = 0 AND tipo_usuario = ? AND LOWER(correo) IN (LOWER(?), LOWER(?))'
            );
            $st->bind_param('sss', $tipo, $correoAnterior, $correo);
            $st->execute();
            $solicitudesAtendidas = $st->affected_rows;
        }

        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    bitacoraSistema(
        $conexion, $tipo === 'empleado' ? 'empleados' : 'clientes', $idReg, $editando ? 'UPDATE' : 'INSERT',
        ($editando ? 'Usuario modificado: ' : 'Usuario creado: ') . $correo
            . ($tipo === 'empleado' && $accesos !== null ? ' · Módulos: ' . implode(', ', $accesos) : '')
            . ($solicitudesAtendidas > 0 ? ' (se le asignó nueva contraseña por su solicitud)' : ''),
        (int)$sesion['id']
    );

    avisarMovimiento($conexion, 'Usuarios', ($editando ? 'Modificó al usuario ' : 'Creó al usuario ') . $correo . '.', 'view-usuarios', 'usuario');

    responder($editando ? 200 : 201, ['ok' => true, 'data' => ['usuario' => consultarUsuarios($conexion, true, $tipo, $idReg)[0]]]);

} catch (InvalidArgumentException $e) {
    errorValidacionUsuarios($e);
} catch (mysqli_sql_exception $e) {
    // 1062 = valor repetido (otra persona guardó el mismo correo justo antes)
    if ($e->getCode() === 1062) {
        responder(422, ['ok' => false, 'error' => 'Ese correo ya está registrado.']);
    }
    errorInterno($e, 'usuarios/guardar.php');
} catch (Throwable $e) {
    errorInterno($e, 'usuarios/guardar.php');
}
