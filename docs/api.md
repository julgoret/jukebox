# API des fichiers audio

Spécification de `api.php`, l’API qu’utilise `bin/jb`. Elle suffit pour réécrire cet outil dans un autre langage, sans lire son code : appels HTTP, chiffrement, comportement attendu et valeurs de test.

L’outil actuel (`cli/`, en Node) sert de référence. En cas de désaccord avec cette page, c’est un défaut à corriger.

## Principe

L’utilisateur choisit un fichier audio sur son ordinateur et l’associe à un titre de ses playlists. L’outil chiffre le fichier, puis l’envoie.

**L’outil n’envoie au site ni le nom du fichier, ni son origine, ni son secret.** Le site connaît seulement le titre associé, la taille du fichier chiffré et la date d’envoi. Toute autre implémentation doit respecter cette règle.

## Conventions HTTP

- Adresse : `{site}/api.php?action={action}`, où `{site}` peut contenir un dossier (`https://exemple.com/jukebox/`).
- **Toujours en `POST`**, même pour lire. Sinon : 405.
- HTTPS obligatoire. L’outil n’accepte `http` que pour `localhost`, `127.0.0.1` et `[::1]`.
- **Ne pas suivre les redirections** : elles pourraient emporter le mot de passe ou le jeton.
- Les paramètres indiqués « adresse » vont dans l’adresse. Ceux indiqués « corps » sont envoyés en `application/x-www-form-urlencoded`.
- Texte en UTF-8. Dates en secondes depuis le 1er janvier 1970, tailles en octets.

