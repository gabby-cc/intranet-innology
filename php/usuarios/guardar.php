<?php
declare(strict_types=1);

/**
 * POST /php/usuarios/guardar.php  (solo con el módulo Administración)
 *
 * Crea o edita un usuario. Con "id" (E-12 / C-5) edita; sin "id" crea.
 * Cuerpo (JSON): { id?, nombre, apellidoPaterno?, apellidoMaterno?, correo, password?, rol, estado,
 *                  perfil?, modulos?[], paises?[], empresa?, paisSolicitante? }
 *
 *  - rol = "Solicitante" → se guarda en `clientes` (empresa obligatoria; el contacto es nombre + apellidos).
 *  - cualquier otro rol  → debe existir en la tabla `roles`; se guarda en `empleados`.
 * La contraseña se guarda con hash; al editar, si va vacía se conserva la actual.
 */

require_once __DIR__ . '/_usuarios.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirModulo(MOD_ADMIN);

    $in = leerJson();
    $txt = static fn(string $clave): string => trim((string)($in[$clave] ?? ''));
    $lista = static fn(string $clave): array => array_values(array_unique(array_filter(
        array_map(static fn($v): string => trim((string)$v), (array)($in[$clave] ?? [])),
        static fn(string $v): bool => $v !== ''
    )));

    $idRaw = $txt('id');
    $editando = $idRaw !== '';
    $nombre = $txt('nombre');
    $paterno = $txt('apellidoPaterno');
    $materno = $txt('apellidoMaterno');
    $correo = $txt('correo');
    $claveNueva = (string)($in['password'] ?? '');
    $rolNombre = $txt('rol');
    $estadoTxt = $txt('estado') !== '' ? $txt('estado') : 'Activo';
    $perfil = $txt('perfil');
    $empresa = $txt('empresa');
    $paisSolicitante = $txt('paisSolicitante');

    /* ---------- Validaciones ---------- */
    if ($nombre === '' || mb_strlen($nombre) > 100) {
        throw new InvalidArgumentException('El nombre es obligatorio (máximo 100 caracteres).');
    }
    if (mb_strlen($paterno) > 100 || mb_strlen($materno) > 100) {
        throw new InvalidArgumentException('Los apellidos no pueden pasar de 100 caracteres.');
    }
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
    $estatus = $estadoTxt === 'Activo' ? 'activo' : 'inactivo';

    $esCliente = $rolNombre === ROL_CLIENTE;
    $tipo = $esCliente ? 'cliente' : 'empleado';
    $idRol = null;

    if ($esCliente) {
        if ($empresa === '' || mb_strlen($empresa) > 150) {
            throw new InvalidArgumentException('La empresa o cliente es obligatoria (máximo 150 caracteres).');
        }
    } else {
        if ($paterno === '') {
            throw new InvalidArgumentException('El apellido paterno es obligatorio.');
        }
        $st = $conexion->prepare('SELECT id_rol FROM roles WHERE nombre = ? LIMIT 1');
        $st->bind_param('s', $rolNombre);
        $st->execute();
        $fila = $st->get_result()->fetch_assoc();
        if (!$fila) {
            throw new InvalidArgumentException('Selecciona un rol válido.');
        }
        $idRol = (int)$fila['id_rol'];
    }

    $idReg = null;
    if ($editando) {
        [$tipoActual, $idReg] = parsearIdUsuario($idRaw);
        if ($tipoActual !== $tipo) {
            throw new InvalidArgumentException('No se puede cambiar un usuario entre empleado y cliente: crea uno nuevo.');
        }
    }

    if (correoEnUso($conexion, $correo, $editando ? $tipo : null, $idReg)) {
        throw new InvalidArgumentException('Ese correo ya está registrado.');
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
        }
        if ($cambiaRol || $desactiva) {
            exigirQueQuedeAdmin($conexion, $idReg);
        }
    }

    /* ---------- Guardar ---------- */
    $conexion->begin_transaction();
    try {
        if ($tipo === 'empleado') {
            $mat = $materno !== '' ? $materno : null;

            if (!$editando) {
                $hash = password_hash($claveNueva, PASSWORD_BCRYPT);
                $st = $conexion->prepare(
                    'INSERT INTO empleados (nombre, apellido_paterno, apellido_materno, correo, password, id_rol, estatus, fecha_creacion)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
                );
                $st->bind_param('sssssis', $nombre, $paterno, $mat, $correo, $hash, $idRol, $estatus);
                $st->execute();
                $idReg = (int)$conexion->insert_id;
            } else {
                $sql = 'UPDATE empleados SET nombre = ?, apellido_paterno = ?, apellido_materno = ?, correo = ?, id_rol = ?,
                               estatus = ?, fecha_actualizacion = NOW()';
                $tipos = 'ssssis';
                $params = [$nombre, $paterno, $mat, $correo, $idRol, $estatus];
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

            guardarExtrasConsultor($conexion, $idReg, $perfil, $lista('modulos'), $lista('paises'));

        } else {
            $contacto = nombreEmpleado($nombre, $paterno, $materno);

            if (!$editando) {
                $hash = password_hash($claveNueva, PASSWORD_BCRYPT);
                $st = $conexion->prepare(
                    'INSERT INTO clientes (nombre_empresa, nombre_contacto, correo, password, estatus, fecha_registro)
                     VALUES (?, ?, ?, ?, ?, NOW())'
                );
                $st->bind_param('sssss', $empresa, $contacto, $correo, $hash, $estatus);
                $st->execute();
                $idReg = (int)$conexion->insert_id;
            } else {
                $sql = 'UPDATE clientes SET nombre_empresa = ?, nombre_contacto = ?, correo = ?, estatus = ?, fecha_actualizacion = NOW()';
                $tipos = 'ssss';
                $params = [$empresa, $contacto, $correo, $estatus];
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

            if (usrExisteColumna($conexion, 'clientes', 'id_pais')) {
                if ($paisSolicitante !== '') {
                    $st = $conexion->prepare('UPDATE clientes SET id_pais = (SELECT id_pais FROM cat_paises WHERE nombre = ? LIMIT 1) WHERE id_cliente = ?');
                    $st->bind_param('si', $paisSolicitante, $idReg);
                } else {
                    $st = $conexion->prepare('UPDATE clientes SET id_pais = NULL WHERE id_cliente = ?');
                    $st->bind_param('i', $idReg);
                }
                $st->execute();
            }
        }

        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    bitacoraSistema(
        $conexion, $tipo === 'empleado' ? 'empleados' : 'clientes', $idReg, $editando ? 'UPDATE' : 'INSERT',
        ($editando ? 'Usuario modificado: ' : 'Usuario creado: ') . $correo, (int)$sesion['id']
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
