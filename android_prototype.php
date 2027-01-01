<?php

ini_set('display_errors', '0');

require_once __DIR__ . '/connect_inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    $respond(405, ['error' => 'Méthode non autorisée.']);
}

$enabled = config_value('ANDROID_PROTO_ENABLED', '0') === '1';
$expectedToken = config_value('ANDROID_PROTO_TOKEN');
$authorization = isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
$providedToken = strpos($authorization, 'Bearer ') === 0 ? substr($authorization, 7) : '';

if (!$enabled || $expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    $respond(403, ['error' => 'Accès refusé.']);
}

$validUrl = static function (string $url, bool $allowEmpty = false): bool {
    if ($url === '') {
        return $allowEmpty;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return false;
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    if ($scheme === 'https') {
        return true;
    }
    return $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '10.0.2.2'], true);
};

$streamUrl = config_value('ANDROID_PROTO_STREAM_URL');
$artworkUrl = config_value('ANDROID_PROTO_ARTWORK_URL');

if (!$validUrl($streamUrl) || !$validUrl($artworkUrl, true)) {
    $respond(503, ['error' => 'Prototype mal configuré.']);
}

$respond(200, [
    'title' => config_value('ANDROID_PROTO_TITLE', 'Prototype Jukebox'),
    'streamUrl' => $streamUrl,
    'artworkUrl' => $artworkUrl,
]);
