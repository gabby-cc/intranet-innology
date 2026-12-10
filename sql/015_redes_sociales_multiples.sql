-- 015: Varias redes sociales por cliente / alianza (módulo Comercial).
-- Se puede ejecutar más de una vez sin problema.

CREATE TABLE IF NOT EXISTS cartera_clientes_redes (
    id_cartera_cliente INT NOT NULL,
    id_red_social      INT NOT NULL,
    PRIMARY KEY (id_cartera_cliente, id_red_social),   -- la misma red no se repite en un cliente
    KEY idx_ccr_red (id_red_social),
    CONSTRAINT fk_ccr_cliente FOREIGN KEY (id_cartera_cliente) REFERENCES cartera_clientes (id_cartera_cliente) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ccr_red     FOREIGN KEY (id_red_social) REFERENCES cat_redes_sociales (id_red_social) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cartera_alianzas_redes (
    id_cartera_alianza INT NOT NULL,
    id_red_social      INT NOT NULL,
    PRIMARY KEY (id_cartera_alianza, id_red_social),
    KEY idx_car_red (id_red_social),
    CONSTRAINT fk_car_alianza FOREIGN KEY (id_cartera_alianza) REFERENCES cartera_alianzas (id_cartera_alianza) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_car_red     FOREIGN KEY (id_red_social) REFERENCES cat_redes_sociales (id_red_social) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- La red social que ya tenía cada registro se pasa a las tablas nuevas.
-- La columna anterior (id_red_social) se vacía para que el dato no quede en dos lugares; ya no se usa.
START TRANSACTION;
INSERT IGNORE INTO cartera_clientes_redes (id_cartera_cliente, id_red_social)
    SELECT id_cartera_cliente, id_red_social FROM cartera_clientes WHERE id_red_social IS NOT NULL;
UPDATE cartera_clientes SET id_red_social = NULL WHERE id_red_social IS NOT NULL;
INSERT IGNORE INTO cartera_alianzas_redes (id_cartera_alianza, id_red_social)
    SELECT id_cartera_alianza, id_red_social FROM cartera_alianzas WHERE id_red_social IS NOT NULL;
UPDATE cartera_alianzas SET id_red_social = NULL WHERE id_red_social IS NOT NULL;
COMMIT;
