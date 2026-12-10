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
return [
    'smtp_host'         => 'smtp.gmail.com',
    'smtp_puerto'       => '587',          // 587 (STARTTLS) o 465 (SSL). La conexión siempre va cifrada.
    'smtp_usuario'      => 'informes@innologyservices.com',   // cuenta que envía (Google Workspace)
    'smtp_password'     => '',             // contraseña de aplicación
    'empresa'           => 'Innology Services',
    'direccion_empresa' => '',             // dirección de las oficinas: se propone en las citas presenciales
];
