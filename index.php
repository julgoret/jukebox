<?php

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/spotify.php';
require_once __DIR__ . '/audio_files.php';

$user = current_user();
$settings = user_settings($user);
$hash = isset($_GET['session']) && is_string($_GET['session']) ? trim($_GET['session']) : '';
$playlist = null;
$tracks = [];
$playlists = [];
$is_owner = false;
$audio_requests = []; // titres à télécharger par playlist, pour leur propriétaire : voir audio_requests()
$audio_files = null; // vidéo => id du fichier. null : rien à montrer, les fichiers ne regardent que leur propriétaire.

if ($hash !== '') {
    $playlist = load_playlist_or_exit($hash);
    $is_owner = is_playlist_owner($playlist, $user);
    $tracks = playlist_tracks((int) $playlist['id']);
    $audio_files = $is_owner ? audio_ready_files($user) : null;
    $audio_requests = $audio_files !== null ? audio_requests($user['id']) : [];
} elseif ($user) {
    $user_id = (int) $user['id'];
    $playlists = db_query('SELECT s.*, u.display_name AS owner_name, (s.fk_user = ?) AS is_owner, (SELECT COUNT(*) FROM playlist p WHERE p.fk_session = s.id) AS track_count FROM sessions s LEFT JOIN users u ON u.id = s.fk_user WHERE s.fk_user = ? OR s.`public` = 1 ORDER BY is_owner DESC, s.nom ASC', [$user_id, $user_id])->fetchAll();
    $audio_requests = is_audio_allowed($user) ? audio_requests($user_id) : [];
} else {
    $playlists = db_query('SELECT s.*, u.display_name AS owner_name, 0 AS is_owner, (SELECT COUNT(*) FROM playlist p WHERE p.fk_session = s.id) AS track_count FROM sessions s LEFT JOIN users u ON u.id = s.fk_user WHERE s.`public` = 1 ORDER BY s.nom ASC')->fetchAll();
}

/** Case « toute la playlist » ; assets/app.js l’enregistre et tient le compte à jour. */
function render_download_box($playlist, $requests)
{
    $request = $requests[(int) $playlist['id']] ?? null;
    if (!$request || !$request['missing']) {
        return; // rien à télécharger
    }
    $wanted = count($request['wanted']);
    ?>
    <div class="download-box">
      <label class="checkbox-label">
        <input type="checkbox" autocomplete="off" data-download="<?= e($playlist['hash']) ?>" data-wanted="<?= $wanted ?>" data-missing="<?= $request['missing'] ?>"<?= $wanted === $request['missing'] ? ' checked' : '' ?>>
        Télécharger toute la playlist
      </label>
      <span class="muted" aria-live="polite">À télécharger : <?= $wanted ?> sur <?= $request['missing'] ?></span>
    </div>
    <?php
}