| En-tête | Contenu |
| --- | --- |
| `X-Jukebox-Token` | Jeton reçu au login. Obligatoire partout, sauf pour `login` |
| `X-Jukebox-Key-Id` | [Empreinte du secret](#secret-et-clés). Obligatoire pour `upload` et `device` |

### Réponses

| Code | Sens | Corps |
| --- | --- | --- |
| 200 | Réussi | JSON |
| 204 | Réussi, rien à renvoyer | Vide |
| 4xx, 507 | Refusé | Message en français, en `text/plain`, à montrer à l’utilisateur |
| 500, 503 | Panne, ou site en cours de mise à jour | Quelconque : afficher un message à soi |

Ces refus sont communs à toutes les actions :

| Code | Cause |
| --- | --- |
| 400 | Action inconnue ou paramètre mal formé |
| 401 | Jeton absent, expiré ou retiré : refaire un `login` |
| 403 | Audio hors connexion non activé pour ce compte. Ne concerne ni `login`, ni `logout` |
| 404 | Audio hors connexion fermé sur ce site |

Les messages peuvent contenir du texte venu d’ailleurs, comme les titres : retirer les caractères de contrôle avant de les afficher dans un terminal.

## Connexion

### `login`

| Paramètre | Où | Contenu |
| --- | --- | --- |
| `email` | corps | Adresse du compte |
| `password` | corps | Mot de passe. Ne jamais l’enregistrer |

```json
{"token": "3f9c…", "user_id": 42}
```

- `token` : 64 caractères hexadécimaux. À garder dans un fichier lisible par l’utilisateur seul (`0600`).
- `user_id` : entier, nécessaire au [calcul de la clé](#secret-et-clés). À garder avec le jeton.
- 401 : adresse ou mot de passe incorrect, ou compte désactivé. 429 : trop d’essais, attendre le nombre de secondes de l’en-tête `Retry-After`.

Le jeton expire 90 jours après sa dernière utilisation. Il est aussi retiré si le mot de passe change ou si le compte est désactivé. Chaque `login` crée un jeton, sans retirer ceux des autres ordinateurs.

### `logout`

Retire le jeton envoyé. Réponse 204. L’outil efface ensuite sa copie du jeton, même si le site ne répond pas, et **garde le secret**.

## Lecture

### `account`

```json
{"email": "alice@example.com", "key_id": "469f…", "used": 4194304, "quota": 1048576000}
```

- `key_id` : empreinte du secret déjà utilisé par ce compte, ou `null` si aucun fichier n’a été envoyé.
- `used` et `quota` : place occupée et place accordée.

### `tracks`

| Paramètre | Où | Contenu |
| --- | --- | --- |
| `all` | adresse | `1` : tous les titres des playlists. Absent ou `0` : seulement ceux demandés hors connexion |

```json
[
  {"id": 318, "playlist_id": 12, "playlist": "Route", "title": "The Sea", "yt_code": "kDF_OSyIFTU", "status": "pending", "size": 0}
]
```

- `id` : entier, désigne le titre dans une playlist. C’est lui que l’utilisateur donne à `upload` et à `rm`.
- `playlist_id` : entier, distingue deux playlists du même nom. Une playlist vide n’apparaît pas.
- `yt_code` : vidéo du titre. Peut être `null` ou mal formé pour un très vieux titre : un tel titre ne peut pas recevoir de fichier.
- `status` : `null` (pas demandé), `pending` (demandé, sans fichier) ou `ready` (fichier reçu).
- `size` : taille du fichier chiffré, 0 s’il n’y en a pas.

Les titres sont rangés par playlist, dans l’ordre de chacune. Deux playlists différentes peuvent avoir le même nom. Si une vidéo est dans plusieurs playlists, elle apparaît plusieurs fois, avec le même fichier et le même état.

## Envoi d’un fichier

### `upload`

| Paramètre | Où | Contenu |
| --- | --- | --- |
| `track` | adresse | `id` du titre |
| `code` | adresse | `yt_code` de ce titre |
| `id` | adresse | UUID **nouveau à chaque envoi**, tiré au hasard, en minuscules avec tirets |
| `replace` | adresse | `1` pour remplacer un fichier déjà associé |
| (corps) | corps brut | [Fichier chiffré](#format-du-fichier-chiffré), en `application/octet-stream`, avec `Content-Length` |

Réponse 204. Un titre qui n’avait pas été demandé peut aussi recevoir un fichier : il devient `ready`.

| Code | Cause |
| --- | --- |
| 400 | Identifiant mal formé, fichier incomplet ou non chiffré |
| 404 | Ce titre n’est pas dans les playlists du compte, ou `code` n’est pas le sien |
| 409 | Secret différent de celui du compte, titre qui a déjà un fichier (sans `replace`), ou `id` déjà utilisé |
| 413 | Fichier de plus de 51 Mo, ou limite de l’hébergeur dépassée |
| 507 | Quota du compte dépassé |

Un envoi coupé ne laisse rien et ne change pas l’état du titre : il suffit de recommencer, avec un nouvel `id`.

### Contrôles à faire avant l’envoi

Le site ne peut pas vérifier un contenu chiffré. C’est à l’outil de refuser :

- un fichier de plus de 50 Mo (52 428 800 octets) avant chiffrement ;
- un format que les téléphones ne lisent pas tous. Sont acceptés, d’après le contenu et non l’extension :

| Format | Début du fichier |
| --- | --- |
| M4A (AAC) | `ftyp` aux octets 4 à 7 |
| MP3 | `ID3`, ou un premier octet `FF` suivi d’un octet `b` tel que `b & E6 = E2` |

## Suppression d’un fichier : `delete`

| Paramètre | Où | Contenu |
| --- | --- | --- |
| `track` | adresse | `id` du titre |

Supprime le fichier du site et libère sa place. Le titre redevient `pending` et peut recevoir un nouveau fichier, sans `replace`. Si la vidéo est dans plusieurs playlists, son fichier disparaît de toutes. Le secret du compte ne change pas.

Réponse 204. 404 : ce titre n’est pas dans les playlists du compte, ou n’a pas de fichier.

## Téléphones

« Téléphone » désigne tout navigateur qui lit les fichiers. Chaque téléphone crée sa paire de clés et attend que l’utilisateur l’autorise depuis son ordinateur. **Ne jamais autoriser un téléphone sans demander** : le site pourrait en proposer un faux.

### `devices`

Téléphones du compte en attente d’autorisation :

```json
[{"id": "01a2d32c-1937-756e-a3a7-2ff34e1af4be", "public_key": "MIIBoj…", "created_at": 1798839212}]
```

`public_key` : clé publique RSA de 3072 bits, au format SPKI (DER) en base64. Refuser une clé d’une autre taille.

### `device`

| Paramètre | Où | Contenu |
| --- | --- | --- |
| `id` | adresse | Téléphone à autoriser |
| `wrapped_key` | corps | [Clé du compte](#secret-et-clés), chiffrée pour ce téléphone : 512 caractères en base64 |

`wrapped_key` est le résultat de RSA-OAEP sur les 32 octets de la clé du compte, avec SHA-256 pour l’empreinte **et** pour MGF1, sans étiquette.

Réponse 204. 404 : téléphone inconnu ou déjà autorisé. 409 : secret différent de celui du compte.

### Code d’autorisation

Un navigateur peut aussi recevoir la clé du compte directement de l’outil, puis s’autoriser lui-même. Le code fait 48 caractères, en base64url sans `=` :

```
base64url( clé du compte ‖ 4 premiers octets de SHA-256( "jukebox-pair|" ‖ user_id ‖ "|" ‖ clé du compte ) )
```

L’outil l’affiche dans un lien, `{site}/pair.php#{code}`, et en QR code. Il est après le `#`, que les navigateurs n’envoient pas au site : ne jamais le mettre ailleurs dans l’adresse. Il ouvre tous les fichiers du compte et n’expire pas.

## Secret perdu : `reset`

Supprime tous les fichiers du compte et oublie l’empreinte de son secret. Les titres redeviennent `pending`, les téléphones sont à autoriser de nouveau. Réponse 204. L’outil doit demander une confirmation.

## Secret et clés

**Secret** : 32 octets aléatoires, créés sur l’ordinateur au premier envoi, un par compte. Il ne quitte jamais l’ordinateur.

**Empreinte** (`X-Jukebox-Key-Id`), 64 caractères hexadécimaux en minuscules :

```
SHA-256( "jukebox-key-id|" ‖ secret )
```

**Clé du compte**, 32 octets :

```
HKDF-SHA-256( clé d’entrée = secret, sel = vide, info = "jukebox-account|" ‖ user_id, longueur = 32 )
```

`user_id` est écrit en décimal (`42`). Les textes sont en ASCII, `‖` désigne la mise bout à bout.

Le site retient la première empreinte reçue et refuse les autres (409). Avant de chiffrer, l’outil appelle donc `account` :

| `key_id` du site | Secret sur l’ordinateur | Que faire |
| --- | --- | --- |
| `null` | Absent | Le créer, et dire à l’utilisateur de le sauvegarder |
| `null` | Présent | L’utiliser |
| Identique à l’empreinte | Présent | L’utiliser |
| Différent, ou secret absent | | S’arrêter : copier le secret depuis l’autre ordinateur, ou `reset` |

Un fichier de secret illisible ne doit jamais être remplacé automatiquement.

## Format du fichier chiffré

| Octets | Contenu |
| --- | --- |
| 4 | `JBX1`, en ASCII |
| 12 | Vecteur d’initialisation, aléatoire, nouveau à chaque envoi |
| reste | Audio chiffré en AES-256-GCM avec la clé du compte |
| 16 derniers | Code d’authentification GCM |

Données authentifiées (AAD) : `JBX1|{id}|{yt_code}`, avec l’`id` et le `code` donnés à `upload`. Le fichier fait donc 32 octets de plus que l’audio.

## Valeurs de test

Les octets sont en hexadécimal.

| Entrée | Valeur |
| --- | --- |
| Secret | `000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f` |
| `user_id` | `42` |
| `id` | `0b9f7c1e-3a52-4d86-9c0e-5f2a7b81d3c4` |
| `yt_code` | `kDF_OSyIFTU` |
| Vecteur d’initialisation | `202122232425262728292a2b` |
| Audio | `49443304000000000000` |

| Résultat attendu | Valeur |
| --- | --- |
| Empreinte du secret | `469f165bd33d96f1b8b1011f5da300a403103c7a74a5c2385110474f8ba32866` |
| Code d’autorisation | `bqayrQDXGJyDu8kVCh_PKQOKNiZ3HH0ofiLS0B3_UwYFZ16z` |
| Clé du compte | `6ea6b2ad00d7189c83bbc9150a1fcf29038a3626771c7d287e22d2d01dff5306` |
| Fichier complet | `4a425831202122232425262728292a2be49bf98268e72f8feb734573506303e8fc1330c4bdec662a24ed` |

`node tests/cli/vectors.mjs` les recalcule, et `make test-cli` vérifie que cette page est à jour. Le résultat de RSA-OAEP change à chaque fois : pour le tester, chiffre puis déchiffre avec une paire de clés créée pour l’occasion.

## Commandes de l’outil

| Commande | Appels |
| --- | --- |
| `login <site> <e-mail> [--stdin]` | `login` |
| `logout` | `logout` |
| `status` | `account` |
| `list [--all]` | Ancienne commande, remplacée par `ls`, gardée pour les scripts. Titres demandés, ou tous. `tracks`, puis `account` pour la place utilisée |
| `ls [playlist] [--all] [--missing] [--requested]` | `tracks` avec `all=1` |
| `cd [playlist]` | `tracks` avec `all=1` ; aucun appel pour revenir à la racine |
| `rm <titre>...` | `tracks` avec `all=1`, puis `delete` pour chaque fichier |
| `upload <titre> <fichier> [--replace]` | `tracks` avec `all=1`, `account`, puis `upload` |
| `pair` | `account` seulement : la clé ne passe pas par l’API. Voir [Code d’autorisation](#code-dautorisation) |
| `devices` | `devices` |
| `devices <id>` | `devices`, `account`, puis `device` |
| `reset [--yes]` | `reset` |

- Le mot de passe est demandé sans être affiché, ou lu sur l’entrée standard avec `--stdin`. Jamais en argument : il resterait dans l’historique.
- `status` échoue (code 1) si l’ordinateur n’est pas connecté, si le jeton a expiré ou si le site refuse. `secret.state` vaut `ok`, `none` (pas encore créé), `missing` (absent, alors que le compte en utilise un) ou `different` (ce n’est pas celui du compte).
- `cd` retient la playlist choisie d’une commande à l’autre. `cd`, `cd /` et `cd ..` en sortent. Sans argument, `ls` montre cette playlist, ou la liste des playlists si aucune n’est choisie ; `ls /` montre toujours cette liste.
- `ls --all` montre les titres de toutes les playlists, même si l’une est choisie. `ls --missing` garde seulement ceux sans fichier, demandés ou non : dans la playlist donnée ou choisie, sinon dans toutes. `ls --requested` fait de même avec les titres demandés sans fichier (`pending`), cochés sur le site.
- `<playlist>` et `<titre>` sont un numéro ou un nom, sans tenir compte des majuscules ni des accents. Un nombre est toujours un numéro. Un nom de titre est cherché dans la playlist choisie seulement. Un nom entier l’emporte ; sinon un morceau suffit, s’il ne désigne qu’un élément. Si plusieurs correspondent, l’outil les montre et demande le numéro. `rm` refuse un morceau de nom.
- `rm` vérifie tous les titres avant la première suppression. Il ne demande pas de confirmation.
- `list` et `ls` affichent l’adresse YouTube de chaque titre : `https://www.youtube.com/watch?v={yt_code}`, ou `-` si `yt_code` est absent ou mal formé.
- Les questions posées à l’utilisateur vont sur la sortie d’erreur.

### Sortie JSON

Toutes les commandes acceptent `--json`. La sortie standard ne porte alors que le résultat. Les avertissements, comme la création du secret, vont sur la sortie d’erreur. Les erreurs y restent en texte, sans JSON sur la sortie standard : se fier au code de sortie.

Un *titre* est un élément de la réponse de `tracks`, avec en plus `url` : son adresse YouTube, ou `null`.

| Commande | Résultat |
| --- | --- |
| `login` | `{"site", "email", "user_id"}`, sans le jeton |
| `logout` | `{"site", "email"}` |
| `status` | `{"site", "email", "user_id", "used", "quota", "secret": {"state", "path"}}` |
| `list` | Liste de titres |
| `ls`, sur la liste des playlists | Liste de `{"id", "name", "ready", "requested", "total"}` : titres prêts, titres demandés sans fichier et nombre de titres |
| `ls`, dans une playlist, ou avec `--all`, `--missing` ou `--requested` | Liste de titres |
| `cd` | `{"id", "name"}` ; `id` vaut `null` à la racine |
| `upload` | Le titre, dans son nouvel état |
| `rm` | Liste des titres dont le fichier est supprimé, dans leur nouvel état |
| `pair` | `{"url", "code"}` |
| `devices` | Réponse de `devices` |
| `devices <id>` | Le téléphone autorisé |
| `reset` | `{"reset": true}` |

### Codes de sortie

0 réussi, 1 échec, 2 commande mal écrite : l’outil dit alors ce qui manque ou ce qui est inconnu. Les erreurs vont sur la sortie d’erreur.

### Fichiers locaux

Dans `$XDG_CONFIG_HOME/jukebox`, ou `~/.config/jukebox` par défaut. Dossier en `0700`, fichiers en `0600`. Une autre implémentation qui garde ces noms reprend la connexion et le secret existants.

| Fichier | Contenu |
| --- | --- |
| `login.json` | `{"site": "https://exemple.com/", "email": "…", "user_id": 42, "token": "…"}`. `site` finit par `/`. `playlist`, facultatif : numéro de la playlist choisie par `cd` |
| `secret-{site}-{user_id}` | Secret en hexadécimal, 64 caractères et un retour à la ligne |

Dans ce nom, `{site}` est l’adresse sans `https://`, où chaque suite de caractères autres que `A-Z a-z 0-9 _ . -` devient un seul `_` : `https://exemple.com/` et le compte 42 donnent `secret-exemple.com_-42`.
