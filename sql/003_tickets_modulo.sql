-- 003: Campo "módulo" del ticket funcional (Ventas, Compras, Contabilidad, Inventario).
--
-- La propuesta de tablas solo trae id_modulo (un catálogo que todavía no existe), así que sin esta
-- columna el módulo que elige el cliente al crear un ticket se pierde. crear.php y _tickets.php
-- ya la usan cuando existe, y funcionan sin ella.
--
-- ADD COLUMN IF NOT EXISTS es de MariaDB (la que usa XAMPP y el hosting), por eso se puede
-- ejecutar varias veces sin error. Respalda la base antes de ejecutarlo.
-- Cada quien lo ejecuta en su base local y, al final, en la base común.

ALTER TABLE tickets ADD COLUMN IF NOT EXISTS modulo VARCHAR(50) NULL AFTER ambiente;
