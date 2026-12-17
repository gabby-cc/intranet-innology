-- 020: Bitácora de correos de tickets. Cada intento de envío (ticket nuevo, asignación y recordatorio) deja una fila,
-- haya salido bien o no. Sirve para auditoría ("¿le llegó el correo a X?") y para no mandar dos veces el mismo correo:
-- antes de enviar se busca una fila 'exitoso' con el mismo ticket, destinatario, tipo y clave.
--   tipo_notificacion → ticket_nuevo | asignacion | recordatorio
--   clave             → qué correo es exactamente: 'nuevo', 'asignacion:<id de asignaciones_ticket>',
--                       'recordatorio:<fecha de asignación>#<número>'
-- Ejecutar después de 019. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS bitacora_correos_tickets (
    id_bitacora       INT(11)       NOT NULL AUTO_INCREMENT,
    id_ticket         INT(11)       NOT NULL,
    destinatario      VARCHAR(190)  NOT NULL,
    tipo_notificacion VARCHAR(30)   NOT NULL,
    clave             VARCHAR(120)  NOT NULL,
    asunto            VARCHAR(255)  NULL DEFAULT NULL,
    fecha_envio       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    estado            ENUM('exitoso', 'fallido') NOT NULL,
    mensaje_error     TEXT          NULL DEFAULT NULL,
    PRIMARY KEY (id_bitacora),
    KEY idx_bitacora_duplicados (id_ticket, tipo_notificacion, destinatario, clave),
    KEY idx_bitacora_fecha (fecha_envio),
    CONSTRAINT fk_bitacora_correos_ticket FOREIGN KEY (id_ticket) REFERENCES tickets (id_ticket) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
