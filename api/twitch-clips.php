<?php
header('Content-Type: application/json');

$debug = isset($_GET['debug']) && $_GET['debug'] === '1';
$publicRoot = dirname(__DIR__);
$cacheDir = $publicRoot . '/cache';
$clipsCache = $cacheDir . '/twitch-clips.json';
$tokenCache = $cacheDir . '/twitch-token.json';
$configFile = __DIR__ . '/../config/twitch-config.php';

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonFile(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) @file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function twitchErrorMessage(array $json, string $fallback): string
{
    if (!empty($json['message'])) {
        return (string) $json['message'];
    }
    if (!empty($json['error'])) {
        return (string) $json['error'];
    }
    return $fallback;
}

function streamRequest(string $url, array $headers = [], ?array $postFields = null): array
{
    $headersList = array_map(static fn($header) => trim((string) $header), $headers);
    $options = [
        'http' => [
            'method' => $postFields === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headersList),
            'ignore_errors' => true,
            'timeout' => 15,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ];
    if ($postFields !== null) {
        $options['http']['content'] = http_build_query($postFields);
    }

    $http_response_header = [];
    $context = stream_context_create($options);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    $responseHeaders = $http_response_header ?: [];
    foreach ($responseHeaders as $headerLine) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/i', $headerLine, $matches)) {
            $status = (int) $matches[1];
            break;
        }
    }

    return [
        'status' => $status,
        'body' => $body === false ? '' : (string) $body,
        'error' => $body === false ? 'Stream request failed' : '',
    ];
}

function httpRequest(string $url, array $headers = [], ?array $postFields = null): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
            ]);
            if ($postFields !== null) {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($body !== false) {
                return ['status' => $status, 'body' => (string) $body, 'error' => $error];
            }
        }
    }

    return streamRequest($url, $headers, $postFields);
}

function cachedClips(string $path): array
{
    $cached = readJsonFile($path);
    return is_array($cached) && is_array($cached['clips'] ?? null) ? $cached['clips'] : [];
}

function normalFailure(string $clipsCache, string $message, bool $debug, array $debugData = []): void
{
    $clips = cachedClips($clipsCache);
    if ($clips) {
        $payload = [
            'clips' => $clips,
            'cached' => true,
            'warning' => $message,
        ];
        if ($debug) {
            $payload['debug'] = $debugData;
        }
        respond($payload, 200);
    }

    $payload = [
        'clips' => [],
        'cached' => false,
        'error' => $message,
    ];
    if ($debug) {
        $payload['debug'] = $debugData;
    }
    respond($payload, 502);
}

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

if (!is_file($configFile)) {
    normalFailure($clipsCache, 'Twitch configuration is not installed.', $debug, [
        'step' => 'config file not found',
        'config_path' => $configFile,
        'http_status' => null,
        'twitch_message' => null,
    ]);
}

try {
    $config = require $configFile;
} catch (Throwable $e) {
    normalFailure($clipsCache, 'Twitch configuration could not be loaded.', $debug, [
        'step' => 'config file not found',
        'config_path' => $configFile,
        'http_status' => null,
        'twitch_message' => null,
    ]);
}

if (!is_array($config) ||
    empty($config['client_id']) ||
    empty($config['client_secret']) ||
    strpos((string) $config['client_id'], 'YOUR_') === 0 ||
    strpos((string) $config['client_secret'], 'YOUR_') === 0) {
    normalFailure($clipsCache, 'Twitch configuration is incomplete.', $debug, [
        'step' => 'config file not found',
        'config_path' => $configFile,
        'http_status' => null,
        'twitch_message' => null,
    ]);
}

$broadcasterLogin = !empty($config['broadcaster_login'])
    ? (string) $config['broadcaster_login']
    : 'savagecabbagezx';

if (!$debug) {
    $freshClips = readJsonFile($clipsCache);
    if (is_array($freshClips) &&
        isset($freshClips['updated_at'], $freshClips['clips']) &&
        time() - (int) $freshClips['updated_at'] < 3600 &&
        is_array($freshClips['clips']) &&
        count($freshClips['clips'])) {
        respond(['clips' => $freshClips['clips'], 'cached' => true]);
    }
}

