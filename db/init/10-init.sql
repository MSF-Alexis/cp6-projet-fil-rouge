-- 00_databases.sql
-- A executer avec un compte d'administration du laboratoire.
-- Aucune base reelle ni donnee reelle n'est concernee.
DROP DATABASE IF EXISTS pret_dev;
DROP DATABASE IF EXISTS pret_test;

CREATE DATABASE IF NOT EXISTS pret_dev
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE DATABASE IF NOT EXISTS pret_test
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 01_schema.sql
-- Schema du projet de pret de materiel.
-- A executer sur la base cible (pret_dev puis pret_test) : aucune
-- instruction USE ni DROP n'est volontairement presente.
-- Prerequis : MySQL 8 ou superieur (contrainte CHECK appliquee).
USE pret_dev;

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


-- 02_seed.sql
-- Jeu de donnees fictif et reinitialisation.
-- ATTENTION : efface users, items et loans de la base COURANTE.
-- Verifier la base ciblee (SELECT DATABASE();) avant execution.
-- A executer sur pret_dev ou pret_test uniquement.

SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE loans;
TRUNCATE TABLE items;
TRUNCATE TABLE users;
SET FOREIGN_KEY_CHECKS = 1;

INSERT INTO users (id, name) VALUES
  (1, 'Alice Exemple'),
  (2, 'Bob Exemple'),
  (3, 'Camille Exemple');

-- id 2 : une seule unite (scenario du dernier exemplaire)
-- id 3 et 4 : kit visioconference (scenario d'interblocage)
INSERT INTO items (id, label, category, total_quantity, available_quantity, version) VALUES
  (1, 'Portable de pret',        'Informatique', 5, 4, 1),
  (2, 'Videoprojecteur',         'Projection',   1, 1, 1),
  (3, 'Webcam HD',               'Visio',        1, 1, 1),
  (4, 'Casque audio',            'Visio',        2, 2, 1),
  (5, 'Adaptateur d''ecran',     'Informatique', 3, 3, 1);

-- Emprunt en cours : Alice a un portable (stock deja decremente ci-dessus)
-- Emprunt termine  : Bob a rendu un casque (stock complet)
INSERT INTO loans (id, user_id, item_id, borrowed_at, returned_at) VALUES
  (1, 1, 1, '2026-12-01 09:30:00', NULL),
  (2, 2, 4, '2026-11-20 09:00:00', '2026-11-21 17:00:00');
  
USE pret_test;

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

CREATE USER IF NOT EXISTS 'pret_app'@'%' IDENTIFIED BY 'pret_app_lab_fictif';
GRANT SELECT, INSERT, UPDATE, DELETE ON pret_dev.*  TO 'pret_app'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON pret_test.* TO 'pret_app'@'%';


