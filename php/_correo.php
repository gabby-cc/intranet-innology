<?php
declare(strict_types=1);

/**
 * Envío de correos por SMTP (texto, HTML y archivos adjuntos) con los datos de la tabla `configuracion`:
 *   smtp_host, smtp_puerto, smtp_usuario, smtp_password  (y correo_empresa / empresa para el remitente)
 *
 * Si smtp_host está vacío no se envía nada (devuelve false) y la intranet sigue funcionando con los avisos de la campana.
 *   - Puerto 465 → conexión cifrada desde el inicio (SSL).
 *   - Otro puerto (587, 25) → si el servidor ofrece STARTTLS, se cifra antes de mandar usuario y contraseña.
 *   - La contraseña nunca se manda sin cifrar (salvo a un servidor de pruebas en esta misma computadora).
 * Lo recomendado es poner la cuenta en php/correo_config.php (no se sube a Git); lo que diga ese archivo manda sobre la tabla.
 * Nunca rompe la operación principal: el detalle técnico de los errores solo queda en el log de PHP.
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

/**
 * Tabla configuracion + php/correo_config.php (los datos no vacíos del archivo tienen prioridad; "****" cuenta como vacío).
 * $modulo ('rh', 'comercial', 'soporte'): si el archivo lo trae en 'cuentas_por_modulo', se usa esa cuenta en vez de la general.
 */
function configuracionCorreo(mysqli $c, ?string $modulo = null): array
{
    $conf = leerConfiguracion($c);
    $archivo = __DIR__ . '/correo_config.php';
    if (is_file($archivo)) {
        $propia = include $archivo;
        foreach (is_array($propia) ? $propia : [] as $clave => $valor) {
            if (!is_array($valor) && trim((string)$valor, "* \t\r\n") !== '') {
                $conf[(string)$clave] = trim((string)$valor);
            }
        }
        $cuenta = $modulo !== null && is_array($propia) ? ($propia['cuentas_por_modulo'][$modulo] ?? null) : null;
        if (is_array($cuenta)) {
            // Cuenta propia: el usuario y la contraseña nunca se mezclan con los de la general (si faltan, se avisa)
            $conf['smtp_usuario'] = $conf['smtp_password'] = '';
            $conf['cuenta_propia'] = '1';
            foreach ($cuenta as $clave => $valor) {
                if (trim((string)$valor, "* \t\r\n") !== '') {
                    $conf[(string)$clave] = trim((string)$valor);
                }
            }
        }
    }
    return $conf;
}

/** ¿Hay servidor de correo configurado? */
function correoConfigurado(mysqli $c): bool
{
    return (configuracionCorreo($c)['smtp_host'] ?? '') !== '';
}

/**
 * Envía un correo de texto. $para = lista de direcciones.
 * Devuelve true si el servidor aceptó el mensaje.
 */
function enviarCorreo(mysqli $c, array $para, string $asunto, string $cuerpo): bool
{
    return intentarCorreo($c, $para, $asunto, $cuerpo) === null;
}

/**
 * Igual que enviarCorreo (y opcionalmente con versión HTML), pero dice qué falló:
 * devuelve null si se envió, o un mensaje que se le puede mostrar al usuario.
 * $modulo = desde qué cuenta sale (ver configuracionCorreo).
 * $adjuntos = archivos que van con el correo: [['nombre' => 'archivo.pdf', 'tipo' => 'application/pdf', 'contenido' => bytes], ...]
 */
