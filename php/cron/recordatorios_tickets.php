<?php
declare(strict_types=1);

/**
 * Recordatorios automáticos de tickets abiertos.
 *
 * A cada ticket abierto con consultor se le manda un correo SOLO a su consultor actual cada 2 horas hábiles,
 * contadas desde el último recordatorio o, si aún no hay, desde la asignación. Solo de lunes a viernes de 09:00
 * a 18:00 (America/Mexico_City). Al cerrarse el ticket se detienen; al reasignarlo el conteo empieza de nuevo
 * para el consultor nuevo. Horario y frecuencia: tabla `configuracion` (sql/019_recordatorios_tickets.sql).
 *
 * Cómo se ejecuta (protegido: SOLO de estas dos formas):
 *   1. Desde la consola (CLI), cada 15 minutos. Es lo recomendado (Cron Job de Hostinger, Programador de tareas
 *      de Windows; ver LEEME.md):
 *        php php/cron/recordatorios_tickets.php
 *   2. Por web, solo con el token secreto 'cron_token' de php/correo_config.php (mínimo 32 caracteres), enviado
 *      en la cabecera X-Cron-Token (o ?token=...). Sin token configurado, el acceso por web siempre se rechaza.
 *      Sirve solo si el servidor no permite tareas por consola.
 *
 * Opciones (solo en consola):
 *   --simular                     muestra a quién le tocaría, sin enviar nada ni cambiar la base
 *   --ahora="AAAA-MM-DD HH:MM"    (solo con --simular) calcula como si fuera ese momento
 *
 * Termina con código 0 si todo salió bien (aunque no hubiera nada que enviar) y 1 si algo falló
 * (por web: respuesta 200 o 500).
 */

$esConsola = PHP_SAPI === 'cli';

require_once __DIR__ . '/../tickets/_recordatorios_tickets.php';
require_once __DIR__ . '/../conexion.php';

if (!$esConsola) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $token = (string)(configuracionCorreo($conexion)['cron_token'] ?? '');
    $recibido = (string)($_SERVER['HTTP_X_CRON_TOKEN'] ?? $_GET['token'] ?? '');
    // hash_equals: la comparación tarda lo mismo acierte o no (no da pistas del token)
    if (strlen($token) < 32 || $recibido === '' || !hash_equals($token, $recibido)) {
        http_response_code(403);
        exit('Acceso denegado.');
    }
    ignore_user_abort(true);   // si quien llamó corta la conexión, el proceso termina igual
    set_time_limit(300);
}

$salida = static function (string $texto) use ($esConsola): void {
    $linea = '[' . date('Y-m-d H:i:s') . "] {$texto}\n";
    if ($esConsola) {
        fwrite(STDOUT, $linea);
    } else {
        echo $linea;
    }
};
$terminar = static function (int $codigo) use ($esConsola): never {
    if (!$esConsola && $codigo !== 0) {
        http_response_code(500);
    }
    exit($codigo);
};

$opciones = $esConsola ? getopt('', ['simular', 'ahora:']) : [];
$simular = isset($opciones['simular']);

