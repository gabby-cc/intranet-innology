-- =====================================================================
-- 008: Noticias administrables del Inicio
--
-- Reutiliza lo que ya existe (no duplica usuarios, roles ni módulos):
--   empleados / clientes  → autor y lectores
--   roles                 → destinatarios por rol      (noticia_roles)
--   modulos               → destinatarios por módulo   (noticia_modulos)
--   modulos + roles_modulos + usuario_permisos → quién puede administrar noticias (módulo "Noticias")
--
-- Se puede ejecutar más de una vez sin problema. Ejecútalo desde phpMyAdmin (pestaña SQL o Importar).
-- =====================================================================
SET NAMES utf8mb4;

-- 1. Permiso para administrar noticias: un módulo más del catálogo `modulos`
INSERT INTO modulos (nombre, ruta, icono, activo)
SELECT 'Noticias', 'intranet/modulos/noticias/', 'newspaper', 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM modulos WHERE nombre = 'Noticias');

-- Se lo damos a los roles que ya tienen "Administración" (después se puede dar o quitar desde la base,
-- por rol en roles_modulos o por persona en usuario_permisos, igual que los demás módulos)
INSERT IGNORE INTO roles_modulos (id_rol, id_modulo)
SELECT rm.id_rol, mn.id_modulo
FROM roles_modulos rm
INNER JOIN modulos ma ON ma.id_modulo = rm.id_modulo AND ma.nombre = 'Administración'
INNER JOIN modulos mn ON mn.nombre = 'Noticias';

-- 2. Noticias
CREATE TABLE IF NOT EXISTS noticias (
    id_noticia            INT(11)      NOT NULL AUTO_INCREMENT,
    titulo                VARCHAR(200) NOT NULL,
    descripcion           VARCHAR(500) NOT NULL COMMENT 'Resumen que se ve en el Inicio',
    contenido             TEXT         NOT NULL COMMENT 'Texto completo',
    imagen_ruta           VARCHAR(255) NULL     COMMENT 'Ruta dentro de /storage (noticias/...)',
    imagen_nombre         VARCHAR(255) NULL     COMMENT 'Nombre original del archivo',
    fecha_publicacion     DATETIME     NOT NULL COMMENT 'Desde cuándo se ve (puede ser futura: programada)',
    fecha_expiracion      DATETIME     NULL     COMMENT 'Hasta cuándo se ve (NULL = sin vencimiento)',
    estatus               ENUM('borrador','publicada') NOT NULL DEFAULT 'borrador',
    es_general            TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '1 = para todos; 0 = solo módulos/roles seleccionados',
    eliminada             TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Baja lógica: no se muestra en ningún lado',
    fecha_eliminacion     DATETIME     NULL,
    id_empleado_autor     INT(11)      NOT NULL,
    id_empleado_actualiza INT(11)      NULL,
    fecha_registro        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_actualizacion   DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_noticia),
    KEY idx_noticias_visibles (eliminada, estatus, fecha_publicacion),
    CONSTRAINT fk_noticias_autor     FOREIGN KEY (id_empleado_autor)     REFERENCES empleados (id_empleado) ON UPDATE CASCADE,
    CONSTRAINT fk_noticias_actualiza FOREIGN KEY (id_empleado_actualiza) REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Destinatarios por módulo y por rol (solo cuenta cuando es_general = 0; se pueden elegir varios)
CREATE TABLE IF NOT EXISTS noticia_modulos (
    id_noticia INT(11) NOT NULL,
    id_modulo  INT(11) NOT NULL,
    PRIMARY KEY (id_noticia, id_modulo),
    KEY fk_noticia_modulos_modulo (id_modulo),
    CONSTRAINT fk_noticia_modulos_noticia FOREIGN KEY (id_noticia) REFERENCES noticias (id_noticia) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_noticia_modulos_modulo  FOREIGN KEY (id_modulo)  REFERENCES modulos (id_modulo)   ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS noticia_roles (
    id_noticia INT(11) NOT NULL,
    id_rol     INT(11) NOT NULL,
    PRIMARY KEY (id_noticia, id_rol),
    KEY fk_noticia_roles_rol (id_rol),
    CONSTRAINT fk_noticia_roles_noticia FOREIGN KEY (id_noticia) REFERENCES noticias (id_noticia) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_noticia_roles_rol     FOREIGN KEY (id_rol)     REFERENCES roles (id_rol)         ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Quién ya leyó cada noticia (para marcar "Nueva" en el Inicio y contar lecturas en la administración)
CREATE TABLE IF NOT EXISTS noticia_lecturas (
    id_lectura   INT(11) NOT NULL AUTO_INCREMENT,
    id_noticia   INT(11) NOT NULL,
    id_empleado  INT(11) NULL,
    id_cliente   INT(11) NULL,
    lector       VARCHAR(20) AS (IF(id_empleado IS NOT NULL, CONCAT('E', id_empleado), CONCAT('C', id_cliente))) STORED,
    fecha_lectura DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_lectura),
    UNIQUE KEY uq_noticia_lector (id_noticia, lector),
    KEY fk_noticia_lecturas_empleado (id_empleado),
    KEY fk_noticia_lecturas_cliente (id_cliente),
    CONSTRAINT fk_noticia_lecturas_noticia  FOREIGN KEY (id_noticia)  REFERENCES noticias (id_noticia)   ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_noticia_lecturas_empleado FOREIGN KEY (id_empleado) REFERENCES empleados (id_empleado) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_noticia_lecturas_cliente  FOREIGN KEY (id_cliente)  REFERENCES clientes (id_cliente)   ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
