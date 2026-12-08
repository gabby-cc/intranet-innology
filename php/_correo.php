<?php
declare(strict_types=1);

/**
 * Envío de correos por SMTP con los datos de la tabla `configuracion`:
 *   smtp_host, smtp_puerto, smtp_usuario, smtp_password  (y correo_empresa / empresa para el remitente)
 *
 * Si smtp_host está vacío no se envía nada (devuelve false) y la intranet sigue funcionando con los avisos de la campana.
 *   - Puerto 465 → conexión cifrada desde el inicio (SSL).
 *   - Otro puerto (587, 25) → si el servidor ofrece STARTTLS, se cifra antes de mandar usuario y contraseña.
 * Nunca rompe la operación principal: los errores solo quedan en el log de PHP.
 */

/** Valores de la tabla configuracion (clave => valor). */
function leerConfiguracion(mysqli $c): array
{
    try {
        $res = $c->query('SELECT clave, valor FROM configuracion');
        $conf = [];
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $f) {
            $conf[(string)$f['clave']] = trim((string)($f['valor'] ?? ''));
        }
        return $conf;
    } catch (Throwable $e) {
        error_log('[Innology] No se pudo leer la configuración: ' . $e->getMessage());
        return [];
    }
}

/** ¿Hay servidor de correo configurado? */
function correoConfigurado(mysqli $c): bool
{
    return (leerConfiguracion($c)['smtp_host'] ?? '') !== '';
}

/**
 * Envía un correo de texto. $para = lista de direcciones.
 * Devuelve true si el servidor aceptó el mensaje.
 */
function enviarCorreo(mysqli $c, array $para, string $asunto, string $cuerpo): bool
{
    $conf = leerConfiguracion($c);
    $host = $conf['smtp_host'] ?? '';
    $para = array_values(array_unique(array_filter($para, static fn($d): bool => (bool)filter_var($d, FILTER_VALIDATE_EMAIL))));
    if ($host === '' || $para === []) {
        return false;
    }
    $puerto = (int)($conf['smtp_puerto'] ?? 0) ?: 587;
    $usuario = $conf['smtp_usuario'] ?? '';
    $clave = $conf['smtp_password'] ?? '';
    $remitente = filter_var($usuario, FILTER_VALIDATE_EMAIL) ? $usuario : ($conf['correo_empresa'] ?? '');
    $nombreRemitente = ($conf['empresa'] ?? '') !== '' ? $conf['empresa'] : 'Intranet Innology';
    if (!filter_var($remitente, FILTER_VALIDATE_EMAIL)) {
        error_log('[Innology] Correo no enviado: no hay un remitente válido (smtp_usuario o correo_empresa).');
        return false;
    }

    $sock = null;
    try {
        $destino = ($puerto === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $puerto;
        $sock = @stream_socket_client($destino, $errno, $errstr, 15);
        if (!$sock) {
            throw new RuntimeException("No se pudo conectar a {$host}:{$puerto} ({$errstr})");
        }
        stream_set_timeout($sock, 15);

        $leer = static function () use ($sock): array {
            $texto = '';
            while (($linea = fgets($sock, 1024)) !== false) {
                $texto .= $linea;
                if (strlen($linea) < 4 || $linea[3] === ' ') {
                    break;   // última línea de la respuesta ("250 ..." y no "250-...")
                }
            }
            return [(int)substr($texto, 0, 3), $texto];
        };
        $orden = static function (string $cmd, array $esperados, string $ocultar = '') use ($sock, $leer): string {
            fwrite($sock, $cmd . "\r\n");
            [$codigo, $texto] = $leer();
            if (!in_array($codigo, $esperados, true)) {
                $visto = $ocultar !== '' ? $ocultar : $cmd;
                throw new RuntimeException("El servidor rechazó «{$visto}»: " . trim($texto));
            }
            return $texto;
        };

        [$codigo, $texto] = $leer();
        if ($codigo !== 220) {
            throw new RuntimeException('Saludo inesperado: ' . trim($texto));
        }
        $yo = 'intranet.local';
        $ehlo = $orden("EHLO {$yo}", [250]);

        if ($puerto !== 465 && stripos($ehlo, 'STARTTLS') !== false) {
            $orden('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('No se pudo cifrar la conexión (STARTTLS).');
            }
            $orden("EHLO {$yo}", [250]);
        }

        if ($usuario !== '') {
            $orden('AUTH LOGIN', [334]);
            $orden(base64_encode($usuario), [334], '(usuario)');
            $orden(base64_encode($clave), [235], '(contraseña)');
        }

        $orden("MAIL FROM:<{$remitente}>", [250]);
        foreach ($para as $d) {
            $orden("RCPT TO:<{$d}>", [250, 251]);
        }
        $orden('DATA', [354]);

        $codificar = static fn(string $t): string => '=?UTF-8?B?' . base64_encode($t) . '?=';
        $cabeceras = [
            'Date: ' . date('r'),
            'From: ' . $codificar($nombreRemitente) . " <{$remitente}>",
            'To: ' . implode(', ', $para),
            'Subject: ' . $codificar($asunto),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $mensaje = implode("\r\n", $cabeceras) . "\r\n\r\n"
            . rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $cuerpo))), 76, "\r\n"));
        $orden($mensaje . "\r\n.", [250]);
        @fwrite($sock, "QUIT\r\n");
        return true;
    } catch (Throwable $e) {
        error_log('[Innology] Correo no enviado: ' . $e->getMessage());
        return false;
    } finally {
        if (is_resource($sock)) {
            fclose($sock);
        }
    }
}
