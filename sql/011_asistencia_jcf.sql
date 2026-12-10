-- 011: Asistencia y retardos de Jóvenes Construyendo el Futuro (JCF).
--
-- Los Trainees siguen usando registro_horas_trainee (entrada, salida y horas acumuladas).
-- Los JCF tienen un periodo de participación establecido: NO se les cuentan horas. Solo se registra
-- la asistencia de cada día y su hora de entrada, para saber si hubo retardo.
-- Por eso esta tabla no tiene hora de salida: es imposible calcular horas con ella.

CREATE TABLE IF NOT EXISTS asistencia_jcf (
    id_asistencia       INT(11) NOT NULL AUTO_INCREMENT,
    id_pjcf             INT(11) NOT NULL,
    fecha               DATE NOT NULL,
    asistencia          ENUM('Asistio', 'Falta', 'Justificada') NOT NULL DEFAULT 'Asistio',
    hora_entrada        TIME NULL,                -- solo cuando asistió
    observaciones       TEXT NULL,
    id_usuario_registro INT(11) NOT NULL,
    fecha_registro      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_asistencia),
    UNIQUE KEY uq_asistencia_jcf_dia (id_pjcf, fecha),   -- un registro por joven por día
    KEY idx_asistencia_jcf_fecha (fecha),
    CONSTRAINT fk_asistencia_jcf_joven FOREIGN KEY (id_pjcf) REFERENCES pjcf (id_pjcf) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_asistencia_jcf_usuario FOREIGN KEY (id_usuario_registro) REFERENCES empleados (id_empleado) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Hora de entrada y tolerancia de los JCF (igual que los turnos de los Trainees en horarios_turno).
-- Llegar después de hora_entrada + tolerancia_min cuenta como retardo. Se puede cambiar aquí.
INSERT IGNORE INTO horarios_turno (turno, hora_entrada, tolerancia_min) VALUES ('JCF', '09:00:00', 10);