try {
    $h = horarioRecordatorios($conexion);
    date_default_timezone_set($h['tz']->getName());

    // Las fechas de la base las pone MySQL (NOW()). Si su reloj estuviera en otra zona, se corrige la diferencia.
    $ahoraReal = new DateTimeImmutable('now', $h['tz']);
    $ahoraBase = new DateTimeImmutable((string)$conexion->query('SELECT NOW()')->fetch_row()[0], $h['tz']);
    $ajuste = (int)(round(($ahoraReal->getTimestamp() - $ahoraBase->getTimestamp()) / 900) * 900);
    $deLaBase = static fn(string $fecha): DateTimeImmutable =>
        (new DateTimeImmutable($fecha, $h['tz']))->modify(sprintf('%+d seconds', $ajuste));

    $ahora = $ahoraReal;
    if (isset($opciones['ahora'])) {
        if (!$simular) {
            fwrite(STDERR, "--ahora solo se puede usar junto con --simular.\n");
            $terminar(1);
        }
        $ahora = new DateTimeImmutable((string)$opciones['ahora'], $h['tz']);
    }

    $dias = ['', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
    $horario = implode(',', array_map(static fn(int $d): string => $dias[$d], $h['dias'])) . ' '
        . sprintf('%02d:%02d-%02d:%02d', intdiv($h['inicio'], 60), $h['inicio'] % 60, intdiv($h['fin'], 60), $h['fin'] % 60)
        . " ({$h['tz']->getName()}), cada {$h['horas']} h hábiles";

    if (!enHorarioLaboral($ahora, $h)) {
        $salida("Fuera del horario laboral [{$horario}]: no se envía nada.");
        $terminar(0);
    }
    if (!$simular && !hayCorreoTickets($conexion)) {
        $salida('La intranet no tiene cuenta de correo configurada (php/correo_config.php): no se envía nada.');
        $terminar(0);
    }

    // Si el Programador de tareas lanza otra copia mientras esta sigue enviando, la segunda no hace nada
    if ((int)$conexion->query("SELECT GET_LOCK('innology_recordatorios_tickets', 0)")->fetch_row()[0] !== 1) {
        $salida('Otra ejecución sigue en curso: se omite esta.');
        $terminar(0);
    }

    $pendientes = ticketsConRecordatorioPendiente($conexion, $h, $ahora, $deLaBase);
    $sistema = ['tipo' => 'empleado', 'id' => 0, 'modulos' => [MOD_ADMIN]];   // para leer cualquier ticket
    $enviados = 0;
    $errores = 0;

    foreach ($pendientes as $p) {
        $encontrados = consultarTickets($conexion, $sistema, $p['id_ticket']);
        $ticket = $encontrados[0] ?? null;
        // Se vuelve a revisar justo antes de enviar: si lo cerraron o reasignaron, no se le manda al anterior
        if ($ticket === null || $ticket['esFinal'] || $ticket['idResponsable'] !== $p['id_consultor']) {
            continue;
        }
        $correo = (string)$p['consultor']['correo'];
        $desde = $p['asignacion'] !== null ? $p['asignacion']->format('d/m/Y H:i') : '';

        if ($simular) {
            $salida("Tocaría: {$ticket['folio']} → {$correo} (recordatorio n.º {$p['numero']}).");
            continue;
        }
        $r = correoRecordatorioTicket($conexion, $ticket, $p['consultor'], $p['numero'], $p['clave'], $desde, $h['horas']);
        if ($r['estado'] === 'exitoso') {
            anotarRecordatorio($conexion, $p);
            $enviados++;
            $salida("Enviado: {$ticket['folio']} → {$correo} (recordatorio n.º {$p['numero']}).");
        } elseif ($r['estado'] === 'duplicado') {
            // Ya había salido (la bitácora lo dice) pero no quedó anotado en el ticket: se anota sin reenviarlo
            anotarRecordatorio($conexion, $p);
            $salida("Ya enviado antes: {$ticket['folio']} → {$correo} (recordatorio n.º {$p['numero']}); no se repite.");
        } else {
            $errores++;   // queda en la bitácora como fallido y se vuelve a intentar en la siguiente ejecución
            $salida("ERROR: {$ticket['folio']} → {$correo}: {$r['error']}");
        }
    }

    $salida($simular
        ? count($pendientes) . " ticket(s) con recordatorio pendiente (simulación, no se envió nada) [{$horario}]."
        : "{$enviados} recordatorio(s) enviado(s), {$errores} con error [{$horario}].");
    $terminar($errores > 0 ? 1 : 0);

} catch (Throwable $e) {
    error_log('[Innology] cron/recordatorios_tickets.php: ' . $e->getMessage());
    $salida('ERROR: ' . $e->getMessage());
    $terminar(1);
}
// El bloqueo (GET_LOCK) lo suelta MySQL solo al terminar el proceso y cerrarse la conexión.
