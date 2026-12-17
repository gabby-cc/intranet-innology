-- 022: "Personal" de RH. Trainees, JCF, internos y externos en un solo expediente.
--
-- Este script SOLO CREA tablas nuevas; no toca ni borra trainees, pjcf ni sus tablas relacionadas.
-- Los datos se copian con sql/023_migrar_personal.sql. Las tablas viejas se borrarán más adelante
-- (sql/028), cuando se confirme que todo funciona.
--
--   cat_tipos_personal  → 1 Trainee, 2 JCF, 3 Interno, 4 Externo
--   personal            → datos generales de cualquier persona (uno por persona y tipo)
--   personal_trainee    → datos propios del Trainee (1 a 1)
--   personal_jcf        → datos propios del JCF (1 a 1)
--   Internos y externos tienen sus propias tablas (personal_interno / personal_externo) en sql/025.
--
--   horas_personal       ← registro_horas_trainee
--   asistencia_personal  ← asistencia_jcf
--   entrevistas_personal ← agenda_entrevistas
--   documentos_personal  ← documentos_cv
--   Conservan el mismo id de cada registro (así siguen valiendo la bitácora y el historial de correos de las entrevistas).
--
-- "Personal" es solo el expediente de RH: NO se relaciona con la tabla empleados (cuentas de la intranet).
-- Ejecutar después de 021. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS cat_tipos_personal (
    id_tipo_personal TINYINT UNSIGNED NOT NULL,
    nombre           VARCHAR(30)      NOT NULL,
    PRIMARY KEY (id_tipo_personal),
    UNIQUE KEY uq_tipos_personal_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO cat_tipos_personal (id_tipo_personal, nombre) VALUES
    (1, 'Trainee'), (2, 'JCF'), (3, 'Interno'), (4, 'Externo')
ON DUPLICATE KEY UPDATE nombre = VALUES(nombre);

CREATE TABLE IF NOT EXISTS personal (
    id_personal         INT(11)          NOT NULL AUTO_INCREMENT,
    id_tipo_personal    TINYINT UNSIGNED NOT NULL,
    nombre              VARCHAR(100)     NOT NULL,
    apellido_paterno    VARCHAR(100)     NOT NULL,
    apellido_materno    VARCHAR(100)     NULL DEFAULT NULL,
    telefono            VARCHAR(20)      NULL DEFAULT NULL,
    correo              VARCHAR(150)     NULL DEFAULT NULL,
    fecha_nacimiento    DATE             NULL DEFAULT NULL,
    direccion           TEXT             NULL DEFAULT NULL,
    observaciones       TEXT             NULL DEFAULT NULL,
    activo              TINYINT(1)       NOT NULL DEFAULT 1,
    fecha_registro      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_actualizacion DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- De dónde se migró (tabla vieja e id). NULL en las personas dadas de alta después de la migración.
    origen              VARCHAR(10)      NULL DEFAULT NULL,
    id_origen           INT(11)          NULL DEFAULT NULL,
    PRIMARY KEY (id_personal),
    UNIQUE KEY uq_personal_origen (origen, id_origen),
    KEY idx_personal_tipo (id_tipo_personal, activo),
    KEY idx_personal_nombre (apellido_paterno, apellido_materno, nombre),
    CONSTRAINT fk_personal_tipo FOREIGN KEY (id_tipo_personal) REFERENCES cat_tipos_personal (id_tipo_personal) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS personal_trainee (
    id_personal      INT(11)           NOT NULL,
    universidad      VARCHAR(150)      NULL DEFAULT NULL,
    carrera          VARCHAR(150)      NULL DEFAULT NULL,
    turno            VARCHAR(50)       NULL DEFAULT NULL,
    estatus          ENUM('Pendiente','Aprobado','Rechazado') NOT NULL DEFAULT 'Pendiente',
    fecha_inicio     DATE              NULL DEFAULT NULL,
    horas_requeridas SMALLINT UNSIGNED NULL DEFAULT NULL,
    id_checador      VARCHAR(30)       NULL DEFAULT NULL,
    PRIMARY KEY (id_personal),
    UNIQUE KEY uq_personal_trainee_checador (id_checador),
    KEY idx_personal_trainee_estatus (estatus),
    CONSTRAINT fk_personal_trainee FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS personal_jcf (
    id_personal      INT(11)      NOT NULL,
    tipo_experiencia VARCHAR(150) NULL DEFAULT NULL,
    tipo_profesion   VARCHAR(150) NULL DEFAULT NULL,
    estatus          ENUM('Pendiente','Aprobado','Rechazado') NOT NULL DEFAULT 'Pendiente',
    fecha_inicio     DATE         NULL DEFAULT NULL,
    -- Liberación: un año exacto después de la fecha de inicio. La calcula la base; no se captura (ver sql/024).
    fecha_fin        DATE         AS (DATE_ADD(fecha_inicio, INTERVAL 1 YEAR)) PERSISTENT,
    id_checador      VARCHAR(30)  NULL DEFAULT NULL,
    PRIMARY KEY (id_personal),
    UNIQUE KEY uq_personal_jcf_checador (id_checador),
    KEY idx_personal_jcf_estatus (estatus),
    CONSTRAINT fk_personal_jcf FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* ---------- Tablas que dependían de trainees / pjcf, ahora con id_personal ---------- */

CREATE TABLE IF NOT EXISTS horas_personal (
    id_registro_horas     INT(11)  NOT NULL AUTO_INCREMENT,
    id_personal           INT(11)  NOT NULL,
    fecha_horas           DATE     NOT NULL,
    hora_entrada          TIME     NOT NULL,
    hora_salida           TIME     NULL DEFAULT NULL,
    hora_entrada_original TIME     NULL DEFAULT NULL,
    hora_salida_original  TIME     NULL DEFAULT NULL,
    origen                ENUM('Manual','Checador') NOT NULL DEFAULT 'Manual',
    observaciones         TEXT     NULL DEFAULT NULL,
    id_usuario_registro   INT(11)  NOT NULL,
    fecha_registro        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_registro_horas),
    UNIQUE KEY uq_horas_personal_dia (id_personal, fecha_horas),
    KEY idx_horas_personal_fecha (fecha_horas),
    KEY idx_horas_personal_usuario (id_usuario_registro),
    CONSTRAINT fk_horas_personal FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON UPDATE CASCADE,
    CONSTRAINT fk_horas_personal_usuario FOREIGN KEY (id_usuario_registro) REFERENCES empleados (id_empleado) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asistencia_personal (
    id_asistencia       INT(11)  NOT NULL AUTO_INCREMENT,
    id_personal         INT(11)  NOT NULL,
    fecha               DATE     NOT NULL,
    asistencia          ENUM('Asistio','Falta','Justificada') NOT NULL DEFAULT 'Asistio',
    hora_entrada        TIME     NULL DEFAULT NULL,
    observaciones       TEXT     NULL DEFAULT NULL,
    id_usuario_registro INT(11)  NOT NULL,
    fecha_registro      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_asistencia),
    UNIQUE KEY uq_asistencia_personal_dia (id_personal, fecha),
    KEY idx_asistencia_personal_fecha (fecha),
    KEY idx_asistencia_personal_usuario (id_usuario_registro),
    CONSTRAINT fk_asistencia_personal FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON UPDATE CASCADE,
    CONSTRAINT fk_asistencia_personal_usuario FOREIGN KEY (id_usuario_registro) REFERENCES empleados (id_empleado) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS entrevistas_personal (
    id_agenda              INT(11)             NOT NULL AUTO_INCREMENT,
    id_personal            INT(11)             NOT NULL,
    numero_filtro          TINYINT(3) UNSIGNED NOT NULL,
    fecha_entrevista       DATE                NOT NULL,
    hora_entrevista        TIME                NOT NULL,
    modalidad              ENUM('Online','Presencial') NOT NULL DEFAULT 'Online',
    liga_sesion            VARCHAR(1000)       NULL DEFAULT NULL,
    correo_invitado        VARCHAR(150)        NULL DEFAULT NULL,
    ubicacion              VARCHAR(500)        NULL DEFAULT NULL,
    indicaciones           TEXT                NULL DEFAULT NULL,
    estatus                ENUM('Programada','Realizada','Cancelada','No asistio') NOT NULL DEFAULT 'Programada',
    observaciones          TEXT                NULL DEFAULT NULL,
    id_usuario_responsable INT(11)             NOT NULL,
    fecha_registro         DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_agenda),
    UNIQUE KEY uq_entrevistas_personal_filtro (id_personal, numero_filtro),
    KEY idx_entrevistas_personal_fecha (fecha_entrevista, hora_entrevista),
    KEY idx_entrevistas_personal_responsable (id_usuario_responsable),
    CONSTRAINT fk_entrevistas_personal FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON UPDATE CASCADE,
    CONSTRAINT fk_entrevistas_personal_responsable FOREIGN KEY (id_usuario_responsable) REFERENCES empleados (id_empleado) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documentos_personal (
    id_documento_cv  INT(11)      NOT NULL AUTO_INCREMENT,
    id_personal      INT(11)      NOT NULL,
    nombre_documento VARCHAR(150) NULL DEFAULT NULL,
    descripcion      VARCHAR(255) NULL DEFAULT NULL,
    nombre_archivo   VARCHAR(255) NOT NULL,
    ruta_archivo     VARCHAR(500) NOT NULL,
    fecha_carga      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    id_usuario_carga INT(11)      NOT NULL,
    PRIMARY KEY (id_documento_cv),
    KEY idx_documentos_personal (id_personal),
    KEY idx_documentos_personal_usuario (id_usuario_carga),
    CONSTRAINT fk_documentos_personal FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON UPDATE CASCADE,
    CONSTRAINT fk_documentos_personal_usuario FOREIGN KEY (id_usuario_carga) REFERENCES empleados (id_empleado) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
