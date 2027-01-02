# Architecture

Le site, l’outil avec lequel chacun envoie ses fichiers audio, et ce qui circule entre eux.

L’audio hors connexion se construit par étapes. **En place : l’envoi avec `bin/jb`, et la lecture en ligne dans le navigateur.** Reste à faire : le bouton « Offline » et la copie des fichiers sur le téléphone.

## Vue d’ensemble

```mermaid
flowchart LR
    subgraph ordinateur["Ordinateur de l’utilisateur"]
        audio["Ses fichiers audio"]
        outil["bin/jb<br/>chiffre et envoie"]
        secret[("Secret")]
    end

    subgraph site["Site (PHP)"]
        api["api.php"]
        pages["Pages<br/>index.php, tr_*.php…"]
        base[("SQLite ou MariaDB")]
        fichiers[("database/audio<br/>fichiers chiffrés")]
    end

    tel["Téléphone ou navigateur"]

    audio --> outil
    secret --> outil
    outil -->|"HTTPS + jeton<br/>fichier chiffré"| api
    api --> base
    api --> fichiers
    tel -->|pages, playlists| pages
    pages --> base
    tel -->|"audio.php, tr_offline.php<br/>fichier et clé chiffrés"| pages
    pages --> fichiers
```

- **Chacun fournit ses propres fichiers, depuis son ordinateur.** Le site ne télécharge rien.
- **Le site ne sait pas d’où vient un fichier.** Il ne reçoit ni son nom, ni son origine, et ne peut pas le lire.
- **Il sait à quel titre le fichier est associé**, sa taille et sa date d’envoi.
- Un fichier appartient à un seul compte. Personne d’autre n’y a accès, même si la playlist est publique.
- Partager une playlist, c’est partager des liens YouTube, rien d’autre : la page montrée aux autres, connectés ou non, n’indique même pas qu’un fichier existe. Seul le propriétaire connecté le voit et peut le lire.

## Envoi d’un fichier

```mermaid
sequenceDiagram
    actor U as Utilisateur
    participant O as bin/jb
    participant S as api.php

    U->>O: login
    O->>S: adresse e-mail, mot de passe
    S-->>O: jeton
    U->>O: list
    O->>S: tracks
    S-->>O: titres et état
    U->>O: upload 318 chanson.mp3
    Note over O: vérifie le format,<br/>chiffre avec la clé du compte
    O->>S: fichier chiffré, titre 318
    Note over S: vérifie le titre, la taille<br/>et le quota
    S-->>O: enregistré
```

```mermaid
stateDiagram-v2
    state "pending (demandé)" as pending
    state "ready (fichier reçu)" as ready
    [*] --> pending: coché sur le site
    [*] --> ready: upload
    pending --> ready: upload
    ready --> ready: upload --replace
    pending --> [*]: décoché
    ready --> pending: rm, reset
```

Le site écrit le fichier sur le disque au fur et à mesure : un envoi de 50 Mo n’occupe que 2 Mo de mémoire dans PHP. Le serveur de développement (`make run`) fait exception : il garde toute la requête en mémoire.

Un titre retiré de toutes les playlists du compte est oublié. Son fichier est supprimé lors d’un appel suivant, au plus tôt une heure après son envoi : il n’y a pas de tâche cron à prévoir.

## Chiffrement

```mermaid
flowchart LR
    secret["Secret de l’utilisateur<br/>32 octets, sur son ordinateur"] -->|"HKDF + numéro du compte"| cle["Clé du compte<br/>AES-256"]
    cle -->|AES-GCM| fichier["Fichier chiffré<br/>sur le site"]
    publique["Clé publique du téléphone<br/>RSA-OAEP 3072"] --> enveloppe["Clé du compte,<br/>chiffrée pour le téléphone"]
    cle --> enveloppe
    enveloppe -->|clé privée du téléphone| lecture["Lecture dans le navigateur"]
    fichier --> lecture
```

- Le mot de passe n’intervient pas : le changer ne touche à aucun fichier, mais déconnecte `bin/jb`.
- « Téléphone » désigne ici tout navigateur, aussi celui d’un ordinateur.
- Un nouveau navigateur est autorisé depuis l’ordinateur, avec `jb pair` ou `jb devices`.
- Chaque fichier est lié à son titre : abîmé ou échangé avec un autre, il est refusé.

