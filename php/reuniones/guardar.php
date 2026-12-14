<?php
declare(strict_types=1);

/**
 * POST /php/reuniones/guardar.php
 * Cuerpo (JSON): { id?, titulo, fecha (AAAA-MM-DD), hora (HH:MM), estado, modalidad, enlace?, ubicacion?, indicaciones?, correos_externos?, enviar_correo?, participantes: ["E-12", "C-5"] }
 *
 * Sin id crea la reunión (debe ser al menos para mañana). Con id la edita (solo quien la creó o Administración).
 * Avisa en la campana a los invitados nuevos, y a todos si la reunión cambia o se cancela. Con enviar_correo, también por correo.
 */

require_once __DIR__ . '/_reuniones.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();

    $in = leerJson();
    $texto = static fn(string $clave): string => trim((string)($in[$clave] ?? ''));
    $id = (int)($in['id'] ?? 0);
    $titulo = $texto('titulo');
    $fecha = $texto('fecha');
    $hora = $texto('hora');
    $estado = $texto('estado') ?: 'Programada';
    $modalidad = $texto('modalidad') ?: 'Online';
    $enlace = $texto('enlace');

    if ($titulo === '' || mb_strlen($titulo) > 180) {
        throw new InvalidArgumentException('El título es obligatorio (máximo 180 caracteres).');
    }
    $f = DateTime::createFromFormat('Y-m-d', $fecha);
    if (!$f || $f->format('Y-m-d') !== $fecha) {
        throw new InvalidArgumentException('La fecha no es válida.');
    }
    $h = DateTime::createFromFormat('H:i', $hora);
    if (!$h || $h->format('H:i') !== $hora) {
        throw new InvalidArgumentException('La hora no es válida.');
    }
    if (!in_array($estado, ESTATUS_REUNION, true) || !in_array($modalidad, MODALIDADES_REUNION, true)) {
        throw new InvalidArgumentException('Estado o modalidad no válidos.');
    }
    if ($modalidad === 'Presencial') {
        $enlace = '';
    }
    if ($enlace !== '' && (mb_strlen($enlace) > 1000 || !preg_match('#^https?://#i', $enlace))) {
        throw new InvalidArgumentException('El enlace debe empezar con http:// o https://');
    }
    $enlaceBD = $enlace !== '' ? $enlace : null;

    $ubicacion = $modalidad === 'Presencial' ? mb_substr($texto('ubicacion'), 0, 500) : '';
    if ($modalidad === 'Presencial' && $ubicacion === '') {
        $ubicacion = direccionEmpresa($conexion) ?? '';
    }
    $ubicacionBD = $ubicacion !== '' ? $ubicacion : null;
    $indicaciones = mb_substr($texto('indicaciones'), 0, 2000);
    $indicacionesBD = $indicaciones !== '' ? $indicaciones : null;
    $enviarCorreo = ($in['enviar_correo'] ?? false) === true;

    $participantes = participantesValidos($conexion, $sesion, is_array($in['participantes'] ?? null) ? $in['participantes'] : []);
    $actor = destinoDeSesion($sesion);
    if ($id <= 0) {
        // quien crea la reunión no necesita estar en su propia lista de invitados
        $participantes = array_values(array_filter($participantes, static fn(array $p): bool => !($p[0] === $actor[0] && $p[1] === $actor[1])));
    }

    // Otras personas a las que solo se les avisa por correo. Un cliente no puede: solo invita a personal de Innology.
    $cambiaExternos = array_key_exists('correos_externos', $in) && ($sesion['tipo'] ?? '') !== 'cliente';
    $externos = $cambiaExternos ? correosExternosValidos($texto('correos_externos')) : [];

    if ($enviarCorreo && ($participantes !== [] || $externos !== []) && $estado === 'Programada' && !citaPasada($fecha, $hora)) {
        $ayuda = ' O desmarca "Enviar invitación por correo".';
        if ($modalidad === 'Online' && $enlaceBD === null) {
            throw new InvalidArgumentException('Escribe el enlace de la reunión para incluirlo en el correo.' . $ayuda);
        }
        if ($modalidad === 'Presencial' && $ubicacionBD === null) {
            throw new InvalidArgumentException('Escribe la ubicación de la reunión para incluirla en el correo.' . $ayuda);
        }
    }

    $anteriores = [];
    $estadoAnterior = null;
    if ($id > 0) {
        $existente = consultarReuniones($conexion, $sesion, $id);
        if (count($existente) === 0) {
            responder(404, ['ok' => false, 'error' => 'La reunión no existe o no tienes acceso a ella.']);
        }
        if (!$existente[0]['puedeEditar']) {
            responder(403, ['ok' => false, 'error' => 'Solo quien creó la reunión (o Administración) puede editarla.']);
        }
        $estadoAnterior = $existente[0]['estado'];
        if (!$cambiaExternos) {
            $externos = $existente[0]['correosExternos'];
        }
        foreach ($existente[0]['participantes'] as $p) {
            $anteriores[$p['id']] = true;
        }
    } elseif ($fecha <= date('Y-m-d')) {
        throw new InvalidArgumentException('La reunión debe agendarse con al menos 1 día de anticipación.');
    }

    $externosBD = $externos !== [] ? implode(', ', $externos) : null;

    $conexion->begin_transaction();
    try {
        if ($id > 0) {
            $st = $conexion->prepare(
                'UPDATE reuniones SET titulo = ?, fecha = ?, hora = ?, modalidad = ?, enlace = ?, estatus = ?, ubicacion = ?, indicaciones = ?, correos_externos = ? WHERE id_reunion = ?'
            );
            $st->bind_param('sssssssssi', $titulo, $fecha, $hora, $modalidad, $enlaceBD, $estado, $ubicacionBD, $indicacionesBD, $externosBD, $id);
            $st->execute();
            $st = $conexion->prepare('DELETE FROM reunion_participantes WHERE id_reunion = ?');
            $st->bind_param('i', $id);
            $st->execute();
        } else {
            $idEmpleado = $actor[0] === 'empleado' ? $actor[1] : null;
            $idCliente = $actor[0] === 'cliente' ? $actor[1] : null;
            $st = $conexion->prepare(
                'INSERT INTO reuniones (titulo, fecha, hora, modalidad, enlace, estatus, id_empleado_creador, id_cliente_creador, ubicacion, indicaciones, correos_externos)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param('ssssssiisss', $titulo, $fecha, $hora, $modalidad, $enlaceBD, $estado, $idEmpleado, $idCliente, $ubicacionBD, $indicacionesBD, $externosBD);
            $st->execute();
            $id = (int)$conexion->insert_id;
        }

        $st = $conexion->prepare('INSERT INTO reunion_participantes (id_reunion, id_empleado, id_cliente) VALUES (?, ?, ?)');
        foreach ($participantes as [$tipo, $num]) {
            $idE = $tipo === 'empleado' ? $num : null;
            $idC = $tipo === 'cliente' ? $num : null;
            $st->bind_param('iii', $id, $idE, $idC);
            $st->execute();
        }
        $conexion->commit();
    } catch (Throwable $e) {
        $conexion->rollback();
        throw $e;
    }

    // Avisos
    $cuando = date('d/m/Y', strtotime($fecha)) . ' a las ' . $hora;
    $nuevos = array_values(array_filter(
        $participantes,
        static fn(array $p): bool => !isset($anteriores[($p[0] === 'empleado' ? 'E-' : 'C-') . $p[1]])
    ));
    notificar($conexion, $nuevos, 'reunion', 'Invitación a reunión',
        "{$sesion['nombre']} te invitó a «{$titulo}» el {$cuando}.", null, $actor);
    if ($estado === 'Cancelada' && $estadoAnterior !== null && $estadoAnterior !== 'Cancelada') {
        notificar($conexion, $participantes, 'reunion', 'Reunión cancelada',
            "La reunión «{$titulo}» del {$cuando} se canceló.", null, $actor);
    } elseif ($estadoAnterior !== null && $estado === 'Programada') {
        // Cambió algo que le importa a quien ya estaba invitado
        $antes = $existente[0];
        $cambios = array_keys(array_filter([
            'fecha'     => $antes['date'] !== $fecha,
            'hora'      => $antes['time'] !== $hora,
            'modalidad' => $antes['modalidad'] !== $modalidad,
            'enlace'    => $antes['enlace'] !== $enlace,
            'ubicación' => $antes['ubicacion'] !== $ubicacion,
        ]));
        if ($cambios !== []) {
            $yaInvitados = array_values(array_filter(
                $participantes,
                static fn(array $p): bool => isset($anteriores[($p[0] === 'empleado' ? 'E-' : 'C-') . $p[1]])
            ));
            notificar($conexion, $yaInvitados, 'reunion', 'Reunión modificada',
                "Cambió la reunión «{$titulo}» (" . implode(', ', $cambios) . "). Ahora es el {$cuando}.", null, $actor);
        }
    }

    avisarMovimiento($conexion, 'Calendario', ($estadoAnterior === null ? 'Programó' : 'Modificó') . " la reunión «{$titulo}» del {$cuando} ($estado).", 'view-calendario', 'reunion');

    $reunion = consultarReuniones($conexion, $sesion, $id)[0] ?? null;
    $correo = $enviarCorreo && $reunion !== null
        ? enviarInvitacionesReunion($conexion, $reunion, idEmpleadoDeSesion($sesion))
        : null;
    responder(200, ['ok' => true, 'data' => ['reunion' => $reunion, 'correo' => $correo]]);

} catch (InvalidArgumentException $e) {
    responder(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    errorInterno($e, 'reuniones/guardar.php');
}
