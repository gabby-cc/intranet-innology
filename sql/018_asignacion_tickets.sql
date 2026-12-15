-- 018: Fecha de asignación y conteo de recordatorios de cada ticket.
--   fecha_asignacion          → cuándo recibió el ticket su consultor actual (se renueva en cada asignación,
--                               reasignación o escalamiento a otra persona)
--   recordatorios_enviados    → cuántos recordatorios se le han mandado al consultor actual (vuelve a 0 al reasignar)
--   fecha_ultimo_recordatorio → cuándo salió el último (vuelve a NULL al reasignar)
-- Ejecutar después de 017. Se puede ejecutar más de una vez sin problema.

ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS fecha_asignacion DATETIME NULL DEFAULT NULL AFTER id_consultor_actual,
    ADD COLUMN IF NOT EXISTS recordatorios_enviados INT UNSIGNED NOT NULL DEFAULT 0 AFTER fecha_asignacion,
    ADD COLUMN IF NOT EXISTS fecha_ultimo_recordatorio DATETIME NULL DEFAULT NULL AFTER recordatorios_enviados;

-- Tickets que ya tenían consultor: se toma la fecha de su última asignación registrada
-- (fecha_actualizacion se deja igual a propósito: tiene ON UPDATE y si no, cambiaría el orden de la lista)
UPDATE tickets t
    SET t.fecha_actualizacion = t.fecha_actualizacion,
        t.fecha_asignacion = (
        SELECT MAX(a.fecha_asignacion) FROM asignaciones_ticket a
        WHERE a.id_ticket = t.id_ticket AND a.id_consultor = t.id_consultor_actual
    )
    WHERE t.id_consultor_actual IS NOT NULL AND t.fecha_asignacion IS NULL;
