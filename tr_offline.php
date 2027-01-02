<?php

/**
 * Navigateurs du propriétaire, en JSON. Action « device » :
 *   avec public_key, et session facultative : enregistre ce navigateur ;
 *   avec id : renvoie la clé du compte chiffrée pour lui, null s’il n’est pas autorisé.
 *   Pas encore autorisé, il reçoit aussi password_key : voir l’action « password ».
 * Action « authorize », avec id et wrapped_key : dépose cette clé, que le navigateur tient de « jb pair ».
 * Action « password », avec password et password_key : garde la clé du compte chiffrée avec ce mot de passe.
 * Action « files » : ids de tous les fichiers du compte, pour oublier les autres du cache du navigateur.
 * Action « queue », avec session, wanted et track facultatif : marque « à télécharger » ce titre, ou toute
 *   la playlist, ou retire la marque. Renvoie l’état de la playlist : voir audio_requests().
 * Comme audio.php, répond 404 à tous ceux que la fonction ne concerne pas.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/audio_files.php';

header('Cache-Control: no-store');
$user = current_user();
$not_found = ['error' => 'Introuvable.'];
if (!is_audio_allowed($user)) {
    json_response(404, $not_found);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_response(405, ['error' => 'Méthode non autorisée.']);
}
if (!csrf_is_valid()) {
    json_response(419, ['error' => 'La session a expiré.']);
}

$input = json_decode(file_get_contents('php://input'), true);
$field = function ($name) use ($input) {
    return is_array($input) && isset($input[$name]) && is_string($input[$name]) ? $input[$name] : '';
};
if ($field('action') === 'files') {
    json_response(200, ['files' => array_values(audio_ready_files($user))]);
}
if ($field('action') === 'queue') {
    $track = isset($input['track']) ? positive_int($input['track']) : null;
    if (!isset($input['wanted']) || !is_bool($input['wanted']) || (isset($input['track']) && $track === null)) {
        json_response(400, ['error' => 'Requête invalide.']);
    }
    $playlist = find_playlist($field('session'));
    if (!$playlist || !is_playlist_owner($playlist, $user) || !request_audio((int) $user['id'], (int) $playlist['id'], $track, $input['wanted'])) {
        json_response(404, $not_found);
    }
    json_response(200, audio_requests($user['id'])[(int) $playlist['id']] ?? ['wanted' => [], 'missing' => 0]);
}
if ($field('action') === 'authorize') {
    if (!is_wrapped_audio_key($field('wrapped_key'))) {
        json_response(400, ['error' => 'Clé invalide.']);
    }
    // Une clé déjà déposée est remplacée : elle peut dater d’avant « jb reset ».
    $device = db_query('SELECT id FROM audio_devices WHERE id = ? AND fk_user = ?', [$field('id'), $user['id']])->fetch();
    if (!$device) {
        json_response(404, $not_found);
    }
    db_query('UPDATE audio_devices SET wrapped_key = ? WHERE id = ?', [$field('wrapped_key'), $device['id']]);
    json_response(200, ['ok' => true]);
}
if ($field('action') === 'password') {
    try {
        confirm_password($user, $field('password'));
    } catch (AccountError $exception) {
        json_response(422, ['error' => $exception->getMessage()]);
    }
    $key = $field('password_key');
    $key !== '' && save_audio_password_key($user['id'], $key) ? json_response(200, ['ok' => true]) : json_response(400, ['error' => 'Clé invalide.']);
}
if ($field('action') !== 'device') {
    json_response(400, ['error' => 'Requête invalide.']);
}

if ($field('id') !== '') {
    $device = db_query('SELECT id, wrapped_key FROM audio_devices WHERE id = ? AND fk_user = ?', [$field('id'), $user['id']])->fetch();
    if (!$device) {
        json_response(404, $not_found);
    }
    json_response(200, $device + ($device['wrapped_key'] === null ? ['password_key' => audio_password_key($user['id'])] : []));
}

// RSA 3072 bits, SPKI : toujours 422 octets, soit 564 caractères en base64. bin/jb vérifie la clé elle-même.
if (!preg_match('~^[A-Za-z0-9+/]{563}=$~D', $field('public_key'))) {
    json_response(400, ['error' => 'Clé invalide.']);
}
// Un navigateur n’est enregistré que s’il a un fichier à lire : dans la playlist ouverte, ou dans le compte depuis pair.php.
if ($field('session') === '') {
    $has_file = (bool) audio_ready_files($user);
} else {
    $playlist = find_playlist($field('session'));
    $has_file = $playlist && is_playlist_owner($playlist, $user) && db_query(
        "SELECT 1 FROM playlist p JOIN audio_files a ON a.yt_code = p.yt_code WHERE p.fk_session = ? AND a.fk_user = ? AND a.status = 'ready' LIMIT 1",
        [$playlist['id'], $user['id']]
    )->fetchColumn() !== false;
}
if (!$has_file) {
    json_response(404, $not_found);
}
json_response(200, ['id' => add_audio_device($user['id'], $field('public_key')), 'wrapped_key' => null, 'password_key' => audio_password_key($user['id'])]);
