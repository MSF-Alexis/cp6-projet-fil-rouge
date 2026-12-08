-- db/init/10-init.sql
-- Execute une seule fois, a la creation du volume pret-db-data.
-- Les fichiers de /sql sont montes depuis le dossier db/ du projet.

SOURCE /sql/00_databases.sql;

USE pret_dev;
SOURCE /sql/01_schema.sql;
SOURCE /sql/02_seed.sql;

USE pret_test;
SOURCE /sql/01_schema.sql;

-- Compte applicatif de laboratoire (les privileges fins ne font pas partie
-- de ce cours : voir le module consacre a la securite du SGBD).
CREATE USER IF NOT EXISTS 'pret_app'@'%' IDENTIFIED BY 'pret_app_lab_fictif';
GRANT SELECT, INSERT, UPDATE, DELETE ON pret_dev.*  TO 'pret_app'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON pret_test.* TO 'pret_app'@'%';
