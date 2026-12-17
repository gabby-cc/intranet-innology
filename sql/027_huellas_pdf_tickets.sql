-- 027: Huellas SHA-256 del historial de tickets en PDF (php/tickets/historial_pdf.php).
--
-- Cada vez que alguien genera el PDF del historial de un ticket (para descargarlo o para enviarlo por correo)
-- queda una fila con la huella del archivo. Sirve para comprobar después que un PDF es auténtico y no se modificó:
-- se saca el SHA-256 del archivo y se busca en hash_sha256.
--
-- Cómo se hace la huella (el valor impreso no puede ser el hash del mismo archivo que lo contiene):
--   1. Se genera una primera versión del PDF con el pie sin huella y se calcula su SHA-256  → hash_contenido.
--   2. Se genera la versión final con ese valor impreso en el pie de cada página.
--   3. Se calcula el SHA-256 de los bytes finales, los que se descargan o se envían        → hash_sha256.
--   El archivo NO se modifica después del paso 3.
--   Para verificar un PDF: su SHA-256 debe coincidir con hash_sha256 y la huella impresa en su pie con
--   hash_contenido de esa misma fila.
--
--   destinatario_tipo → descarga (nadie: se descargó) | administrador | cliente | consultor
--   destinatarios     → correos a los que se envió (separados por coma); NULL si fue descarga
--   estado_envio      → no_aplica (descarga) | exitoso | parcial (a algunos sí y a otros no) | fallido
--   Cada correo enviado también queda en bitacora_correos_tickets (tipo 'historial_pdf'), con su error si falló.
--
-- Solo crea una tabla nueva; no modifica ni borra nada. Ejecutar después de 026.
-- Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS huellas_pdf_tickets (
    id_huella          INT(11)       NOT NULL AUTO_INCREMENT,
    id_ticket          INT(11)       NOT NULL,
    hash_sha256        CHAR(64)      NOT NULL COMMENT 'SHA-256 de los bytes finales del PDF entregado',
    hash_contenido     CHAR(64)      NOT NULL COMMENT 'Huella impresa en el pie (SHA-256 de la primera versión)',
    nombre_archivo     VARCHAR(150)  NOT NULL,
    tamano_bytes       INT UNSIGNED  NOT NULL,
    fecha_generacion   DATETIME      NOT NULL,
    id_empleado        INT(11)       NULL DEFAULT NULL COMMENT 'Quién lo generó (empleado)',
    id_cliente         INT(11)       NULL DEFAULT NULL COMMENT 'Quién lo generó (cliente)',
    generado_por       VARCHAR(150)  NOT NULL COMMENT 'Nombre de quien lo generó, tal como salió en el PDF',
    destinatario_tipo  ENUM('descarga', 'administrador', 'cliente', 'consultor') NOT NULL DEFAULT 'descarga',
    destinatarios      TEXT          NULL DEFAULT NULL,
    estado_envio       ENUM('no_aplica', 'exitoso', 'parcial', 'fallido') NOT NULL DEFAULT 'no_aplica',
    PRIMARY KEY (id_huella),
    UNIQUE KEY uq_huellas_pdf_hash (hash_sha256),
    KEY idx_huellas_pdf_contenido (hash_contenido),
    KEY idx_huellas_pdf_ticket (id_ticket, fecha_generacion),
    CONSTRAINT fk_huellas_pdf_ticket   FOREIGN KEY (id_ticket)   REFERENCES tickets (id_ticket)     ON UPDATE CASCADE,
    CONSTRAINT fk_huellas_pdf_empleado FOREIGN KEY (id_empleado) REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_huellas_pdf_cliente  FOREIGN KEY (id_cliente)  REFERENCES clientes (id_cliente)   ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
