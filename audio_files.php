<?php

/**
 * Audio hors connexion, côté site : fichiers chiffrés envoyés par l’utilisateur avec
 * bin/jb. Chargé par api.php, bin/admin et les pages qui lisent ou comptent ces fichiers.
 * Le site ne voit ni l’audio en clair, ni le nom ou l’origine du fichier, ni aucune clé.
 */

const AUDIO_MAX_SIZE = 51 * 1024 * 1024; // octets ; bin/jb limite l’audio en clair à 50 Mo
const AUDIO_MAGIC = 'JBX1';
const AUDIO_MIN_SIZE = 33; // en-tête (4), vecteur (12), un octet d’audio, authentification (16)
const AUDIO_ABANDONED = 3600; // secondes avant de supprimer un fichier sans titre
const AUDIO_DEVICE_WAIT = 30 * 86400; // secondes laissées pour autoriser un navigateur
const AUDIO_DEFAULT_QUOTA = 1000; // Mo par compte

function is_audio_enabled()
{
    return config_value('OFFLINE_AUDIO', '0') === '1';
}

/** Place accordée à chaque compte, en octets. */
function audio_quota()
{
    return (int) config_value('AUDIO_QUOTA_MB', (string) AUDIO_DEFAULT_QUOTA) * 1024 * 1024;
}

function audio_used($user_id)
{
    return (int) db_query('SELECT COALESCE(SUM(size), 0) FROM audio_files WHERE fk_user = ?', [$user_id])->fetchColumn();
}

/** Tous comptes confondus. « free » : place libre sur le disque, null si l’hébergeur ne la donne pas. */
function audio_totals()
{
    $totals = array_map('intval', db_query("SELECT COUNT(*) AS files, COALESCE(SUM(size), 0) AS size, COUNT(DISTINCT fk_user) AS users FROM audio_files WHERE status = 'ready'")->fetch());
    $directory = is_dir(audio_directory()) ? audio_directory() : __DIR__;
    $free = function_exists('disk_free_space') ? @disk_free_space($directory) : false;
    return $totals + ['free' => $free === false ? null : (int) $free];
}

/** 86,9 Mo ; 1,2 Go à partir de 1024 Mo. Même unité que bin/jb et AUDIO_QUOTA_MB. */
function format_size($bytes)
{
    $megabytes = $bytes / 1024 / 1024;
    return $megabytes < 1024 ? number_format($megabytes, 1, ',', ' ') . ' Mo' : number_format($megabytes / 1024, 1, ',', ' ') . ' Go';
}

/** Place d’un compte : « 86,9 Mo sur 1000,0 Mo (9 %) ». */
function format_audio_usage($bytes)
{
    $quota = audio_quota();
    return format_size($bytes) . ' sur ' . format_size($quota) . ($quota > 0 ? ' (' . round($bytes / $quota * 100) . ' %)' : '');
}

/** UUIDv7 : commence par l’heure, donc rangé par ordre de création. */
function uuid7()
{
    $bytes = substr(pack('J', (int) (microtime(true) * 1000)), 2) . random_bytes(10);
    $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x70);
    $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

// --- Dossier des fichiers : seules ces fonctions y touchent ---

function audio_directory()
{
    // Par défaut dans database/, interdit d’accès HTTP (.htaccess, bin/router.php).
    return config_value('AUDIO_PATH', __DIR__ . '/database/audio');
}

function audio_path($id)
{
    return audio_directory() . '/' . $id . '.jbx';
}

/** Fichier provisoire, propre à cet envoi. */
function audio_temporary_path($id)
{
    $directory = audio_directory();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Dossier audio impossible à créer : ' . $directory);
    }
    return $directory . '/' . $id . '.' . bin2hex(random_bytes(4)) . '.part';
}

function delete_audio_files($ids)
{
    foreach ($ids as $id) {
        @unlink(audio_path($id)); // absent : titre demandé, mais jamais reçu
    }
}

/** Oublie les titres retirés de toutes les playlists de leur compte, et les fichiers sans titre. */
function clean_audio_files()
{
    db_query(
        'DELETE FROM audio_files WHERE NOT EXISTS (
            SELECT 1 FROM playlist p JOIN sessions s ON s.id = p.fk_session
            WHERE s.fk_user = audio_files.fk_user AND p.yt_code = audio_files.yt_code)'
    );
    $ids = array_flip(db_query('SELECT id FROM audio_files')->fetchAll(PDO::FETCH_COLUMN));
    foreach (array_merge(glob(audio_directory() . '/*.jbx') ?: [], glob(audio_directory() . '/*.part') ?: []) as $path) {
        $is_orphan = substr($path, -5) === '.part' || !isset($ids[basename($path, '.jbx')]);
        // Le délai protège un envoi en cours, dont la ligne n’est pas encore visible ici.
        if ($is_orphan && (int) @filemtime($path) <= time() - AUDIO_ABANDONED) {
            @unlink($path);
        }
    }
}

// --- Titres ---

