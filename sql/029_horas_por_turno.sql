-- 029: Horas que cubre al día cada turno (para la fecha de término de los Trainees).
--
--   Tiempo completo            → 9 horas al día
--   Matutino y Vespertino      → 4 horas al día (medio tiempo)
--   JCF                        → vacío: a los JCF no se les cuentan horas (terminan 1 año después de su inicio)
--
-- El cálculo está en php/rh/_personal.php (terminoTrainee). Si un turno cambia de horas, basta con cambiar horas_dia aquí.
-- Solo agrega una columna; no borra nada. Ejecutar después de 028.
-- Se puede ejecutar más de una vez: respeta las horas que ya se hayan cambiado.
SET NAMES utf8mb4;

ALTER TABLE horarios_turno
    ADD COLUMN IF NOT EXISTS horas_dia DECIMAL(4,2) NULL DEFAULT NULL AFTER tolerancia_min;

UPDATE horarios_turno SET horas_dia = 9 WHERE turno = 'Tiempo completo' AND horas_dia IS NULL;
UPDATE horarios_turno SET horas_dia = 4 WHERE turno IN ('Matutino', 'Vespertino') AND horas_dia IS NULL;
