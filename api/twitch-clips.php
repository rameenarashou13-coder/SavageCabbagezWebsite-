<?php
header('Content-Type: application/json');

$cacheDir = dirname(__DIR__) . '/cache';
$clipsCache = $cacheDir . '/twitch-clips.json';
$tokenCache = $cacheDir . '/twitch-token.json';
$configFile = dirname(__DIR__) . '/config/twitch-config.php';

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

function respond(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonFile(string $path): ?array {
    if (!is_file($path)) return null;
    $data = json_decode((string) @file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function httpRequest(string $url, array $headers = [], array $postFields = null): array {
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => '', 'error' => 'cURL is unavailable'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['status' => 0, 'body' => '', 'error' => 'Could not initialize cURL'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $body, 'error' => $error];
}

function fallbackResponse(string $clipsCache, string $message): void {
    $cached = readJsonFile($clipsCache);
    if (is_array($cached) && isset($cached['clips']) && is_array($cached['clips']) && count($cached['clips'])) {
        respond(['clips' => $cached['clips'], 'cached' => true, 'warning' => $message]);
    }
    respond(['clips' => [], 'cached' => false, 'error' => $message], 502);
}

$freshClips = readJsonFile($clipsCache);
if (is_array($freshClips) && isset($freshClips['updated_at'], $freshClips['clips']) &&
    time() - (int) $freshClips['updated_at'] < 3600 &&
    is_array($freshClips['clips']) && count($freshClips['clips'])) {
    respond(['clips' => $freshClips['clips'], 'cached' => true]);
}

if (!is_file($configFile)) {
    fallbackResponse($clipsCache, 'Twitch configuration is not installed.');
}
$config = require $configFile;
if (!is_array($config) || empty($config['client_id']) || empty($config['client_secret']) || empty($config['broadcaster_login'])) {
    fallbackResponse($clipsCache, 'Twitch configuration is incomplete.');
}

$tokenData = readJsonFile($tokenCache);
$token = null;
if (is_array($tokenData) && isset($tokenData['access_token'], $tokenData['expires_at']) && $tokenData['expires_at'] > time() + 300) {
    $token = $tokenData['access_token'];
} else {
    $tokenResponse = httpRequest(
        'https://id.twitch.tv/oauth2/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        [
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'grant_type' => 'client_credentials',
        ]
    );
    $tokenJson = json_decode($tokenResponse['body'], true);
    if ($tokenResponse['status'] !== 200 || empty($tokenJson['access_token'])) {
        fallbackResponse($clipsCache, 'Twitch authentication failed.');
    }
    $token = $tokenJson['access_token'];
    @file_put_contents($tokenCache, json_encode([
        'access_token' => $token,
        'expires_at' => time() + (int) ($tokenJson['expires_in'] ?? 3600),
    ]));
}

$helixHeaders = [
    'Client-Id: ' . $config['client_id'],
    'Authorization: Bearer ' . $token,
];
$userResponse = httpRequest(
    'https://api.twitch.tv/helix/users?' . http_build_query(['login' => $config['broadcaster_login']]),
    $helixHeaders
);
$userJson = json_decode($userResponse['body'], true);
if ($userResponse['status'] !== 200 || empty($userJson['data'][0]['id'])) {
    fallbackResponse($clipsCache, 'Twitch broadcaster lookup failed.');
}
$broadcasterId = $userJson['data'][0]['id'];

$fetchClips = function (int $days) use ($helixHeaders, $broadcasterId): array {
    $query = http_build_query([
        'broadcaster_id' => $broadcasterId,
        'first' => 20,
        'started_at' => gmdate(DATE_RFC3339, time() - ($days * 86400)),
    ]);
    $response = httpRequest('https://api.twitch.tv/helix/clips?' . $query, $helixHeaders);
    $json = json_decode($response['body'], true);
    return $response['status'] === 200 && is_array($json) ? ($json['data'] ?? []) : [];
};

$clips = $fetchClips(30);
if (count($clips) < 6) $clips = $fetchClips(365);

usort($clips, fn($a, $b) => (int) ($b['view_count'] ?? 0) <=> (int) ($a['view_count'] ?? 0));
$clips = array_slice($clips, 0, 6);
$result = array_map(fn($clip) => [
    'id' => $clip['id'] ?? '',
    'title' => $clip['title'] ?? 'Twitch clip',
    'view_count' => (int) ($clip['view_count'] ?? 0),
    'thumbnail_url' => $clip['thumbnail_url'] ?? '',
    'url' => $clip['url'] ?? '',
    'created_at' => $clip['created_at'] ?? '',
], $clips);

if (count($result)) {
    @file_put_contents($clipsCache, json_encode(['updated_at' => time(), 'clips' => $result], JSON_UNESCAPED_SLASHES));
    respond(['clips' => $result, 'cached' => false]);
}
fallbackResponse($clipsCache, 'Twitch clips are temporarily unavailable.');
