-- 014: Invitaciones por correo en las reuniones del calendario general (Gestión de Soporte).
-- Ejecutar después de 013. Se puede ejecutar más de una vez sin problema.

ALTER TABLE reuniones
    ADD COLUMN IF NOT EXISTS ubicacion VARCHAR(500) NULL AFTER enlace,
    ADD COLUMN IF NOT EXISTS indicaciones TEXT NULL AFTER ubicacion;   -- información adicional que se le envía a los invitados

ALTER TABLE invitaciones_correo
    MODIFY origen ENUM('entrevista', 'reunion', 'calendario') NOT NULL;   -- calendario = reuniones.id_reunion
