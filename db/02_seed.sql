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
