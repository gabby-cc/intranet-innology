-- 028: Módulo Contratos solo para Administrador y Jurídico.
--
-- El menú Contratos (Panel de contratos, Todos los contratos, Clientes y Nuevo contrato) y php/contratos/ se
-- muestran a quien tiene el módulo "Contratos" por su rol. Este script:
--   1. Da el módulo Contratos al rol Jurídico (el Administrador ya lo tenía).
--   2. Se lo quita a cualquier otro rol, para que nadie más lo vea.
-- Los clientes siguen viendo "Mis contratos" (no depende de este módulo).
--
-- Solo cambia permisos en roles_modulos; no borra contratos, clientes ni usuarios. Ejecutar después de 027.
-- Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

INSERT IGNORE INTO roles_modulos (id_rol, id_modulo)
SELECT r.id_rol, m.id_modulo
FROM roles r
INNER JOIN modulos m ON m.nombre = 'Contratos'
WHERE r.nombre IN ('Administrador', 'Jurídico');

DELETE rm FROM roles_modulos rm
INNER JOIN modulos m ON m.id_modulo = rm.id_modulo AND m.nombre = 'Contratos'
INNER JOIN roles r ON r.id_rol = rm.id_rol
WHERE r.nombre NOT IN ('Administrador', 'Jurídico');
