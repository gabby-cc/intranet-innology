<?php
declare(strict_types=1);

/**
 * Invitaciones por correo de las entrevistas (RH), las reuniones (Comercial) y las del calendario general,
 * que pueden tener varios participantes (a cada uno le llega su propio correo). Ver sql/013 y sql/014.
 *
 *   - Cada correo queda en `invitaciones_correo`. Antes de enviar se compara con el último que sí salió:
 *     si nada cambió NO se repite; si cambió fecha, hora, modalidad, enlace, etc., sale un aviso de cambio;
 *     si se canceló, sale un aviso de cancelación (solo a quien ya se le había invitado).
 *   - Un problema con el correo nunca impide guardar la cita: se informa y se puede reintentar.
 *   - Las observaciones internas NO se envían; solo "indicaciones", que es la información para el invitado.
 */

require_once __DIR__ . '/_correo.php';

const ESTATUS_CITA_VIGENTE = ['Programada', 'Reprogramada'];
const SEGUNDOS_ENTRE_REENVIOS = 60;
const MODULO_DE_ORIGEN = ['entrevista' => 'rh', 'reunion' => 'comercial', 'calendario' => 'soporte'];   // de qué cuenta sale el correo

/* ------------------------------------------------------------------ datos del formulario */

/** Correo opcional del formulario: null si viene vacío; error si está mal escrito. */
function correoOpcional(array $in, string $clave): ?string
{
    $correo = trim((string)($in[$clave] ?? ''));
    if ($correo === '') {
        return null;
    }
    if (mb_strlen($correo) > 150 || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('El correo electrónico no es válido.');
    }
    return $correo;
}

/**
 * Campos de la invitación. $cita = datos ya validados: ['presencial' => bool, 'enlace' => ?string, 'fecha', 'hora', 'estatus'].
 * Si se pidió enviar el correo y la cita sigue vigente, se exige lo necesario ANTES de guardar.
 */
function limpiarInvitacion(mysqli $c, array $in, array $cita, bool $pideNombre): array
{
    $v = static function (string $k, int $max) use ($in): ?string {
        $t = trim((string)($in[$k] ?? ''));
        return $t === '' ? null : mb_substr($t, 0, $max);
    };
    $d = [
        'enviar'          => ($in['enviar_correo'] ?? false) === true,
        'nombre_invitado' => $v('nombre_invitado', 180),
        'correo_invitado' => correoOpcional($in, 'correo_invitado'),
        'ubicacion'       => $cita['presencial'] ? $v('ubicacion', 500) : null,
        'indicaciones'    => $v('indicaciones', 2000),
    ];
    if ($cita['presencial'] && $d['ubicacion'] === null) {
        $d['ubicacion'] = direccionEmpresa($c);
    }

    $vigente = in_array($cita['estatus'], ESTATUS_CITA_VIGENTE, true) && !citaPasada($cita['fecha'], $cita['hora']);
    if ($d['enviar'] && $vigente) {
        $ayuda = ' O desmarca "Enviar invitación por correo".';
        if ($d['correo_invitado'] === null) {
            throw new InvalidArgumentException('Escribe el correo de la persona a la que se le enviará la invitación.' . $ayuda);
        }
        if ($pideNombre && $d['nombre_invitado'] === null) {
            throw new InvalidArgumentException('Escribe el nombre de la persona a la que se le enviará la invitación.' . $ayuda);
        }
        if (!$cita['presencial'] && ($cita['enlace'] ?? null) === null) {
            throw new InvalidArgumentException('Escribe el enlace de la reunión para incluirlo en el correo.' . $ayuda);
        }
        if ($cita['presencial'] && $d['ubicacion'] === null) {
            throw new InvalidArgumentException('Escribe la ubicación de la reunión para incluirla en el correo.' . $ayuda);
        }
    }
    return $d;
}

function citaPasada(string $fecha, string $hora): bool
{
    return strtotime("{$fecha} {$hora}") < time();
}

