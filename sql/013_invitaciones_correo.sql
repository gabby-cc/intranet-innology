-- 013: Invitaciones por correo de entrevistas (RH) y reuniones (Comercial).
-- Ejecutar después de 012. Se puede ejecutar más de una vez sin problema.

-- 1) Correo de las personas a las que se invita
ALTER TABLE trainees         ADD COLUMN IF NOT EXISTS correo VARCHAR(150) NULL AFTER telefono;
ALTER TABLE pjcf             ADD COLUMN IF NOT EXISTS correo VARCHAR(150) NULL AFTER telefono;
ALTER TABLE cartera_clientes ADD COLUMN IF NOT EXISTS contacto_correo VARCHAR(150) NULL AFTER contacto_nombre;
ALTER TABLE cartera_alianzas ADD COLUMN IF NOT EXISTS contacto_correo VARCHAR(150) NULL AFTER contacto_nombre;

-- 2) Datos de la invitación en cada cita
--    ubicacion: solo presencial · indicaciones: información adicional que SÍ se le envía al invitado
--    (las "observaciones" / "descripción" son notas internas y nunca se envían)
ALTER TABLE agenda_entrevistas
    ADD COLUMN IF NOT EXISTS correo_invitado VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER liga_sesion,
    ADD COLUMN IF NOT EXISTS ubicacion VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER correo_invitado,
    ADD COLUMN IF NOT EXISTS indicaciones TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER ubicacion;

ALTER TABLE reuniones_comerciales
    ADD COLUMN IF NOT EXISTS nombre_invitado VARCHAR(180) NULL AFTER liga_meet,
    ADD COLUMN IF NOT EXISTS correo_invitado VARCHAR(150) NULL AFTER nombre_invitado,
    ADD COLUMN IF NOT EXISTS ubicacion VARCHAR(500) NULL AFTER correo_invitado,
    ADD COLUMN IF NOT EXISTS indicaciones TEXT NULL AFTER ubicacion;

-- 3) Registro de cada correo (para no repetirlos y saber qué cambió)
CREATE TABLE IF NOT EXISTS invitaciones_correo (
    id_invitacion INT(11) NOT NULL AUTO_INCREMENT,
    origen        ENUM('entrevista', 'reunion') NOT NULL,
    id_origen     INT(11) NOT NULL,                -- agenda_entrevistas.id_agenda o reuniones_comerciales.id_reunion
    tipo          ENUM('invitacion', 'cambio', 'cancelacion') NOT NULL,
    destinatario  VARCHAR(150) NOT NULL,
    estado        ENUM('enviado', 'error') NOT NULL,
    error         VARCHAR(255) NULL,
    datos         TEXT NOT NULL,                   -- lo que decía el correo (JSON), para comparar después
    id_usuario    INT(11) NULL,
    fecha         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_invitacion),
    KEY idx_invitacion_origen (origen, id_origen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Dirección de las instalaciones (se propone sola en las citas presenciales)
INSERT IGNORE INTO configuracion (clave, valor, descripcion)
VALUES ('direccion_empresa', '', 'Dirección de las instalaciones (invitaciones presenciales)');
