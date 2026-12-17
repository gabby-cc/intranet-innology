-- 023: Copia a "Personal" los trainees, los JCF y todo lo relacionado con ellos (sql/022).
--
-- NO borra ni modifica las tablas viejas (trainees, pjcf, registro_horas_trainee, asistencia_jcf,
-- agenda_entrevistas, documentos_cv). Se puede ejecutar más de una vez: lo que ya se copió no se repite
-- (cada persona migrada guarda de dónde vino en personal.origen / personal.id_origen).
--
-- Apellidos: hoy hay un solo campo "apellidos". La primera palabra pasa a apellido_paterno y el resto a
-- apellido_materno. Los apellidos compuestos ("De la Cruz") hay que corregirlos a mano desde "Editar datos";
-- al final se listan los que tienen más de dos palabras para revisarlos.
--
-- Campos nuevos sin dato en el sistema anterior (quedan vacíos para capturarlos): fecha_inicio y
-- horas_requeridas del Trainee; fecha_inicio del JCF (su liberación se calcula sola, ver sql/024).
-- Ejecutar después de 022.
SET NAMES utf8mb4;

START TRANSACTION;

/* ---------- 1. Personas ---------- */
INSERT INTO personal (id_tipo_personal, nombre, apellido_paterno, apellido_materno, telefono, correo,
                      fecha_nacimiento, direccion, observaciones, activo, fecha_registro, origen, id_origen)
SELECT 1, TRIM(t.nombre),
       SUBSTRING_INDEX(TRIM(t.apellidos), ' ', 1),
       NULLIF(TRIM(SUBSTRING(TRIM(t.apellidos), CHAR_LENGTH(SUBSTRING_INDEX(TRIM(t.apellidos), ' ', 1)) + 2)), ''),
       t.telefono, t.correo, t.fecha_nacimiento, t.direccion, t.observaciones, t.activo, t.fecha_registro,
       'trainees', t.id_trainee
FROM trainees t
WHERE NOT EXISTS (SELECT 1 FROM personal p WHERE p.origen = 'trainees' AND p.id_origen = t.id_trainee)
ORDER BY t.id_trainee;

INSERT INTO personal (id_tipo_personal, nombre, apellido_paterno, apellido_materno, telefono, correo,
                      fecha_nacimiento, direccion, observaciones, activo, fecha_registro, origen, id_origen)
SELECT 2, TRIM(j.nombre),
       SUBSTRING_INDEX(TRIM(j.apellidos), ' ', 1),
       NULLIF(TRIM(SUBSTRING(TRIM(j.apellidos), CHAR_LENGTH(SUBSTRING_INDEX(TRIM(j.apellidos), ' ', 1)) + 2)), ''),
       j.telefono, j.correo, j.fecha_nacimiento, j.direccion, j.observaciones, j.activo, j.fecha_registro,
       'pjcf', j.id_pjcf
FROM pjcf j
WHERE NOT EXISTS (SELECT 1 FROM personal p WHERE p.origen = 'pjcf' AND p.id_origen = j.id_pjcf)
ORDER BY j.id_pjcf;

/* ---------- 2. Datos propios de cada tipo ---------- */
INSERT INTO personal_trainee (id_personal, universidad, carrera, turno, estatus, id_checador)
SELECT p.id_personal, t.universidad, t.carrera, t.turno, t.estatus, t.id_checador
FROM trainees t
INNER JOIN personal p ON p.origen = 'trainees' AND p.id_origen = t.id_trainee
WHERE NOT EXISTS (SELECT 1 FROM personal_trainee x WHERE x.id_personal = p.id_personal);

INSERT INTO personal_jcf (id_personal, tipo_experiencia, tipo_profesion, estatus, id_checador)
SELECT p.id_personal, j.tipo_experiencia, j.tipo_profesion, j.estatus, j.id_checador
FROM pjcf j
INNER JOIN personal p ON p.origen = 'pjcf' AND p.id_origen = j.id_pjcf
WHERE NOT EXISTS (SELECT 1 FROM personal_jcf x WHERE x.id_personal = p.id_personal);

/* ---------- 3. Registros relacionados (con el mismo id que tenían) ---------- */
INSERT INTO horas_personal (id_registro_horas, id_personal, fecha_horas, hora_entrada, hora_salida,
                            hora_entrada_original, hora_salida_original, origen, observaciones,
                            id_usuario_registro, fecha_registro)
SELECT h.id_registro_horas, p.id_personal, h.fecha_horas, h.hora_entrada, h.hora_salida,
       h.hora_entrada_original, h.hora_salida_original, h.origen, h.observaciones,
       h.id_usuario_registro, h.fecha_registro
FROM registro_horas_trainee h
INNER JOIN personal p ON p.origen = 'trainees' AND p.id_origen = h.id_trainee
WHERE NOT EXISTS (SELECT 1 FROM horas_personal x WHERE x.id_registro_horas = h.id_registro_horas);