/** Dirección de las instalaciones de Innology (correo_config.php o tabla configuracion). */
function direccionEmpresa(mysqli $c): ?string
{
    $dir = configuracionCorreo($c)['direccion_empresa'] ?? '';
    return $dir !== '' ? $dir : null;
}

/** Guarda el correo de una persona/empresa si el formulario lo trae (trainees, pjcf, carteras). */
function guardarCorreoContacto(mysqli $c, string $tabla, string $pk, string $columna, int $id, array $in): void
{
    if (!array_key_exists($columna, $in)) {
        return;
    }
    $correo = correoOpcional($in, $columna);
    $st = $c->prepare("UPDATE {$tabla} SET {$columna} = ? WHERE {$pk} = ?");   // tabla y columnas son fijas, no vienen del usuario
    $st->bind_param('si', $correo, $id);
    $st->execute();
}

/* ------------------------------------------------------------------ historial de envíos */

/** Último envío de cada cita: [id_cita => ['estado', 'tipo', 'destinatario', 'fecha', 'error']]. */
function ultimosEnvios(mysqli $c, string $origen): array
{
    $st = $c->prepare(
        'SELECT i.id_origen, i.estado, i.tipo, i.destinatario, i.fecha, i.error
         FROM invitaciones_correo i
         INNER JOIN (SELECT MAX(id_invitacion) AS id FROM invitaciones_correo WHERE origen = ? GROUP BY id_origen) u ON u.id = i.id_invitacion'
    );
    $st->bind_param('s', $origen);
    $st->execute();
    $envios = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $id = (int)$f['id_origen'];
        unset($f['id_origen']);
        $envios[$id] = $f;
    }
    return $envios;
}

/** El último correo que sí salió de una cita (con segundos transcurridos), o null. Con $correo: solo los de esa persona. */
function ultimoEnviado(mysqli $c, string $origen, int $id, ?string $correo = null): ?array
{
    $st = $c->prepare(
        "SELECT tipo, destinatario, datos, TIMESTAMPDIFF(SECOND, fecha, NOW()) AS segundos
         FROM invitaciones_correo WHERE origen = ? AND id_origen = ? AND estado = 'enviado' AND (? IS NULL OR destinatario = ?)
         ORDER BY id_invitacion DESC LIMIT 1"
    );
    $st->bind_param('siss', $origen, $id, $correo, $correo);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: null;
}

/* ------------------------------------------------------------------ envío */

/** Datos de la cita tal como deben aparecer en el correo. */
function datosDeCita(mysqli $c, string $origen, int $id): ?array
{
    $sql = $origen === 'entrevista'
        ? "SELECT COALESCE(CONCAT(t.nombre, ' ', t.apellidos), CONCAT(j.nombre, ' ', j.apellidos)) AS nombre,
                  COALESCE(a.correo_invitado, t.correo, j.correo) AS correo,
                  CONCAT('Entrevista (filtro ', a.numero_filtro, ')') AS motivo, a.fecha_entrevista AS fecha,
                  TIME_FORMAT(a.hora_entrevista, '%H:%i') AS hora, NULL AS hora_fin, a.modalidad, a.liga_sesion AS enlace,
                  a.ubicacion, a.indicaciones, a.estatus, e.nombre AS e_nombre, e.apellido_paterno AS e_paterno, e.apellido_materno AS e_materno
           FROM agenda_entrevistas a
           LEFT JOIN trainees t ON t.id_trainee = a.id_trainee
           LEFT JOIN pjcf j ON j.id_pjcf = a.id_pjcf
           INNER JOIN empleados e ON e.id_empleado = a.id_usuario_responsable
           WHERE a.id_agenda = ?"
        : "SELECT COALESCE(r.nombre_invitado, cl.contacto_nombre, al.contacto_nombre, cl.empresa, al.empresa) AS nombre,
                  COALESCE(r.correo_invitado, cl.contacto_correo, al.contacto_correo) AS correo,
                  r.titulo AS motivo, r.fecha, TIME_FORMAT(r.hora_inicio, '%H:%i') AS hora, TIME_FORMAT(r.hora_fin, '%H:%i') AS hora_fin,
                  r.modalidad, r.liga_meet AS enlace, r.ubicacion, r.indicaciones, r.estatus,
                  e.nombre AS e_nombre, e.apellido_paterno AS e_paterno, e.apellido_materno AS e_materno
           FROM reuniones_comerciales r
           LEFT JOIN cartera_clientes cl ON cl.id_cartera_cliente = r.id_cartera_cliente
           LEFT JOIN cartera_alianzas al ON al.id_cartera_alianza = r.id_cartera_alianza
           INNER JOIN empleados e ON e.id_empleado = r.id_usuario_responsable
           WHERE r.id_reunion = ?";
    $st = $c->prepare($sql);
    $st->bind_param('i', $id);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    if (!$f) {
        return null;
    }
    $presencial = $f['modalidad'] === 'Presencial';
    return [
        'estatus'      => $f['estatus'],
        'nombre'       => trim((string)$f['nombre']),
        'correo'       => trim((string)$f['correo']),
        'motivo'       => (string)$f['motivo'],
        'fecha'        => (string)$f['fecha'],
        'hora'         => (string)$f['hora'],
        'hora_fin'     => $f['hora_fin'],
        'modalidad'    => $presencial ? 'Presencial' : 'En línea',
        'enlace'       => $presencial ? null : $f['enlace'],
        'ubicacion'    => $presencial ? ($f['ubicacion'] ?: direccionEmpresa($c)) : null,
        'indicaciones' => $f['indicaciones'],
        'responsable'  => nombreEmpleado($f['e_nombre'], $f['e_paterno'], $f['e_materno']),
    ];
}

