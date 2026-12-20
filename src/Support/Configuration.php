<?php

declare(strict_types=1);

namespace B18Retro\Support;

use B18Retro\Exception\ConfigurationException;
use B18Retro\Service\FieldCipher;
use B18Retro\Service\Flarum;

/**
 * Deep configuration module: one place for defaults, schema coercion, invariants
 * and one-time key decoding. Composition receives an already-valid object and
 * constructors do not re-check configuration input.
 */
final class Configuration
{
    private function __construct(
        public readonly bool $debug,
        public readonly string $dbPath,
        public readonly int $sessionTtl,
        public readonly string $jwtSecret,
        public readonly int $jwtTtl,
        public readonly string $jwtIssuer,
        public readonly string $fieldKey,
        /** @var array<string, string> Raw 32-byte channel keys indexed by channel name. */
        public readonly array $channelKeys,
        public readonly string $examBaseUrl,
        public readonly string $examApiKey,
        public readonly string $examAuthHeader,
        public readonly string $examAuthScheme,
        public readonly int $examTimeout,
        public readonly string $flarumBaseUrl,
        public readonly string $flarumApiKey,
        public readonly string $flarumAdminUserId,
        public readonly int $flarumTimeout,
        public readonly string $flarumInviteMode,
        public readonly string $flarumInviteField,
        public readonly string $flarumRelationshipName,
        public readonly string $flarumRelationshipType,
        public readonly int $flarumCacheTtl,
        public readonly int $flarumSessionTtl,
        public readonly int $handshakeRateLimit,
        public readonly int $examRateLimit,
        public readonly int $wapRateLimit,
        public readonly int $rateWindow,
    ) {
    }

