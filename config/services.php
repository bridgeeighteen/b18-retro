<?php

declare(strict_types=1);

/**
 * Raw environment input. Defaults, coercion, invariants and key decoding live in
 * B18Retro\Support\Configuration; this file never contains secrets and is safe to commit.
 */

$env = static function (string $name): ?string {
    $value = getenv($name);

    return ($value === false || $value === '') ? null : $value;
};

$channelKeys = [];
$channelKeysJson = $env('CHANNEL_KEYS');
if (is_string($channelKeysJson)) {
    $decoded = json_decode($channelKeysJson, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('CHANNEL_KEYS must be a JSON object mapping channel names to base64 keys');
    }
    foreach ($decoded as $name => $key) {
        if (is_string($name) && is_string($key) && $name !== '' && $key !== '') {
            $channelKeys[$name] = $key;
        }
    }
}

foreach (['nds', 'java', 's60'] as $channelName) {
    $override = $env('CHANNEL_KEY_' . strtoupper($channelName));
    if (is_string($override)) {
        $channelKeys[$channelName] = $override;
    }
}

return [
    'app' => [
        'debug' => $env('APP_DEBUG'),
    ],
    'db' => [
        'path' => $env('DB_PATH'),
    ],
    'session' => [
        'ttl' => $env('SESSION_TTL'),
    ],
    'jwt' => [
        'secret' => $env('JWT_SECRET'),
        'ttl' => $env('JWT_TTL'),
    ],
    'crypto' => [
        'field_key' => $env('FIELD_KEY'),
    ],
    'channel_keys' => $channelKeys,
    'exam' => [
        'base_url' => $env('EXAM_BASE_URL'),
        'api_key' => $env('EXAM_API_KEY'),
        'auth_header' => $env('EXAM_AUTH_HEADER'),
        'auth_scheme' => $env('EXAM_AUTH_SCHEME'),
        'timeout' => $env('EXAM_TIMEOUT'),
    ],
    'flarum' => [
        'base_url' => $env('FLARUM_BASE_URL'),
        'api_key' => $env('FLARUM_API_KEY'),
        'admin_user_id' => $env('FLARUM_ADMIN_USER_ID'),
        'timeout' => $env('FLARUM_TIMEOUT'),
        'invite_mode' => $env('FLARUM_INVITE_MODE'),
        'invite_field' => $env('FLARUM_INVITE_FIELD'),
        'relationship_name' => $env('FLARUM_RELATIONSHIP_NAME'),
        'relationship_type' => $env('FLARUM_RELATIONSHIP_TYPE'),
        'cache_ttl' => $env('FLARUM_CACHE_TTL'),
        'session_ttl' => $env('FLARUM_SESSION_TTL'),
    ],
    'rate_limit' => [
        'handshake' => $env('HANDSHAKE_RATE_LIMIT'),
        'exam' => $env('EXAM_RATE_LIMIT'),
        'wap' => $env('WAP_RATE_LIMIT'),
        'window' => $env('RATE_WINDOW'),
    ],
];
