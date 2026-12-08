-- 00_databases.sql
-- A executer avec un compte d'administration du laboratoire.
-- Aucune base reelle ni donnee reelle n'est concernee.

CREATE DATABASE IF NOT EXISTS pret_dev
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE DATABASE IF NOT EXISTS pret_test
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
