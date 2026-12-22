-- 032: Dónde van, dentro del PDF del contrato, la firma del cliente, la firma de Innology y la fecha.
--
-- Una fila por recuadro y por versión del PDF (`id_documento`): si en Borrador se sube otra versión, sus recuadros se
-- vuelven a ubicar. Las medidas van en fracción de la página (0 a 1, desde la esquina de arriba a la izquierda), así
-- no dependen del tamaño de hoja. Al firmar, la intranet dibuja ahí cada firma y, cuando firman las dos partes, la fecha.
-- Sin filas, la copia firmada solo lleva la hoja de firmas al final (como antes).
--
-- No borra información. Ejecutar después de 031. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS contrato_ubicacion_firmas (
    id_ubicacion         INT(11) NOT NULL AUTO_INCREMENT,
    id_documento         INT(11) NOT NULL,
    campo                ENUM('firma_cliente','firma_innology','fecha') NOT NULL,
    pagina               SMALLINT UNSIGNED NOT NULL,
    x                    DECIMAL(7,6) NOT NULL,
    y                    DECIMAL(7,6) NOT NULL,
    ancho                DECIMAL(7,6) NOT NULL,
    alto                 DECIMAL(7,6) NOT NULL,
    id_empleado          INT(11) NULL DEFAULT NULL,
    fecha_actualizacion  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_ubicacion),
    UNIQUE KEY uq_ubicacion_campo (id_documento, campo),
    CONSTRAINT fk_ubicacion_documento FOREIGN KEY (id_documento) REFERENCES documentos (id_documento) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ubicacion_empleado FOREIGN KEY (id_empleado) REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
