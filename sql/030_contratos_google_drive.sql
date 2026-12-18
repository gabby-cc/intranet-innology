-- 030: Documentos de contratos en Google Drive.
--
-- Reutiliza la tabla `documentos`, que ya tenía `drive_id`: solo le agrega columnas. El archivo NO se guarda en la base.
--   estado 'Local'      → el archivo está en el hosting (storage/contratos). Así quedan los que ya existían.
--   estado 'Almacenado' → el archivo está en Google Drive (drive_id y drive_carpeta_id lo localizan)
--   estado 'Eliminado'  → se eliminó desde la intranet; el registro se conserva como constancia
-- `drive_url` ya existía y no se usa: la intranet nunca guarda ni muestra enlaces de Drive.
--
-- Crea `drive_carpetas`: qué carpeta de Drive le toca a cada cliente y a cada año (por ID, no por nombre).
--
-- No borra información. Ejecutar después de 029. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

ALTER TABLE documentos
    MODIFY COLUMN ruta_local VARCHAR(255) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS id_cliente INT(11) NULL DEFAULT NULL AFTER id_contrato,
    ADD COLUMN IF NOT EXISTS tipo_documento VARCHAR(30) NOT NULL DEFAULT 'Contrato' AFTER nombre_archivo,
    ADD COLUMN IF NOT EXISTS extension VARCHAR(10) NULL DEFAULT NULL AFTER tipo_documento,
    ADD COLUMN IF NOT EXISTS mime VARCHAR(120) NULL DEFAULT NULL AFTER extension,
    ADD COLUMN IF NOT EXISTS tamano_bytes BIGINT UNSIGNED NULL DEFAULT NULL AFTER mime,
    ADD COLUMN IF NOT EXISTS sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER tamano_bytes,
    ADD COLUMN IF NOT EXISTS drive_carpeta_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER drive_id,
    ADD COLUMN IF NOT EXISTS subido_por_tipo ENUM('empleado','cliente') NULL DEFAULT NULL AFTER fecha_subida,
    ADD COLUMN IF NOT EXISTS subido_por_id INT(11) NULL DEFAULT NULL AFTER subido_por_tipo,
    ADD COLUMN IF NOT EXISTS estado ENUM('Local','Almacenado','Eliminado') NOT NULL DEFAULT 'Local' AFTER subido_por_id,
    ADD COLUMN IF NOT EXISTS fecha_eliminacion DATETIME NULL DEFAULT NULL AFTER estado,
    ADD COLUMN IF NOT EXISTS eliminado_por INT(11) NULL DEFAULT NULL AFTER fecha_eliminacion,
    ADD INDEX IF NOT EXISTS idx_documento_cliente (id_cliente),
    ADD INDEX IF NOT EXISTS idx_documento_estado (estado);

-- Documentos que ya existían: su cliente es el del contrato, y la extensión sale del nombre
UPDATE documentos d
INNER JOIN contratos c ON c.id_contrato = d.id_contrato
SET d.id_cliente = c.id_cliente
WHERE d.id_cliente IS NULL;

UPDATE documentos
SET extension = LOWER(SUBSTRING_INDEX(nombre_archivo, '.', -1))
WHERE extension IS NULL AND nombre_archivo LIKE '%.%' AND CHAR_LENGTH(SUBSTRING_INDEX(nombre_archivo, '.', -1)) <= 10;

-- Copias que generó la intranet al firmar (antes de este script no se distinguían del contrato original)
UPDATE documentos SET tipo_documento = 'Contrato firmado'
WHERE tipo_documento = 'Contrato' AND subido_por_tipo IS NULL AND ruta_local LIKE 'contratos/%' AND nombre_archivo LIKE '% (firmado).pdf';
UPDATE documentos SET tipo_documento = 'Constancia de firma'
WHERE tipo_documento = 'Contrato' AND subido_por_tipo IS NULL AND ruta_local LIKE 'contratos/%' AND nombre_archivo LIKE 'Constancia de firma CT-%.pdf';

ALTER TABLE documentos
    ADD FOREIGN KEY IF NOT EXISTS fk_documento_cliente (id_cliente) REFERENCES clientes (id_cliente) ON UPDATE CASCADE;

-- anio = 0 → carpeta del cliente;  anio = 2026 → subcarpeta de ese año
CREATE TABLE IF NOT EXISTS drive_carpetas (
    id_carpeta      INT(11) NOT NULL AUTO_INCREMENT,
    id_cliente      INT(11) NOT NULL,
    anio            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    padre_drive_id  VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    drive_id        VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    nombre          VARCHAR(200) NOT NULL,
    fecha_creacion  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_carpeta),
    UNIQUE KEY uq_drive_carpeta (padre_drive_id, id_cliente, anio),
    KEY idx_drive_carpeta_cliente (id_cliente),
    CONSTRAINT fk_drive_carpeta_cliente FOREIGN KEY (id_cliente) REFERENCES clientes (id_cliente) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
