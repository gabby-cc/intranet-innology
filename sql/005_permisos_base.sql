-- 005: Permisos iniciales. La base de datos decide quién entra a cada módulo; el código solo comprueba.
--
-- Cómo funciona:
--   modulos           → catálogo de módulos de la intranet.
--   roles_modulos     → qué módulos tiene cada ROL. Para un rol nuevo, basta agregar sus filas aquí.
--   usuario_permisos  → excepción por PERSONA: puede_ver = 1 le concede un módulo; puede_ver = 0 se lo quita.
--
-- El código reconoce estos módulos (columna modulos.nombre):
--   Tickets         → atender tickets: ve y trabaja los que le asignaron (también aparece en la lista de asignables)
--   Administración  → ver todos los tickets, asignar, escalar, cerrar, gestionar usuarios, horas y reportes
--   RH              → módulo de Recursos Humanos
-- Los clientes no necesitan nada aquí: siempre tienen su área de tickets.
--
-- ⚠️ Sin filas en roles_modulos NADIE puede iniciar sesión (un empleado sin módulos no entra), así que este
-- script es necesario. Revisa y ajusta el reparto antes de ejecutarlo. Se puede correr varias veces.
-- Respalda la base antes (phpMyAdmin > Exportar).

-- 1. Los módulos que el código necesita (si alguno ya existe, no se toca)
INSERT INTO modulos (nombre, ruta, icono, activo)
SELECT 'Administración', 'intranet/modulos/administracion/', 'settings', 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM modulos WHERE nombre = 'Administración');

INSERT INTO modulos (nombre, ruta, icono, activo)
SELECT 'Tickets', 'intranet/modulos/tickets/', 'ticket', 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM modulos WHERE nombre = 'Tickets');

INSERT INTO modulos (nombre, ruta, icono, activo)
SELECT 'RH', 'intranet/modulos/rh/', 'users', 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM modulos WHERE nombre = 'RH');

-- Por si alguno quedó desactivado
UPDATE modulos SET activo = 1 WHERE nombre IN ('Administración', 'Tickets', 'RH');

-- 2. Administrador: todos los módulos
INSERT IGNORE INTO roles_modulos (id_rol, id_modulo)
SELECT r.id_rol, m.id_modulo
FROM roles r
INNER JOIN modulos m ON m.activo = 1
WHERE r.nombre = 'Administrador';

-- 3. Consultor: atiende tickets
INSERT IGNORE INTO roles_modulos (id_rol, id_modulo)
SELECT r.id_rol, m.id_modulo
FROM roles r
INNER JOIN modulos m ON m.nombre = 'Tickets'
WHERE r.nombre = 'Consultor';

-- 4. RH: módulo de Recursos Humanos
INSERT IGNORE INTO roles_modulos (id_rol, id_modulo)
SELECT r.id_rol, m.id_modulo
FROM roles r
INNER JOIN modulos m ON m.nombre = 'RH'
WHERE r.nombre = 'RH';

-- 5. Comercial y Jurídico: sus módulos de siempre (la intranet de tickets aún no los usa)
INSERT IGNORE INTO roles_modulos (id_rol, id_modulo)
SELECT r.id_rol, m.id_modulo
FROM roles r
INNER JOIN modulos m ON (r.nombre = 'Comercial' AND m.nombre IN ('Comercial', 'Contratos'))
                     OR (r.nombre = 'Jurídico'  AND m.nombre = 'Contratos');

-- Revisión (solo lee): módulos que tiene cada rol
SELECT r.nombre AS rol, GROUP_CONCAT(m.nombre ORDER BY m.nombre SEPARATOR ', ') AS modulos
FROM roles r
LEFT JOIN roles_modulos rm ON rm.id_rol = r.id_rol
LEFT JOIN modulos m ON m.id_modulo = rm.id_modulo
GROUP BY r.id_rol, r.nombre
ORDER BY r.nombre;
