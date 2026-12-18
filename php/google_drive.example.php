<?php
/**
 * Conexión con Google Drive (documentos de contratos).
 *
 * ESTE ARCHIVO ES SOLO LA PLANTILLA. El real se llama  google_drive.php  y va en una carpeta llamada
 * innology-privado  FUERA de la carpeta pública del sitio (la intranet la busca sola hacia arriba):
 *
 *   XAMPP:      C:\xampp\innology-privado\google_drive.php          (junto a htdocs, NO dentro)
 *   Hostinger:  .../domains/<tu dominio>/innology-privado/google_drive.php   (junto a public_html, NO dentro)
 *
 * Cada entorno tiene el suyo con sus propios datos. Al autorizar la cuenta, la intranet guarda ahí mismo el token,
 * cifrado (google_drive_token.dat). Nada de esa carpeta se sube a Git ni se comparte.
 *
 * Mientras no exista google_drive.php (o le falten datos), los contratos se siguen guardando en el hosting.
 */
return [
    'entorno'              => 'local',     // 'local' o 'produccion'

    // Google Cloud > APIs y servicios > Credenciales > ID de cliente de OAuth (tipo "Aplicación web")
    'client_id'            => '',
    'client_secret'        => '',

    // Tiene que ser IDÉNTICA a la registrada en Google Cloud. En producción, con https:// y tu dominio.
    'redirect_uri'         => 'http://localhost/intranet-innology/php/contratos/drive_callback.php',

    // Cuenta de Google de la empresa dueña de los documentos: no se acepta autorizar con ninguna otra
    'cuenta_empresa'       => '',

    // Carpeta principal: se crea sola. En local conviene otro nombre, p. ej. 'Contratos Innology (pruebas)'
    'carpeta_principal'    => 'Contratos Innology',

    // Opcional: ID de una carpeta principal que ya haya creado la propia intranet. Normalmente se deja vacío.
    'carpeta_principal_id' => '',
];