Ce que cela ne protège pas : qui contrôle le site pendant qu’il tourne peut modifier le JavaScript envoyé au téléphone, ou proposer un faux téléphone à autoriser.

## Lecture dans le navigateur

```mermaid
sequenceDiagram
    actor U as Propriétaire
    participant N as Navigateur
    participant S as Site
    participant O as bin/jb

    N->>S: tr_offline.php : clé publique
    S-->>N: id, en attente
    N-->>U: « jb devices <id> »
    U->>O: jb devices <id>
    O->>S: clé du compte, chiffrée pour ce navigateur
    N->>S: tr_offline.php : ma clé ?
    S-->>N: clé du compte chiffrée
    N->>S: audio.php?id=…
    S-->>N: fichier chiffré
    Note over N: déchiffre en mémoire, puis lit
```

Le schéma montre `jb devices`. **`jb pair` est plus simple** : il affiche un QR code et un lien vers `pair.php`, qui contient la clé du compte. Le navigateur la chiffre pour lui-même et la dépose sur le site, comme l’aurait fait l’outil, puis l’oublie.

- La clé est après le `#` du lien : elle n’est pas envoyée au site, et la page l’efface de la barre d’adresse. Si l’utilisateur n’est pas connecté, elle attend dans `sessionStorage`, propre à l’onglet, et en est retirée au retour.
- Ce lien n’expire pas et ouvre tous les fichiers du compte : il se garde comme un mot de passe. Il faut aussi être connecté au compte pour télécharger les fichiers.
- Au moment de l’import, un site piraté pourrait voler la clé. `jb devices` évite ce risque.

**« Ouvrir mes fichiers avec mon mot de passe »**, case décochée par défaut de `pair.php`, évite de recommencer sur chaque navigateur. Le site garde alors la clé du compte chiffrée avec le mot de passe (PBKDF2, 600 000 tours, puis AES-GCM), dans `users.audio_password_key`.

- À la connexion, `assets/password.js` tire du mot de passe une clé non extractible et la garde dans IndexedDB. La première playlist ouverte s’en sert pour autoriser le navigateur, puis l’efface. Le mot de passe n’est jamais gardé.
- L’utilisateur change son mot de passe : son navigateur rechiffre la clé. L’administration ou `bin/admin` le remplace, ou `jb reset` : la copie est effacée, il faut refaire `jb pair`. Les navigateurs déjà autorisés le restent, sauf après `jb reset`.
- Un navigateur déjà connecté ne connaît pas le mot de passe : il faut s’y déconnecter puis s’y reconnecter, ou utiliser `jb pair`.
- **La protection baisse** : une base volée suffit à qui devine le mot de passe, et le site, qui reçoit celui-ci à chaque connexion, pourrait ouvrir la clé s’il était piraté.

- Un titre qui a un fichier est lu depuis ce fichier, sans ouvrir YouTube. La case « Lire mes fichiers audio plutôt que YouTube » des réglages, cochée par défaut, permet de revenir à YouTube.
- **YouTube prend le relais** tant que le navigateur n’est pas autorisé, ou si un fichier ne peut pas être lu. Un message dit pourquoi.
- Le navigateur s’enregistre en ouvrant une playlist qui a au moins un fichier. Jamais autorisé, il est oublié après 30 jours.
- Il garde sa clé privée, non extractible, dans IndexedDB, à part pour chaque compte. La clé du compte n’est pas gardée : après une déconnexion, plus rien n’est lisible.
- **Les fichiers déjà lus sont gardés, chiffrés, dans la Cache API** (`audio-1|…`, un cache par compte) : ils ne sont pas téléchargés de nouveau. Une ligne sous le lecteur donne leur nombre et leur place, avec un bouton « Vider » ; un point marque les titres gardés. Les réglages montrent la même chose, même si la lecture de ces fichiers est désactivée. Les fichiers supprimés ou remplacés sur le site en sont retirés à l’ouverture d’une playlist. Si la place manque, les plus anciens partent d’abord. Le navigateur peut aussi les effacer de lui-même.
- Pendant la lecture, le fichier du titre suivant est téléchargé en avance, sauf si le navigateur économise les données. En aléatoire, ce titre est donc tiré au sort dès le début du précédent.
- Ce cache n’est pas encore une lecture hors connexion : la page et la clé viennent toujours du site.
- Après `jb reset`, chaque navigateur est à autoriser de nouveau, avec le même id.
- **HTTPS obligatoire**, sauf sur `localhost` : sans lui, le navigateur n’a pas WebCrypto. L’adresse `http://…` donnée par `make run` au téléphone lit donc toujours YouTube.
- `audio.php` répond le même 404 pour un fichier absent, celui d’un autre compte, un visiteur ou une fonction fermée.

