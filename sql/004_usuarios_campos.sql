-- 004: Campos que la pantalla "Gestión de Usuarios" necesita y que las tablas actuales no tienen.
--
--   empleados  →  perfil profesional del consultor (Técnico, Funcional, PM, Arquitecto de soluciones)
--   clientes   →  país del solicitante
--   consultor_modulos_erp  →  módulos del ERP que atiende cada consultor (Ventas, Compras, Contabilidad, Inventario)
--   consultor_paises       →  países que atiende cada consultor
--
-- Es un cambio a tablas COMPARTIDAS (empleados, clientes): lo ejecuta cada quien en su base local y, al final,
-- en la base común. Se puede correr varias veces sin error (MariaDB). Respalda la base antes (phpMyAdmin > Exportar).
-- Sin este script la pantalla de usuarios funciona igual, pero esos datos no se guardan.

ALTER TABLE empleados ADD COLUMN IF NOT EXISTS perfil_profesional VARCHAR(40) NULL AFTER id_rol;

ALTER TABLE clientes ADD COLUMN IF NOT EXISTS id_pais INT(11) NULL AFTER direccion;

CREATE TABLE IF NOT EXISTS consultor_modulos_erp (
    id_empleado INT(11) NOT NULL,
    modulo      VARCHAR(50) NOT NULL,
    PRIMARY KEY (id_empleado, modulo),
    CONSTRAINT fk_consultor_modulos_empleado FOREIGN KEY (id_empleado)
        REFERENCES empleados (id_empleado) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS consultor_paises (
    id_empleado INT(11) NOT NULL,
    id_pais     INT(11) NOT NULL,
    PRIMARY KEY (id_empleado, id_pais),
    CONSTRAINT fk_consultor_paises_empleado FOREIGN KEY (id_empleado)
        REFERENCES empleados (id_empleado) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_consultor_paises_pais FOREIGN KEY (id_pais)
        REFERENCES cat_paises (id_pais) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Opcional (no se puede repetir, por eso va comentado): llave foránea del país del cliente.
--   ALTER TABLE clientes ADD CONSTRAINT fk_clientes_pais FOREIGN KEY (id_pais)
--       REFERENCES cat_paises (id_pais) ON DELETE SET NULL ON UPDATE CASCADE;

-- Revisión (solo lee): ¿hay un correo que exista en empleados Y en clientes? El login busca primero en empleados,
-- así que ese cliente no podría entrar. Debe devolver 0 filas.
SELECT e.correo FROM empleados e INNER JOIN clientes c ON c.correo = e.correo;