function intentarCorreo(
    mysqli $c, array $para, string $asunto, string $cuerpo, ?string $html = null, ?string $modulo = null, array $adjuntos = []
): ?string {
    $conf = configuracionCorreo($c, $modulo);
    $host = $conf['smtp_host'] ?? '';
    $para = array_values(array_unique(array_filter($para, static fn($d): bool => (bool)filter_var($d, FILTER_VALIDATE_EMAIL))));
    if ($para === []) {
        return 'No hay una dirección de correo válida.';
    }
    if ($host === '') {
        return 'La intranet todavía no tiene una cuenta de correo configurada. Avisa al administrador.';
    }
    if (isset($conf['cuenta_propia']) && $conf['smtp_usuario'] === '') {
        return 'Falta configurar la cuenta de correo de este módulo. Avisa al administrador.';
    }
    $puerto = (int)($conf['smtp_puerto'] ?? 0) ?: 587;
    $usuario = $conf['smtp_usuario'] ?? '';
    $clave = $conf['smtp_password'] ?? '';
    $remitente = filter_var($usuario, FILTER_VALIDATE_EMAIL) ? $usuario : ($conf['correo_empresa'] ?? '');
    $nombreRemitente = ($conf['empresa'] ?? '') !== '' ? $conf['empresa'] : 'Intranet Innology';
    if (!filter_var($remitente, FILTER_VALIDATE_EMAIL)) {
        error_log('[Innology] Correo no enviado: no hay un remitente válido (smtp_usuario o correo_empresa).');
        return 'La cuenta de correo de la intranet está mal configurada. Avisa al administrador.';
    }

    if ($usuario !== '' && $clave === '') {
        return 'Falta la contraseña de la cuenta de correo de la intranet. Avisa al administrador.';
    }

    $sock = null;
    $fallo = 'No se pudo conectar con el servidor de correo.';   // mensaje para el usuario según el paso en que falle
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
        $fallo = 'No se pudo enviar el correo: el servidor de correo rechazó la conexión.';
        $cifrada = $puerto === 465;
        $yo = 'intranet.local';
        $ehlo = $orden("EHLO {$yo}", [250]);

        if ($puerto !== 465 && stripos($ehlo, 'STARTTLS') !== false) {
            $orden('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('No se pudo cifrar la conexión (STARTTLS).');
            }
            $cifrada = true;
            $orden("EHLO {$yo}", [250]);
        }

        if ($usuario !== '') {
            if (!$cifrada && !in_array($host, ['localhost', '127.0.0.1'], true)) {
                throw new RuntimeException('El servidor no ofrece cifrado: no se manda la contraseña.');
            }
            $fallo = 'El servidor de correo no aceptó el usuario o la contraseña de la intranet. Avisa al administrador.';
            $orden('AUTH LOGIN', [334]);
            $orden(base64_encode($usuario), [334], '(usuario)');
            $orden(base64_encode($clave), [235], '(contraseña)');
        }

        $fallo = 'El servidor de correo no aceptó el envío.';
        $orden("MAIL FROM:<{$remitente}>", [250]);
        foreach ($para as $d) {
            $fallo = "El servidor de correo rechazó la dirección {$d}. Revisa que esté bien escrita.";
            $orden("RCPT TO:<{$d}>", [250, 251]);
        }
        $fallo = 'El servidor de correo no aceptó el mensaje.';
        $orden('DATA', [354]);

        // Los textos largos se parten (cada trozo codificado admite 75 caracteres)
        $codificar = static fn(string $t): string => implode("\r\n ", array_map(
            static fn(string $p): string => '=?UTF-8?B?' . base64_encode($p) . '?=',
            mb_str_split($t, 12, 'UTF-8') ?: ['']
        ));
        $base64 = static fn(string $t): string => rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $t))), 76, "\r\n"));
        $cabeceras = [
            'Date: ' . date('r'),
            'From: ' . $codificar($nombreRemitente) . " <{$remitente}>",
            'To: ' . implode(', ', $para),
            'Subject: ' . $codificar($asunto),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($remitente, '@'), 1) . '>',
            'MIME-Version: 1.0',
        ];
        // Cuerpo: texto solo, o texto + HTML (multipart/alternative). [cabecera Content-Type, contenido]
        if ($html === null) {
            $tipoCuerpo = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
            $cuerpoMime = $base64($cuerpo);
        } else {
            $sep = 'innology_' . bin2hex(random_bytes(12));
            $tipoCuerpo = "Content-Type: multipart/alternative; boundary=\"{$sep}\"";
            $cuerpoMime = '';
            foreach (['plain' => $cuerpo, 'html' => $html] as $formato => $t) {
                $cuerpoMime .= "--{$sep}\r\nContent-Type: text/{$formato}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $base64($t) . "\r\n";
            }
            $cuerpoMime .= "--{$sep}--";
        }

        if ($adjuntos === []) {
            $cabeceras[] = $tipoCuerpo;
            $contenido = $cuerpoMime;
        } else {
            // Con archivos: multipart/mixed = el cuerpo de arriba + un bloque por archivo (en base64: nunca hay
            // líneas que empiecen con "." que el servidor confunda con el fin del mensaje)
            $sepMixto = 'innology_mixto_' . bin2hex(random_bytes(12));
            $cabeceras[] = "Content-Type: multipart/mixed; boundary=\"{$sepMixto}\"";
            $contenido = "--{$sepMixto}\r\n{$tipoCuerpo}\r\n\r\n{$cuerpoMime}\r\n";
            foreach ($adjuntos as $adjunto) {
                // El nombre del archivo solo con caracteres seguros (lo arma la intranet, pero se limpia igual)
                $nombreArchivo = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($adjunto['nombre'] ?? 'archivo')) ?: 'archivo';
                $tipoArchivo = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', (string)($adjunto['tipo'] ?? ''))
                    ? (string)$adjunto['tipo'] : 'application/octet-stream';
                $contenido .= "--{$sepMixto}\r\n"
                    . "Content-Type: {$tipoArchivo}; name=\"{$nombreArchivo}\"\r\n"
                    . "Content-Disposition: attachment; filename=\"{$nombreArchivo}\"\r\n"
                    . "Content-Transfer-Encoding: base64\r\n\r\n"
                    . rtrim(chunk_split(base64_encode((string)($adjunto['contenido'] ?? '')), 76, "\r\n")) . "\r\n";
            }
            $contenido .= "--{$sepMixto}--";
        }
        $orden(implode("\r\n", $cabeceras) . "\r\n\r\n" . $contenido . "\r\n.", [250], '(mensaje)');
        @fwrite($sock, "QUIT\r\n");
        return null;
    } catch (Throwable $e) {
        error_log('[Innology] Correo no enviado: ' . $e->getMessage());
        return $fallo;
    } finally {
        if (is_resource($sock)) {
            fclose($sock);
        }
    }
}
