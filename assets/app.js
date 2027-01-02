(function () {
  'use strict';

  const config = window.JUKEBOX || null;
  let tracks = config && Array.isArray(config.tracks) ? config.tracks.slice() : [];
  let currentIndex = -1;
  let drawnIndex = null; // en aléatoire : piste suivante déjà tirée, pour la préparer
  let player = null;
  let playerReady = false;
  let playWhenReady = false;
  let youtubeRequested = false;
  let mode = 'sequential';
  // Lecteur de la piste en cours : 'youtube', 'storage' (fichier de l’utilisateur), ou null si rien n’a été lancé.
  let source = null;
  const storage = {
    session: null, // voir openStorage() dans storage.js
    opening: null, // promesse : peut-on lire les fichiers ?
    audio: null,
    url: '',
    opened: false, // « opening » est terminée
    panel: null,
    loading: null, // AbortController du chargement en cours
    playWhenLoaded: false
  };
  let autoplay = document.documentElement.dataset.autoplay !== 'off';
  let startsYouTube = false; // ouverture de la page : YouTube démarre de lui-même
  let clearTrackSearch = function () {};
  let refreshTitleScrollers = function () {};
  let searchYoutubeFor = function () {};

  function setNowPlaying(message) {
    const element = document.getElementById('now-playing');
    if (element) {
      element.textContent = message;
    }
  }

  function updateMediaSession() {
    if (!config || !('mediaSession' in navigator)) {
      return;
    }
    const track = tracks[currentIndex];
    if (!track || !window.MediaMetadata) {
      navigator.mediaSession.metadata = null;
      navigator.mediaSession.playbackState = 'none';
      return;
    }
    navigator.mediaSession.metadata = new window.MediaMetadata({
      title: track.title,
      artist: config.ownerName || 'Jukebox',
      album: config.playlistName || 'Jukebox',
      artwork: [{
        src: 'https://i.ytimg.com/vi/' + encodeURIComponent(track.videoId) + '/hqdefault.jpg',
        sizes: '480x360',
        type: 'image/jpeg'
      }]
    });
  }

  function updateMediaPlaybackState(state) {
    if (!('mediaSession' in navigator)) {
      return;
    }
    const states = window.YT && window.YT.PlayerState ? window.YT.PlayerState : {};
    if (state === states.PLAYING) {
      navigator.mediaSession.playbackState = 'playing';
    } else if (state === states.PAUSED || state === states.CUED) {
      navigator.mediaSession.playbackState = 'paused';
    } else {
      navigator.mediaSession.playbackState = 'none';
    }
  }

  function setMediaAction(action, handler) {
    try {
      navigator.mediaSession.setActionHandler(action, handler);
    } catch (error) {
      return;
    }
  }

  function setupMediaSession() {
    if (!('mediaSession' in navigator)) {
      return;
    }
    setMediaAction('play', function () {
      if (tracks.length && !isPlaying()) {
        togglePlayback();
      }
    });
    setMediaAction('pause', pausePlayback);
    setMediaAction('previoustrack', function () {
      if (currentIndex > 0) {
        playIndex(currentIndex - 1, true);
      }
    });
    setMediaAction('nexttrack', playNext);
    setMediaAction('stop', function () {
      pausePlayback();
      if (source === 'storage') {
        storage.audio.currentTime = 0;
      } else if (playerReady && player) {
        if (player.seekTo) {
          player.seekTo(0, true);
        }
      }
    });
  }

  function randomIndex(except) {
    if (tracks.length <= 1) {
      return 0;
    }
    if (except < 0) {
      return Math.floor(Math.random() * tracks.length);
    }
    let index = except;
    while (index === except) {
      index = Math.floor(Math.random() * tracks.length);
    }
    return index;
  }

  /** Piste qui suivra, ou -1 à la fin de la playlist. */
  function nextIndex() {
    if (mode !== 'random') {
      return currentIndex < tracks.length - 1 ? currentIndex + 1 : -1;
    }
    if (drawnIndex === null || drawnIndex >= tracks.length) {
      drawnIndex = randomIndex(currentIndex);
    }
    return drawnIndex;
  }

  /** Télécharge en avance le fichier de la piste suivante, pendant la lecture seulement. */
  function prepareNext() {
    const isSaving = navigator.connection && navigator.connection.saveData;
    if (!storage.session || !storage.session.isReady() || isSaving || !isPlaying()) {
      return;
    }
    const next = tracks[nextIndex()];
    storage.session.prepare(next && next.audio ? next.audio : null);
  }

  function updateModeButtons() {
    document.querySelectorAll('[data-mode]').forEach(function (button) {
      const active = button.dataset.mode === mode;
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  function updateTrackUI() {
    const current = tracks[currentIndex];
    document.querySelectorAll('.track-item').forEach(function (item) {
      item.classList.toggle('active', Boolean(current && Number(item.dataset.id) === current.id));
    });
    if (current) {
      setNowPlaying('Sélection : ' + current.title);
    }
    updateMediaSession();
  }

  function updatePositions() {
    const list = document.getElementById('track-list');
    if (!list) {
      return;
    }
    const items = Array.from(list.children);
    items.forEach(function (item, index) {
      const position = item.querySelector('.track-position');
      if (position) {
        position.textContent = String(index + 1);
      }
      const up = item.querySelector('[data-direction="up"]');
      const down = item.querySelector('[data-direction="down"]');
      if (up) {
        up.disabled = index === 0;
      }
      if (down) {
        down.disabled = index === items.length - 1;
      }
    });
  }

  function reorderTracks(ids) {
    const byId = new Map(tracks.map(function (track) {
      return [Number(track.id), track];
    }));
    const reordered = ids.map(function (id) {
      return byId.get(Number(id));
    });
    if (reordered.length !== tracks.length || reordered.some(function (track) { return !track; })) {
      return;
    }
    const activeId = tracks[currentIndex] ? tracks[currentIndex].id : null;
    tracks = reordered;
    currentIndex = activeId === null ? 0 : tracks.findIndex(function (track) {
      return track.id === activeId;
    });
    drawnIndex = null;
    updatePositions();
    updateTrackUI();
    prepareNext();
  }

  function playIndex(index, autoplay) {
    if (index < 0 || index >= tracks.length) {
      return;
    }
    currentIndex = index;
    drawnIndex = null;
    const track = tracks[index];
    if (canUseStorage(track)) {
      playFromStorage(track, autoplay !== false);
    } else {
      playFromYouTube(track, autoplay);
    }
  }

  function playFromYouTube(track, autoplay) {
    leaveStorage();
    source = 'youtube';
    updateTrackUI();
    if (playerReady && player) {
      playWhenReady = false;
      if (autoplay === false) {
        player.cueVideoById(track.videoId);
      } else {
        player.loadVideoById(track.videoId);
      }
    } else {
      playWhenReady = autoplay !== false;
      loadYouTube();
    }
  }

  // --- Fichiers de l’utilisateur ---

  function canUseStorage(track) {
    if (!config.storage || !track.audio || !storage.opening) {
      return false;
    }
    if (!storage.opened || (storage.session && storage.session.isReady())) {
      return true;
    }
    // Peut-être autorisé depuis : vérifié sans retarder la lecture, pour la piste suivante.
    refreshStorage();
    return false;
  }

  /** Message sous le lecteur. parts : texte ou éléments qui le suivent ; il demande alors une action, et se voit mieux. */
  function setStorageNotice(message, parts) {
    let notice = document.getElementById('storage-notice');
    if (!notice) {
      notice = document.createElement('p');
      notice.id = 'storage-notice';
      notice.className = 'storage-notice';
      notice.setAttribute('role', 'status');
      document.getElementById('now-playing').after(notice);
    }
    notice.hidden = message === '';
    notice.textContent = message;
    notice.classList.toggle('storage-notice-action', Boolean(parts));
    notice.append(...(parts || []));
  }

  function showStorageState(ready) {
    if (ready) {
      setStorageNotice('');
      showCacheState();
    } else {
      const command = function (text) {
        const code = document.createElement('code');
        code.textContent = text;
        return code;
      };
      const link = document.createElement('a');
      link.href = 'pair.php';
      link.textContent = 'colle le code ici';
      setStorageNotice('YouTube remplace tes fichiers : ce navigateur n’est pas encore autorisé à les lire. Sur l’ordinateur où tu utilises jb, lance ', [
        command('bin/jb pair'), ', puis ouvre le lien affiché ou ', link, '. Autre moyen : ', command('bin/jb devices ' + storage.session.deviceId())
      ]);
    }
    return ready;
  }

  /** État du cache : une ligne sous le lecteur, et un point sur la note des titres gardés. */
  async function showCacheState() {
    const state = await storage.session.cacheState();
    let line = document.getElementById('storage-cache');
    if (!line) {
      line = document.createElement('p');
      line.id = 'storage-cache';
      line.className = 'storage-cache muted';
      const clear = document.createElement('button');
      clear.type = 'button';
      clear.className = 'button button-quiet button-small';
      clear.textContent = 'Vider';
      clear.addEventListener('click', function () {
        clear.disabled = true;
        storage.session.clearCache().catch(function () {}).then(showCacheState).then(function () { clear.disabled = false; });
      });
      line.append(document.createElement('span'), clear);
      document.getElementById('now-playing').after(line);
    }
    const files = new Set();
    const kept = new Set();
    tracks.forEach(function (track) {
      const isKept = Boolean(track.audio && state && state.has(track.audio));
      if (track.audio) {
        files.add(track.audio);
      }
      if (isKept) {
        kept.add(track.audio);
      }
      const mark = document.querySelector('.track-item[data-id="' + track.id + '"] .track-audio');
      if (mark && track.audio) {
        const label = isKept ? 'Fichier audio gardé dans ce navigateur' : 'Fichier audio présent';
        mark.classList.toggle('is-kept', isKept);
        mark.querySelector('svg').setAttribute('aria-label', label);
        mark.querySelector('title').textContent = label;
      }
    });
    const megabytes = function (size) { return (size / 1024 / 1024).toFixed(1).replace('.', ',') + ' Mo'; };
    line.firstChild.textContent = state
      ? 'Gardés dans ce navigateur : ' + kept.size + ' fichier' + (kept.size > 1 ? 's' : '') + ' sur ' + files.size + ' de cette playlist · ' + megabytes(state.size) + ' pour tout ton compte'
      : 'Ce navigateur ne garde pas les fichiers : ils sont téléchargés à chaque lecture.';
    line.lastChild.hidden = !state || state.size === 0;
  }

  /** Vérifie si ce navigateur vient d’être autorisé. */
  function refreshStorage() {
    if (!storage.session || storage.session.isReady()) {
      return;
    }
    storage.session.refresh().then(function (ready) {
      showStorageState(ready);
      if (ready) {
        setStorageNotice('Navigateur autorisé : tes fichiers sont lus à partir de la prochaine piste.');
      }
    }).catch(function () {
      return; // le message précédent reste juste
    });
  }

  /** Renvoie une promesse : ce navigateur peut-il lire les fichiers ? */
  async function openStorage() {
    try {
      if (!window.isSecureContext || !window.crypto || !window.crypto.subtle || !window.indexedDB) {
        throw new Error('il faut ouvrir le site en HTTPS');
      }
      const module = await import(new URL(config.storage.module, document.baseURI).href);
      storage.session = module.openStorage({ account: config.storage.account, playlist: config.playlistHash, csrf: config.csrf, onCache: showCacheState });
      return showStorageState(await storage.session.refresh());
    } catch (error) {
      setStorageNotice('Tes fichiers audio ne peuvent pas être lus ici (' + error.message + ') : YouTube les remplace.');
      return false;
    } finally {
      storage.opened = true;
    }
  }

  function createStoragePlayer() {
    const frame = document.querySelector('.player-section .player-frame');
    const panel = document.createElement('div');
    panel.className = 'storage-player';
    panel.hidden = true;
    const audio = document.createElement('audio');
    audio.controls = true;
    audio.preload = 'auto';
    panel.appendChild(audio);
    frame.appendChild(panel);
    storage.audio = audio;
    storage.panel = panel;
    audio.addEventListener('ended', function () {
      if (source === 'storage') {
        playNext();
      }
    });
    ['play', 'pause'].forEach(function (name) {
      audio.addEventListener(name, function () {
        if (source === 'storage' && 'mediaSession' in navigator) {
          navigator.mediaSession.playbackState = name === 'play' ? 'playing' : 'paused';
        }
      });
    });
    // « playing » et non « play » : le fichier en cours est arrivé, la connexion est libre.
    audio.addEventListener('playing', prepareNext);
    audio.addEventListener('error', function () {
      // Sans adresse, l’erreur vient d’un fichier déjà quitté.
      if (source === 'storage' && storage.url) {
        replaceByYouTube(tracks[currentIndex], 'format refusé par ce navigateur', storage.playWhenLoaded);
      }
    });
  }

  /** Arrête le fichier en cours et libère sa mémoire. */
  function unloadStorage() {
    if (storage.loading) {
      storage.loading.abort();
      storage.loading = null;
    }
    if (storage.url) {
      const url = storage.url;
      storage.url = '';
      storage.audio.pause();
      storage.audio.removeAttribute('src');
      storage.audio.load();
      URL.revokeObjectURL(url);
    }
  }

  function leaveStorage() {
    if (source === 'storage') {
      unloadStorage();
      storage.panel.hidden = true;
      storage.panel.parentElement.classList.remove('has-storage');
    }
  }

  function replaceByYouTube(track, reason, autoplay) {
    setStorageNotice('« ' + track.title + ' » : ' + reason + '. Lecture sur YouTube.');
    playFromYouTube(track, autoplay);
  }

  function startAudio() {
    storage.playWhenLoaded = true;
    storage.audio.play().catch(function (error) {
      if (error.name === 'NotAllowedError' && source === 'storage') {
        // Le navigateur exige un geste plus récent ; le fichier, lui, est prêt.
        storage.playWhenLoaded = false;
        setNowPlaying('Appuie sur Lecture / pause pour écouter : ' + tracks[currentIndex].title);
      }
    });
  }

  async function playFromStorage(track, autoplay) {
    unloadStorage();
    playWhenReady = false;
    if (playerReady && player) {
      player.stopVideo();
    }
    source = 'storage';
    storage.playWhenLoaded = autoplay;
    storage.panel.hidden = false;
    storage.panel.parentElement.classList.add('has-storage');
    storage.panel.style.backgroundImage = 'url("https://i.ytimg.com/vi/' + encodeURIComponent(track.videoId) + '/hqdefault.jpg")';
    updateTrackUI();
    setNowPlaying('Chargement : ' + track.title);
    const loading = new AbortController();
    storage.loading = loading;
    let reason = '';
    const timer = window.setTimeout(function () {
      reason = 'le site met trop de temps à répondre';
      loading.abort();
    }, 60000);
    try {
      await storage.opening;
      if (!storage.session || !storage.session.isReady()) {
        // Le message affiché dit déjà pourquoi.
        if (storage.loading === loading) {
          storage.loading = null;
          playFromYouTube(track, storage.playWhenLoaded);
        }
        return;
      }
      const blob = await storage.session.load(track.audio, track.videoId, loading.signal);
      if (storage.loading !== loading) {
        return; // une autre piste a été choisie entre-temps
      }
      storage.loading = null;
      storage.url = URL.createObjectURL(blob);
      storage.audio.src = storage.url;
      setStorageNotice('');
      updateTrackUI();
      if (storage.playWhenLoaded) {
        startAudio();
      }
    } catch (error) {
      if (storage.loading === loading) {
        storage.loading = null;
        replaceByYouTube(track, reason || error.message, storage.playWhenLoaded);
      }
    } finally {
      window.clearTimeout(timer);
    }
  }

  function initStorage() {
    createStoragePlayer();
    storage.opening = openStorage();
    // De retour sur la page après « jb devices », sans la recharger.
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden && storage.opened) {
        refreshStorage();
      }
    });
    storage.opening.then(function (ready) {
      // Rien de lancé, et rien à lire depuis le site : prépare YouTube comme d’habitude.
      if (!ready && source === null) {
        source = 'youtube';
        loadYouTube();
      }
    });
  }

  function playNext() {
    if (!tracks.length) {
      return;
    }
    const index = nextIndex();
    if (index >= 0) {
      playIndex(index, true);
    } else {
      setNowPlaying('Fin de la playlist.');
    }
  }

  function createPlayer() {
    if (player || !tracks.length || !document.getElementById('youtube-player')) {
      return;
    }
    const initial = tracks[currentIndex] || tracks[0];
    player = new window.YT.Player('youtube-player', {
      videoId: initial.videoId,
      playerVars: {
        autoplay: startsYouTube ? 1 : 0,
        playsinline: 1,
        rel: 0,
        origin: window.location.origin
      },
      events: {
        onReady: function () {
          playerReady = true;
          if (source !== 'youtube') {
            return;
          }
          updateTrackUI();
          if (playWhenReady) {
            playWhenReady = false;
            player.loadVideoById(tracks[currentIndex].videoId);
          }
        },
        onStateChange: function (event) {
          if (source !== 'youtube') {
            // Une vidéo encore en chargement ne doit pas se superposer au fichier.
            if (event.data === window.YT.PlayerState.PLAYING) {
              player.stopVideo();
            }
            return;
          }
          updateMediaPlaybackState(event.data);
          const current = tracks[currentIndex];
          if (event.data === window.YT.PlayerState.PLAYING && current) {
            setNowPlaying('Lecture : ' + current.title);
            prepareNext();
          } else if (event.data === window.YT.PlayerState.PAUSED) {
            setNowPlaying('Lecture en pause.');
          } else if (event.data === window.YT.PlayerState.CUED) {
            setNowPlaying('Appuie sur Lecture / pause pour commencer.');
          }
          if (event.data === window.YT.PlayerState.ENDED) {
            playNext();
          }
        },
        onError: function () {
          if (source !== 'youtube') {
            return;
          }
          updateMediaPlaybackState(null);
          setNowPlaying('Cette vidéo YouTube ne peut pas être lue.');
        }
      }
    });
  }

  function loadYouTube() {
    if (youtubeRequested) {
      return;
    }
    youtubeRequested = true;
    if (window.YT && window.YT.Player) {
      createPlayer();
      return;
    }
    const previousCallback = window.onYouTubeIframeAPIReady;
    window.onYouTubeIframeAPIReady = function () {
      if (typeof previousCallback === 'function') {
        previousCallback();
      }
      createPlayer();
    };
    const script = document.createElement('script');
    script.src = 'https://www.youtube.com/iframe_api';
    script.async = true;
    script.onerror = function () {
      setNowPlaying('L’API YouTube n’a pas pu être chargée.');
    };
    document.head.appendChild(script);
  }

  function restoreMode() {
    if (!config || !config.playlistHash) {
      return;
    }
    // Préférence du compte ; un choix fait sur cette playlist reste prioritaire.
    mode = document.documentElement.dataset.playMode === 'random' ? 'random' : 'sequential';
    try {
      const saved = window.localStorage.getItem('jukebox-mode-' + config.playlistHash);
      if (saved === 'sequential' || saved === 'random') {
        mode = saved;
      }
    } catch (error) {
      return;
    }
  }

  function setMode(value) {
    mode = value === 'random' ? 'random' : 'sequential';
    try {
      window.localStorage.setItem('jukebox-mode-' + config.playlistHash, mode);
    } catch (error) {
      setNowPlaying('Le mode ne pourra pas être mémorisé sur ce navigateur.');
    }
    drawnIndex = null;
    updateModeButtons();
    prepareNext();
    setNowPlaying(mode === 'random' ? 'Mode aléatoire activé.' : 'Lecture dans l’ordre de la playlist.');
  }

  function togglePlayback() {
    if (!tracks.length) {
      return;
    }
    if (source === null) {
      playIndex(currentIndex, true);
    } else if (source === 'storage') {
      if (!storage.url) {
        storage.playWhenLoaded = !storage.playWhenLoaded; // encore en chargement
      } else if (storage.audio.paused) {
        startAudio();
      } else {
        pausePlayback();
      }
    } else if (!playerReady || !player) {
      playWhenReady = true;
    } else if (isPlaying()) {
      player.pauseVideo();
    } else {
      player.playVideo();
    }
  }

  function isPlaying() {
    if (source === 'storage') {
      return storage.url ? !storage.audio.paused : storage.playWhenLoaded;
    }
    return Boolean(playerReady && player && player.getPlayerState && player.getPlayerState() === window.YT.PlayerState.PLAYING);
  }

  function pausePlayback() {
    if (source === 'storage') {
      storage.playWhenLoaded = false;
      storage.audio.pause();
    } else if (playerReady && player) {
      player.pauseVideo();
    }
  }

  function setAutoplay(enabled) {
    autoplay = Boolean(enabled);
    document.documentElement.dataset.autoplay = autoplay ? 'on' : 'off';
  }

  /** Commandes du lecteur pour assets/terminal.js. */
  function exposePlayer() {
    window.JukeboxPlayer = {
      tracks: function () { return tracks.slice(); },
      index: function () { return currentIndex; },
      mode: function () { return mode; },
      setMode: setMode,
      autoplay: function () { return autoplay; },
      setAutoplay: setAutoplay,
      play: function (index) { playIndex(index, true); },
      toggle: togglePlayback,
      next: playNext,
      previous: function () { playIndex(currentIndex - 1, true); },
      progress: function () {
        if (source === 'storage') {
          return { playing: isPlaying(), current: storage.audio.currentTime || 0, duration: storage.audio.duration || 0 };
        }
        const ready = playerReady && player && player.getDuration;
        return {
          playing: isPlaying(),
          current: ready ? player.getCurrentTime() || 0 : 0,
          duration: ready ? player.getDuration() || 0 : 0
        };
      }
    };
  }

  function bindPlayerControls() {
    document.querySelectorAll('[data-mode]').forEach(function (button) {
      button.addEventListener('click', function () {
        setMode(button.dataset.mode);
      });
    });

    document.querySelectorAll('.track-play').forEach(function (button) {
      button.addEventListener('click', function () {
        const id = Number(button.dataset.trackId);
        const index = tracks.findIndex(function (track) {
          return track.id === id;
        });
        playIndex(index, true);
      });
    });

    const toggle = document.getElementById('play-toggle');
    if (toggle) {
      toggle.addEventListener('click', togglePlayback);
    }

    const next = document.getElementById('next-track');
    if (next) {
      next.addEventListener('click', playNext);
    }
  }

  function initReorder() {
    const list = document.getElementById('track-list');
    const status = document.getElementById('reorder-status');
    if (!list) {
      return;
    }

    let dragged = null;
    let activeHandle = null;
    let activePointer = null;
    let originalIds = [];
    let changed = false;

    function setStatus(message, state) {
      if (status) {
        status.textContent = message;
        status.dataset.state = state || '';
      }
    }

    function getIds() {
      return Array.from(list.children).map(function (item) {
        return Number(item.dataset.id);
      });
    }

    function restoreDom(ids) {
      const items = new Map(Array.from(list.children).map(function (item) {
        return [Number(item.dataset.id), item];
      }));
      ids.forEach(function (id) {
        const item = items.get(Number(id));
        if (item) {
          list.appendChild(item);
        }
      });
      updatePositions();
    }

    async function saveOrder(previousIds) {
      const ids = getIds();
      if (ids.join(',') === previousIds.join(',')) {
        return;
      }
      list.classList.add('saving');
      setStatus('Enregistrement de l’ordre…', 'saving');
      try {
        const response = await fetch(config.reorderUrl, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': config.csrf
          },
          body: JSON.stringify({ session: config.playlistHash, ids: ids })
        });
        let data = {};
        try {
          data = await response.json();
        } catch (error) {
          data = {};
        }
        if (!response.ok) {
          throw new Error(data.error || 'L’ordre n’a pas pu être enregistré (HTTP ' + response.status + ').');
        }
        reorderTracks(ids);
        setStatus('Ordre enregistré.', 'success');
      } catch (error) {
        restoreDom(previousIds);
        reorderTracks(previousIds);
        setStatus(error.message || 'L’ordre n’a pas pu être enregistré.', 'error');
      } finally {
        list.classList.remove('saving');
      }
    }

    function moveItem(item, direction) {
      if (!item || list.classList.contains('saving')) {
        return;
      }
      clearTrackSearch();
      const previousIds = getIds();
      const sibling = direction === 'up' ? item.previousElementSibling : item.nextElementSibling;
      if (!sibling) {
        return;
      }
      if (direction === 'up') {
        list.insertBefore(item, sibling);
      } else {
        list.insertBefore(item, sibling.nextElementSibling);
      }
      updatePositions();
      saveOrder(previousIds);
    }

    function moveDrag(event) {
      if (!dragged || event.pointerId !== activePointer) {
        return;
      }
      event.preventDefault();
      const element = document.elementFromPoint(event.clientX, event.clientY);
      const target = element ? element.closest('.track-item') : null;
      if (!target || target === dragged || target.parentElement !== list) {
        return;
      }
      const rect = target.getBoundingClientRect();
      const after = event.clientY >= rect.top + rect.height / 2;
      const reference = after ? target.nextElementSibling : target;
      if (reference !== dragged) {
        list.insertBefore(dragged, reference);
        changed = true;
        updatePositions();
      }
    }

    function finishDrag(event) {
      if (!dragged || event.pointerId !== activePointer) {
        return;
      }
      const handle = activeHandle;
      const item = dragged;
      const previousIds = originalIds;
      const shouldSave = event.type === 'pointerup' && changed;
      const cancelled = event.type === 'pointercancel';
      document.removeEventListener('pointermove', moveDrag);
      document.removeEventListener('pointerup', finishDrag);
      document.removeEventListener('pointercancel', finishDrag);
      if (handle && handle.hasPointerCapture && handle.hasPointerCapture(event.pointerId)) {
        handle.releasePointerCapture(event.pointerId);
      }
      item.classList.remove('dragging');
      dragged = null;
      activeHandle = null;
      activePointer = null;
      changed = false;
      if (shouldSave) {
        saveOrder(previousIds);
      } else if (cancelled) {
        restoreDom(previousIds);
        setStatus('Réorganisation annulée.', '');
      } else {
        setStatus('', '');
      }
    }

    function startDrag(event) {
      if (dragged || list.classList.contains('saving') || (event.pointerType === 'mouse' && event.button !== 0)) {
        return;
      }
      event.preventDefault();
      clearTrackSearch();
      const handle = event.currentTarget;
      dragged = handle.closest('.track-item');
      if (!dragged) {
        return;
      }
      activeHandle = handle;
      activePointer = event.pointerId;
      originalIds = getIds();
      changed = false;
      dragged.classList.add('dragging');
      document.addEventListener('pointermove', moveDrag);
      document.addEventListener('pointerup', finishDrag);
      document.addEventListener('pointercancel', finishDrag);
      if (handle.setPointerCapture) {
        try {
          handle.setPointerCapture(event.pointerId);
        } catch (error) {
          setStatus('Utilise les boutons ↑ ↓ si le glisser ne répond pas.', '');
        }
      }
    }

    list.querySelectorAll('.drag-handle').forEach(function (handle) {
      handle.addEventListener('pointerdown', startDrag);
    });
    list.querySelectorAll('.move-track').forEach(function (button) {
      button.addEventListener('click', function () {
        moveItem(button.closest('.track-item'), button.dataset.direction);
      });
    });
    updatePositions();
  }

  /** Cases « à télécharger » : une par titre, et une pour toute la playlist, aussi sur l’accueil. */
  function initDownloads() {
    const csrf = document.querySelector('input[name="csrf"]');
    document.querySelectorAll('[data-download]').forEach(function (all) {
      const boxes = config ? Array.from(document.querySelectorAll('[data-download-track]')) : [];
      const text = all.closest('.download-box').querySelector('span');
      // Dernier état connu du site, remis en place après un échec.
      let state = {
        wanted: boxes.filter(function (box) { return box.checked; }).map(function (box) { return Number(box.dataset.downloadTrack); }),
        missing: Number(all.dataset.missing)
      };
      let waiting = 0;
      let queue = Promise.resolve();

      function show(count, error) {
        all.checked = state.missing > 0 && count === state.missing;
        all.indeterminate = count > 0 && count < state.missing;
        all.disabled = state.missing === 0;
        text.textContent = error || 'À télécharger : ' + count + ' sur ' + state.missing;
      }

      async function save(track, wanted) {
        const response = await fetch('tr_offline.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf ? csrf.value : '' },
          body: JSON.stringify({ action: 'queue', session: all.dataset.download, track: track, wanted: wanted })
        });
        const data = await response.json().catch(function () { return {}; });
        if (!response.ok || !Array.isArray(data.wanted)) {
          throw new Error(data.error || 'HTTP ' + response.status);
        }
        state = data;
        all.dataset.wanted = data.wanted.length;
      }

      // Une demande à la fois, dans l’ordre des clics ; la page n’est mise à jour qu’après la dernière.
      function change(track, wanted) {
        let message = '';
        waiting++;
        queue = queue.then(function () { return save(track, wanted); }).catch(function (error) {
          message = 'Non enregistré : ' + error.message;
        }).then(function () {
          waiting--;
          if (waiting) {
            return;
          }
          boxes.forEach(function (box) { box.checked = state.wanted.includes(Number(box.dataset.downloadTrack)); });
          show(Number(all.dataset.wanted), message);
        });
      }

      all.addEventListener('change', function () { change(null, all.checked); });
      boxes.forEach(function (box) {
        box.addEventListener('change', function () { change(Number(box.dataset.downloadTrack), box.checked); });
      });
      show(Number(all.dataset.wanted));
    });
  }

  function initTitleScrollers() {
    let resizeTimer = null;
    const canvas = document.createElement('canvas');
    let context = null;
    try {
      context = canvas.getContext('2d');
    } catch (error) {
      context = null;
    }

    function measure(text, fullTitle) {
      if (!context) {
        text.style.display = 'inline-block';
        const width = text.scrollWidth;
        text.style.removeProperty('display');
        return width;
      }
      const style = window.getComputedStyle(text);
      context.font = style.fontStyle + ' ' + style.fontWeight + ' ' + style.fontSize + ' ' + style.fontFamily;
      return Math.ceil(context.measureText(fullTitle).width) + 2;
    }

    function refresh() {
      document.querySelectorAll('.title-scroll').forEach(function (scroller) {
        const text = scroller.querySelector('.title-scroll-text');
        if (!text) {
          return;
        }
        const fullTitle = scroller.dataset.fullTitle || text.dataset.fullTitle || text.textContent;
        scroller.classList.remove('is-scrollable');
        text.style.removeProperty('--title-shift');
        text.textContent = fullTitle;
        const available = scroller.clientWidth;
        const required = measure(text, fullTitle);
        if (available > 0 && required > available) {
          text.style.setProperty('--title-shift', (available - required) + 'px');
          scroller.classList.add('is-scrollable');
        }
      });
    }

    refreshTitleScrollers = refresh;
    window.addEventListener('resize', function () {
      if (resizeTimer) {
        window.clearTimeout(resizeTimer);
      }
      resizeTimer = window.setTimeout(refresh, 120);
    });
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(refresh);
    }
    refresh();
  }

  function initSearch() {
    const input = document.getElementById('track-search-input');
    const results = document.getElementById('track-search-results');
    const count = document.getElementById('track-search-count');
    const clearButton = document.getElementById('track-search-clear');
    const list = document.getElementById('track-list');
    if (!input || !results || !list) {
      clearTrackSearch = function () {};
      return;
    }

    const items = Array.from(list.children);
    let matches = [];
    let activeIndex = -1;

    function normalize(value) {
      const normalized = String(value).toLowerCase().trim();
      return normalized.normalize ? normalized.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : normalized;
    }

    function closeResults() {
      results.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      activeIndex = -1;
    }

    function setActive(index) {
      const options = results.querySelectorAll('[role="option"]');
      if (!options.length) {
        return;
      }
      activeIndex = (index + options.length) % options.length;
      options.forEach(function (option, optionIndex) {
        const active = optionIndex === activeIndex;
        option.classList.toggle('active', active);
        option.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      input.setAttribute('aria-activedescendant', options[activeIndex].id);
      if (options[activeIndex].scrollIntoView) {
        options[activeIndex].scrollIntoView({ block: 'nearest' });
      }
    }

    function selectTrack(id) {
      const track = tracks.find(function (item) {
        return item.id === Number(id);
      });
      if (!track) {
        return;
      }
      input.value = track.title;
      applyFilter();
      closeResults();
      const item = items.find(function (trackItem) {
        return Number(trackItem.dataset.id) === track.id;
      });
      if (item) {
        item.hidden = false;
        if (item.scrollIntoView) {
          item.scrollIntoView({ block: 'center' });
        }
        item.classList.add('search-highlight');
        window.setTimeout(function () {
          item.classList.remove('search-highlight');
        }, 1600);
      }
      if (count) {
        count.textContent = 'Piste sélectionnée.';
      }
    }

    function renderResults() {
      results.textContent = '';
      matches.slice(0, 8).forEach(function (track, index) {
        const option = document.createElement('button');
        option.type = 'button';
        option.id = 'track-search-option-' + track.id;
        option.dataset.id = String(track.id);
        option.className = 'track-search-option';
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');

        const title = document.createElement('span');
        title.className = 'track-search-option-title title-scroll';
        title.dataset.fullTitle = track.title;
        title.title = track.title;
        const titleText = document.createElement('span');
        titleText.className = 'title-scroll-text';
        titleText.textContent = track.title;
        title.appendChild(titleText);
        const duration = document.createElement('span');
        duration.className = 'track-search-option-duration';
        const seconds = String(track.duration % 60).padStart(2, '0');
        duration.textContent = Math.floor(track.duration / 60) + ':' + seconds;
        option.appendChild(title);
        option.appendChild(duration);
        option.addEventListener('pointerdown', function (event) {
          event.preventDefault();
        });
        option.addEventListener('mouseenter', function () {
          setActive(index);
        });
        option.addEventListener('click', function () {
          selectTrack(track.id);
        });
        results.appendChild(option);
      });

      if (matches.length && input.value.trim()) {
        results.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        refreshTitleScrollers();
      } else {
        closeResults();
      }
    }

    function applyFilter() {
      const query = normalize(input.value);
      matches = query ? tracks.filter(function (track) {
        return normalize(track.title).indexOf(query) !== -1;
      }) : [];
      items.forEach(function (item) {
        const id = Number(item.dataset.id);
        item.hidden = Boolean(query) && !matches.some(function (track) {
          return track.id === id;
        });
      });
      activeIndex = -1;
      if (count) {
        if (!query) {
          count.textContent = '';
        } else if (!matches.length) {
          count.textContent = 'Aucune piste trouvée.';
        } else {
          count.textContent = matches.length + ' piste' + (matches.length > 1 ? 's' : '') + ' trouvée' + (matches.length > 1 ? 's' : '') + '.';
        }
      }
      renderResults();
    }

    function clear(focusInput) {
      input.value = '';
      matches = [];
      items.forEach(function (item) {
        item.hidden = false;
      });
      if (count) {
        count.textContent = '';
      }
      closeResults();
      if (focusInput) {
        input.focus();
      }
    }

    clearTrackSearch = function () {
      clear(false);
    };

    input.addEventListener('input', applyFilter);
    input.addEventListener('search', applyFilter);
    input.addEventListener('focus', function () {
      if (input.value.trim()) {
        applyFilter();
      }
    });
    input.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        if (!matches.length) {
          return;
        }
        if (results.hidden) {
          renderResults();
        }
        const options = results.querySelectorAll('[role="option"]');
        const direction = event.key === 'ArrowDown' ? 1 : -1;
        setActive(activeIndex < 0 ? (direction > 0 ? 0 : options.length - 1) : activeIndex + direction);
      } else if (event.key === 'Enter' && matches.length) {
        event.preventDefault();
        selectTrack(matches[activeIndex >= 0 ? activeIndex : 0].id);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        clear(true);
      }
    });

    if (clearButton) {
      clearButton.addEventListener('click', function () {
        clear(true);
      });
    }
    document.addEventListener('pointerdown', function (event) {
      if (!event.target.closest('.track-search')) {
        closeResults();
      }
    });
  }

  function initYoutubeDiscovery() {
    const form = document.getElementById('youtube-search-form');
    const input = document.getElementById('youtube-search-query');
    const submit = document.getElementById('youtube-search-submit');
    const status = document.getElementById('youtube-search-status');
    const container = document.getElementById('youtube-search-results');
    const panel = document.getElementById('direct-player');
    const frame = document.getElementById('direct-player-frame');
    const title = document.getElementById('direct-player-title');
    const close = document.getElementById('direct-player-close');
    const discoveryPanel = document.getElementById('discovery-panel');
    const discoveryToggle = document.getElementById('discovery-toggle');
    if (!form || !input || !submit || !status || !container) {
      return;
    }

    let controller = null;
    const bulkForm = document.getElementById('youtube-bulk-form');
    const bulkAll = document.getElementById('youtube-bulk-all');
    const bulkSubmit = document.getElementById('youtube-bulk-submit');

    // Les cases sont dans les cartes mais envoyées avec bulkForm, par leur attribut form.
    function updateSelection() {
      const boxes = Array.from(container.querySelectorAll('input[name="videos[]"]'));
      const checked = boxes.filter(function (box) { return box.checked; }).length;
      bulkForm.hidden = boxes.length === 0;
      bulkAll.checked = boxes.length > 0 && checked === boxes.length;
      bulkAll.indeterminate = checked > 0 && checked < boxes.length;
      bulkSubmit.disabled = checked === 0;
      bulkSubmit.textContent = 'Ajouter la sélection' + (checked ? ' (' + checked + ')' : '');
    }

    function createSelector(video) {
      const label = document.createElement('label');
      label.className = 'youtube-result-select';
      label.title = 'Sélectionner';
      const box = document.createElement('input');
      box.type = 'checkbox';
      box.name = 'videos[]';
      box.value = video.id;
      box.setAttribute('form', bulkForm.id);
      box.setAttribute('aria-label', 'Sélectionner ' + video.title);
      label.appendChild(box);
      return label;
    }

    container.addEventListener('change', updateSelection);
    bulkAll.addEventListener('change', function () {
      container.querySelectorAll('input[name="videos[]"]').forEach(function (box) {
        box.checked = bulkAll.checked;
      });
      updateSelection();
    });
    bulkForm.addEventListener('submit', function () {
      bulkSubmit.disabled = true;
      bulkSubmit.textContent = 'Ajout…';
    });

    function setStatus(message, state) {
      status.textContent = message;
      status.dataset.state = state || '';
    }

    function durationText(duration) {
      if (typeof duration !== 'number' || !Number.isFinite(duration) || duration < 0) {
        return '';
      }
      const seconds = String(Math.floor(duration % 60)).padStart(2, '0');
      return Math.floor(duration / 60) + ':' + seconds;
    }

    function hiddenField(formElement, name, value) {
      const field = document.createElement('input');
      field.type = 'hidden';
      field.name = name;
      field.value = value;
      formElement.appendChild(field);
    }

    function setDirectTitle(value) {
      if (!title) {
        return;
      }
      title.dataset.fullTitle = value;
      title.title = value;
      let text = title.querySelector('.title-scroll-text');
      if (!text) {
        text = document.createElement('span');
        text.className = 'title-scroll-text';
        title.appendChild(text);
      }
      text.textContent = value;
      title.classList.remove('is-scrollable');
      refreshTitleScrollers();
    }

    function closeDirectPlayer() {
      if (frame) {
        frame.src = 'about:blank';
        frame.title = 'Lecture directe YouTube';
      }
      if (panel) {
        panel.hidden = true;
      }
      setDirectTitle('');
    }

    function openDirectPlayer(video) {
      if (!panel || !frame) {
        return;
      }
      frame.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(video.id) + '?autoplay=1&rel=0';
      frame.title = 'Lecture directe : ' + video.title;
      setDirectTitle(video.title);
      panel.hidden = false;
      if (panel.scrollIntoView) {
        const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        panel.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
      }
    }

    function setDiscoveryVisible(visible) {
      if (!discoveryPanel || !discoveryToggle) {
        return;
      }
      discoveryPanel.hidden = !visible;
      discoveryToggle.setAttribute('aria-expanded', visible ? 'true' : 'false');
      discoveryToggle.classList.toggle('active', visible);
      if (!visible) {
        closeDirectPlayer();
      } else {
        refreshTitleScrollers();
      }
    }

    function renderResults(items) {
      container.textContent = '';
      items.forEach(function (result) {
        if (!result || typeof result.id !== 'string' || !/^[A-Za-z0-9_-]{11}$/.test(result.id)) {
          return;
        }
        const video = {
          id: result.id,
          title: typeof result.title === 'string' && result.title ? result.title : 'Vidéo YouTube',
          channel: typeof result.channel === 'string' ? result.channel : '',
          duration: result.duration
        };
        const card = document.createElement('article');
        card.className = 'youtube-result-card';
        card.dataset.videoId = video.id;

        const image = document.createElement('img');
        image.src = 'https://i.ytimg.com/vi/' + encodeURIComponent(video.id) + '/mqdefault.jpg';
        image.alt = '';
        image.loading = 'lazy';
        image.width = 120;
        image.height = 68;

        const body = document.createElement('div');
        body.className = 'youtube-result-body';
        const heading = document.createElement('h3');
        heading.className = 'youtube-result-title title-scroll';
        heading.dataset.fullTitle = video.title;
        heading.title = video.title;
        const headingText = document.createElement('span');
        headingText.className = 'title-scroll-text';
        headingText.textContent = video.title;
        heading.appendChild(headingText);
        const channel = document.createElement('p');
        channel.className = 'youtube-result-channel';
        channel.textContent = video.channel || 'YouTube';
        const duration = document.createElement('p');
        duration.className = 'youtube-result-duration';
        duration.textContent = durationText(video.duration);
        duration.hidden = duration.textContent === '';
        body.appendChild(heading);
        body.appendChild(channel);
        body.appendChild(duration);

        const actions = document.createElement('div');
        actions.className = 'youtube-result-actions';
        const play = document.createElement('button');
        play.type = 'button';
        play.className = 'button button-small button-secondary';
        play.textContent = 'Lire';
        play.addEventListener('click', function () {
          openDirectPlayer(video);
        });

        const addForm = document.createElement('form');
        addForm.method = 'post';
        addForm.action = 'play_tr.php';
        addForm.className = 'youtube-result-add';
        const csrf = form.querySelector('[name="csrf"]');
        const session = form.querySelector('[name="session"]');
        hiddenField(addForm, 'csrf', csrf ? csrf.value : '');
        hiddenField(addForm, 'session', session ? session.value : '');
        hiddenField(addForm, 'url', 'https://www.youtube.com/watch?v=' + encodeURIComponent(video.id));
        hiddenField(addForm, 'spotify_track', bulkForm.elements.spotify_track.value);
        const add = document.createElement('button');
        add.type = 'submit';
        add.className = 'button button-small';
        add.textContent = 'Ajouter';
        addForm.appendChild(add);
        addForm.addEventListener('submit', function () {
          add.disabled = true;
          add.textContent = 'Ajout…';
        });
        actions.appendChild(play);
        actions.appendChild(addForm);
        card.appendChild(image);
        card.appendChild(createSelector(video));
        card.appendChild(body);
        card.appendChild(actions);
        container.appendChild(card);
      });
      updateSelection();
      refreshTitleScrollers();
    }

    // Recherche lancée pour un titre Spotify introuvable : la vidéo ajoutée le remplace.
    const target = document.getElementById('spotify-search-target');
    function setSearchTarget(id, label) {
      bulkForm.elements.spotify_track.value = id;
      container.querySelectorAll('input[name="spotify_track"]').forEach(function (field) {
        field.value = id;
      });
      target.querySelector('span').textContent = label;
      target.hidden = id === '';
    }
    target.querySelector('button').addEventListener('click', function () {
      setSearchTarget('', '');
    });
    searchYoutubeFor = function (id, query) {
      setDiscoveryVisible(true);
      setSearchTarget(id, query);
      input.value = Array.from(query).slice(0, 100).join('');
      form.scrollIntoView({ block: 'center' });
      form.requestSubmit();
    };

    if (close) {
      close.addEventListener('click', closeDirectPlayer);
    }
    if (discoveryToggle && discoveryPanel) {
      discoveryToggle.addEventListener('click', function () {
        setDiscoveryVisible(discoveryPanel.hidden);
      });
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !discoveryPanel.hidden && discoveryPanel.contains(event.target)) {
          setDiscoveryVisible(false);
          discoveryToggle.focus();
        }
      });
    }

    form.addEventListener('submit', async function (event) {
      event.preventDefault();
      const query = input.value.trim();
      const length = Array.from(query).length;
      if (length < 2 || length > 100) {
        setStatus('La recherche doit contenir entre 2 et 100 caractères.', 'error');
        input.focus();
        return;
      }
      if (controller) {
        controller.abort();
      }
      const currentController = new AbortController();
      controller = currentController;
      submit.disabled = true;
      form.setAttribute('aria-busy', 'true');
      setStatus('Recherche en cours…', 'saving');
      container.textContent = '';
      updateSelection();

      try {
        const response = await fetch(form.action, {
          method: 'POST',
          body: new FormData(form),
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' },
          signal: currentController.signal
        });
        let data = {};
        try {
          data = await response.json();
        } catch (error) {
          data = {};
        }
        if (!response.ok) {
          throw new Error(data.error || 'La recherche a échoué (HTTP ' + response.status + ').');
        }
        if (!Array.isArray(data.results)) {
          throw new Error('Réponse YouTube invalide.');
        }
        renderResults(data.results);
        if (data.results.length) {
          setStatus(data.results.length + ' résultat' + (data.results.length > 1 ? 's' : '') + '.', 'success');
        } else {
          setStatus('Aucun résultat pour cette recherche.', '');
        }
      } catch (error) {
        if (error.name === 'AbortError') {
          return;
        }
        setStatus(error.message || 'La recherche a échoué.', 'error');
      } finally {
        if (controller === currentController) {
          controller = null;
          submit.disabled = false;
          form.removeAttribute('aria-busy');
        }
      }
    });
  }

  function initSpotifyImport() {
    const form = document.getElementById('spotify-import-form');
    const submit = document.getElementById('spotify-import-submit');
    const section = document.getElementById('spotify-missing');
    if (!form || !submit) {
      return;
    }

    const resume = document.getElementById('spotify-import-resume');
    let running = false;

    function plural(count, word) {
      return count + ' ' + word + (count > 1 ? 's' : '');
    }

    function setStatus(element, message, state) {
      element.textContent = message;
      element.dataset.state = state || '';
    }

    async function send(fields) {
      const body = new FormData(form);
      body.delete('url');
      Object.keys(fields).forEach(function (name) {
        body.append(name, fields[name]);
      });
      let response = null;
      try {
        response = await fetch(form.action, {
          method: 'POST',
          body: body,
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' }
        });
      } catch (error) {
        throw new Error('Connexion perdue.');
      }
      let data = {};
      try {
        data = await response.json();
      } catch (error) {
        data = {};
      }
      if (!response.ok || typeof data.remaining !== 'number') {
        throw new Error(data.error || 'L’import a échoué (HTTP ' + response.status + ').');
      }
      return data;
    }

    window.addEventListener('beforeunload', function (event) {
      if (running) {
        event.preventDefault();
        event.returnValue = '';
      }
    });

    function setRunning(value) {
      running = value;
      submit.disabled = value;
      if (section) {
        section.querySelectorAll('button').forEach(function (button) {
          button.disabled = value;
        });
      }
    }

    /** Barre de progression et journal, créés sous la ligne d’état au premier import. */
    function createProgress(status) {
      const next = status.nextElementSibling;
      if (next && next.classList.contains('spotify-progress')) {
        next.remove();
      }
      const box = document.createElement('div');
      box.className = 'spotify-progress';
      const bar = document.createElement('progress');
      bar.setAttribute('aria-label', 'Progression de l’import');
      const current = document.createElement('p');
      current.className = 'muted';
      const log = document.createElement('ul');
      box.append(bar, current, log);
      status.after(box);
      const marks = { added: ['✓', 'Ajouté'], existing: ['=', 'Déjà présent'], missing: ['✗', 'Introuvable'] };
      return {
        update: function (done, total, labels) {
          bar.max = Math.max(1, total);
          bar.value = done;
          current.textContent = labels && labels.length ? 'Recherche sur YouTube : ' + labels.join(' ; ') : '';
        },
        add: function (result) {
          const mark = marks[result.status];
          const item = document.createElement('li');
          item.dataset.status = result.status;
          const label = document.createElement('strong');
          label.textContent = mark[0] + ' ' + result.label;
          const detail = document.createElement('span');
          detail.textContent = mark[1] + (result.video ? ' : ' + result.video : '');
          item.append(label, detail);
          log.prepend(item); // le plus récent en haut
        },
        stop: function () {
          current.textContent = '';
        }
      };
    }

    async function run(first, status, reload, retry) {
      if (running) {
        return;
      }
      let added = 0;
      let existing = 0;
      let notFound = 0;
      let queued = false;
      let remaining = 0;
      const progress = createProgress(status);
      setRunning(true);
      reload.hidden = true;
      retry.hidden = true;
      setStatus(status, 'Préparation de l’import…', 'saving');
      try {
        const source = await first();
        const total = source.remaining;
        queued = true;
        remaining = total;
        progress.update(0, total, source.next);
        while (remaining > 0) {
          setStatus(status, (source.name ? 'Import de « ' + source.name + ' »' : 'Recherche') + ' : ' + Math.max(0, total - remaining) + ' / ' + total + '. Garde cette page ouverte.', 'saving');
          const step = await send({ import: '1' });
          remaining = step.remaining;
          added += step.added;
          existing += step.existing;
          notFound += step.missing.length;
          step.results.forEach(progress.add);
          progress.update(Math.max(0, total - remaining), total, step.next);
        }
        let message = plural(added, 'titre') + ' ajouté' + (added > 1 ? 's' : '') + '.';
        if (existing) {
          message += ' ' + plural(existing, 'titre') + ' déjà présent' + (existing > 1 ? 's' : '') + '.';
        }
        if (notFound) {
          message += ' ' + plural(notFound, 'titre') + ' introuvable' + (notFound > 1 ? 's' : '') + ', à retrouver sous la playlist.';
        }
        if (source.truncated) {
          message += ' Spotify ne donne accès qu’aux 100 premiers titres d’une playlist.';
        }
        setStatus(status, message, 'success');
      } catch (error) {
        setStatus(status, (error.message || 'L’import a échoué.') + (queued ? ' ' + plural(remaining, 'titre') + ' encore à chercher.' : ''), 'error');
        // Les titres restants sont en base : rien n’est à refaire.
        retry.dataset.pending = remaining;
        retry.hidden = !queued;
      } finally {
        progress.stop();
        setRunning(false);
        reload.hidden = !queued;
      }
    }

    /** Bouton « Réessayer » : continue avec les titres restants. */
    function bindRetry(button, status, reload) {
      button.addEventListener('click', function () {
        const remaining = Number(button.dataset.pending);
        run(async function () { return { remaining: remaining }; }, status, reload, button);
      });
    }

    const importStatus = document.getElementById('spotify-import-status');
    const importReload = document.getElementById('spotify-import-reload');
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      const url = form.elements.url.value;
      run(function () { return send({ url: url }); }, importStatus, importReload, resume);
    });
    bindRetry(resume, importStatus, importReload);

    if (!section) {
      return;
    }
    const status = document.getElementById('spotify-missing-status');
    const reload = document.getElementById('spotify-missing-reload');
    const retry = document.getElementById('spotify-missing-resume');
    bindRetry(retry, status, reload);

    async function forget(id, element) {
      try {
        await send({ forget: id });
        element.remove();
      } catch (error) {
        setStatus(status, error.message, 'error');
      }
    }

    section.addEventListener('click', function (event) {
      const button = event.target.closest('[data-spotify]');
      if (!button) {
        return;
      }
      const item = button.closest('li');
      const action = button.dataset.spotify;
      if (action === 'retry') {
        run(function () { return send({ retry: '1' }); }, status, reload, retry);
      } else if (action === 'search') {
        searchYoutubeFor(item.dataset.id, item.dataset.query);
      } else if (action === 'forget') {
        forget(item.dataset.id, item);
      } else if (action === 'forget-all' && window.confirm('Retirer tous les titres Spotify en attente ou introuvables ?')) {
        forget('all', section);
      }
    });
  }

  function initPlaylistMenu() {
    const menu = document.querySelector('.new-playlist-menu');
    if (!menu) {
      return;
    }
    document.addEventListener('click', function (event) {
      if (menu.open && !menu.contains(event.target)) {
        menu.open = false;
      }
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && menu.open) {
        menu.open = false;
        const summary = menu.querySelector('summary');
        if (summary) {
          summary.focus();
        }
      }
    });
  }

  function initConfirmations() {
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
      form.addEventListener('submit', function (event) {
        if (!window.confirm(form.dataset.confirm)) {
          event.preventDefault();
        }
      });
    });
  }

  function initShare() {
    const button = document.getElementById('copy-share');
    const label = button ? button.querySelector('.share-button-label') : null;
    if (!button || !label) {
      return;
    }
    let resetTimer = null;
    button.addEventListener('click', async function () {
      const url = new URL('index.php?session=' + encodeURIComponent(button.dataset.hash), window.location.href).href;
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          await navigator.clipboard.writeText(url);
        } else {
          const input = document.createElement('textarea');
          input.value = url;
          input.setAttribute('readonly', '');
          input.style.position = 'fixed';
          input.style.opacity = '0';
          document.body.appendChild(input);
          input.select();
          const copied = document.execCommand('copy');
          input.remove();
          if (!copied) {
            throw new Error('Copie impossible');
          }
        }
        label.textContent = 'Lien copié';
      } catch (error) {
        label.textContent = 'Copie impossible';
      }
      if (resetTimer) {
        window.clearTimeout(resetTimer);
      }
      resetTimer = window.setTimeout(function () {
        label.textContent = 'Partager';
      }, 2000);
    });
  }

  function init() {
    initConfirmations();
    initPlaylistMenu();
    initShare();
    initDownloads();
    if (!config) {
      return;
    }
    initSearch();
    initTitleScrollers();
    restoreMode();
    currentIndex = tracks.length ? (mode === 'random' ? randomIndex(-1) : 0) : -1;
    bindPlayerControls();
    setupMediaSession();
    exposePlayer();
    updateModeButtons();
    updateTrackUI();
    if (config.storage) {
      initStorage();
    }
    if (tracks.length && !canUseStorage(tracks[currentIndex])) {
      source = 'youtube';
      startsYouTube = autoplay;
      loadYouTube();
    } else if (tracks.length && autoplay) {
      playIndex(currentIndex, true); // fichier de l’utilisateur
    }
    if (config.isOwner) {
      initYoutubeDiscovery();
      initSpotifyImport();
      initReorder();
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
}());
