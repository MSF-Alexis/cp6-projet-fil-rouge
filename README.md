# Projet fil rouge - Pret de materiel (v0)

Laboratoire fictif : PHP 8.6 (Apache), MariaDB 11.7.2, PDO.
Les mots de passe sont fictifs et reserves au laboratoire.

## Arborescence a creer

```text
pret-materiel/
|-- Dockerfile
|-- docker-compose.yml
|-- composer.json
|-- DOCKER_CONF/php.ini        (votre fichier existant)
|-- config/database.php
|-- scripts/check-env.php
|-- public/index.php
|-- src/                       (vide pour le moment)
`-- db/
    |-- 00_databases.sql
    |-- 01_schema.sql
    |-- 02_seed.sql
    |-- 03_invariants.sql
    `-- init/10-init.sql
```

## Premier demarrage

```powershell
docker compose build --pull
docker compose up -d
docker compose logs -f mariadb-dev
```

Attendre le message indiquant que le serveur est pret a recevoir des
connexions, puis quitter les journaux avec Ctrl+C.

```powershell
docker compose exec apache-php-dev composer install
docker compose exec apache-php-dev php scripts/check-env.php
```

Resultat attendu : PHP 8.6.x, pdo_mysql present, serveur 11.7.2-MariaDB,
base pret_dev, isolation REPEATABLE-READ, snapshot isolation 1,
3 users, 5 items, 2 loans, invariant OK.

Le serveur web repond sur http://127.0.0.1:8081 et le port SQL de la machine
hote est 3307 (127.0.0.1 uniquement). Votre ancien laboratoire peut rester
actif : ces ports et le volume sont distincts.

## Reinitialiser les donnees

Depuis le conteneur, pour eviter les redirections PowerShell :

```powershell
docker compose exec mariadb-dev sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" pret_dev < /sql/02_seed.sql'
docker compose exec mariadb-dev sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" pret_dev < /sql/03_invariants.sql'
```

Ces commandes effacent le contenu de pret_dev uniquement.

## Si l'initialisation echoue

Le script db/init/10-init.sql ne s'execute qu'a la creation du volume.
Apres une correction :

```powershell
docker compose down -v
docker compose up -d
```

`down -v` supprime uniquement le volume de ce projet (pret-db-data). Ne le
lancez pas depuis le dossier de votre ancien laboratoire.

Solution de repli si l'instruction SOURCE n'est pas acceptee : lancer les
trois fichiers SQL a la main avec la commande de reinitialisation ci-dessus,
en remplacant le nom du fichier et de la base.
