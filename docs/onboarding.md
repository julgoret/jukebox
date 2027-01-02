# Guide de démarrage pour les développeurs

Ce guide t'emmène d'une machine vide à l'application qui tourne en local, tests compris. Les commandes sont données pour Debian/Ubuntu.

## 1. Installer les prérequis

| Outil | À quoi il sert |
| --- | --- |
| [asdf](https://asdf-vm.com/guide/getting-started.html) (0.16 ou plus) | Installe PHP, Node et dotenvx aux versions fixées dans `.tool-versions` |
| `make` et un compilateur C | asdf compile PHP à partir des sources |
| [Docker](https://docs.docker.com/engine/install/) (facultatif) | Uniquement pour travailler avec MariaDB |

```bash
sudo apt-get install build-essential autoconf bison pkg-config libsqlite3-dev libssl-dev libxml2-dev zlib1g-dev unzip
```

Vérifie que les *shims* d'asdf sont dans ton `PATH` (voir le guide d'asdf).

## 2. Préparer le projet

Depuis le dossier du projet :

```bash
make setup
```

Cette commande installe les outils et les dépendances Composer, puis crée `config.php`, réglé sur SQLite. La première fois, la compilation de PHP prend plusieurs minutes. Tu peux la relancer sans risque : un `config.php` existant est conservé.

### La clé YouTube

Sans clé, tu peux créer des comptes et des playlists, mais pas chercher ni ajouter de vidéo. Pour en obtenir une :

1. Ouvre la [console Google Cloud](https://console.cloud.google.com) et crée un projet.
2. Active **YouTube Data API v3**.
3. Crée une clé API et restreins-la à cette API.
4. Colle-la dans `config.php`, à la ligne `'YOUTUBE_API_KEY'`.

Chaque développeur utilise sa propre clé.

## 3. Lancer l'application

```bash
make run
```

Ouvre <http://localhost:8000> et crée un compte avec « Créer un compte ». Pour un compte d'administration, décommente `ADMIN_EMAIL` et `ADMIN_PASSWORD` dans `config.php` avant de lancer, puis connecte-toi avec. `Ctrl+C` arrête l'application.

La base est un fichier SQLite, `database/jukebox.sqlite`, créé à la première visite, avec ses [migrations](migrations.md). Pour repartir de zéro, supprime-le.

Si le port 8000 est pris : `make run PORT=8080`.

### Depuis un téléphone

`make run` affiche un QR code : scanne-le avec un téléphone connecté au même réseau. Il faut `qrencode` (`sudo apt-get install qrencode`) ; sans lui, seul le lien est affiché.

- Le serveur est alors visible de tout le réseau, en HTTP non chiffré. Sur un réseau public, lance `make run LAN=0`.
- Le lien passe par [sslip.io](https://sslip.io), un DNS public qui traduit `192.168.1.2.sslip.io` en `192.168.1.2`, car YouTube refuse la lecture depuis une adresse IP. Les pages, elles, ne sortent pas du réseau.
- Si le lien ne s'ouvre pas, ta box bloque peut-être ce type de nom : essaie `make run LAN_HOST=mon-pc.local`, avec le nom de ton ordinateur. Vérifie aussi son pare-feu.

Ce lien est en HTTP : il montre le site, mais ne permet pas d'installer l'application. Pour l'essayer, voir [Installer l'application](application.md#essayer-en-local).

### Avec MariaDB (facultatif)

1. Dans `config.php`, mets `DB_DRIVER` à `mysql`, `DB_HOST` à `127.0.0.1` (avec `localhost`, PDO utilise un socket Unix) et `DB_PORT` à `3307`, puis choisis `DB_USER` et `DB_PASS`.
2. Lance `make db-up`, `make migrate`, puis `make run`.

`make db-down` arrête MariaDB et garde les données, `make db-shell` ouvre un client SQL.

## 4. Lancer les tests

```bash
make test
```

| Commande | Contenu |
| --- | --- |
| `make lint` | Syntaxe PHP et JavaScript |
| `make test-unit` | Fonctions utilitaires, sans base |
| `make test-cli` | Chiffrement et contrôles de `bin/jb`, sans site |
| `make test-integration` | L'application entière : comptes, playlists, pistes et droits d'accès |
| `make test-mysql` | Les mêmes tests d'intégration sur MariaDB (Docker). Non inclus dans `make test` |

Les tests d'intégration utilisent un fichier SQLite temporaire (ou, avec `make test-mysql`, leur propre MariaDB en mémoire sur le port 3308). **Ils ne touchent pas à ta base locale.** YouTube et Spotify y sont simulés : ni clé ni connexion nécessaires.

Pour lancer un seul test :

```bash
vendor/bin/phpunit --testdox --filter testReorder
```

La base de test MariaDB reste allumée pour accélérer les lancements suivants. Arrête-la avec `make test-db-down`, notamment si tu modifies une migration en cours d'écriture : elle n'est appliquée qu'une fois.

## 5. Se repérer dans le code

Il n'y a pas de framework : chaque URL correspond à un fichier PHP à la racine.

| Fichier | Rôle |
| --- | --- |
| `bootstrap.php` | Chargé par chaque page : connexion à la base puis `app.php` |
| `connect_inc.php` | Connexion PDO (SQLite ou MariaDB), à partir de `config.php` |
| `app.php` | Session, CSRF, droits d'accès, appels YouTube, fonctions communes |
| `migrations.php` | Applique les migrations de `database/migrations/` |
| `migrate.php` | Page qui liste et lance les migrations, avec les identifiants de `config.php` |
| `accounts.php` | Comptes, rôles, administrateur initial, réglages du site et préférences |
| `admin.php`, `admin_playlists.php`, `tr_admin.php` | Console d'administration web et ses actions |
| `administration.php` | Playlists de tous les comptes et blocages de connexion, communs à la console et à `bin/admin` |
| `settings.php`, `tr_settings.php` | Réglages de l'utilisateur |
| `layout.php` | En-tête et pied de page HTML |
| `index.php` | Liste des playlists et page d'une playlist |
| `login.php`, `register.php`, `logout.php` | Comptes |
| `tr_*.php`, `play_tr.php` | Actions qui modifient les données |
| `youtube_search.php` | Recherche YouTube (JSON) |
| `spotify.php`, `spotify_import.php` | Import Spotify : lecture et correspondance des titres, puis requêtes JSON par lots |
| `bin/admin` | Administration en ligne de commande (`bin/admin.php`) : comptes, playlists, statistiques |
| `api.php`, `audio_files.php`, `audio.php`, `tr_offline.php`, `pair.php`, `assets/storage.js`, `assets/pair.js`, `assets/password.js`, `assets/device.js`, `bin/jb`, `cli/` | Fichiers audio de l'utilisateur : API, stockage, lecture dans le navigateur et outil en ligne de commande. Voir [Architecture](architecture.md) et [API](api.md) |
| `assets/` | CSS et JavaScript, sans étape de compilation : `themes.css` pour les thèmes, `terminal.js` pour la console et les raccourcis |
| `manifest.webmanifest`, `sw.js`, `offline.html`, `assets/pwa.js` | Application installable (PWA) : description, service worker, page hors connexion, bouton d'installation |
| `database/migrations/` | Schéma de la base, étape par étape |
| `tests/` | Tests unitaires, tests d'intégration et leurs outils |

Attention au vocabulaire de la base, hérité de la première version :

- la table `sessions` contient les **playlists** (rien à voir avec les sessions PHP) ;
- la table `playlist` contient les **pistes** d'une playlist.

## 6. Les règles à suivre

Toute page qui modifie des données commence par ces contrôles :

```php
require_post();                                // refuse les GET
$user = require_user();                        // refuse les visiteurs
verify_csrf();                                 // refuse les formulaires externes
$playlist = load_playlist_or_exit($hash, true); // refuse les non-propriétaires
```

- **SQL :** toujours des requêtes préparées, avec `db_query($sql, $params)`. Le SQL doit fonctionner sur SQLite et sur MariaDB : lance `make test-mysql` si tu modifies une requête.
- **Schéma :** ajoute `database/migrations/NNNN_nom.sqlite.sql` **et** `NNNN_nom.mysql.sql`, sans jamais modifier une migration déjà publiée. Termine chaque instruction par `;` en fin de ligne. Pour MariaDB, écris-la rejouable (`IF NOT EXISTS`) : un échec n'y est pas annulé. Voir [Migrations](migrations.md).
- **Thème :** ajoute-le à `THEMES` dans `accounts.php`, à la liste de `assets/terminal.js` et ses couleurs dans `assets/themes.css`. Dans le CSS, utilise les variables, jamais une couleur en dur.
- **Page d'administration :** commence par `require_admin()`, et pour une action par `require_post()`, `require_admin()` puis `verify_csrf()`.
- **HTML :** toute valeur affichée passe par `e()`.
- **Nouvelle action :** ajoute-la à `writes()` dans `tests/Integration/AccessTest.php`. Les contrôles ci-dessus seront alors testés.
- **Réglages :** lis-les avec `config_value()`, jamais avec `getenv()` : ils viennent de `config.php`, une variable d'environnement n'étant qu'une surcharge.
- **Secrets :** uniquement dans `config.php`, jamais dans le code ni dans `config.example.php`. Un secret committé doit être révoqué : le supprimer dans un commit suivant ne suffit pas.
- **Avant un commit :** `make test` doit passer.

## 7. En cas de problème

| Symptôme | Solution |
| --- | --- |
| `Definition 8.x.y not found` pendant `make setup` | Le plugin asdf ne connaît pas cette version de PHP : `asdf plugin update php`, puis relance |
| La compilation de PHP échoue | Une bibliothèque manque : son nom est dans le message d'erreur. Installe le paquet `-dev` correspondant |
| `could not find driver` | PHP a été compilé sans `pdo_sqlite` : relance `make setup` et suis ses instructions |
| « Le site est en cours de mise à jour » | Des migrations attendent sur MariaDB : `make migrate`. Voir [Migrations](migrations.md) |
| `DB_USER doit être défini` | `DB_DRIVER` vaut `mysql` mais `DB_USER` est vide dans `config.php` |
| `Access denied` après un changement de `DB_*` dans `config.php` | MariaDB n'applique ces valeurs qu'à la création de la base. Remets les anciennes |
| « Cette vidéo n'est pas disponible » sur la plupart des titres | YouTube refuse la lecture depuis une adresse IP : ouvre <http://localhost:8000>, pas `http://127.0.0.1:8000` |
| Port 3307 déjà utilisé | Change `DB_PORT` dans `config.php` avant le premier `make db-up` |
| Port 3308 déjà utilisé | `make test-mysql TEST_DB_PORT=3309` |
| MariaDB ne répond pas | `docker logs jukebox-mariadb` |

Pour voir toutes les commandes : `make`.