    /**
     * @param array<string, mixed> $raw Raw environment/config values; null entries fall back to defaults.
     */
    public static function fromArray(array $raw): self
    {
        $config = array_replace_recursive(self::defaults(), self::withoutNulls($raw));

        $app = self::section($config, 'app');
        $db = self::section($config, 'db');
        $session = self::section($config, 'session');
        $jwt = self::section($config, 'jwt');
        $crypto = self::section($config, 'crypto');
        $exam = self::section($config, 'exam');
        $flarum = self::section($config, 'flarum');
        $rate = self::section($config, 'rate_limit');

        $debug = self::boolValue($app['debug'] ?? false, 'APP_DEBUG');
        $dbPath = self::stringValue($db['path'] ?? '', 'DB_PATH');
        $sessionTtl = self::intValue($session['ttl'] ?? 7200, 'SESSION_TTL');

        $jwtSecret = self::stringValue($jwt['secret'] ?? '', 'JWT_SECRET');
        if (strlen($jwtSecret) < 32) {
            throw new ConfigurationException('JWT_SECRET must be at least 32 bytes');
        }
        $jwtTtl = self::intValue($jwt['ttl'] ?? 1800, 'JWT_TTL');
        if ($jwtTtl < 60 || $jwtTtl > 86400) {
            throw new ConfigurationException('JWT_TTL must be between 60 and 86400 seconds');
        }
        $jwtIssuer = self::stringValue($jwt['issuer'] ?? 'b18-retro', 'JWT issuer');
        if ($jwtIssuer === '') {
            throw new ConfigurationException('JWT issuer must not be empty');
        }

        try {
            $fieldKey = FieldCipher::decodeBase64Key(self::stringValue($crypto['field_key'] ?? '', 'FIELD_KEY'));
        } catch (\InvalidArgumentException $e) {
            throw new ConfigurationException('FIELD_KEY must be a base64 encoded 32-byte key', 0, $e);
        }

        $channelKeysRaw = $config['channel_keys'] ?? [];
        if (!is_array($channelKeysRaw) || $channelKeysRaw === []) {
            throw new ConfigurationException('At least one channel key is required (CHANNEL_KEYS / CHANNEL_KEY_*)');
        }
        $channelKeys = [];
        foreach ($channelKeysRaw as $channel => $encodedKey) {
            if (!is_string($channel) || $channel === '' || !is_string($encodedKey)) {
                throw new ConfigurationException('Channel keys must map non-empty channel names to base64 encoded 32-byte keys');
            }
            try {
                $channelKeys[$channel] = FieldCipher::decodeBase64Key($encodedKey);
            } catch (\InvalidArgumentException $e) {
                throw new ConfigurationException("Channel key for '{$channel}' must be a base64 encoded 32-byte key", 0, $e);
            }
        }
        if ($channelKeys === []) {
            throw new ConfigurationException('At least one channel key is required (CHANNEL_KEYS / CHANNEL_KEY_*)');
        }

        if ($sessionTtl < 300) {
            throw new ConfigurationException('SESSION_TTL must be at least 300 seconds');
        }
        if ($dbPath === '') {
            throw new ConfigurationException('DB_PATH must not be empty');
        }

        $examBaseUrl = self::stringValue($exam['base_url'] ?? '', 'EXAM_BASE_URL');
        self::validateUpstreamUrl($examBaseUrl, 'EXAM_BASE_URL');
        $examApiKey = self::stringValue($exam['api_key'] ?? '', 'EXAM_API_KEY');
        $examAuthHeader = self::stringValue($exam['auth_header'] ?? 'Authorization', 'EXAM_AUTH_HEADER');
        if ($examAuthHeader === '') {
            throw new ConfigurationException('EXAM_AUTH_HEADER must not be empty');
        }
        $examAuthScheme = self::stringValue($exam['auth_scheme'] ?? 'Bearer', 'EXAM_AUTH_SCHEME');
        $examTimeout = self::intValue($exam['timeout'] ?? 10, 'EXAM_TIMEOUT');
        if ($examTimeout < 1 || $examTimeout > 60) {
            throw new ConfigurationException('EXAM_TIMEOUT must be between 1 and 60 seconds');
        }
        $flarumBaseUrl = self::stringValue($flarum['base_url'] ?? '', 'FLARUM_BASE_URL');
        self::validateUpstreamUrl($flarumBaseUrl, 'FLARUM_BASE_URL');
        $flarumApiKey = self::stringValue($flarum['api_key'] ?? '', 'FLARUM_API_KEY');
        if ($flarumApiKey === '') {
            throw new ConfigurationException('FLARUM_API_KEY is required');
        }
        $flarumAdminUserId = self::stringValue($flarum['admin_user_id'] ?? '1', 'FLARUM_ADMIN_USER_ID');
        if ($flarumAdminUserId === '') {
            throw new ConfigurationException('FLARUM_ADMIN_USER_ID must not be empty');
        }
        $flarumTimeout = self::intValue($flarum['timeout'] ?? 10, 'FLARUM_TIMEOUT');
        if ($flarumTimeout < 1 || $flarumTimeout > 60) {
            throw new ConfigurationException('FLARUM_TIMEOUT must be between 1 and 60 seconds');
        }
        $flarumInviteMode = self::stringValue($flarum['invite_mode'] ?? 'attribute', 'FLARUM_INVITE_MODE');
        if (!in_array($flarumInviteMode, Flarum::INVITE_MODES, true)) {
            throw new ConfigurationException('FLARUM_INVITE_MODE must be one of: ' . implode(', ', Flarum::INVITE_MODES));
        }
        $flarumInviteField = self::stringValue($flarum['invite_field'] ?? 'fof-doorkey', 'FLARUM_INVITE_FIELD');
        $flarumRelationshipName = self::stringValue($flarum['relationship_name'] ?? 'doorkey', 'FLARUM_RELATIONSHIP_NAME');
        $flarumRelationshipType = self::stringValue($flarum['relationship_type'] ?? 'fof-doorkeys', 'FLARUM_RELATIONSHIP_TYPE');
        if ($flarumInviteField === '' || $flarumRelationshipName === '' || $flarumRelationshipType === '') {
            throw new ConfigurationException('Flarum invite field and relationship names must not be empty');
        }
        $flarumCacheTtl = self::intValue($flarum['cache_ttl'] ?? 900, 'FLARUM_CACHE_TTL');
        if ($flarumCacheTtl < 0) {
            throw new ConfigurationException('FLARUM_CACHE_TTL must be 0 or greater');
        }
        $flarumSessionTtl = self::intValue($flarum['session_ttl'] ?? 604800, 'FLARUM_SESSION_TTL');
        if ($flarumSessionTtl < 300) {
            throw new ConfigurationException('FLARUM_SESSION_TTL must be at least 300 seconds');
        }

        $handshakeRateLimit = self::intValue($rate['handshake'] ?? 60, 'HANDSHAKE_RATE_LIMIT');
        $examRateLimit = self::intValue($rate['exam'] ?? 120, 'EXAM_RATE_LIMIT');
        $wapRateLimit = self::intValue($rate['wap'] ?? 120, 'WAP_RATE_LIMIT');
        $rateWindow = self::intValue($rate['window'] ?? 60, 'RATE_WINDOW');
        foreach ([
            'HANDSHAKE_RATE_LIMIT' => $handshakeRateLimit,
            'EXAM_RATE_LIMIT' => $examRateLimit,
            'WAP_RATE_LIMIT' => $wapRateLimit,
            'RATE_WINDOW' => $rateWindow,
        ] as $name => $value) {
            if ($value < 1) {
                throw new ConfigurationException("{$name} must be at least 1");
            }
        }

        return new self(
            $debug,
            $dbPath,
            $sessionTtl,
            $jwtSecret,
            $jwtTtl,
            $jwtIssuer,
            $fieldKey,
            $channelKeys,
            $examBaseUrl,
            $examApiKey,
            $examAuthHeader,
            $examAuthScheme,
            $examTimeout,
            $flarumBaseUrl,
            $flarumApiKey,
            $flarumAdminUserId,
            $flarumTimeout,
            $flarumInviteMode,
            $flarumInviteField,
            $flarumRelationshipName,
            $flarumRelationshipType,
            $flarumCacheTtl,
            $flarumSessionTtl,
            $handshakeRateLimit,
            $examRateLimit,
            $wapRateLimit,
            $rateWindow,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function defaults(): array
    {
        return [
            'app' => ['debug' => false],
            'db' => ['path' => dirname(__DIR__, 2) . '/storage/gateway.sqlite'],
            'session' => ['ttl' => 7200],
            'jwt' => ['secret' => '', 'ttl' => 1800, 'issuer' => 'b18-retro'],
            'crypto' => ['field_key' => ''],
            'channel_keys' => [],
            'exam' => [
                'base_url' => '',
                'api_key' => '',
                'auth_header' => 'Authorization',
                'auth_scheme' => 'Bearer',
                'timeout' => 10,
            ],
            'flarum' => [
                'base_url' => '',
                'api_key' => '',
                'admin_user_id' => '1',
                'timeout' => 10,
                'invite_mode' => 'attribute',
                'invite_field' => 'fof-doorkey',
                'relationship_name' => 'doorkey',
                'relationship_type' => 'fof-doorkeys',
                'cache_ttl' => 900,
                'session_ttl' => 604800,
            ],
            'rate_limit' => [
                'handshake' => 60,
                'exam' => 120,
                'wap' => 120,
                'window' => 60,
            ],
        ];
    }

    /**
     * Null values in raw input (for example unset environment variables from
     * config/services.php) mean "use the default", not "override with null".
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private static function withoutNulls(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            if ($item === null) {
                continue;
            }
            $out[$key] = is_array($item) ? self::withoutNulls($item) : $item;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function section(array $config, string $name): array
    {
        if (!isset($config[$name]) || !is_array($config[$name])) {
            throw new ConfigurationException("Configuration section {$name} must be an object");
        }

        return $config[$name];
    }

    private static function stringValue(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new ConfigurationException("{$name} must be a string");
        }

        return $value;
    }

    private static function intValue(mixed $value, string $name): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        throw new ConfigurationException("{$name} must be an integer");
    }

    private static function boolValue(mixed $value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new ConfigurationException("{$name} must be a boolean");
        }

        return $parsed;
    }

    /**
     * Upstream links must use HTTPS, except plain HTTP on loopback for local development.
     */
    private static function validateUpstreamUrl(string $url, string $envName): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new ConfigurationException("{$envName} must be an absolute URL");
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https') {
            return;
        }
        if ($scheme === 'http' && self::isLoopbackHost($host)) {
            return;
        }
        throw new ConfigurationException("{$envName} must use HTTPS (HTTP is allowed only for loopback addresses)");
    }

    private static function isLoopbackHost(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    }
}