/** Pistes du compte avec l’état de leur audio (null : pas demandé). $all : toutes, sinon les demandées. */
function audio_tracks($user_id, $all)
{
    $tracks = db_query(
        'SELECT p.id, s.id AS playlist_id, s.nom AS playlist, p.title, p.yt_code, a.status, a.size
        FROM playlist p JOIN sessions s ON s.id = p.fk_session
        LEFT JOIN audio_files a ON a.fk_user = s.fk_user AND a.yt_code = p.yt_code
        WHERE s.fk_user = ?' . ($all ? '' : ' AND a.id IS NOT NULL') . '
        ORDER BY s.id, p.`position`, p.id',
        [$user_id]
    )->fetchAll();
    return array_map(function ($track) {
        $track['id'] = (int) $track['id'];
        $track['playlist_id'] = (int) $track['playlist_id'];
        $track['size'] = (int) $track['size'];
        return $track;
    }, $tracks);
}

/** La fonction est-elle ouverte, sur le site et pour ce compte ? */
function is_audio_allowed($user)
{
    return $user && is_audio_enabled() && (int) db_query('SELECT offline_audio FROM users WHERE id = ?', [$user['id']])->fetchColumn() === 1;
}

/** Fichiers du compte, vidéo => id ; null si la fonction lui est fermée. */
function audio_ready_files($user)
{
    return is_audio_allowed($user)
        ? db_query("SELECT yt_code, id FROM audio_files WHERE fk_user = ? AND status = 'ready'", [$user['id']])->fetchAll(PDO::FETCH_KEY_PAIR)
        : null;
}

function is_video_code($code)
{
    return is_string($code) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $code) === 1;
}

/**
 * Titres à télécharger, playlist => [« wanted » : ids des titres marqués, « missing » : nombre
 * de titres sans fichier, marqués ou non]. Sans les playlists vides.
 */
function audio_requests($user_id)
{
    $requests = [];
    foreach (audio_tracks($user_id, true) as $track) {
        $request = $requests[$track['playlist_id']] ?? ['wanted' => [], 'missing' => 0];
        if ($track['status'] !== 'ready' && is_video_code($track['yt_code'])) {
            $request['missing']++;
            if ($track['status'] === 'pending') {
                $request['wanted'][] = $track['id'];
            }
        }
        $requests[$track['playlist_id']] = $request;
    }
    return $requests;
}

/**
 * Marque « à télécharger » un titre de la playlist, ou tous si $track_id est null ; ou retire
 * cette marque. Un titre qui a déjà son fichier ne change pas. false : titre introuvable.
 */
