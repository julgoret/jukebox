# Utilisation

- Une playlist **privée** n’est visible que par son propriétaire connecté.
- Une playlist **publique** est visible par tous ; son propriétaire peut copier son lien avec le bouton « Partager » sous le lecteur.
- Pour créer une playlist, le propriétaire utilise « + Nouvelle playlist » dans le header.
- Le bouton « Ajouter », placé après les modes de lecture, affiche ou masque les formulaires d’ajout par URL et de recherche YouTube. Pour une playlist publique, « Partager » copie son lien. Les actions de visibilité et de suppression se trouvent dans la même barre sous le lecteur. Masquer la recherche arrête aussi la lecture directe.
- Le propriétaire ajoute une URL YouTube classique, courte, `shorts`, `live` ou `embed`.
- Pour découvrir un titre, le propriétaire saisit du texte dans « Rechercher sur YouTube » puis valide avec Entrée ou le bouton. Chaque carte propose « Lire » pour une lecture directe sans modifier la playlist, ou « Ajouter » pour l’ajouter en haut de la playlist. Pour en ajouter plusieurs d’un coup, coche leurs vignettes (ou « Tout cocher ») puis « Ajouter la sélection ». Le bouton « Fermer » arrête la lecture directe.
- Pour importer une playlist Spotify publique, le propriétaire colle son lien dans « Importer une playlist Spotify », dans le même panneau, et garde la page ouverte jusqu’à la fin. Voir [Import Spotify](spotify.md).
- Le mode de lecture choisi est mémorisé localement pour chaque playlist.
- Pour rechercher, saisis un titre ou une partie du titre : la liste est filtrée et des suggestions apparaissent. Utilise les flèches et Entrée au clavier, ou clique une suggestion pour atteindre la piste.
- Pour réorganiser, utilise la poignée `↕` ou les boutons `↑` et `↓`. Une recherche active est effacée avant le déplacement afin de toujours enregistrer la liste complète.
- Les titres de plus de 40 caractères sont tronqués avec une ellipse ; le titre complet reste disponible dans l’info-bulle, les libellés accessibles et le lecteur. Sur les navigateurs avec JavaScript, un titre qui dépasse réellement son conteneur peut être balayé au survol ou au focus ; la distance est recalculée après redimensionnement et l’animation est désactivée avec `prefers-reduced-motion`.

## Marquer les titres à télécharger

Si l’audio hors connexion est ouvert pour ton compte, chaque titre sans fichier de tes playlists a une case « à télécharger ». « Télécharger toute la playlist », au-dessus des titres et sur l’accueil, les coche ou les décoche tous. Un titre ajouté ensuite à la playlist n’est pas coché.

Le site ne télécharge rien lui-même : il retient ces marques. `jb ls --requested` les liste. Quand un titre reçoit son fichier, la note de musique remplace la case. La marque vaut pour la vidéo : présente dans deux playlists, elle est cochée dans les deux.

## Thèmes et pilotage au clavier

« Réglages » propose les thèmes automatique (suit l’appareil), clair, sombre, synthwave et trois terminaux ASCII : vert, ambre et glace. Les préférences sont dans la table `user_settings` : elles suivent le compte d’un appareil à l’autre. Un visiteur a le thème automatique.

| Touche | Action |
| --- | --- |
| Espace | Lecture ou pause |
| `n` / `p` | Piste suivante ou précédente |
| `j` / `k`, puis Entrée | Parcourir la liste, puis lire |
| `r` | Aléatoire ou dans l’ordre |
| `/` | Chercher dans la playlist |
| `:` ou `?` | Ouvrir la console, avec l’aide pour `?` |

La console est ouverte d’office dans les thèmes terminal. `help` liste ses commandes : `ls`, `cd trip-hop`, `play 3`, `yt morcheeba`, `mk Ma playlist`, `theme amber`… `auto` bascule la lecture automatique, tandis que `auto on` et `auto off` la règlent explicitement. Tab complète, les flèches rappellent l’historique, Échap ferme. L’égaliseur du lecteur ASCII est décoratif : une page ne peut pas lire le son du lecteur YouTube.

## Installer l’application

Jukebox s’installe sur un téléphone ou un ordinateur, depuis le navigateur : voir [Installer l’application](application.md).

## Rester connecté

Coche « Rester connecté sur cet appareil » à la connexion, surtout dans l’application installée : sinon, il faut se reconnecter une fois la session terminée. L’appareil est reconnu pendant 90 jours, prolongés à chaque reconnexion automatique. « Déconnexion » l’oublie, et changer de mot de passe oublie tous les autres. Ne coche pas cette case sur un ordinateur partagé.

## Lecture en tâche de fond

Une page web ne peut pas garantir la continuation du son lorsque le navigateur passe en tâche de fond ou est fermé. Le système mobile peut suspendre ou terminer l’onglet, et le lecteur YouTube intégré peut interrompre la lecture. Chrome et Firefox peuvent continuer l’audio dans certains cas, mais ce comportement ne peut pas être forcé par le site.

L’application utilise la Media Session API en meilleur effort pour afficher le titre, la pochette et les commandes lecture/pause/précédent/suivant sur les navigateurs compatibles. Cette API ne maintient pas le navigateur en vie et ne force pas le lecteur YouTube à continuer en tâche de fond. Une lecture garantie nécessite une application native avec un service audio au premier plan, ou l’application YouTube officielle selon les fonctions et l’abonnement disponibles sur l’appareil.

## Liste des fonctionnalités

- Inscription et connexion par e-mail avec mot de passe haché.
- Playlists privées réservées à leur propriétaire.
- Playlists publiques visibles dans l’annuaire et partageables par lien.
- Lecture dans l’ordre de la playlist ou en mode aléatoire sans répétition immédiate.
- Lecture automatique de la piste initiale à l’ouverture d’une playlist si le réglage « Autoplay » est activé (par défaut) et si le navigateur l’autorise ; sinon, le bouton « Lecture / pause » reste disponible.
- Passage à la vidéo suivante piloté par l’API YouTube IFrame, sans rechargement de page.
- Métadonnées et commandes Media Session en meilleur effort sur les navigateurs compatibles.
- Recherche YouTube en texte brut avec cartes de résultats, lecture directe et ajout à la playlist.
- Import d’une playlist Spotify publique : chaque titre est retrouvé sur YouTube.
- Réorganisation par glisser-déposer ou avec les boutons Monter/Descendre, enregistrée en base avec restauration en cas d’échec.
- Recherche instantanée des pistes avec suggestions, filtrage insensible aux accents et navigation clavier.
- Titres visibles limités à 40 caractères, avec titre complet dans l’info-bulle et le lecteur.
- Contraintes anti-débordement sur mobile et balayage mesuré des titres trop longs au survol ou au focus, désactivé si le mouvement réduit est demandé.
- Interface responsive en CSS et JavaScript natifs, sans jQuery Mobile.
- Console d’administration web : comptes, rôles, ouverture ou fermeture des inscriptions.
- Préférences enregistrées dans le compte : thème, mode de lecture, autoplay activé par défaut, raccourcis clavier.
- Sept thèmes, dont trois en interface ASCII, et une console de commandes pour piloter le site au clavier.
- Connexion limitée à 5 échecs par compte et par IP, et 20 par IP, sur 15 minutes.
- Requêtes préparées, protection CSRF et contrôle de propriété sur chaque modification.
