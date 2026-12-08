-- 03_invariants.sql
-- Controles a rejouer apres chaque etape. Ne modifient aucune donnee.

-- C1. Invariant de stock : disponible = total - emprunts non rendus.
-- Resultat attendu : 0 ligne. Toute ligne retournee est un stock incoherent.
SELECT i.id, i.label, i.total_quantity, i.available_quantity,
       COUNT(l.id) AS active_loans,
       i.total_quantity - COUNT(l.id) AS expected_available
FROM items i
LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
GROUP BY i.id, i.label, i.total_quantity, i.available_quantity
HAVING i.available_quantity <> i.total_quantity - COUNT(l.id);

-- C2. Dates incoherentes (retour avant emprunt).
-- Resultat attendu : 0 ligne.
SELECT id, user_id, item_id, borrowed_at, returned_at
FROM loans
WHERE returned_at IS NOT NULL AND returned_at < borrowed_at;

-- C3. Etat lisible du catalogue.
-- Apres 02_seed.sql : Portable 4/5, Videoprojecteur 1/1, Webcam 1/1,
-- Casque 2/2, Adaptateur 3/3.
SELECT i.id, i.label, i.available_quantity, i.total_quantity, i.version,
       COUNT(l.id) AS active_loans
FROM items i
LEFT JOIN loans l ON l.item_id = i.id AND l.returned_at IS NULL
GROUP BY i.id, i.label, i.available_quantity, i.total_quantity, i.version
ORDER BY i.id;

-- C4. Emprunts d'un utilisateur donne (exemple : Alice, id 1).
SELECT l.id, i.label, l.borrowed_at, l.returned_at
FROM loans l
JOIN items i ON i.id = l.item_id
WHERE l.user_id = 1
ORDER BY l.id;
