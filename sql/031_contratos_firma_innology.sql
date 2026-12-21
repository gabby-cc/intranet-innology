-- 031: Los contratos los firman las dos partes: primero el cliente y después Innology Services (un administrador).
--
--   Enviado / Visto  → firma el cliente       → "Firmado por el cliente"
--   Firmado por el cliente → firma Innology   → "Firmado"
--
-- Reutiliza la tabla `firmas`: cada fila dice quién firmó (columna `firmante`). Las firmas que ya existían son del
-- cliente. Los contratos que ya estaban "Firmado" se quedan así (se firmaron antes de pedir la firma de Innology).
--
-- No borra información. Ejecutar después de 030. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

INSERT INTO estados_contrato (nombre, color)
SELECT 'Firmado por el cliente', '#6f42c1' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM estados_contrato WHERE nombre = 'Firmado por el cliente');

ALTER TABLE firmas
    ADD COLUMN IF NOT EXISTS firmante ENUM('cliente','innology') NOT NULL DEFAULT 'cliente' AFTER id_contrato,
    MODIFY COLUMN id_cliente INT(11) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS id_empleado INT(11) NULL DEFAULT NULL AFTER id_cliente,
    ADD INDEX IF NOT EXISTS idx_firma_empleado (id_empleado);

ALTER TABLE firmas
    ADD FOREIGN KEY IF NOT EXISTS fk_firma_empleado (id_empleado) REFERENCES empleados (id_empleado) ON UPDATE CASCADE;
