-- 017: Invitar a las reuniones del calendario general (Gestión de Soporte) a personas que no son usuarios de la intranet.
-- Ejecutar después de 016. Se puede ejecutar más de una vez sin problema.

ALTER TABLE reuniones
    ADD COLUMN IF NOT EXISTS correos_externos TEXT NULL AFTER indicaciones;   -- correos separados por coma
