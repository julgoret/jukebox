#!/usr/bin/env bash
# Déploie le dernier commit par SFTP. Ne touche ni à config.php ni à la base du serveur.
set -euo pipefail

usage() {
  cat <<'USAGE'
Usage : bin/deploy.sh [--dry [--json]] [<serveur> <répertoire>]
        bin/deploy.sh --list [--json]

  serveur      user@hote, un alias de ~/.ssh/config, ou sftp://user@hote:port
  répertoire   racine du site sur le serveur ; elle doit déjà exister

  Sans serveur ni répertoire, DEPLOY_SERVER et DEPLOY_DIR sont lus dans .env (dotenvx).
  DEPLOY_PASSWORD, s'il est défini, sert de mot de passe pour DEPLOY_SERVER uniquement.

  --list       liste les fichiers à déployer, sans connexion
  --dry        vérifie la connexion et le répertoire, puis liste les fichiers, sans rien écrire
  --json       sortie JSON, avec --list ou --dry

Exemple : bin/deploy.sh moi@exemple.com /var/www/jukebox
USAGE
}

fail_usage() {
  echo "$1" >&2
  usage >&2
  exit 2
}

mode=deploy
json=0
server=
directory=
count=0
for arg in "$@"; do
  case "$arg" in
    -h | --help) usage; exit 0 ;;
    --list | --dry)
      [ "$mode" = deploy ] || [ "$mode" = "${arg#--}" ] || fail_usage "--list et --dry ne vont pas ensemble."
      mode="${arg#--}" ;;
    --json) json=1 ;;
    -*) fail_usage "Option inconnue : $arg" ;;
    *)
      count=$((count + 1))
      case $count in 1) server="$arg" ;; 2) directory="$arg" ;; esac ;;
  esac
done

cd "$(dirname "$0")/.."

# Affiche la valeur de $1 : .env déchiffré par dotenvx, sinon l'environnement.
setting() {
  if [ -f .env ] && grep -qE "^(export )?$1=" .env; then
    # En cas d'échec, dotenvx affiche la valeur chiffrée : elle ne doit pas servir.
    # « cat » lui cache le terminal, où il dessinerait une animation.
    dotenvx get "$1" -f .env 2> >(cat >&2) || { echo "Lecture de $1 dans .env impossible : il faut dotenvx et .env.keys." >&2; return 1; }
  else
    printf '%s' "${!1:-}"
  fi
}

password=
if [ "$mode" != list ]; then
  env_server="$(setting DEPLOY_SERVER)"
  if [ $count -eq 0 ] && [ -n "$env_server" ]; then
    server="$env_server"
    directory="$(setting DEPLOY_DIR)"
    [ -n "$directory" ] || fail_usage "DEPLOY_DIR manque dans .env."
    count=2
  fi
  # Jamais envoyé à un autre serveur que celui auquel il appartient.
  if [ -n "$server" ] && [ "$server" = "$env_server" ]; then
    password="$(setting DEPLOY_PASSWORD)"
  fi
fi

if [ "$mode" = list ]; then
  [ $count -eq 0 ] || fail_usage "--list ne prend ni serveur ni répertoire."
elif [ $count -ne 2 ] || [ -z "$server" ] || [ -z "$directory" ]; then
  fail_usage "Il faut un serveur et un répertoire, en arguments ou dans .env."
fi
if [ $json -eq 1 ] && [ "$mode" = deploy ]; then
  fail_usage "--json s'utilise avec --list ou --dry."
