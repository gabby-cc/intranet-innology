<?php
declare(strict_types=1);

/**
 * GET /php/tickets/bitacora_correos.php
 * Bitácora de correos de tickets (tabla bitacora_correos_tickets, sql/020). Solo Administración.
 *
 * Filtros (todos opcionales):
 *   estado = exitoso | fallido
 *   tipo   = ticket_nuevo | asignacion | recordatorio | historial_pdf
 *   desde, hasta = AAAA-MM-DD (fecha de envío, ambos incluidos)
 *   texto  = busca en folio, destinatario y asunto
 *   pagina = 1, 2, … (50 por página, lo más reciente primero)
 *
 * Devuelve { filas, total, pagina, paginas, resumen: { total, exitosos, fallidos } } — el resumen respeta los filtros
 * de fecha, tipo y texto, pero no el de estado (así se ve cuántos fallaron aunque se esté viendo solo "exitosos").
 */

require_once __DIR__ . '/_tickets.php';

const TIPOS_BITACORA_CORREO = ['ticket_nuevo', 'asignacion', 'recordatorio', 'historial_pdf'];
const POR_PAGINA_BITACORA = 50;

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
}

try {
    require_once __DIR__ . '/../conexion.php';
    $sesion = requerirSesion();
    exigirNivel($sesion, 'admin');

    // ---- filtros: cada uno se valida y se pasa como parámetro (nunca pegado al SQL)
    $donde = [];
    $tipos = '';
    $valores = [];

    $tipo = (string)($_GET['tipo'] ?? '');
    if ($tipo !== '') {
        if (!in_array($tipo, TIPOS_BITACORA_CORREO, true)) {
            throw new InvalidArgumentException('Tipo de correo no válido.');
        }
        $donde[] = 'b.tipo_notificacion = ?';
        $tipos .= 's';
        $valores[] = $tipo;
    }
    foreach (['desde' => '>=', 'hasta' => '<'] as $campo => $operador) {
        $fecha = (string)($_GET[$campo] ?? '');
        if ($fecha === '') {
            continue;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        if ($d === false || $d->format('Y-m-d') !== $fecha) {
            throw new InvalidArgumentException('La fecha «' . $campo . '» no es válida.');
        }
        if ($campo === 'hasta') {
            $d = $d->modify('+1 day');   // "hasta" incluye todo ese día
        }
        $donde[] = "b.fecha_envio {$operador} ?";
        $tipos .= 's';
        $valores[] = $d->format('Y-m-d H:i:s');
    }
    $texto = trim((string)($_GET['texto'] ?? ''));
    if ($texto !== '') {
        if (mb_strlen($texto) > 100) {
            throw new InvalidArgumentException('La búsqueda es demasiado larga.');
        }
        $like = '%' . addcslashes($texto, '%_\\') . '%';
        $donde[] = '(t.folio LIKE ? OR b.destinatario LIKE ? OR b.asunto LIKE ?)';
        $tipos .= 'sss';
        array_push($valores, $like, $like, $like);
    }

    $desdeTablas = ' FROM bitacora_correos_tickets b JOIN tickets t ON t.id_ticket = b.id_ticket ';
    $whereBase = $donde === [] ? '' : ' WHERE ' . implode(' AND ', $donde);

    // ---- resumen (sin el filtro de estado)
    $st = $conexion->prepare(
        "SELECT COUNT(*) AS total, COALESCE(SUM(b.estado = 'exitoso'), 0) AS exitosos, COALESCE(SUM(b.estado = 'fallido'), 0) AS fallidos"
        . $desdeTablas . $whereBase
    );
    if ($tipos !== '') {
        $st->bind_param($tipos, ...$valores);
    }
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $resumen = ['total' => (int)$r['total'], 'exitosos' => (int)$r['exitosos'], 'fallidos' => (int)$r['fallidos']];

    // ---- filtro de estado
    $estado = (string)($_GET['estado'] ?? '');
    if ($estado !== '') {
        if (!in_array($estado, ['exitoso', 'fallido'], true)) {
            throw new InvalidArgumentException('Estado no válido.');
        }
        $donde[] = 'b.estado = ?';
        $tipos .= 's';
        $valores[] = $estado;
    }
    $where = $donde === [] ? '' : ' WHERE ' . implode(' AND ', $donde);
    $total = $estado === '' ? $resumen['total'] : $resumen[$estado === 'exitoso' ? 'exitosos' : 'fallidos'];

    $paginas = max(1, (int)ceil($total / POR_PAGINA_BITACORA));
    $pagina = min($paginas, max(1, (int)($_GET['pagina'] ?? 1)));
    $desde = ($pagina - 1) * POR_PAGINA_BITACORA;

    $st = $conexion->prepare(
        'SELECT b.id_bitacora, b.fecha_envio, t.folio, b.tipo_notificacion, b.destinatario, b.asunto, b.estado, b.mensaje_error'
        . $desdeTablas . $where
        . ' ORDER BY b.fecha_envio DESC, b.id_bitacora DESC LIMIT ? OFFSET ?'
    );
    $parametros = [...$valores, POR_PAGINA_BITACORA, $desde];
    $st->bind_param($tipos . 'ii', ...$parametros);
    $st->execute();
    $filas = array_map(static fn(array $f): array => [
        'id'           => (int)$f['id_bitacora'],
        'fecha'        => (string)$f['fecha_envio'],
        'folio'        => (string)$f['folio'],
        'tipo'         => (string)$f['tipo_notificacion'],
        'destinatario' => (string)$f['destinatario'],
        'asunto'       => (string)($f['asunto'] ?? ''),
        'estado'       => (string)$f['estado'],
        'error'        => (string)($f['mensaje_error'] ?? ''),
    ], $st->get_result()->fetch_all(MYSQLI_ASSOC));

    responder(200, ['ok' => true, 'data' => [
        'filas'   => $filas,
        'total'   => $total,
        'pagina'  => $pagina,
        'paginas' => $paginas,
        'resumen' => $resumen,
    ]]);

} catch (InvalidArgumentException $e) {
    errorValidacion($e);
} catch (Throwable $e) {
    errorInterno($e, 'tickets/bitacora_correos.php');
}
