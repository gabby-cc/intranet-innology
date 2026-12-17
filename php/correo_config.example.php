<?php
/**
 * Cuenta desde la que la intranet envía correos.
 *
 * 1. Copia este archivo como  php/correo_config.php  (ese NO se sube a Git, porque lleva la contraseña).
 * 2. Llena los datos. Con Gmail / Google Workspace la contraseña NO es la normal: es una
 *    "contraseña de aplicación" (Cuenta de Google > Seguridad > Verificación en 2 pasos > Contraseñas de aplicaciones).
 *
 * Lo que se ponga aquí manda sobre lo que haya en la tabla `configuracion`.
 */
// RH y Comercial envían desde la misma cuenta
$rhComercial = [
    'smtp_usuario'  => '',   // correo de RH y Comercial
    'smtp_password' => '',   // su contraseña de aplicación
];

return [
    'smtp_host'         => 'smtp.gmail.com',
    'smtp_puerto'       => '587',          // 587 (STARTTLS) o 465 (SSL). La conexión siempre va cifrada.
    'smtp_usuario'      => 'informes@innologyservices.com',   // cuenta que envía (Google Workspace)
    'smtp_password'     => '',             // contraseña de aplicación
    // Dirección de la intranet para los enlaces de los correos (ej. http://192.168.1.50/intranet-innology).
    // Vacío = la dirección con la que se abrió la página; "localhost" solo funciona en la computadora del servidor.
    'url_intranet'      => '',
    'empresa'           => 'Innology Services',
    'direccion_empresa' => '',             // dirección de las oficinas: se propone en las citas presenciales
    // Token secreto para ejecutar los recordatorios de tickets POR WEB (php/cron/recordatorios_tickets.php).
    // Solo hace falta si el servidor no permite Cron Jobs por consola. Mínimo 32 caracteres; para generarlo:
    //   php -r "echo bin2hex(random_bytes(32));"
    // Vacío = el acceso por web queda bloqueado (lo recomendado si se usa el Cron Job por consola).
    'cron_token'        => '',

    // La cuenta de arriba es la general: la usa Soporte.
    'cuentas_por_modulo' => [
        'rh'        => $rhComercial,
        'comercial' => $rhComercial,
    ],
];