INSERT INTO asistencia_personal (id_asistencia, id_personal, fecha, asistencia, hora_entrada, observaciones,
                                 id_usuario_registro, fecha_registro)
SELECT a.id_asistencia, p.id_personal, a.fecha, a.asistencia, a.hora_entrada, a.observaciones,
       a.id_usuario_registro, a.fecha_registro
FROM asistencia_jcf a
INNER JOIN personal p ON p.origen = 'pjcf' AND p.id_origen = a.id_pjcf
WHERE NOT EXISTS (SELECT 1 FROM asistencia_personal x WHERE x.id_asistencia = a.id_asistencia);

INSERT INTO entrevistas_personal (id_agenda, id_personal, numero_filtro, fecha_entrevista, hora_entrevista,
                                  modalidad, liga_sesion, correo_invitado, ubicacion, indicaciones, estatus,
                                  observaciones, id_usuario_responsable, fecha_registro)
SELECT a.id_agenda, p.id_personal, a.numero_filtro, a.fecha_entrevista, a.hora_entrevista,
       a.modalidad, a.liga_sesion, a.correo_invitado, a.ubicacion, a.indicaciones, a.estatus,
       a.observaciones, a.id_usuario_responsable, a.fecha_registro
FROM agenda_entrevistas a
INNER JOIN personal p ON (a.id_trainee IS NOT NULL AND p.origen = 'trainees' AND p.id_origen = a.id_trainee)
                      OR (a.id_trainee IS NULL AND p.origen = 'pjcf' AND p.id_origen = a.id_pjcf)
WHERE NOT EXISTS (SELECT 1 FROM entrevistas_personal x WHERE x.id_agenda = a.id_agenda);

INSERT INTO documentos_personal (id_documento_cv, id_personal, nombre_documento, descripcion, nombre_archivo,
                                 ruta_archivo, fecha_carga, id_usuario_carga)
SELECT d.id_documento_cv, p.id_personal, d.nombre_documento, d.descripcion, d.nombre_archivo,
       d.ruta_archivo, d.fecha_carga, d.id_usuario_carga
FROM documentos_cv d
INNER JOIN personal p ON (d.id_trainee IS NOT NULL AND p.origen = 'trainees' AND p.id_origen = d.id_trainee)
                      OR (d.id_trainee IS NULL AND p.origen = 'pjcf' AND p.id_origen = d.id_pjcf)
WHERE NOT EXISTS (SELECT 1 FROM documentos_personal x WHERE x.id_documento_cv = d.id_documento_cv);

COMMIT;

/* ---------- 4. Comprobación: en cada fila "antes" y "migrados" deben ser iguales ---------- */
SELECT 'Trainees' AS dato,
       (SELECT COUNT(*) FROM trainees) AS antes,
       (SELECT COUNT(*) FROM personal p INNER JOIN personal_trainee d ON d.id_personal = p.id_personal WHERE p.origen = 'trainees') AS migrados
UNION ALL SELECT 'JCF',
       (SELECT COUNT(*) FROM pjcf),
       (SELECT COUNT(*) FROM personal p INNER JOIN personal_jcf d ON d.id_personal = p.id_personal WHERE p.origen = 'pjcf')
UNION ALL SELECT 'Registro de horas',
       (SELECT COUNT(*) FROM registro_horas_trainee),
       (SELECT COUNT(*) FROM horas_personal h WHERE EXISTS (SELECT 1 FROM registro_horas_trainee o WHERE o.id_registro_horas = h.id_registro_horas))
UNION ALL SELECT 'Asistencia JCF',
       (SELECT COUNT(*) FROM asistencia_jcf),
       (SELECT COUNT(*) FROM asistencia_personal a WHERE EXISTS (SELECT 1 FROM asistencia_jcf o WHERE o.id_asistencia = a.id_asistencia))
UNION ALL SELECT 'Entrevistas',
       (SELECT COUNT(*) FROM agenda_entrevistas),
       (SELECT COUNT(*) FROM entrevistas_personal e WHERE EXISTS (SELECT 1 FROM agenda_entrevistas o WHERE o.id_agenda = e.id_agenda))
UNION ALL SELECT 'Documentos (CV)',
       (SELECT COUNT(*) FROM documentos_cv),
       (SELECT COUNT(*) FROM documentos_personal d WHERE EXISTS (SELECT 1 FROM documentos_cv o WHERE o.id_documento_cv = d.id_documento_cv));

/* Apellidos que conviene revisar (tenían más de dos palabras) */
SELECT p.id_personal, t.nombre AS tipo, p.nombre, p.apellido_paterno, p.apellido_materno
FROM personal p
INNER JOIN cat_tipos_personal t ON t.id_tipo_personal = p.id_tipo_personal
WHERE p.apellido_materno LIKE '% %';
