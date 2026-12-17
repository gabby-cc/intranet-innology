-- 024: La liberación de un JCF es un año exacto después de su fecha de inicio.
-- personal_jcf.fecha_fin deja de capturarse: la base la calcula sola (columna calculada) a partir de fecha_inicio,
-- así siempre es exactamente un año, aunque la fecha de inicio se cambie desde la intranet o desde phpMyAdmin.
--   Ej.: inicio 05/01/2026 → liberación 05/01/2027. Si inicia un 29 de febrero, se libera el 28 de febrero.
-- Ejecutar después de 023. Se puede ejecutar más de una vez sin problema (la fecha de fin siempre se vuelve a calcular).
SET NAMES utf8mb4;

ALTER TABLE personal_jcf DROP COLUMN fecha_fin;
ALTER TABLE personal_jcf
    ADD COLUMN fecha_fin DATE AS (DATE_ADD(fecha_inicio, INTERVAL 1 YEAR)) PERSISTENT
        COMMENT 'Liberación: un año exacto después de fecha_inicio (calculada)' AFTER fecha_inicio;
