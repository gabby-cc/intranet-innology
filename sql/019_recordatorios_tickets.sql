-- 019: Horario de los recordatorios automáticos de tickets (php/cron/recordatorios_tickets.php).
-- Se cambian en la tabla `configuracion` (phpMyAdmin): el siguiente envío ya usa los valores nuevos.
--   tickets_recordatorio_horas → cada cuántas horas HÁBILES se le recuerda al consultor su ticket abierto
--   horario_laboral_dias       → días en que se envían: 1 = lunes … 7 = domingo, separados por coma
--   horario_laboral_inicio     → hora de inicio (HH:MM, 24 h)
--   horario_laboral_fin        → hora de fin (HH:MM, 24 h)
--   timezone                   → zona horaria (ya existía; p. ej. America/Mexico_City)
-- Ejecutar después de 018. Se puede ejecutar más de una vez sin problema (no pisa valores ya cambiados).

INSERT IGNORE INTO configuracion (clave, valor, descripcion) VALUES
    ('tickets_recordatorio_horas', '2', 'Recordatorio de ticket abierto al consultor cada N horas hábiles'),
    ('horario_laboral_dias', '1,2,3,4,5', 'Días hábiles para recordatorios (1 = lunes … 7 = domingo)'),
    ('horario_laboral_inicio', '09:00', 'Inicio del horario laboral (HH:MM)'),
    ('horario_laboral_fin', '18:00', 'Fin del horario laboral (HH:MM)'),
    ('timezone', 'America/Mexico_City', 'Zona horaria');