/**
 * Envía (si corresponde) el correo de una cita. $origen: 'entrevista' | 'reunion'. $forzar = reenvío pedido con el botón.
 * Devuelve ['estado' => 'enviado' | 'error' | 'omitido', 'mensaje' => texto para el usuario ('' = no hay nada que decir)].
 */
function enviarInvitacion(mysqli $c, string $origen, int $id, int $usuario, bool $forzar = false): array
{
    return conCandado($c, $origen, $id, static function () use ($c, $origen, $id, $usuario, $forzar): array {
        $d = datosDeCita($c, $origen, $id);
        return $d === null
            ? ['estado' => 'omitido', 'mensaje' => '']
            : procesarCita($c, $origen, $id, $d, ultimoEnviado($c, $origen, $id), $usuario, $forzar);
    });
}

/** Ejecuta un envío sin que dos peticiones a la vez (doble clic) lo repitan. Nunca lanza errores. */
function conCandado(mysqli $c, string $origen, int $id, callable $enviar): array
{
    $resp = static fn(string $estado, string $mensaje = ''): array => ['estado' => $estado, 'mensaje' => $mensaje];
    $candado = "innology_inv_{$origen}_{$id}";
    $conCandado = false;

    try {
        // El servidor de correo puede tardar: no se bloquea la sesión ni se corta si el usuario cierra la ventana
        ignore_user_abort(true);
        set_time_limit(300);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Dos peticiones a la vez (doble clic): solo una envía
        $st = $c->prepare('SELECT GET_LOCK(?, 0)');
        $st->bind_param('s', $candado);
        $st->execute();
        $conCandado = (int)$st->get_result()->fetch_row()[0] === 1;
        if (!$conCandado) {
            return $resp('omitido', 'El correo de esta cita ya se está enviando.');
        }
        return $enviar();
    } catch (Throwable $e) {
        error_log('[Innology] Invitación por correo: ' . $e->getMessage());
        return $resp('error', 'Ocurrió un problema al preparar el correo.');
    } finally {
        if ($conCandado) {
            try {
                $st = $c->prepare('SELECT RELEASE_LOCK(?)');
                $st->bind_param('s', $candado);
                $st->execute();
                $st->get_result();
            } catch (Throwable $e) {
                error_log('[Innology] Invitación por correo: ' . $e->getMessage());
            }
        }
    }
}