render_header($playlist ? $playlist['nom'] : ($user ? 'Tes playlists' : 'Playlists publiques'), $user, $settings);
?>
<?php if ($playlist): ?>
  <div class="page-heading">
    <div>
      <a class="back-link" href="index.php">← Toutes les playlists</a>
      <h1><?= e($playlist['nom']) ?></h1>
      <p class="muted">Par <?= e($playlist['owner_name'] ?: 'Compte historique') ?> · <?= count($tracks) ?> titre<?= count($tracks) > 1 ? 's' : '' ?></p>
    </div>
    <span class="visibility <?= (int) $playlist['public'] === 1 ? 'visibility-public' : 'visibility-private' ?>"><?= (int) $playlist['public'] === 1 ? 'Publique' : 'Privée' ?></span>
  </div>

  <section class="player-section" aria-label="Lecteur vidéo">
    <?php if ($tracks): ?>
      <div class="player-frame"><div id="youtube-player"></div></div>
    <?php else: ?>
      <div class="player-frame player-empty">Ajoute une vidéo pour lancer la lecture.</div>
    <?php endif; ?>
    <div class="player-toolbar<?= $is_owner && (int) $playlist['public'] === 1 ? ' has-share' : '' ?>">
      <button id="play-toggle" class="button button-small" type="button" <?= $tracks ? '' : 'disabled' ?>>Lecture / pause</button>
      <button id="next-track" class="button button-secondary button-small" type="button" <?= $tracks ? '' : 'disabled' ?>>Vidéo suivante</button>
      <div class="mode-switch" role="group" aria-label="Mode de lecture">
        <button class="mode-button active" type="button" data-mode="sequential" aria-pressed="true" <?= $tracks ? '' : 'disabled' ?>>Dans l’ordre</button>
        <button class="mode-button" type="button" data-mode="random" aria-pressed="false" <?= $tracks ? '' : 'disabled' ?>>Aléatoire</button>
      </div>
      <?php if ($is_owner): ?>
        <button id="discovery-toggle" class="button button-secondary button-small" type="button" aria-label="Ajouter / rechercher" title="Ajouter / rechercher" aria-expanded="false" aria-controls="discovery-panel">
          <svg class="button-icon" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="M8 3v10M3 8h10" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
          <span>Ajouter</span>
        </button>
        <?php if ((int) $playlist['public'] === 1): ?>
          <button id="copy-share" class="button button-secondary button-small share-button" type="button" data-hash="<?= e($hash) ?>">
            <svg class="button-icon" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><circle cx="12" cy="3" r="2" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="4" cy="8" r="2" fill="none" stroke="currentColor" stroke-width="1.5"/><circle cx="12" cy="13" r="2" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="m5.8 7.1 4.4-3.2M5.8 8.9l4.4 3.2" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>
            <span class="share-button-label">Partager</span>
          </button>
        <?php endif; ?>
        <div class="management-actions">
          <form method="post" action="tr_visibility.php">
            <?= csrf_field() ?>
            <input type="hidden" name="session" value="<?= e($hash) ?>">
            <input type="hidden" name="public" value="<?= (int) $playlist['public'] === 1 ? '0' : '1' ?>">
            <button class="button button-secondary button-small" type="submit"><?= (int) $playlist['public'] === 1 ? 'Rendre privée' : 'Rendre publique' ?></button>
          </form>
          <form method="post" action="tr_del_session.php" data-confirm="Supprimer définitivement cette playlist et toutes ses vidéos ?">
            <?= csrf_field() ?>
            <input type="hidden" name="session" value="<?= e($hash) ?>">
            <button class="button button-danger button-small" type="submit" aria-label="Supprimer la playlist" title="Supprimer la playlist">Supprimer</button>
          </form>
        </div>
      <?php endif; ?>
    </div>
    <p id="now-playing" class="now-playing" aria-live="polite"><?= $tracks ? ($settings['autoplay'] === 'on' ? 'Lecture automatique si ton navigateur l’autorise.' : 'Appuie sur Lecture / pause pour commencer.') : 'La playlist est vide.' ?></p>
  </section>

  <?php if ($is_owner): ?>
    <section id="discovery-panel" class="discovery-panel" aria-label="Ajouter et rechercher des vidéos" hidden>
    <section class="add-track-compact" aria-label="Ajouter une vidéo YouTube par URL">
      <form class="add-track-form" method="post" action="play_tr.php">
        <?= csrf_field() ?>
        <input type="hidden" name="session" value="<?= e($hash) ?>">
        <label class="sr-only" for="youtube-url">Ajouter une vidéo YouTube</label>
        <input id="youtube-url" type="text" name="url" placeholder="Ajouter une vidéo YouTube (URL)…" required>
        <button class="button button-small" type="submit">Ajouter</button>
      </form>
    </section>

    <section class="youtube-discovery" aria-labelledby="spotify-import-title">
      <h2 id="spotify-import-title">Importer une playlist Spotify</h2>
      <form id="spotify-import-form" class="add-track-form" method="post" action="spotify_import.php">
        <?= csrf_field() ?>
        <input type="hidden" name="session" value="<?= e($hash) ?>">
        <label class="sr-only" for="spotify-url">Lien de la playlist Spotify</label>
        <input id="spotify-url" type="text" name="url" placeholder="https://open.spotify.com/playlist/…" autocomplete="off" required>
        <button id="spotify-import-submit" class="button button-small" type="submit">Importer</button>
      </form>
      <p id="spotify-import-status" class="muted" aria-live="polite"></p>
      <button id="spotify-import-resume" class="button button-small" type="button" hidden>Réessayer</button>
      <a id="spotify-import-reload" class="button button-small" href="index.php?session=<?= e(rawurlencode($hash)) ?>" hidden>Afficher la playlist à jour</a>
    </section>

    <section class="youtube-discovery" aria-labelledby="youtube-discovery-title">
      <h2 id="youtube-discovery-title">Rechercher sur YouTube</h2>
      <form id="youtube-search-form" class="add-track-form youtube-search-form" method="post" action="youtube_search.php">
        <?= csrf_field() ?>
        <input type="hidden" name="session" value="<?= e($hash) ?>">
        <label class="sr-only" for="youtube-search-query">Rechercher un titre ou un artiste sur YouTube</label>
        <input id="youtube-search-query" type="search" name="q" minlength="2" maxlength="100" placeholder="Titre, artiste, mots-clés…" autocomplete="off" required>
        <button id="youtube-search-submit" class="button button-small" type="submit">Rechercher</button>
      </form>
      <p id="spotify-search-target" class="muted" hidden>
        Pour remplacer « <span></span> ».
        <button class="button button-quiet button-small" type="button">Annuler</button>
      </p>
      <p id="youtube-search-status" class="muted" aria-live="polite"></p>
      <form id="youtube-bulk-form" class="youtube-bulk" method="post" action="play_tr.php" hidden>
        <?= csrf_field() ?>
        <input type="hidden" name="session" value="<?= e($hash) ?>">
        <input type="hidden" name="spotify_track" value="">
        <label class="checkbox-label"><input id="youtube-bulk-all" type="checkbox"> Tout cocher</label>
        <button id="youtube-bulk-submit" class="button button-small" type="submit" disabled>Ajouter la sélection</button>
      </form>
      <div id="youtube-search-results" class="youtube-search-results"></div>
      <section id="direct-player" class="direct-player" aria-label="Lecture directe" hidden>
        <div class="direct-player-heading">
          <h2 id="direct-player-title" class="title-scroll" data-full-title="" title=""><span class="title-scroll-text"></span></h2>
          <button id="direct-player-close" class="button button-small button-quiet" type="button">Fermer</button>
        </div>
        <div class="player-frame">
          <iframe id="direct-player-frame" title="Lecture directe YouTube" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
        </div>
      </section>
    </section>
    </section>

  <?php endif; ?>

  <section class="tracks-section">
    <div class="tracks-tools">
      <div class="section-heading">
        <h2>Rechercher</h2>
      </div>
      <?php if ($tracks): ?>
        <div class="track-search">
          <label class="sr-only" for="track-search-input">Rechercher dans cette playlist</label>
          <div class="track-search-controls">
            <input type="search" id="track-search-input" placeholder="Titre ou artiste…" autocomplete="off" role="combobox" aria-autocomplete="list" aria-haspopup="listbox" aria-expanded="false" aria-controls="track-search-results">
            <button type="button" id="track-search-clear" class="button button-quiet">Effacer</button>
            <div id="track-search-results" class="track-search-results" role="listbox" hidden></div>
          </div>
          <p id="track-search-count" class="muted" aria-live="polite"></p>
        </div>
      <?php endif; ?>
    </div>
    <?php render_download_box($playlist, $audio_requests); ?>
    <p id="reorder-status" class="muted" aria-live="polite"></p>
    <?php if ($tracks): ?>
      <ol id="track-list" class="track-list">
        <?php foreach ($tracks as $index => $track): ?>
          <li class="track-item" data-id="<?= (int) $track['id'] ?>">
            <?php if ($is_owner): ?>
              <div class="reorder-controls">
                <span class="drag-handle" title="Glisser pour réordonner" aria-hidden="true">↕</span>
                <div class="move-buttons">
                  <button class="move-track" type="button" data-direction="up" aria-label="Monter <?= e($track['title']) ?>" title="Monter">↑</button>
                  <button class="move-track" type="button" data-direction="down" aria-label="Descendre <?= e($track['title']) ?>" title="Descendre">↓</button>
                </div>
              </div>
            <?php endif; ?>
            <span class="track-position"><?= $index + 1 ?></span>
            <button class="track-play" type="button" data-track-id="<?= (int) $track['id'] ?>" aria-label="Lire <?= e($track['title']) ?>">
              <span class="track-title title-scroll" title="<?= e($track['title']) ?>" data-full-title="<?= e($track['title']) ?>"><span class="title-scroll-text"><?= e(truncate_text($track['title'], 40)) ?></span></span>
              <span class="track-duration"><?= e(format_duration($track['duree'])) ?></span>
            </button>
            <?php if ($audio_files !== null): ?>
              <span class="track-audio">
                <?php if (isset($audio_files[(string) $track['yt_code']])): ?>
                  <svg width="16" height="16" viewBox="0 0 16 16" role="img" aria-label="Fichier audio présent"><title>Fichier audio présent</title><path d="M6 12V3l7-1.5v9" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><circle cx="4.25" cy="12" r="1.9" fill="currentColor"/><circle cx="11.25" cy="10.5" r="1.9" fill="currentColor"/></svg>
                <?php elseif (is_video_code($track['yt_code'])): ?>
                  <label title="À télécharger"><input type="checkbox" autocomplete="off" data-download-track="<?= (int) $track['id'] ?>" aria-label="Télécharger <?= e($track['title']) ?>"<?= in_array((int) $track['id'], $audio_requests[(int) $playlist['id']]['wanted'] ?? [], true) ? ' checked' : '' ?>></label>
                <?php endif; ?>
              </span>
            <?php endif; ?>
            <?php if ($is_owner): ?>
              <form method="post" action="tr_del_playlist.php" data-confirm="Supprimer cette vidéo de la playlist ?">
                <?= csrf_field() ?>
                <input type="hidden" name="session" value="<?= e($hash) ?>">
                <input type="hidden" name="id" value="<?= (int) $track['id'] ?>">
                <button class="button button-quiet delete-button" type="submit">Supprimer</button>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
    <?php else: ?>
      <div class="empty-state">Cette playlist ne contient encore aucune vidéo.</div>
    <?php endif; ?>
  </section>

  <?php
  $spotify_pending = $is_owner ? spotify_pending_count((int) $playlist['id']) : 0;
  $spotify_missing = $is_owner ? spotify_stored_tracks((int) $playlist['id'], 'missing') : [];
  ?>
  <?php if ($spotify_pending || $spotify_missing): ?>
    <section id="spotify-missing" class="panel spotify-missing" aria-labelledby="spotify-missing-title">
      <h2 id="spotify-missing-title">Import Spotify</h2>
      <?php if ($spotify_pending): ?>
        <p>Import interrompu : <?= $spotify_pending ?> titre<?= $spotify_pending > 1 ? 's' : '' ?> à chercher.</p>
      <?php endif; ?>
      <?php if ($spotify_missing): ?>
        <p class="muted"><?= count($spotify_missing) ?> titre<?= count($spotify_missing) > 1 ? 's' : '' ?> sans vidéo sur YouTube. Réessaie plus tard, ou choisis une vidéo toi-même.</p>
      <?php endif; ?>
      <div class="spotify-missing-actions">
        <button id="spotify-missing-resume" class="button button-small" type="button" data-pending="<?= $spotify_pending ?>"<?= $spotify_pending ? '' : ' hidden' ?>>Reprendre l’import</button>
        <?php if ($spotify_missing): ?><button class="button button-secondary button-small" type="button" data-spotify="retry">Réessayer les introuvables</button><?php endif; ?>
        <button class="button button-quiet button-small" type="button" data-spotify="forget-all">Tout retirer</button>
      </div>
      <p id="spotify-missing-status" class="muted" aria-live="polite"></p>
      <a id="spotify-missing-reload" class="button button-small" href="index.php?session=<?= e(rawurlencode($hash)) ?>" hidden>Afficher la playlist à jour</a>
      <ul>
        <?php foreach ($spotify_missing as $track): ?>
          <li data-id="<?= $track['id'] ?>" data-query="<?= e($track['artists'][0] . ' - ' . $track['title']) ?>">
            <span><?= e(spotify_track_label($track)) ?></span>
            <button class="button button-secondary button-small" type="button" data-spotify="search">Chercher</button>
            <button class="button button-quiet button-small" type="button" data-spotify="forget" aria-label="Retirer <?= e(spotify_track_label($track)) ?>">Retirer</button>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <?php
  // Fichiers à lire à la place de YouTube. Absent de la page si rien n’est à lire.
  $playable = $audio_files && user_settings($user)['audio_source'] === 'storage' ? $audio_files : [];
  $has_playable = false;
  $client_tracks = array_map(function ($track) use ($playable, &$has_playable) {
      $code = (string) $track['yt_code'];
      $has_playable = $has_playable || isset($playable[$code]);
      return (isset($playable[$code]) ? ['audio' => $playable[$code]] : []) + [
          'id' => (int) $track['id'],
          'title' => (string) $track['title'],
          'videoId' => (string) $track['yt_code'],
          'duration' => (int) $track['duree'],
      ];
  }, $tracks);
  ?>
  <script>
    window.JUKEBOX = <?= json_encode([
        'playlistHash' => $hash,
        'playlistName' => (string) $playlist['nom'],
        'ownerName' => (string) ($playlist['owner_name'] ?: 'Jukebox'),
        'tracks' => $client_tracks,
        'isOwner' => $is_owner,
        'csrf' => $is_owner ? csrf_token() : '',
        'reorderUrl' => 'tr_reorder.php',
    ] + ($has_playable ? ['storage' => ['module' => asset('assets/storage.js'), 'account' => (int) $user['id']]] : []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  </script>
<?php else: ?>
  <pre class="ascii-banner" aria-hidden="true">     _ _   _ _  _______ ____   _____  __
    | | | | | |/ / ____| __ ) / _ \ \/ /
 _  | | | | | ' /|  _| |  _ \| | | \  /
| |_| | |_| | . \| |___| |_) | |_| /  \
 \___/ \___/|_|\_\_____|____/ \___/_/\_\</pre>
  <?php if (!$user): ?>
    <section class="hero">
      <p class="eyebrow">Ton jukebox YouTube</p>
      <h1>Écoute les playlists publiques.</h1>
      <p>Connecte-toi pour créer tes propres playlists et gérer leur visibilité.</p>
      <?php if (is_registration_open()): ?>
        <a class="button" href="register.php">Créer gratuitement un compte</a>
      <?php else: ?>
        <a class="button" href="login.php">Se connecter</a>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <section class="playlist-section">
    <div class="section-heading"><h2><?= $user ? 'Playlists accessibles' : 'Playlists publiques' ?></h2></div>
    <?php if ($playlists): ?>
      <div class="playlist-grid">
        <?php foreach ($playlists as $item): ?>
          <article class="playlist-card">
            <span class="visibility <?= (int) $item['public'] === 1 ? 'visibility-public' : 'visibility-private' ?>"><?= (int) $item['public'] === 1 ? 'Publique' : 'Privée' ?></span>
            <h3><a href="index.php?session=<?= e(rawurlencode($item['hash'])) ?>"><?= e($item['nom']) ?></a></h3>
            <p class="muted">Par <?= e($item['owner_name'] ?: 'Compte historique') ?> · <?= (int) $item['track_count'] ?> titre<?= (int) $item['track_count'] > 1 ? 's' : '' ?></p>
            <?php render_download_box($item, $audio_requests); ?>
            <a class="card-link" href="index.php?session=<?= e(rawurlencode($item['hash'])) ?>">Ouvrir la playlist →</a>
          </article>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="empty-state"><?= $user ? 'Crée ta première playlist avec le bouton + du header.' : 'Aucune playlist publique pour le moment.' ?></div>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php render_footer(); ?>
