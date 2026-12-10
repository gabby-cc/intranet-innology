-- 012: Número de empleado del checador en los Jóvenes Construyendo el Futuro (igual que en trainees).
-- Así, al importar el Excel del checador, se recuerda quién es cada joven.
-- Requiere antes 011_asistencia_jcf.sql

ALTER TABLE pjcf
    ADD COLUMN IF NOT EXISTS id_checador VARCHAR(30) NULL DEFAULT NULL,
    ADD UNIQUE KEY IF NOT EXISTS uq_pjcf_checador (id_checador);