/**
 * Decide qué correo le toca a UNA persona (invitación, cambio, cancelación o ninguno), lo envía y lo registra.
 * $d = datos de la cita (con 'estatus'); $previo = último correo que se le envió.
 * $errorComun: si ya se sabe que el servidor de correo está fallando, no se intenta: solo queda registrado.
 */
function procesarCita(
    mysqli $c, string $origen, int $id, array $d, ?array $previo, ?int $usuario, bool $forzar, ?string $errorComun = null
): array {
        $resp = static fn(string $estado, string $mensaje = ''): array => ['estado' => $estado, 'mensaje' => $mensaje];
        $estatus = $d['estatus'];
        unset($d['estatus']);
        $pasada = citaPasada($d['fecha'], $d['hora']);
        $cambios = [];

        if ($estatus === 'Cancelada') {
            if ($previo === null || $previo['tipo'] === 'cancelacion' || $pasada) {
                return $resp('omitido');   // nunca se le invitó, ya se le avisó o ya pasó
            }
            $tipo = 'cancelacion';
            $d['correo'] = $previo['destinatario'];
        } elseif (!in_array($estatus, ESTATUS_CITA_VIGENTE, true)) {
            return $resp('omitido', $forzar ? 'La cita ya no está programada: no se envía la invitación.' : '');
        } elseif ($pasada) {
            return $resp('omitido', 'La fecha de la cita ya pasó: no se envía la invitación.');
        } else {
            if (!filter_var($d['correo'], FILTER_VALIDATE_EMAIL)) {
                return $resp('error', 'La persona no tiene un correo registrado. Edita la cita y escríbelo.');
            }
            if ($d['modalidad'] === 'En línea' && !$d['enlace']) {
                return $resp('error', 'Falta el enlace de la reunión. Edita la cita y escríbelo.');
            }
            if ($d['modalidad'] === 'Presencial' && !$d['ubicacion']) {
                return $resp('error', 'Falta la ubicación de la reunión. Edita la cita y escríbela.');
            }

            $vigente = $previo !== null && $previo['tipo'] !== 'cancelacion'
                && strcasecmp($previo['destinatario'], $d['correo']) === 0;
            if (!$vigente) {
                $tipo = 'invitacion';   // primera vez, se reactivó una cancelada o cambió el destinatario
            } else {
                $cambios = cambiosDeCita(json_decode($previo['datos'], true) ?: [], $d);
                if ($cambios !== []) {
                    $tipo = 'cambio';
                } elseif (!$forzar) {
                    return $resp('omitido', 'El correo no se volvió a enviar porque la invitación no cambió.');
                } elseif ((int)$previo['segundos'] < SEGUNDOS_ENTRE_REENVIOS) {
                    return $resp('omitido', 'Este correo se acaba de enviar. Espera un minuto para reenviarlo.');
                } else {
                    $tipo = 'invitacion';
                }
            }
        }

        [$asunto, $texto, $html] = redactarInvitacion($c, $origen, $tipo, $d, $cambios);
        $error = $errorComun ?? intentarCorreo($c, [$d['correo']], $asunto, $texto, $html, MODULO_DE_ORIGEN[$origen]);

        $estado = $error === null ? 'enviado' : 'error';
        $json = json_encode($d, JSON_UNESCAPED_UNICODE);
        $st = $c->prepare(
            'INSERT INTO invitaciones_correo (origen, id_origen, tipo, destinatario, estado, error, datos, id_usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->bind_param('sisssssi', $origen, $id, $tipo, $d['correo'], $estado, $error, $json, $usuario);
        $st->execute();

        if ($error !== null) {
            return $resp('error', $error);
        }
        $que = ['invitacion' => 'Invitación enviada', 'cambio' => 'Aviso de cambio enviado', 'cancelacion' => 'Aviso de cancelación enviado'][$tipo];
        return $resp('enviado', "{$que} a {$d['correo']}.");
}

/**
 * Reunión del calendario general: un correo por participante (nadie ve la dirección de los demás).
 * $r = reunión con el formato de consultarReuniones(). Devuelve un solo resultado con el resumen.
 */
function enviarInvitacionesReunion(mysqli $c, array $r, ?int $usuario, bool $forzar = false): array
{
    return conCandado($c, 'calendario', $r['id'], static function () use ($c, $r, $usuario, $forzar): array {
        $presencial = $r['modalidad'] === 'Presencial';
        $base = [
            'motivo' => $r['title'], 'fecha' => $r['date'], 'hora' => $r['time'], 'hora_fin' => null,
            'modalidad'    => $presencial ? 'Presencial' : 'En línea',
            'enlace'       => $presencial ? null : ($r['enlace'] ?: null),
            'ubicacion'    => $presencial ? ($r['ubicacion'] ?: direccionEmpresa($c)) : null,
            'indicaciones' => $r['indicaciones'] ?: null,
            'responsable'  => $r['creador'] !== '' ? $r['creador'] : 'Innology Services',
        ];

        // Los participantes actuales + los que ya se habían invitado y se quitaron de la reunión (se les avisa)
        $envios = [];
        foreach ($r['participantes'] as $p) {
            $correo = trim($p['correo']);
            $envios[mb_strtolower($correo)] = ['nombre' => $p['nombre'], 'correo' => $correo, 'estatus' => $r['estado']] + $base;
        }
        // Personas que no son usuarios de la intranet (solo se conoce su correo)
        foreach ($r['correosExternos'] as $correo) {
            $envios[mb_strtolower($correo)] ??= ['nombre' => '', 'correo' => $correo, 'estatus' => $r['estado']] + $base;
        }
        if ($envios === []) {
            $resultadoVacio = 'La reunión no tiene participantes a quienes enviarles el correo.';
        }
        if (in_array($r['estado'], ESTATUS_CITA_VIGENTE, true)) {
            $st = $c->prepare("SELECT DISTINCT destinatario FROM invitaciones_correo WHERE origen = 'calendario' AND id_origen = ? AND estado = 'enviado'");
            $st->bind_param('i', $r['id']);
            $st->execute();
            foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
                $clave = mb_strtolower($f['destinatario']);
                if (!isset($envios[$clave])) {
                    $previo = ultimoEnviado($c, 'calendario', $r['id'], $f['destinatario']);
                    $nombre = (json_decode((string)($previo['datos'] ?? ''), true) ?: [])['nombre'] ?? '';
                    $envios[$clave] = ['nombre' => $nombre, 'correo' => $f['destinatario'], 'estatus' => 'Cancelada', 'retirado' => true] + $base;
                }
            }
        }

        $cuenta = ['enviado' => 0, 'error' => 0, 'omitido' => 0];
        $ultimo = ['enviado' => '', 'error' => '', 'omitido' => $resultadoVacio ?? ''];
        $errorComun = null;
        foreach ($envios as $d) {
            $previo = ultimoEnviado($c, 'calendario', $r['id'], $d['correo']);
            $res = procesarCita($c, 'calendario', $r['id'], $d, $previo, $usuario, $forzar, $errorComun);
            $cuenta[$res['estado']]++;
            $ultimo[$res['estado']] = $res['mensaje'] ?: $ultimo[$res['estado']];
            // Si falla la cuenta o el servidor (no una dirección), tampoco saldrán los demás
            if ($res['estado'] === 'error' && !str_contains($res['mensaje'], 'rechazó la dirección') && !str_contains($res['mensaje'], 'Edita la cita')) {
                $errorComun = $res['mensaje'];
            }
        }

        $personas = static fn(int $n): string => $n . ($n === 1 ? ' persona' : ' personas');
        if ($cuenta['error'] > 0) {
            $ok = $cuenta['enviado'] > 0 ? 'Se envió a ' . $personas($cuenta['enviado']) . ', pero falló para ' . $personas($cuenta['error']) . '. ' : '';
            return ['estado' => 'error', 'mensaje' => $ok . $ultimo['error']];
        }
        if ($cuenta['enviado'] > 0) {
            return ['estado' => 'enviado', 'mensaje' => $cuenta['enviado'] === 1 ? $ultimo['enviado'] : 'Correo enviado a ' . $personas($cuenta['enviado']) . '.'];
        }
        return ['estado' => 'omitido', 'mensaje' => $ultimo['omitido']];
    });
}

