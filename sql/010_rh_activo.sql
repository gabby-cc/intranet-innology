-- 010: Trainees y Jóvenes Construyendo el Futuro pueden marcarse como Activo / Inactivo.
-- Es independiente del estado de aprobación (Pendiente / Aprobado / Rechazado).
-- En las tablas de RH solo se listan los activos; los inactivos aparecen al filtrarlos.
-- Los registros existentes quedan como activos.

ALTER TABLE trainees ADD COLUMN IF NOT EXISTS activo TINYINT(1) NOT NULL DEFAULT 1 AFTER estatus;
ALTER TABLE pjcf     ADD COLUMN IF NOT EXISTS activo TINYINT(1) NOT NULL DEFAULT 1 AFTER estatus;