## Fichiers et tables

| Élément | Rôle |
| --- | --- |
| `api.php` | API de l’outil. Voir la [spécification](api.md) |
| `audio_files.php` | Titres, quota et dossier des fichiers chiffrés |
| `bin/jb`, `cli/` | L’outil, en Node et sans dépendance |
| `audio.php` | Envoie un fichier chiffré à son propriétaire |
| `tr_offline.php` | Enregistre un navigateur et lui remet sa clé ; marque les titres à télécharger |
| `pair.php`, `assets/pair.js` | Autorise un navigateur avec le lien de `jb pair` |
| `assets/device.js` | Réglages : autorisation et cache de ce navigateur |
| `assets/password.js` | Connexion et changement de mot de passe, quand il ouvre les fichiers |
| `cli/qr.mjs` | QR code dans le terminal |
| `assets/storage.js` | Clés du navigateur, téléchargement et déchiffrement ; le lecteur est dans `assets/app.js` |
| `assets/jbx.js` | Chiffrement et déchiffrement, commun à l’outil et au téléphone |
| `audio_files` (table) | Un titre par compte : état, taille |
| `audio_devices` (table) | Un téléphone par ligne : clé publique, et clé du compte chiffrée pour lui |
| `api_tokens` (table) | Ordinateurs connectés : empreinte du jeton, expiration |
| `users.offline_audio` | Autorisation du compte |
| `users.audio_key_id` | Empreinte du secret de l’utilisateur |
| `users.audio_password_key` | Clé du compte chiffrée avec le mot de passe, si l’utilisateur l’a choisi |

## Ouvrir la fonction

Elle est fermée par défaut, pour le site et pour chaque compte.

1. Dans `config.php`, mets `OFFLINE_AUDIO` à `'1'` et, si besoin, `AUDIO_QUOTA_MB`.
2. Règle PHP pour accepter 52 Mo par envoi : `post_max_size`, et `LimitRequestBody` ou l’équivalent du serveur web. `make run` le fait déjà.
3. Autorise chaque compte : bouton « Autoriser l’audio » de la console web, ou `bin/admin audio:allow alice@example.com`. « Interdire l’audio » ou `audio:deny` retire ce droit et garde les fichiers.

## Utiliser l’outil

Il faut Node 24 et une copie du dépôt. Le nom `jb` est aussi celui de Jupyter Book et de jsonnet-bundler : si tu les utilises, garde le chemin `bin/jb`.

```bash
bin/jb login https://jukebox.example.com alice@example.com
bin/jb status            # connexion et place utilisée
bin/jb ls                # playlists, avec leur numéro
bin/jb cd 2              # choisit une playlist, par son numéro ou un morceau de son nom
bin/jb ls                # ses titres, avec leur numéro
bin/jb ls --missing      # seulement ceux sans fichier
bin/jb ls --requested    # seulement ceux à télécharger, cochés sur le site
bin/jb upload 318 ~/Musique/chanson.mp3
bin/jb rm 318            # supprime le fichier du site, pour en envoyer un autre
bin/jb pair              # autorise un navigateur à lire tes fichiers
bin/jb ls --json         # toutes les commandes acceptent --json
bin/jb logout
```

Sur le site, une note de musique marque les titres qui ont un fichier, dans tes propres playlists seulement. Les autres ont une case « à télécharger » : voir [Utilisation](utilisation.md#marquer-les-titres-à-télécharger).

**Sauvegarde le secret** dont le chemin s’affiche au premier envoi. Sans lui, tous les titres sont à envoyer de nouveau, après `bin/jb reset`. Pour utiliser un second ordinateur, copie ce fichier au même endroit.