/** Resumen de los correos de cada reunión del calendario: [id => ['enviados' => n, 'errores' => n]] (último intento de cada persona). */
function resumenEnviosCalendario(mysqli $c): array
{
    $resumen = [];
    foreach ($c->query(
        "SELECT i.id_origen, SUM(i.estado = 'enviado') AS enviados, SUM(i.estado = 'error') AS errores
         FROM invitaciones_correo i
         INNER JOIN (SELECT MAX(id_invitacion) AS id FROM invitaciones_correo WHERE origen = 'calendario' GROUP BY id_origen, destinatario) u
                 ON u.id = i.id_invitacion
         GROUP BY i.id_origen"
    ) as $f) {
        $resumen[(int)$f['id_origen']] = ['enviados' => (int)$f['enviados'], 'errores' => (int)$f['errores']];
    }
    return $resumen;
}

/** Qué cambió respecto al último correo enviado: ['Fecha', 'Enlace', ...]. */
function cambiosDeCita(array $antes, array $ahora): array
{
    $etiquetas = [
        'nombre' => null, 'motivo' => 'Asunto', 'fecha' => 'Fecha', 'hora' => 'Hora', 'hora_fin' => 'Hora de término', 'modalidad' => 'Modalidad',
        'enlace' => 'Enlace', 'ubicacion' => 'Ubicación', 'responsable' => 'Responsable', 'indicaciones' => 'Información adicional',
    ];
    $cambios = [];
    foreach ($etiquetas as $k => $etiqueta) {
        if ($etiqueta !== null && (string)($antes[$k] ?? '') !== (string)($ahora[$k] ?? '')) {
            $cambios[] = $etiqueta;
        }
    }
    return $cambios;
}