fi
# Le répertoire est écrit entre guillemets dans les commandes sftp.
if [[ "$directory" == *[\"\\]* || "$directory" == *$'\n'* ]]; then
  echo "Le répertoire ne peut contenir ni guillemet, ni antislash, ni retour à la ligne." >&2
  exit 2
fi

commit="$(git rev-parse --short HEAD)"
if [ -n "$(git status --porcelain)" ]; then
  echo "Attention : les modifications non commitées ne seront pas déployées." >&2
fi

umask 022
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir "$work/site"

# Seulement les fichiers suivis par Git, donc jamais .env, config.php ni une base locale.
git archive HEAD -- . \
  ':(exclude)tests' ':(exclude)docs' ':(exclude)specs' ':(exclude).config' \
  ':(exclude)bin/setup' ':(exclude)bin/serve' ':(exclude)bin/router.php' ':(exclude)bin/deploy.sh' \
  ':(exclude).env.example' ':(exclude).gitignore' ':(exclude).tool-versions' \
  ':(exclude)Makefile' ':(exclude)justfile' ':(exclude)phpunit.xml' \
  ':(exclude)composer.json' ':(exclude)composer.lock' ':(exclude,glob)*.md' \
  | tar -x -C "$work/site"

(cd "$work/site" && find . -mindepth 1 -type d | sed 's|^\./||' | sort) > "$work/dirs"
# .htaccess d'abord, pour protéger le reste, puis les migrations, avant le code qui en dépend.
(cd "$work/site" && {
  echo .htaccess
  find database -type f | sort
  find . -type f ! -path './database/*' ! -path ./.htaccess | sed 's|^\./||' | sort
}) > "$work/files"

# ssh ne lit pas de mot de passe sur son entrée : il le demande à ce programme (OpenSSH 8.4+).
# Les autres questions, comme l'empreinte d'un nouveau serveur, restent posées au terminal.
auth=()
if [ -n "$password" ]; then
  cat > "$work/askpass" <<'ASKPASS'
#!/bin/sh
case "$1" in
  *fingerprint*) ;;
  *[Pp]assword*) printf '%s\n' "$DEPLOY_ASKPASS_VALUE"; exit 0 ;;
esac
{ printf '%s' "$1" > /dev/tty && read -r answer < /dev/tty; } 2> /dev/null || exit 1
printf '%s\n' "$answer"
ASKPASS
  chmod 700 "$work/askpass"
  # Une seule tentative, sans clé : trop d'échecs peuvent faire bloquer l'adresse.
  auth=(-o PubkeyAuthentication=no -o PreferredAuthentications=password,keyboard-interactive -o NumberOfPasswordPrompts=1)
fi

# Lance les commandes sftp du fichier $1.
# Les dossiers déjà présents font échouer mkdir : ces messages sont masqués.
# -b interdit la saisie d'un mot de passe ; BatchMode=no, placé avant, la rétablit.
run_sftp() (
  if [ -n "$password" ]; then
    export SSH_ASKPASS="$work/askpass" SSH_ASKPASS_REQUIRE=force DEPLOY_ASKPASS_VALUE="$password"
  fi
  sftp -o LogLevel=ERROR -o BatchMode=no ${auth[@]+"${auth[@]}"} -b "$1" -- "$server" > "$work/log" 2> >(grep --line-buffered -v '^remote mkdir ' >&2)
)

print_files() {
  if [ $json -eq 0 ]; then
    cat "$work/files"
    return
  fi
  php -r '
    [, $commit, $server, $directory] = $argv;
    $target = $server === "" ? [] : ["server" => $server, "directory" => $directory];
    $files = file("php://stdin", FILE_IGNORE_NEW_LINES);
    echo json_encode(["commit" => $commit] + $target + ["files" => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
  ' -- "$commit" "$server" "$directory" < "$work/files"
}

if [ "$mode" = list ]; then
  print_files
  exit 0
fi

if [ "$mode" = dry ]; then
  echo "cd \"$directory\"" > "$work/batch"
  if ! run_sftp "$work/batch"; then
    echo "Connexion impossible, ou répertoire introuvable : $directory" >&2
    exit 1
  fi
  echo "Essai à blanc : $(wc -l < "$work/files" | tr -d ' ') fichiers de $commit iraient vers $server, dossier $directory. Rien n'est écrit." >&2
  print_files
  exit 0
fi

# Tout est envoyé dans un dossier temporaire, puis mis en place par renommage : un envoi
# interrompu laisse le site intact. Un « - » en tête de ligne ignore l'échec de la commande.
staging=".deploy-$commit-$$"
{
  echo "cd \"$directory\""
  echo "put -r \"$work/site\" \"$staging\""
  while IFS= read -r path; do echo "-mkdir \"$path\""; done < "$work/dirs"
  while IFS= read -r path; do echo "rename \"$staging/$path\" \"$path\""; done < "$work/files"
  sort -r "$work/dirs" | while IFS= read -r path; do echo "rmdir \"$staging/$path\""; done
  echo "rmdir \"$staging\""
} > "$work/batch"

echo "Déploiement de $commit ($(wc -l < "$work/files" | tr -d ' ') fichiers) vers $server, dossier $directory…"
if ! run_sftp "$work/batch"; then
  echo "Échec du déploiement. Dernière commande : $(tail -n 1 "$work/log")" >&2
  echo "Le dossier $staging est peut-être resté sur le serveur : tu peux le supprimer." >&2
  exit 1
fi

echo "Déployé. Avec MariaDB, ouvre maintenant migrate.php s'il reste des migrations."
echo "Première installation : crée config.php sur le serveur, d'après config.example.php."
