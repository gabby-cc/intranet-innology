-- 026: dos tipos de ticket, Técnico y Funcional, cada uno con sus propios datos.
--
--   Ticket técnico   → sistema afectado, ambiente (Producción o Pruebas), tipo de falla, descripción del problema,
--                      mensaje de error (si aparece) y captura de pantalla (adjunto, si aplica).
--   Ticket funcional → sistema afectado, módulo afectado, funcionalidad involucrada, descripción del problema
--                      o solicitud, qué se esperaba obtener y captura de pantalla (adjunto, si aplica).
--
-- Sistema, ambiente, módulo y descripción ya existían en tickets (sistema, ambiente, modulo_afectado,
-- descripcion_breve); las capturas van en adjuntos_ticket. Aquí solo se agrega lo que faltaba.
-- Los tipos anteriores (Incidencia, Solicitud, Consulta) NO se borran: se desactivan para que ya no aparezcan
-- al crear un ticket, y los tickets que los tenían pasan a Técnico o Funcional (ver abajo).
-- Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

INSERT INTO cat_tipos_ticket (nombre, descripcion, activo) VALUES
    ('Técnico',   'Falla técnica de un sistema: errores, caídas, accesos, lentitud', 1),
    ('Funcional', 'Duda o problema sobre cómo funciona un proceso o módulo del sistema', 1)
ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion), activo = 1;

UPDATE cat_tipos_ticket SET activo = 0 WHERE nombre IN ('Incidencia', 'Solicitud', 'Consulta');

-- Los tickets que ya existían pasan al tipo nuevo equivalente, para que reportes y Excel digan Técnico o Funcional:
--   Incidencia (falla) → Técnico · Solicitud y Consulta → Funcional
-- Se conserva su fecha de última actualización (no "suben" en la lista por este cambio).
UPDATE tickets t
INNER JOIN cat_tipos_ticket viejo ON viejo.id_tipo_ticket = t.id_tipo_ticket
INNER JOIN cat_tipos_ticket nuevo ON nuevo.nombre = IF(viejo.nombre = 'Incidencia', 'Técnico', 'Funcional')
SET t.id_tipo_ticket = nuevo.id_tipo_ticket,
    t.fecha_actualizacion = t.fecha_actualizacion
WHERE viejo.nombre IN ('Incidencia', 'Solicitud', 'Consulta');

ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS tipo_falla         VARCHAR(150) NULL DEFAULT NULL COMMENT 'Técnico: tipo de falla'                AFTER modulo_afectado,
    ADD COLUMN IF NOT EXISTS mensaje_error      TEXT         NULL DEFAULT NULL COMMENT 'Técnico: mensaje de error (si aparece)' AFTER tipo_falla,
    ADD COLUMN IF NOT EXISTS funcionalidad      VARCHAR(150) NULL DEFAULT NULL COMMENT 'Funcional: funcionalidad involucrada'  AFTER mensaje_error,
    ADD COLUMN IF NOT EXISTS resultado_esperado TEXT         NULL DEFAULT NULL COMMENT 'Funcional: qué se esperaba obtener'    AFTER funcionalidad;
