<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\ApiException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

final class TokenService
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 1800,
        private readonly string $issuer = 'b18-retro',
    ) {
    }

    /**
     * @return array{token: string, expires_in: int, expires_at: int, issued_at: int, jti: string, claims: array<string, mixed>}
     */
    public function issue(string $subject, string $clientChannel, ?string $sessionId = null, ?int $now = null): array
    {
        $now ??= time();
        $claims = [
            'sub' => $subject,
            'ch' => $clientChannel,
            'sid' => $sessionId,
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $now,
            'exp' => $now + $this->ttlSeconds,
            'iss' => $this->issuer,
        ];

        $token = JWT::encode($claims, $this->secret, 'HS256');

        return [
            'token' => $token,
            'expires_in' => $this->ttlSeconds,
            'expires_at' => $claims['exp'],
            'issued_at' => $now,
            'jti' => $claims['jti'],
            'claims' => $claims,
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws ApiException 401 token_expired / invalid_token
     */
    public function verify(string $token): array
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, 'HS256'));
        } catch (ExpiredException $e) {
            throw new ApiException(401, 'token_expired', '令牌已过期，请重新 handshake', [], $e);
        } catch (Throwable $e) {
            throw new ApiException(401, 'invalid_token', '令牌无效', [], $e);
        }

        $claims = get_object_vars($decoded);
        if (
            !isset($claims['sub'], $claims['ch'], $claims['jti'], $claims['exp'], $claims['iat'])
            || !is_string($claims['sub']) || $claims['sub'] === ''
            || !is_string($claims['ch']) || $claims['ch'] === ''
            || !is_string($claims['jti']) || !preg_match('/^[a-f0-9]{32}$/', $claims['jti'])
            || !is_int($claims['exp']) || !is_int($claims['iat'])
            || (isset($claims['iss']) && $claims['iss'] !== $this->issuer)
            || (isset($claims['sid']) && !is_string($claims['sid']))
        ) {
            throw new ApiException(401, 'invalid_token', '令牌声明无效');
        }

        return $claims;
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }
}
