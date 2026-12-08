-- =====================================================================
-- 009 · Solicitante del ticket
-- ---------------------------------------------------------------------
-- Antes el "solicitante" de un ticket siempre era el contacto del cliente (clientes.nombre_contacto).
-- Ahora, al crear un ticket, el solicitante por defecto es el usuario con sesión activa:
--   - solicitante_nombre       nombre que se muestra como solicitante
--   - id_empleado_solicitante  si lo creó alguien del personal, quién fue (si lo creó un cliente queda NULL,
--                              porque el cliente ya está en tickets.id_cliente)
-- Los tickets que ya existían quedan con NULL y se siguen mostrando con el contacto del cliente.
--
-- Tickets internos: cuando Administración crea un ticket que NO es a nombre de un cliente, el ticket no se
-- liga a ninguna cuenta de cliente (id_cliente = NULL) y su empresa se muestra como "Innology Services".
-- Así no aparece en la lista de tickets de ningún cliente.
-- Se puede ejecutar más de una vez.
-- =====================================================================

ALTER TABLE tickets MODIFY id_cliente INT(11) NULL;

ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS solicitante_nombre VARCHAR(150) NULL AFTER id_cliente,
    ADD COLUMN IF NOT EXISTS id_empleado_solicitante INT(11) NULL AFTER solicitante_nombre;

-- Llave foránea (solo si todavía no existe)
SET @existe_fk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets'
                     AND CONSTRAINT_NAME = 'fk_tickets_empleado_solicitante');
SET @sql := IF(@existe_fk = 0,
    'ALTER TABLE tickets ADD CONSTRAINT fk_tickets_empleado_solicitante FOREIGN KEY (id_empleado_solicitante)
         REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE',
    'SELECT 1');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;
