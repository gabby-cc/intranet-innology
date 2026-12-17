-- 021: Los comentarios de tickets son permanentes.
-- La base de datos rechaza cualquier UPDATE o DELETE sobre comentarios_ticket (venga de la intranet, de phpMyAdmin
-- o de un script), así se conservan siempre el autor, el texto y la fecha de creación.
-- Además, un ticket que tiene comentarios ya no se puede borrar (antes se borraban sus comentarios en cascada).
-- Solo se permite INSERT (php/tickets/comentar.php).
-- Ejecutar después de 020. Se puede ejecutar más de una vez sin problema.
SET NAMES utf8mb4;

DROP TRIGGER IF EXISTS trg_comentarios_ticket_sin_editar;
CREATE TRIGGER trg_comentarios_ticket_sin_editar
    BEFORE UPDATE ON comentarios_ticket
    FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los comentarios de tickets son permanentes: no se pueden editar.';

DROP TRIGGER IF EXISTS trg_comentarios_ticket_sin_borrar;
CREATE TRIGGER trg_comentarios_ticket_sin_borrar
    BEFORE DELETE ON comentarios_ticket
    FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los comentarios de tickets son permanentes: no se pueden eliminar.';

-- Los borrados en cascada no pasan por los triggers, por eso la llave hacia tickets cambia de CASCADE a RESTRICT.
ALTER TABLE comentarios_ticket DROP FOREIGN KEY fk_comentarios_ticket;
ALTER TABLE comentarios_ticket
    ADD CONSTRAINT fk_comentarios_ticket FOREIGN KEY (id_ticket) REFERENCES tickets (id_ticket)
        ON DELETE RESTRICT ON UPDATE CASCADE;
