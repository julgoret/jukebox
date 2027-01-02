# Déploiement par SFTP

`bin/deploy.sh` envoie le dernier commit sur le serveur. Il suffit d’un accès SFTP : rien à installer côté serveur. Sur ta machine, il faut Git et `sftp` (OpenSSH), plus PHP pour `--json` et [dotenvx](https://dotenvx.com) si tu utilises `.env`.

Pour un premier déploiement, lis d’abord [Installation en production](installation.md).

## Commandes

```bash
bin/deploy.sh --list                                      # fichiers à déployer, sans connexion
bin/deploy.sh --dry moi@exemple.com /var/www/jukebox      # vérifie l’accès, sans rien écrire
bin/deploy.sh moi@exemple.com /var/www/jukebox            # déploie
bin/deploy.sh                                             # déploie vers le serveur décrit dans .env
```

- **Serveur** : `user@hote`, un alias de `~/.ssh/config`, ou `sftp://user@hote:2222` pour un autre port.
- **Répertoire** : la racine du site. Il doit déjà exister.
- **`--json`** : sortie JSON, avec `--list` ou `--dry`.

`--dry` vérifie la connexion et le répertoire, mais pas les droits d’écriture.

## Configurer l’accès

### Par clé SSH

Si l’hébergeur l’accepte, préfère une clé SSH : il n’y a alors aucun mot de passe à saisir ni à stocker. Décris le serveur dans `~/.ssh/config` :

```
Host jukebox
    HostName exemple.com
    User moi
    Port 22
    IdentityFile ~/.ssh/id_ed25519
```

Puis : `bin/deploy.sh jukebox /var/www/jukebox`. Sans clé ni `.env`, `sftp` demande le mot de passe.

### Par mot de passe (OVH mutualisé)

Le serveur et le mot de passe se rangent dans `.env`, à la racine du projet, chiffré par dotenvx. Écris-y :

```bash
DEPLOY_SERVER='identifiant@ftp.clusterXXX.hosting.ovh.net'
DEPLOY_DIR='www'
DEPLOY_PASSWORD='mot de passe'
```

Puis chiffre le fichier, et contrôle l’accès :

```bash
dotenvx encrypt
bin/deploy.sh --dry
```

- **Garde les guillemets simples**, et passe par `dotenvx encrypt` plutôt que `dotenvx set` : sinon, un `$` dans le mot de passe est pris pour une variable.
- **OVH** : l’hôte et l’identifiant sont dans l’espace client, onglet « FTP - SSH ». SFTP doit y être activé. `DEPLOY_DIR` est relatif au dossier de connexion.
- **Clé de déchiffrement** : elle est dans `.env.keys`. Sans elle, `.env` est illisible. Git ignore les deux fichiers, et aucun n’est déployé.
- **Autre serveur** : le mot de passe n’est envoyé qu’à `DEPLOY_SERVER`, même si tu donnes un autre serveur en argument.
- **Première connexion** : `ssh` demande de confirmer l’empreinte du serveur.
- **Sans `.env`**, les mêmes variables sont lues dans l’environnement.

Il faut OpenSSH 8.4 ou plus récent.

## Déployer une mise à jour

1. Place-toi sur la branche à déployer, à jour : `git switch main && git pull`.
2. Lance `make test`.
3. Sauvegarde la base du serveur.
4. Contrôle avec `--dry`, puis déploie.
5. Avec MariaDB, ouvre `migrate.php` s’il y a de nouvelles migrations : d’ici là, le site répond 503, sauf avec `DB_AUTO_MIGRATE=1`. Avec SQLite, elles s’appliquent à la première visite. Voir [Migrations](migrations.md).

Au premier déploiement, crée aussi `config.php` sur le serveur, d’après `config.example.php` (voir [Configuration](configuration.md)).

## Ce qui est envoyé

Seuls les fichiers du dernier commit partent, sans les tests, la documentation ni les outils de développement. Les modifications non commitées sont ignorées, avec un avertissement.

`config.php` et la base du serveur ne sont jamais touchés.

La sélection se fait par exclusion : tout nouveau fichier commité part. S’il ne sert qu’au développement, ajoute-le aux exclusions de `git archive` dans `bin/deploy.sh`.

Un fichier supprimé du dépôt reste sur le serveur : supprime-le à la main.

## En cas d’échec

Les fichiers sont d’abord envoyés dans un dossier temporaire `.deploy-…`, puis mis en place un par un par renommage.

- **Pendant l’envoi** : le site reste intact. Supprime le dossier `.deploy-…` s’il est resté sur le serveur, puis relance.
- **Pendant la mise en place** : une partie des fichiers peut déjà être à jour. Corrige la cause, puis relance aussitôt.
- **Erreur sur `rename`** : le serveur refuse de remplacer un fichier par renommage. OpenSSH l’accepte, mais pas tous les hébergeurs ; le script ne peut alors pas mettre à jour un site existant.

Pour revenir en arrière, place-toi sur l’ancien commit (`git switch --detach <commit>`) et redéploie. Les migrations déjà appliquées ne sont pas annulées.