function request_audio($user_id, $playlist_id, $track_id, $wanted)
{
    $codes = db_query(
        'SELECT yt_code FROM playlist WHERE fk_session = ?' . ($track_id === null ? '' : ' AND id = ?'),
        $track_id === null ? [$playlist_id] : [$playlist_id, $track_id]
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($track_id !== null && !$codes) {
        return false;
    }
    db()->beginTransaction();
    try {
        // Même verrou que publish_audio_file() : un envoi simultané passe avant ou après.
        db_query('UPDATE users SET offline_audio = offline_audio WHERE id = ?', [$user_id]);
        $known = array_flip(db_query('SELECT yt_code FROM audio_files WHERE fk_user = ?', [$user_id])->fetchAll(PDO::FETCH_COLUMN));
        foreach (array_unique(array_filter($codes, 'is_video_code')) as $code) {
            if (!$wanted) {
                db_query("DELETE FROM audio_files WHERE fk_user = ? AND yt_code = ? AND status = 'pending'", [$user_id, $code]);
            } elseif (!isset($known[$code])) {
                db_query("INSERT INTO audio_files (id, fk_user, yt_code, status, size, updated_at) VALUES (?, ?, ?, 'pending', 0, ?)", [uuid7(), $user_id, $code, time()]);
            }
        }
        db()->commit();
    } catch (Throwable $exception) {
        db()->rollBack();
        throw $exception;
    }
    return true;
}

/**
 * Associe un fichier reçu en entier à une vidéo des playlists du compte. Renvoie
 * [code HTTP, message].
 */
function publish_audio_file($user_id, $id, $code, $temporary, $size, $replace)
{
    $old = false;
    db()->beginTransaction();
    try {
        // Verrouille le compte : deux envois simultanés ne dépassent pas le quota à eux deux.
        db_query('UPDATE users SET offline_audio = offline_audio WHERE id = ?', [$user_id]);
        $old = db_query('SELECT id, status, size FROM audio_files WHERE fk_user = ? AND yt_code = ?', [$user_id, $code])->fetch();
        $result = [204, ''];
        if ($old && $old['status'] === 'ready' && !$replace) {
            $result = [409, 'Ce titre a déjà un fichier. Ajoute --replace pour le remplacer.'];
        } elseif (audio_used($user_id) - ($old ? (int) $old['size'] : 0) + $size > audio_quota()) {
            $result = [507, 'Plus assez de place : ton compte est limité à ' . (audio_quota() / 1024 / 1024) . ' Mo.'];
        } elseif (db_query('SELECT 1 FROM audio_files WHERE id = ?', [$id])->fetchColumn() !== false) {
            $result = [409, 'Identifiant déjà utilisé.'];
        } else {
            db_query('DELETE FROM audio_files WHERE fk_user = ? AND yt_code = ?', [$user_id, $code]);
            db_query("INSERT INTO audio_files (id, fk_user, yt_code, status, size, updated_at) VALUES (?, ?, ?, 'ready', ?, ?)", [$id, $user_id, $code, $size, time()]);
            // Renommé dans la transaction : un titre « ready » a toujours son fichier.
            if (!rename($temporary, audio_path($id))) {
                throw new RuntimeException('Fichier audio impossible à mettre en place.');
            }
        }
        db()->commit();
    } catch (Throwable $exception) {
        db()->rollBack();
        throw $exception;
    }
    if ($old && $result[0] === 204) {
        delete_audio_files([$old['id']]);
    }
    return $result;
}

/** Supprime le fichier d’une vidéo, qui redevient « demandée ». false : elle n’en avait pas. */
function delete_track_audio($user_id, $code)
{
    db()->beginTransaction();
    try {
        // Même verrou que publish_audio_file() : un envoi simultané passe avant ou après.
        db_query('UPDATE users SET offline_audio = offline_audio WHERE id = ?', [$user_id]);
        $id = db_query("SELECT id FROM audio_files WHERE fk_user = ? AND yt_code = ? AND status = 'ready'", [$user_id, $code])->fetchColumn();
        if ($id !== false) {
            db_query("UPDATE audio_files SET status = 'pending', size = 0, updated_at = ? WHERE id = ?", [time(), $id]);
        }
        db()->commit();
    } catch (Throwable $exception) {
        db()->rollBack();
        throw $exception;
    }
    if ($id === false) {
        return false;
    }
    delete_audio_files([$id]);
    return true;
}

// --- Navigateurs et téléphones ---

/** Clé du compte chiffrée pour un navigateur : RSA 3072 bits, toujours 384 octets, soit 512 caractères en base64. */
function is_wrapped_audio_key($text)
{
    return (bool) preg_match('~^[A-Za-z0-9+/]{512}$~D', $text);
}

/** Clé du compte chiffrée avec son mot de passe, par le navigateur ; null si l’utilisateur ne l’a pas choisi. */
function audio_password_key($user_id)
{
    return db_query('SELECT audio_password_key FROM users WHERE id = ?', [$user_id])->fetchColumn() ?: null;
}

/** $key : vecteur (12), clé (32) et authentification (16), en base64 ; null pour l’oublier. false : mal formée. */
function save_audio_password_key($user_id, $key)
{
    if ($key !== null && !preg_match('~^[A-Za-z0-9+/]{80}$~D', $key)) {
        return false;
    }
    db_query('UPDATE users SET audio_password_key = ? WHERE id = ?', [$key, $user_id]);
    return true;
}

/** Enregistre la clé publique d’un navigateur et renvoie son id. L’utilisateur l’autorise ensuite avec « jb devices ». */
function add_audio_device($user_id, $public_key)
{
    // Jamais autorisés : oubliés. S’ils reviennent, ils s’enregistrent de nouveau.
    db_query('DELETE FROM audio_devices WHERE fk_user = ? AND wrapped_key IS NULL AND created_at < ?', [$user_id, time() - AUDIO_DEVICE_WAIT]);
    $id = uuid7();
    db_query('INSERT INTO audio_devices (id, fk_user, public_key, created_at) VALUES (?, ?, ?, ?)', [$id, $user_id, $public_key, time()]);
    return $id;
}

// --- Secret de l’utilisateur ---

/**
 * Vérifie l’empreinte du secret de l’utilisateur. La première reçue est gardée : ses
 * fichiers ne doivent pas être chiffrés avec deux secrets différents.
 */
function accept_audio_key($user_id, $key_id)
{
    db_query('UPDATE users SET audio_key_id = ? WHERE id = ? AND audio_key_id IS NULL', [$key_id, $user_id]);
    return hash_equals((string) db_query('SELECT audio_key_id FROM users WHERE id = ?', [$user_id])->fetchColumn(), $key_id);
}

/**
 * Secret perdu : supprime les fichiers du compte, devenus illisibles. Ses titres
 * redeviennent « demandés », et ses téléphones sont à autoriser de nouveau.
 */
function reset_audio($user_id)
{
    db()->beginTransaction();
    try {
        $ids = db_query('SELECT id FROM audio_files WHERE fk_user = ?', [$user_id])->fetchAll(PDO::FETCH_COLUMN);
        db_query('UPDATE users SET audio_key_id = NULL, audio_password_key = NULL WHERE id = ?', [$user_id]);
        db_query('UPDATE audio_devices SET wrapped_key = NULL WHERE fk_user = ?', [$user_id]);
        db_query("UPDATE audio_files SET status = 'pending', size = 0, updated_at = ? WHERE fk_user = ?", [time(), $user_id]);
        db()->commit();
    } catch (Throwable $exception) {
        db()->rollBack();
        throw $exception;
    }
    delete_audio_files($ids);
}
