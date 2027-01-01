# Jukebox

Application PHP (SQLite ou MariaDB) pour créer des playlists de vidéos YouTube, les organiser et les partager.

- Playlists privées ou publiques, partageables par lien.
- Recherche YouTube et import de playlists Spotify.
- Lecture dans l’ordre ou aléatoire, réorganisation par glisser-déposer.
- Sept thèmes, dont trois terminaux ASCII, et pilotage au clavier.
- Console d’administration, sur le web et en ligne de commande.

## Démarrer

```bash
make setup   # outils, dépendances et .env
make run     # http://localhost:8000, et un QR code pour le téléphone
make test    # tests sur SQLite ; make test-mysql pour MariaDB
```

Avec [just](https://just.systems), les mêmes commandes existent : `just run`, `just test`… Pour ajouter des vidéos, il faut une [clé YouTube](docs/onboarding.md#la-clé-youtube).

## Documentation

| Document | Contenu |
| --- | --- |
| [Guide de démarrage](docs/onboarding.md) | Installer en local, tester, se repérer dans le code |
| [Utilisation](docs/utilisation.md) | Playlists, recherche, thèmes, raccourcis clavier, lecture en tâche de fond |
| [Import Spotify](docs/spotify.md) | Fonctionnement et limites |
| [Installation en production](docs/installation.md) | Prérequis, installation, mise à jour, proxy |
| [Configuration](docs/configuration.md) | Réglages, secrets, identifiants à révoquer |
| [Migrations](docs/migrations.md) | Ce qui les démarre, les lancer, en écrire une |
| [Administration](docs/administration.md) | Administrateur initial, console web, `bin/admin` |
| [Prototype Android](docs/android.md) | Lecture Media3 d’un flux autorisé, arrière-plan, écran verrouillé et widget |
