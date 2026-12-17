-- 025: datos propios de internos y externos (Personal de RH).
--
--   personal_interno → experiencia y puesto/profesión del personal interno (1 a 1 con personal)
--   personal_externo → experiencia y puesto/profesión del personal externo (1 a 1 con personal)
--
-- Mismos campos que ya usa el JCF (tipo_experiencia, tipo_profesion). Van en una tabla por tipo,
-- igual que personal_trainee y personal_jcf, para poder agregarles después sus propios campos.
-- Solo crea tablas nuevas; no modifica ni borra nada.
-- Ejecutar después de 024. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS personal_interno (
    id_personal      INT(11)      NOT NULL,
    tipo_experiencia VARCHAR(150) NULL DEFAULT NULL,
    tipo_profesion   VARCHAR(150) NULL DEFAULT NULL,
    PRIMARY KEY (id_personal),
    CONSTRAINT fk_personal_interno FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS personal_externo (
    id_personal      INT(11)      NOT NULL,
    tipo_experiencia VARCHAR(150) NULL DEFAULT NULL,
    tipo_profesion   VARCHAR(150) NULL DEFAULT NULL,
    PRIMARY KEY (id_personal),
    CONSTRAINT fk_personal_externo FOREIGN KEY (id_personal) REFERENCES personal (id_personal) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
