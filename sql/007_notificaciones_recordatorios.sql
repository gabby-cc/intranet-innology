-- =====================================================================
-- 007: Recordatorios de reuniones en la campana
-- Agrega `clave` a notificaciones_ticket para que cada recordatorio ("hoy" / "mañana") de una reunión,
-- entrevista de RH o reunión comercial se cree UNA sola vez por persona (ver generarRecordatorios() en
-- php/_notificaciones.php). Las notificaciones normales dejan `clave` en NULL.
-- Se puede ejecutar más de una vez sin problema.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE notificaciones_ticket
    ADD COLUMN IF NOT EXISTS clave VARCHAR(120) NULL DEFAULT NULL AFTER vista;

ALTER TABLE notificaciones_ticket
    ADD UNIQUE INDEX IF NOT EXISTS uq_notificaciones_clave (clave);
