-- 006: Lo que necesitan los módulos que todavía vivían en el navegador:
--      notificaciones, calendario de reuniones, documentos (y adjuntos de tickets) e historial de reportes.
--
--   notificaciones_ticket  → se le agregan título y vista (a qué pantalla lleva el aviso).
--                            Avisos sin leer: estado_envio = 'pendiente'. Al abrirlos pasan a 'enviado' (fecha_envio = cuándo se leyó).
--   reuniones              → reuniones del calendario de la intranet (las comerciales siguen en reuniones_comerciales).
--   reunion_participantes  → invitados de cada reunión (empleado o cliente).
--   documentos_intranet    → archivos del módulo Documentos. Los adjuntos de tickets usan la tabla adjuntos_ticket que ya existía.
--   reportes_generados     → historial de reportes mensuales (Excel) que se han generado.
--
-- Los archivos se guardan en la carpeta /storage (bloqueada al navegador); en la base solo va la ruta.
-- Se puede ejecutar varias veces sin error (MariaDB). Respalda la base antes (phpMyAdmin > Exportar).

-- Los acentos deben viajar en UTF-8; si no, "Administración" se guarda como "Administraci?n"
SET NAMES utf8mb4;

-- 0. Corrige textos que se guardaron con los acentos dañados ("?" en lugar de la letra).
--    El más importante es el módulo Administración: con el nombre dañado NADIE tiene permisos de administrador.
UPDATE modulos m
LEFT JOIN (SELECT id_modulo FROM modulos WHERE nombre = 'Administración') ok ON 1 = 1
SET m.nombre = 'Administración'
WHERE m.nombre = 'Administraci?n' AND ok.id_modulo IS NULL;

UPDATE cat_prioridades_ticket p
LEFT JOIN (SELECT id_prioridad FROM cat_prioridades_ticket WHERE nombre = 'Crítica') ok ON 1 = 1
SET p.nombre = 'Crítica'
WHERE p.nombre = 'Cr?tica' AND ok.id_prioridad IS NULL;

UPDATE cat_tipos_ticket SET descripcion = REPLACE(descripcion, 'informaci?n', 'información')
WHERE descripcion LIKE '%informaci?n%';

ALTER TABLE notificaciones_ticket ADD COLUMN IF NOT EXISTS titulo VARCHAR(150) NULL AFTER tipo_notificacion;
ALTER TABLE notificaciones_ticket ADD COLUMN IF NOT EXISTS vista VARCHAR(60) NULL AFTER mensaje;

CREATE TABLE IF NOT EXISTS reuniones (
    id_reunion          INT(11) NOT NULL AUTO_INCREMENT,
    titulo              VARCHAR(180) NOT NULL,
    fecha               DATE NOT NULL,
    hora                TIME NOT NULL,
    modalidad           ENUM('Online','Presencial') NOT NULL DEFAULT 'Online',
    enlace              VARCHAR(1000) NULL,
    estatus             ENUM('Programada','En proceso','Completada','Cancelada') NOT NULL DEFAULT 'Programada',
    id_empleado_creador INT(11) NULL,
    id_cliente_creador  INT(11) NULL,
    fecha_registro      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_actualizacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_reunion),
    KEY idx_reuniones_fecha (fecha),
    KEY idx_reuniones_empleado (id_empleado_creador),
    KEY idx_reuniones_cliente (id_cliente_creador),
    CONSTRAINT fk_reuniones_empleado FOREIGN KEY (id_empleado_creador)
        REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_reuniones_cliente FOREIGN KEY (id_cliente_creador)
        REFERENCES clientes (id_cliente) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reunion_participantes (
    id_participante INT(11) NOT NULL AUTO_INCREMENT,
    id_reunion      INT(11) NOT NULL,
    id_empleado     INT(11) NULL,
    id_cliente      INT(11) NULL,
    PRIMARY KEY (id_participante),
    KEY idx_participantes_reunion (id_reunion),
    KEY idx_participantes_empleado (id_empleado),
    KEY idx_participantes_cliente (id_cliente),
    CONSTRAINT fk_participantes_reunion FOREIGN KEY (id_reunion)
        REFERENCES reuniones (id_reunion) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_participantes_empleado FOREIGN KEY (id_empleado)
        REFERENCES empleados (id_empleado) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_participantes_cliente FOREIGN KEY (id_cliente)
        REFERENCES clientes (id_cliente) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documentos_intranet (
    id_documento      INT(11) NOT NULL AUTO_INCREMENT,
    nombre            VARCHAR(255) NOT NULL,
    carpeta           VARCHAR(60) NOT NULL,
    nombre_archivo    VARCHAR(255) NOT NULL,
    ruta_archivo      VARCHAR(500) NOT NULL,
    tipo_mime         VARCHAR(150) NULL,
    tamano_bytes      BIGINT(20) UNSIGNED NULL,
    id_empleado_carga INT(11) NULL,
    id_cliente_carga  INT(11) NULL,
    fecha_carga       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_documento),
    KEY idx_documentos_carpeta (carpeta),
    KEY idx_documentos_empleado (id_empleado_carga),
    KEY idx_documentos_cliente (id_cliente_carga),
    CONSTRAINT fk_documentos_int_empleado FOREIGN KEY (id_empleado_carga)
        REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_documentos_int_cliente FOREIGN KEY (id_cliente_carga)
        REFERENCES clientes (id_cliente) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reportes_generados (
    id_reporte     INT(11) NOT NULL AUTO_INCREMENT,
    empresa        VARCHAR(180) NOT NULL,
    objetivo       TEXT NULL,
    periodo        VARCHAR(20) NOT NULL,
    anio           SMALLINT NOT NULL,
    fecha_inicio   DATE NOT NULL,
    fecha_fin      DATE NOT NULL,
    nombre_archivo VARCHAR(255) NOT NULL,
    total_tickets  INT(11) NOT NULL DEFAULT 0,
    total_horas    DECIMAL(10,2) NOT NULL DEFAULT 0,
    id_empleado    INT(11) NULL,
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_reporte),
    KEY idx_reportes_fecha (fecha_creacion),
    CONSTRAINT fk_reportes_empleado FOREIGN KEY (id_empleado)
        REFERENCES empleados (id_empleado) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
