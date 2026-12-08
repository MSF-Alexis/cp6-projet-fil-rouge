-- 01_schema.sql
-- Schema du projet de pret de materiel.
-- A executer sur la base cible (pret_dev puis pret_test) : aucune
-- instruction USE ni DROP n'est volontairement presente.
-- Prerequis : MySQL 8 ou superieur (contrainte CHECK appliquee).

CREATE TABLE users (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  CONSTRAINT pk_users PRIMARY KEY (id),
  CONSTRAINT uq_users_name UNIQUE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE items (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  label              VARCHAR(100) NOT NULL,
  category           VARCHAR(50)  NOT NULL,
  total_quantity     INT UNSIGNED NOT NULL,
  available_quantity INT UNSIGNED NOT NULL,
  version            INT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT pk_items PRIMARY KEY (id),
  CONSTRAINT uq_items_label UNIQUE (label),
  CONSTRAINT ck_items_stock CHECK (available_quantity <= total_quantity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE loans (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  item_id     INT UNSIGNED NOT NULL,
  borrowed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  returned_at DATETIME NULL DEFAULT NULL,
  CONSTRAINT pk_loans PRIMARY KEY (id),
  CONSTRAINT fk_loans_user FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT fk_loans_item FOREIGN KEY (item_id) REFERENCES items (id),
  CONSTRAINT ck_loans_dates CHECK (returned_at IS NULL OR returned_at >= borrowed_at),
  INDEX idx_loans_user (user_id, returned_at),
  INDEX idx_loans_item (item_id, returned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
