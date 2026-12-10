-- 016: Varios países por cliente / alianza (módulo Comercial). Igual que las redes sociales (015).
-- Se puede ejecutar más de una vez sin problema.

CREATE TABLE IF NOT EXISTS cartera_clientes_paises (
    id_cartera_cliente INT NOT NULL,
    id_pais            INT NOT NULL,
    PRIMARY KEY (id_cartera_cliente, id_pais),   -- el mismo país no se repite en un cliente
    KEY idx_ccp_pais (id_pais),
    CONSTRAINT fk_ccp_cliente FOREIGN KEY (id_cartera_cliente) REFERENCES cartera_clientes (id_cartera_cliente) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ccp_pais    FOREIGN KEY (id_pais) REFERENCES cat_paises (id_pais) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cartera_alianzas_paises (
    id_cartera_alianza INT NOT NULL,
    id_pais            INT NOT NULL,
    PRIMARY KEY (id_cartera_alianza, id_pais),
    KEY idx_cap_pais (id_pais),
    CONSTRAINT fk_cap_alianza FOREIGN KEY (id_cartera_alianza) REFERENCES cartera_alianzas (id_cartera_alianza) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_cap_pais    FOREIGN KEY (id_pais) REFERENCES cat_paises (id_pais) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- El país que ya tenía cada registro se pasa a las tablas nuevas.
-- La columna anterior (id_pais) se vacía para que el dato no quede en dos lugares; ya no se usa.
START TRANSACTION;
INSERT IGNORE INTO cartera_clientes_paises (id_cartera_cliente, id_pais)
    SELECT id_cartera_cliente, id_pais FROM cartera_clientes WHERE id_pais IS NOT NULL;
UPDATE cartera_clientes SET id_pais = NULL WHERE id_pais IS NOT NULL;
INSERT IGNORE INTO cartera_alianzas_paises (id_cartera_alianza, id_pais)
    SELECT id_cartera_alianza, id_pais FROM cartera_alianzas WHERE id_pais IS NOT NULL;
UPDATE cartera_alianzas SET id_pais = NULL WHERE id_pais IS NOT NULL;
COMMIT;