/* ------------------------------------------------------------------ redacción */

function fechaLarga(string $fecha): string
{
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $f = new DateTime($fecha);
    return $dias[(int)$f->format('w')] . ' ' . $f->format('j') . ' de ' . $meses[(int)$f->format('n') - 1] . ' de ' . $f->format('Y');
}

/** Mensaje precargado según el módulo ($origen). Devuelve [asunto, texto plano, html]. */
function redactarInvitacion(mysqli $c, string $origen, string $tipo, array $d, array $cambios): array
{
    $h = static fn(?string $t): string => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
    $empresa = (configuracionCorreo($c, MODULO_DE_ORIGEN[$origen])['empresa'] ?? '') ?: 'Innology Services';
    $cuando = date('d/m/Y', strtotime($d['fecha'])) . ' ' . $d['hora'];

    // Cómo se le llama a la cita, el texto de la invitación y cómo se presenta al responsable en cada módulo
    [$cita, $invita, $quien] = match ($origen) {
        'entrevista' => ['entrevista', "Como parte de nuestro proceso de selección en {$empresa}, te invitamos a una entrevista. Estos son los datos:", 'Te entrevistará'],
        'reunion'    => ['reunión', "El equipo comercial de {$empresa} te invita a una reunión. Estos son los datos:", 'Te atenderá'],
        'calendario' => ['reunión', "{$empresa} te invita a la siguiente reunión:", 'Organiza'],
    };
    [$prefijo, $titulo, $intro] = match ($tipo) {
        'invitacion'  => ['Invitación', "Tienes una {$cita} programada", $invita],
        'cambio'      => ["Cambio en tu {$cita}", "Tu {$cita} cambió", "Hubo cambios en tu {$cita} (" . mb_strtolower(implode(', ', $cambios)) . '). Estos son los datos actualizados:'],
        'cancelacion' => [ucfirst($cita) . ' cancelada', "Tu {$cita} fue cancelada", "Te informamos que la siguiente {$cita} fue cancelada:"],
    };
    if ($d['retirado'] ?? false) {   // la reunión sigue, pero quitaron a esta persona
        [$prefijo, $titulo, $intro] = ['Ya no es necesaria tu asistencia', 'Ya no es necesaria tu asistencia', 'Te informamos que ya no es necesario que asistas a la siguiente reunión:'];
    }
    $asunto = "{$prefijo}: {$d['motivo']} - {$cuando}";

    $filas = [
        'Asunto'         => $d['motivo'],
        'Fecha'          => fechaLarga($d['fecha']),
        'Hora de inicio' => $d['hora'] . ' h' . ($d['hora_fin'] ? " (termina a las {$d['hora_fin']} h)" : ''),
    ];
    if ($tipo !== 'cancelacion') {
        $filas['Modalidad'] = $d['modalidad'];
        if ($d['ubicacion']) {
            $filas['Ubicación'] = $d['ubicacion'];
        }
    }
    $filas[$quien] = $d['responsable'];
    if ($tipo !== 'cancelacion' && $d['indicaciones']) {
        $filas['Información adicional'] = $d['indicaciones'];
    }

    // Botón: entrar a la reunión (en línea) o ver el lugar en el mapa (presencial)
    [$url, $boton] = match (true) {
        $tipo === 'cancelacion' => [null, ''],
        (bool)$d['enlace']      => [$d['enlace'], "Entrar a la {$cita}"],
        (bool)$d['ubicacion']   => ['https://www.google.com/maps/search/?api=1&query=' . rawurlencode($d['ubicacion']), 'Ver en el mapa'],
        default                 => [null, ''],
    };

    $texto = ($d['nombre'] !== '' ? "Hola, {$d['nombre']}" : 'Hola') . ":\n\n{$intro}\n\n";
    $tabla = '';
    foreach ($filas as $etiqueta => $valor) {
        $texto .= "{$etiqueta}: {$valor}\n";
        $tabla .= '<tr><td style="padding:8px 12px 8px 0;color:#6B7280;vertical-align:top;white-space:nowrap;">' . $h($etiqueta)
            . '</td><td style="padding:8px 0;color:#1F2937;font-weight:600;">' . nl2br($h($valor)) . '</td></tr>';
    }
    if ($url !== null) {
        $texto .= "\n{$boton}: {$url}\n";
    }
    $texto .= "\nSaludos,\n{$d['responsable']}\n{$empresa}\n";

    $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"></head>'
        . '<body style="margin:0;padding:24px;background:#F3F4F6;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1F2937;">'
        . '<div style="max-width:560px;margin:0 auto;background:#FFFFFF;border-radius:8px;border-top:5px solid #C8102E;padding:28px;">'
        . '<h1 style="margin:0 0 16px;font-size:20px;color:#1F2937;">' . $h($titulo) . '</h1>'
        . '<p style="margin:0 0 12px;">Hola' . ($d['nombre'] !== '' ? ', <strong>' . $h($d['nombre']) . '</strong>' : '') . ':</p>'
        . '<p style="margin:0 0 12px;">' . $h($intro) . '</p>'
        . '<table style="border-collapse:collapse;width:100%;font-size:14px;margin:0 0 20px;">' . $tabla . '</table>';
    if ($url !== null) {
        $html .= '<p style="margin:0 0 12px;"><a href="' . $h($url) . '" style="display:inline-block;background:#C8102E;color:#FFFFFF;text-decoration:none;'
            . 'padding:12px 22px;border-radius:6px;font-weight:bold;">' . $h($boton) . '</a></p>';
        if ($d['enlace']) {
            $html .= '<p style="margin:0 0 20px;font-size:12px;color:#6B7280;word-break:break-all;">Si el botón no funciona, copia este enlace: ' . $h($url) . '</p>';
        }
    }
    $html .= '<p style="margin:20px 0 0;">Saludos,<br><strong>' . $h($d['responsable']) . '</strong><br>' . $h($empresa) . '</p></div></body></html>';

    return [$asunto, $texto, $html];
}