$token = null;
$tokenData = readJsonFile($tokenCache);
if (is_array($tokenData) &&
    isset($tokenData['access_token'], $tokenData['expires_at']) &&
    $tokenData['expires_at'] > time() + 300) {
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
    if (!is_array($tokenJson)) {
        $tokenJson = [];
    }
    if ($tokenResponse['status'] !== 200 || empty($tokenJson['access_token'])) {
        normalFailure($clipsCache, 'Twitch authentication failed.', $debug, [
            'step' => 'token request failed',
            'http_status' => $tokenResponse['status'],
            'twitch_message' => twitchErrorMessage($tokenJson, $tokenResponse['error'] ?: 'Token request failed'),
        ]);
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
    'https://api.twitch.tv/helix/users?' . http_build_query(['login' => $broadcasterLogin]),
    $helixHeaders
);
$userJson = json_decode($userResponse['body'], true);
if (!is_array($userJson)) {
    $userJson = [];
}
if ($userResponse['status'] !== 200 || empty($userJson['data'][0]['id'])) {
    normalFailure($clipsCache, 'Twitch broadcaster lookup failed.', $debug, [
        'step' => 'user lookup failed',
        'username' => $broadcasterLogin,
        'http_status' => $userResponse['status'],
        'twitch_message' => twitchErrorMessage($userJson, $userResponse['error'] ?: 'User lookup failed'),
    ]);
}
$broadcasterId = $userJson['data'][0]['id'];

$fetchClips = static function (?int $days) use ($helixHeaders, $broadcasterId): array {
    $parameters = [
        'broadcaster_id' => $broadcasterId,
        'first' => 20,
    ];
    if ($days !== null) {
        $parameters['started_at'] = gmdate(DATE_RFC3339, time() - ($days * 86400));
    }
    $query = http_build_query($parameters);
    $response = httpRequest('https://api.twitch.tv/helix/clips?' . $query, $helixHeaders);
    $json = json_decode($response['body'], true);
    return [
        'clips' => $response['status'] === 200 && is_array($json) ? ($json['data'] ?? []) : [],
        'response' => $response,
        'json' => is_array($json) ? $json : [],
    ];
};

$clips30 = $fetchClips(30);
$clipsResult = $clips30['clips'];
$clipsResponse = $clips30['response'];
$clipsJson = $clips30['json'];

if (count($clipsResult) < 6) {
    $clips365 = $fetchClips(365);
    $clipsResult = $clips365['clips'];
    $clipsResponse = $clips365['response'];
    $clipsJson = $clips365['json'];
}

if (count($clipsResult) === 0) {
    $clipsAllTime = $fetchClips(null);
    $clipsResult = $clipsAllTime['clips'];
    $clipsResponse = $clipsAllTime['response'];
    $clipsJson = $clipsAllTime['json'];
}

if ($clipsResponse['status'] === 200 &&
    is_array($clipsJson) &&
    array_key_exists('data', $clipsJson) &&
    count($clipsResult) === 0) {
    $payload = [
        'clips' => [],
        'cached' => false,
        'error' => 'No clips returned for the requested Twitch date ranges.',
    ];
    if ($debug) {
        $payload['debug'] = [
            'step' => 'clips request succeeded - no clips returned',
            'username' => $broadcasterLogin,
            'http_status' => 200,
            'twitch_message' => 'No clip records were returned for 30 days, 365 days, or all-time.',
        ];
    }
    respond($payload, 200);
}

if ($clipsResponse['status'] !== 200 || !is_array($clipsJson) || !array_key_exists('data', $clipsJson)) {
    normalFailure($clipsCache, 'Twitch clips request failed.', $debug, [
        'step' => 'clips request failed',
        'http_status' => $clipsResponse['status'],
        'twitch_message' => twitchErrorMessage($clipsJson, $clipsResponse['error'] ?: 'Clips request failed'),
    ]);
}

usort($clipsResult, static function ($a, $b) {
    return (int) ($b['view_count'] ?? 0) <=> (int) ($a['view_count'] ?? 0);
});
$clipsResult = array_slice($clipsResult, 0, 6);
$result = array_map(static function ($clip) {
    return [
        'id' => $clip['id'] ?? '',
        'title' => $clip['title'] ?? 'Twitch clip',
        'view_count' => (int) ($clip['view_count'] ?? 0),
        'thumbnail_url' => $clip['thumbnail_url'] ?? '',
        'url' => $clip['url'] ?? '',
        'created_at' => $clip['created_at'] ?? '',
    ];
}, $clipsResult);

if (count($result)) {
    @file_put_contents($clipsCache, json_encode([
        'updated_at' => time(),
        'clips' => $result,
    ], JSON_UNESCAPED_SLASHES));
    $payload = ['clips' => $result, 'cached' => false];
    if ($debug) {
        $payload['debug'] = [
            'step' => 'success',
            'username' => $broadcasterLogin,
        ];
    }
    respond($payload);
}

normalFailure($clipsCache, 'Twitch clips are temporarily unavailable.', $debug, [
    'step' => 'clips request succeeded - no clips returned',
    'http_status' => $clipsResponse['status'],
    'username' => $broadcasterLogin,
    'twitch_message' => 'No clip records were returned',
]);
