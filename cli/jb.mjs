// bin/jb : associe des fichiers audio de l’utilisateur aux titres de ses playlists.
// Le fichier est chiffré ici. Le site n’en reçoit ni le nom, ni l’origine, ni la clé.

import { randomUUID } from 'node:crypto';
import { mkdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { createInterface } from 'node:readline/promises';
import { Writable } from 'node:stream';
import { parseArgs } from 'node:util';
import { encryptTrack } from '../assets/jbx.js';
import { readAudio } from './audio.mjs';
import { accountKey, createSecret, pairingCode, readSecret, secretId, wrapAccountKey } from './keys.mjs';
import { qrCode, qrText } from './qr.mjs';

const directory = join(process.env.XDG_CONFIG_HOME || join(homedir(), '.config'), 'jukebox');
const loginFile = join(directory, 'login.json');

/** Réponse du site autre que celle attendue. */
class SiteError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

/** Titres et messages viennent d’ailleurs : retire de quoi piloter le terminal. */
function clean(text) {
  return String(text).replace(/[\p{Cc}\u202a-\u202e\u2066-\u2069]+/gu, ' ');
}

/** Avec --json, la sortie standard ne porte que le résultat de la commande. */
let json = false;

function say(text) {
  if (!json) {
    console.log(clean(text));
  }
}

/** À lire même avec --json : passe alors par la sortie d’erreur. */
function warn(text) {
  (json ? console.error : console.log)(clean(text));
}

function megabytes(size) {
  return (size / 1024 / 1024).toFixed(1).replace('.', ',') + ' Mo';
}

// --- Site ---

function siteUrl(text) {
  let url;
  try {
    url = new URL((text.includes('://') ? text : 'https://' + text).replace(/\/*$/, '/'));
  } catch {
    throw new Error('Adresse du site invalide : ' + text);
  }
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && local)) {
    throw new Error('L’adresse du site doit être en https (http seulement pour localhost).');
  }
  return url.origin + url.pathname;
}

/** Appelle api.php ; renvoie le JSON d’une réponse 200, ou null pour une 204. */
async function call(login, parameters, { body, headers = {} } = {}) {
  const url = new URL('api.php', login.site);
  url.search = new URLSearchParams(parameters);
  if (login.token) {
    headers['X-Jukebox-Token'] = login.token;
  }
  let response;
  try {
    // Ni le mot de passe ni le jeton ne suivent une redirection.
    response = await fetch(url, { method: 'POST', headers, body, redirect: 'error', signal: AbortSignal.timeout(600000) });
  } catch (error) {
    throw new Error('Le site ne répond pas : ' + (error.cause?.message || error.message));
  }
  if (response.status === 204) {
    return null;
  }
  const text = await response.text();
  if (response.status === 200) {
    try {
      return JSON.parse(text);
    } catch {
      throw new Error('Réponse inattendue : est-ce bien l’adresse d’un Jukebox ?');
    }
  }
  const isPlain = response.headers.get('content-type')?.startsWith('text/plain');
  throw new SiteError(response.status, isPlain && text ? text : 'Le site répond ' + response.status + '.');
}

// --- Connexion et secret ---

function readLogin() {
  try {
    return JSON.parse(readFileSync(loginFile, 'utf8'));
  } catch (error) {
    if (error.code === 'ENOENT') {
      throw new Error('Pas connecté : lance « jb login <site> <e-mail> ».');
    }
    throw error;
  }
}

function saveLogin(login) {
  const temporary = loginFile + '.' + process.pid;
  writeFileSync(temporary, JSON.stringify(login) + '\n', { mode: 0o600, flag: 'wx' });
  renameSync(temporary, loginFile);
}

function secretPath(login) {
  return join(directory, 'secret-' + login.site.replace(/^https?:\/\//, '').replace(/[^\w.-]+/g, '_') + '-' + login.user_id);
}

/** Secret du compte, créé au premier besoin. Refuse d’en utiliser un autre que celui des fichiers déjà envoyés. */
async function accountSecret(login) {
  const { key_id: known } = await call(login, { action: 'account' });
  const path = secretPath(login);
  let secret = readSecret(path);
  if (known && (!secret || secretId(secret) !== known)) {
    throw new Error('Tes fichiers sont chiffrés avec un autre secret. Copie-le depuis ton premier ordinateur vers '
      + path + '. S’il est perdu : « jb reset ».');
  }
  if (!secret) {
    secret = createSecret(path);
    warn('Secret créé : ' + path);
    warn('Sauvegarde ce fichier. Sans lui, tes titres seront à envoyer de nouveau.');
  }
  return secret;
}

async function readPassword(fromStdin) {
  if (fromStdin) {
    let text = '';
    for await (const chunk of process.stdin.setEncoding('utf8')) {
      text += chunk;
    }
    return text.replace(/\r?\n[^]*$/, '');
  }
  if (!process.stdin.isTTY) {
    throw new Error('Mot de passe impossible à demander sans terminal : ajoute --stdin.');
  }
  return ask('Mot de passe : ', true);
}

async function ask(question, hidden = false) {
  const output = hidden ? new Writable({ write: (chunk, encoding, done) => done() }) : process.stderr;
  const terminal = createInterface({ input: process.stdin, output, terminal: true });
  terminal.on('SIGINT', () => {
    console.error();
    process.exit(130);
  });
  if (hidden) {
    process.stderr.write(question);
  }
  const answer = await terminal.question(hidden ? '' : question);
  terminal.close();
  if (hidden) {
    console.error();
  }
  return answer;
}

// --- Playlists, vues comme des dossiers ---

const ROOT = ['/', '..'];

/** Titres du site, avec l’adresse de leur vidéo ; null si son code est absent ou mal formé. */
async function fetchTracks(login, all = true) {
  const tracks = await call(login, { action: 'tracks', all: all ? '1' : '0' });
  return tracks.map((track) => ({
    ...track,
    url: /^[\w-]{11}$/.test(track.yt_code ?? '') ? 'https://www.youtube.com/watch?v=' + track.yt_code : null,
  }));
}

/** Playlists qui ont au moins un titre, dans l’ordre du site. */
function groupByPlaylist(tracks) {
  const playlists = new Map();
  for (const track of tracks) {
    if (!playlists.has(track.playlist_id)) {
      playlists.set(track.playlist_id, { id: track.playlist_id, name: track.playlist, tracks: [] });
    }
    playlists.get(track.playlist_id).tracks.push(track);
  }
  return [...playlists.values()];
}

/** Erreur suivie d’une liste où choisir un numéro. */
class ChoiceError extends Error {
  constructor(message, items, nameKey) {
    super(message);
    this.choices = items.slice(0, 10).map((item) => '  ' + String(item.id).padStart(idWidth(items)) + '  ' + item[nameKey]);
    if (items.length > 10) {
      this.choices.push('  … et ' + (items.length - 10) + ' de plus');
    }
  }
}

/** Pour comparer ce qui est tapé au clavier : ni majuscules, ni accents, ni apostrophe typographique. */
function fold(text) {
  return clean(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').replaceAll('’', "'").trim().toLowerCase();
}

/**
 * Élément désigné par son numéro, son nom ou un morceau de son nom. Renvoie null s’il n’y en a aucun.
 * Un nombre est toujours un numéro : « rm 1979 » ne doit pas être ambigu. exact : refuse un morceau.
 */
function pick(items, reference, nameKey, exact = false) {
  if (/^\d+$/.test(reference)) {
    return items.find((item) => String(item.id) === reference) ?? null;
  }
  const wanted = fold(reference);
  if (!wanted) {
    return null;
  }
  const same = items.filter((item) => fold(item[nameKey]) === wanted);
  const near = same.length ? same : items.filter((item) => fold(item[nameKey]).includes(wanted));
  if (near.length === 1 && (same.length || !exact)) {
    return near[0];
  }
  if (near.length) {
    throw new ChoiceError(exact && !same.length
      ? 'Aucun nom n’est exactement « ' + reference + ' ». Donne le numéro :'
      : 'Plusieurs noms correspondent à « ' + reference + ' » : précise le numéro.', near, nameKey);
  }
  return null;
}

function findPlaylist(tracks, reference) {
  const playlists = groupByPlaylist(tracks);
  const playlist = pick(playlists, reference, 'name');
  if (!playlist) {
    throw new ChoiceError('Aucune playlist « ' + reference + ' » avec des titres.' + (playlists.length ? ' Playlists :' : ''), playlists, 'name');
  }
  return playlist;
}

function findTrack(login, tracks, reference, exact = false) {
  const isId = /^\d+$/.test(reference);
  if (!isId && !login.playlist) {
    throw new Error('Donne le numéro du titre, ou choisis d’abord sa playlist avec « jb cd ».');
  }
  const track = pick(isId ? tracks : tracks.filter((candidate) => candidate.playlist_id === login.playlist), reference, 'title', exact);
  if (!track) {
    throw new Error(isId ? 'Aucun titre n° ' + reference + ' dans tes playlists : voir « jb ls --all ».'
      : 'Aucun titre « ' + reference + ' » dans la playlist choisie : voir « jb ls ».');
  }
  return track;
}

// --- Commandes ---

const STATUS = { pending: 'demandé', ready: 'prêt' };
const SECRET_STATE = {
  ok: 'présent',
  none: 'pas encore créé, il le sera au premier envoi',
  missing: 'absent, à copier depuis ton premier ordinateur',
  different: 'différent de celui de tes fichiers, à copier depuis ton premier ordinateur',
};

function idWidth(items) {
  return Math.max(2, ...items.map((item) => String(item.id).length));
}

/** Titres rangés par playlist. Le titre passe avant l’adresse, qui peut être coupée par le terminal. */
function sayTracks(tracks) {
  const width = idWidth(tracks);
  const titleWidth = Math.min(50, Math.max(5, ...tracks.map((track) => clean(track.title).length)));
  const row = (id, state, size, title, url) => say('  ' + String(id).padStart(width) + '  ' + state.padEnd(7) + '  ' + size.padStart(7) + '  ' + clean(title).padEnd(titleWidth) + '  ' + url);
  for (const [index, playlist] of groupByPlaylist(tracks).entries()) {
    if (index) {
      say('');
    }
    say('/' + playlist.name + '  (n° ' + playlist.id + ')');
    row('N°', 'ÉTAT', 'TAILLE', 'TITRE', 'ADRESSE');
    for (const track of playlist.tracks) {
      row(track.id, STATUS[track.status] ?? '-', track.status === 'ready' ? megabytes(track.size) : '', track.title, track.url ?? '-');
    }
  }
}

/** Chaque commande parle avec say(), et renvoie ce qu’affiche --json. */
const commands = {
  async login([site, email], options) {
    const url = siteUrl(site);
    const password = await readPassword(options.stdin);
    const { token, user_id } = await call({ site: url }, { action: 'login' }, { body: new URLSearchParams({ email, password }) });
    mkdirSync(directory, { recursive: true, mode: 0o700 });
    saveLogin({ site: url, email, user_id, token });
    say('Connecté : ' + email + ' sur ' + url);
    return { site: url, email, user_id };
  },

  async logout() {
    const login = readLogin();
    try {
      await call(login, { action: 'logout' });
    } catch (error) {
      if (error.status !== 401) {
        warn('Le site n’a pas pu être prévenu (' + error.message + '). Le jeton y expirera seul, 90 jours après sa dernière utilisation.');
      }
    }
    rmSync(loginFile);
    say('Déconnecté. Ton secret est conservé : ' + secretPath(login));
    return { site: login.site, email: login.email };
  },

  async status() {
    const login = readLogin();
    // Affiché avant l’appel : utile aussi quand le site refuse ou ne répond pas.
    say('Site      : ' + login.site);
    say('Compte    : ' + login.email);
    const { email, key_id: known, used, quota } = await call(login, { action: 'account' });
    say('Connexion : active');
    say('Place     : ' + megabytes(used) + ' sur ' + megabytes(quota) + (quota ? ' (' + Math.round(used / quota * 100) + ' %)' : ''));
    const path = secretPath(login);
    const secret = readSecret(path);
    let state = 'ok';
    if (!secret) {
      state = known ? 'missing' : 'none';
    } else if (known && secretId(secret) !== known) {
      state = 'different';
    }
    say('Secret    : ' + SECRET_STATE[state] + ' (' + path + ')');
    return { site: login.site, email, user_id: login.user_id, used, quota, secret: { state, path } };
  },

  async list(args, options) {
    const login = readLogin();
    const tracks = await fetchTracks(login, Boolean(options.all));
    if (json) {
      return tracks;
    }
    if (!tracks.length) {
      say(options.all ? 'Tes playlists sont vides.' : 'Aucun titre demandé. « jb ls --all » montre tous tes titres.');
    }
    sayTracks(tracks);
    const { used, quota } = await call(login, { action: 'account' });
    say('');
    say('Place utilisée : ' + megabytes(used) + ' sur ' + megabytes(quota));
    return tracks;
  },

  async ls([reference], options) {
    const login = readLogin();
    if (reference && options.all) {
      throw new UsageError('Choisis entre une playlist et --all.');
    }
    const tracks = await fetchTracks(login);
    const isRoot = ROOT.includes(reference) || (!reference && !login.playlist);
    if (isRoot && !options.all && !options.missing && !options.requested) {
      const playlists = groupByPlaylist(tracks).map(({ id, name, tracks: content }) => (
        { id, name, ready: content.filter((track) => track.status === 'ready').length, requested: content.filter((track) => track.status === 'pending').length, total: content.length }));
      const width = idWidth(playlists);
      if (playlists.length) {
        say('N°'.padStart(width) + '   PRÊTS  DEMANDÉS  PLAYLIST');
      }
      for (const { id, name, ready, requested, total } of playlists) {
        say(String(id).padStart(width) + '  ' + (ready + '/' + total).padStart(6) + '  ' + String(requested || '-').padStart(8) + '  ' + name + '/');
      }
      if (!playlists.length) {
        say('Tes playlists sont vides.');
      }
      return playlists;
    }
    let found = tracks;
    if (reference && !isRoot) {
      found = findPlaylist(tracks, reference).tracks;
    } else if (!options.all && !isRoot) {
      found = tracks.filter((track) => track.playlist_id === login.playlist);
      if (!found.length) {
        throw new Error('La playlist choisie est vide ou n’existe plus : « jb cd / » pour en sortir.');
      }
    }
    if (options.missing) {
      found = found.filter((track) => track.status !== 'ready');
    }
    if (options.requested) {
      found = found.filter((track) => track.status === 'pending');
    }
    sayTracks(found);
    if (!found.length) {
      say(options.requested && tracks.length ? 'Aucun titre à télécharger : coche-les sur le site.' : options.missing && tracks.length ? 'Tous les titres ont un fichier.' : 'Tes playlists sont vides.');
    }
    return found;
  },

  async cd([reference = '/']) {
    const login = readLogin();
    if (ROOT.includes(reference)) {
      delete login.playlist;
      saveLogin(login);
      say('/');
      return { id: null, name: '/' };
    }
    const playlist = findPlaylist(await fetchTracks(login), reference);
    saveLogin({ ...login, playlist: playlist.id });
    say('/' + playlist.name);
    return { id: playlist.id, name: playlist.name };
  },

  async rm(references) {
    const login = readLogin();
    const tracks = await fetchTracks(login);
    // Tout est vérifié avant la première suppression. Une vidéo en double n’a qu’un fichier.
    const chosen = new Map();
    for (const reference of references) {
      const track = findTrack(login, tracks, reference, true);
      if (track.status !== 'ready') {
        throw new Error('« ' + track.title + ' » n’a pas de fichier. Rien n’a été supprimé.');
      }
      chosen.set(track.yt_code, track);
    }
    for (const track of chosen.values()) {
      await call(login, { action: 'delete', track: track.id });
      const copies = tracks.filter((other) => other.yt_code === track.yt_code).length - 1;
      say('Fichier supprimé du site : « ' + track.title + ' »' + (copies ? ' (présent ' + (copies + 1) + ' fois dans tes playlists, avec le même fichier)' : ''));
    }
    return [...chosen.values()].map((track) => ({ ...track, status: 'pending', size: 0 }));
  },

  async upload([reference, path], options) {
    const login = readLogin();
    const audio = await readAudio(path);
    const track = findTrack(login, await fetchTracks(login), reference);
    if (track.status === 'ready' && !options.replace) {
      throw new Error('« ' + track.title + ' » a déjà un fichier. Ajoute --replace pour le remplacer.');
    }
    const secret = await accountSecret(login);
    const uuid = randomUUID();
    const file = await encryptTrack(await accountKey(secret, login.user_id), uuid, track.yt_code, audio);
    await call(login, { action: 'upload', id: uuid, track: track.id, code: track.yt_code, replace: options.replace ? '1' : '0' }, {
      body: file,
      headers: { 'Content-Type': 'application/octet-stream', 'X-Jukebox-Key-Id': secretId(secret) },
    });
    say('Envoyé, chiffré : « ' + track.title + ' » (' + megabytes(file.length) + ')');
    return { ...track, status: 'ready', size: file.length };
  },

  async pair() {
    const login = readLogin();
    if (!(await call(login, { action: 'account' })).key_id) {
      throw new Error('Rien à lire pour l’instant : envoie d’abord un fichier avec « jb upload ».');
    }
    const code = await pairingCode(await accountSecret(login), login.user_id);
    const url = login.site + 'pair.php#' + code;
    const isLocal = new URL(login.site).protocol === 'http:';
    const modules = qrCode(url);
    // Un QR code ne sert qu’à l’écran, et un téléphone ne peut pas ouvrir « localhost ».
    if (!json && !isLocal && modules && process.stdout.isTTY) {
      console.log('\n' + qrText(modules) + '\n');
      say('Scanne ce QR code avec ton téléphone, ou ouvre ce lien dans le navigateur à autoriser :');
    } else {
      say('Ouvre ce lien dans le navigateur à autoriser :');
    }
    say('');
    say(url);
    say('');
    if (isLocal) {
      say('Pas de QR code : un téléphone ne peut pas ouvrir cette adresse. Il faut un site en HTTPS.');
    }
    say('Garde-le pour toi, comme un mot de passe : il contient la clé de tes fichiers et n’expire pas.');
    return { url, code };
  },

  async devices([id]) {
    const login = readLogin();
    const devices = await call(login, { action: 'devices' });
    if (!id) {
      for (const device of devices) {
        say(device.id + '  ajouté le ' + new Date(device.created_at * 1000).toLocaleString('fr-FR'));
      }
      say(devices.length ? 'N’autorise qu’un téléphone que tu viens d’ajouter : « jb devices <id> ».' : 'Aucun téléphone en attente.');
      return devices;
    }
    const device = devices.find((candidate) => candidate.id === id);
    if (!device) {
      throw new Error('Aucun téléphone en attente avec cet id.');
    }
    const secret = await accountSecret(login);
    await call(login, { action: 'device', id }, {
      body: new URLSearchParams({ wrapped_key: await wrapAccountKey(secret, login.user_id, device.public_key) }),
      headers: { 'X-Jukebox-Key-Id': secretId(secret) },
    });
    say('Téléphone autorisé.');
    return device;
  },

  async reset(args, options) {
    const login = readLogin();
    if (!options.yes) {
      if (!process.stdin.isTTY) {
        throw new Error('Confirmation impossible sans terminal : ajoute --yes.');
      }
      if ((await ask('Supprimer du site tous tes fichiers audio ? Tape « oui » pour confirmer : ')).trim().toLowerCase() !== 'oui') {
        throw new Error('Annulé, rien n’a été modifié.');
      }
    }
    await call(login, { action: 'reset' });
    say('Fichiers supprimés. Tes titres sont de nouveau à envoyer, et tes téléphones à autoriser.');
    return { reset: true };
  },
};

// --- Aide et lecture de la ligne de commande ---

/** commande => [arguments, description, options acceptées en plus de --json] ; <x> : obligatoire, [x] : facultatif */
const SYNTAX = {
  login: ['<site> <e-mail>', 'Connecte cet ordinateur à ton compte', ['stdin']],
  logout: ['', 'Le déconnecte ; ton secret est conservé', []],
  status: ['', 'Connexion, place utilisée et état du secret', []],
  ls: ['[playlist]', 'Playlists, ou titres de la playlist choisie', ['all', 'missing', 'requested']],
  cd: ['[playlist]', 'Choisit une playlist ; « cd / » en sort', []],
  upload: ['<titre> <fichier>', 'Chiffre un fichier MP3 ou M4A et l’associe à un titre', ['replace']],
  rm: ['<titre>...', 'Supprime du site le fichier d’un titre, pour en envoyer un autre', []],
  pair: ['', 'Autorise un navigateur à lire tes fichiers, par QR code ou par lien', []],
  devices: ['[id]', 'Navigateurs en attente ; avec un id, autorise celui-là', []],
  reset: ['', 'Secret perdu : supprime tes fichiers du site pour recommencer', ['yes']],
  // Remplacée par ls, et absente de l’aide : gardée pour les scripts.
  list: ['', 'Titres demandés hors connexion, et leur état', ['all']],
};

const OPTIONS = {
  all: 'ls : titres de toutes les playlists',
  missing: 'ls : seulement les titres sans fichier',
  requested: 'ls : seulement les titres à télécharger, cochés sur le site',
  replace: 'upload : remplace le fichier déjà associé',
  stdin: 'login : lit le mot de passe sur l’entrée standard',
  yes: 'reset : ne demande pas de confirmation',
  json: 'résultat en JSON, pour les scripts',
  help: 'aide d’une commande',
};

/** Commande mal écrite : code de sortie 2. */
class UsageError extends Error {}

function usage(name) {
  return ('jb ' + name + ' ' + SYNTAX[name][0]).trim();
}

function optionLines(names) {
  return names.map((name) => '  --' + name.padEnd(9) + OPTIONS[name].replace(/^\w+ : /, names.length > 4 ? '$&' : '')).join('\n') + '\n';
}

function help(name) {
  if (name) {
    return 'Usage : ' + usage(name) + '\n\n' + SYNTAX[name][1] + '.\n\n' + optionLines([...SYNTAX[name][2], 'json']);
  }
  const commandLines = Object.keys(SYNTAX).filter((command) => command !== 'list')
    .map((command) => '  ' + usage(command).slice(3).padEnd(26) + SYNTAX[command][1]);
  return 'Usage : jb <commande> [options]\n\n' + commandLines.join('\n') + `

Une playlist ou un titre se désigne par son numéro, première colonne de « jb ls »,
ou par un morceau de son nom. Un titre se cherche par son nom dans la playlist choisie.
« rm » demande le nom entier.

  jb ls                     les playlists et leur numéro
  jb cd 2                   choisit la playlist n° 2
  jb ls --missing           ses titres sans fichier
  jb ls --requested         ses titres à télécharger, cochés sur le site
  jb upload 14 chanson.mp3  envoie le fichier du titre n° 14
  jb rm 14                  le supprime du site

Options
` + optionLines(Object.keys(OPTIONS));
}

/** Renvoie [commande ou null pour l’aide générale, arguments, options]. */
function parseCommand() {
  const names = Object.keys(OPTIONS);
  const { positionals, values, tokens } = parseArgs({
    allowPositionals: true, strict: false, tokens: true, options: Object.fromEntries(names.map((name) => [name, { type: 'boolean' }])),
  });
  let [name, ...args] = positionals;
  if (name === 'help') {
    [name, ...args] = args;
    values.help = true;
  }
  if (name && !Object.hasOwn(SYNTAX, name)) {
    throw new UsageError('Commande inconnue : ' + name + '. « jb help » les affiche toutes.');
  }
  for (const token of tokens.filter(({ kind }) => kind === 'option')) {
    if (!names.includes(token.name) || !token.rawName.startsWith('--')) {
      throw new UsageError('Option inconnue : ' + token.rawName + '. ' + (name ? 'Voir « jb help ' + name + ' ».' : 'Voir « jb help ».'));
    }
    if (token.value !== undefined) {
      throw new UsageError('L’option ' + token.rawName + ' n’attend pas de valeur.');
    }
    if (name && !['json', 'help', ...SYNTAX[name][2]].includes(token.name)) {
      throw new UsageError('L’option ' + token.rawName + ' ne va pas avec « jb ' + name + ' ». Voir « jb help ' + name + ' ».');
    }
  }
  if (values.help || !name) {
    return [null, name ? [name] : [], values];
  }
  const expected = SYNTAX[name][0].split(' ').filter(Boolean);
  const required = expected.filter((argument) => argument.startsWith('<'));
  if (args.length < required.length) {
    throw new UsageError('Il manque ' + required.slice(args.length).join(' et ').replaceAll('...', '') + '. Usage : ' + usage(name));
  }
  if (args.length > expected.length && !SYNTAX[name][0].endsWith('...')) {
    throw new UsageError('Trop d’arguments. Un nom avec des espaces se met entre guillemets. Usage : ' + usage(name));
  }
  return [name, args, values];
}

async function main() {
  const [name, args, options] = parseCommand();
  if (!name) {
    process.stdout.write(help(args[0]));
    return;
  }
  json = Boolean(options.json);
  const result = await commands[name](args, options);
  if (json) {
    console.log(JSON.stringify(result, null, 2));
  }
}

main().catch((error) => {
  console.error(clean(error.message));
  error.choices?.forEach((choice) => console.error(clean(choice)));
  process.exitCode = error instanceof UsageError ? 2 : 1;
});
