<?php

declare(strict_types=1);

namespace B18Retro\Service;

use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Server-side forum login session for the legacy WAP portal.
 *
 * The browser only receives a random HttpOnly cookie; the Flarum user access token
 * is encrypted with Sodium at rest and never sent to the browser.
 */
final class ForumPortalSession
{
    public const COOKIE_NAME = 'forum_session';

    public function __construct(
        private readonly PDO $pdo,
        private readonly FieldCipher $cipher,
        private readonly WebFlowToken $flow,
        private readonly int $ttlSeconds = 604800,
    ) {
    }

    /**
     * @return array{session_key: string, forum_user_id: int, username: string, token: string}|null
     */
    public function current(ServerRequestInterface $request): ?array
    {
        $sessionKey = self::cookieValue($request, self::COOKIE_NAME);
        if ($sessionKey === null || preg_match('/^[a-f0-9]{64}$/', $sessionKey) !== 1) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT * FROM forum_session WHERE session_key = :key');
        $stmt->execute([':key' => $sessionKey]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        if ((int) $row['expires_at'] < time()) {
            $this->destroy($sessionKey);

            return null;
        }

        try {
            $token = $this->cipher->decrypt((string) $row['token_enc']);
        } catch (\Throwable) {
            $this->destroy($sessionKey);

            return null;
        }

        return [
            'session_key' => $sessionKey,
            'forum_user_id' => (int) $row['forum_user_id'],
            'username' => (string) $row['username'],
            'token' => $token,
        ];
    }

    public function create(int $forumUserId, string $username, string $forumToken): string
    {
        $sessionKey = bin2hex(random_bytes(32));
        $now = time();
        $stmt = $this->pdo->prepare(
            'INSERT INTO forum_session (session_key, forum_user_id, username, token_enc, created_at, expires_at)
             VALUES (:session_key, :forum_user_id, :username, :token_enc, :created_at, :expires_at)'
        );
        $stmt->execute([
            ':session_key' => $sessionKey,
            ':forum_user_id' => $forumUserId,
            ':username' => $username,
            ':token_enc' => $this->cipher->encrypt($forumToken),
            ':created_at' => $now,
            ':expires_at' => $now + $this->ttlSeconds,
        ]);

        return $sessionKey;
    }

    public function destroy(string $sessionKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM forum_session WHERE session_key = :key');
        $stmt->execute([':key' => $sessionKey]);
    }

    public function cookieHeader(string $sessionKey): string
    {
        return self::COOKIE_NAME . '=' . $sessionKey
            . '; Path=/wap; Max-Age=' . $this->ttlSeconds . '; HttpOnly; SameSite=Lax';
    }

    public function clearCookieHeader(): string
    {
        return self::COOKIE_NAME . '=; Path=/wap; Max-Age=0; HttpOnly; SameSite=Lax';
    }

    /**
     * @param array{session_key: string} $session
     */
    public function csrfToken(array $session): string
    {
        return $this->flow->forumSessionToken($session['session_key']);
    }

    /**
     * @param array{session_key: string} $session
     */
    public function verifyCsrf(array $session, string $token): bool
    {
        return $this->flow->verifyForumSessionToken($session['session_key'], $token);
    }

    public function cleanupExpired(?int $now = null): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM forum_session WHERE expires_at < :now');
        $stmt->execute([':now' => $now ?? time()]);

        return $stmt->rowCount();
    }

    public static function cookieValue(ServerRequestInterface $request, string $name): ?string
    {
        $cookies = $request->getCookieParams();
        if (isset($cookies[$name]) && is_string($cookies[$name]) && $cookies[$name] !== '') {
            return $cookies[$name];
        }
        $header = $request->getHeaderLine('Cookie');
        if ($header === '') {
            return null;
        }
        foreach (explode(';', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2 && trim($pair[0]) === $name) {
                $value = urldecode(trim($pair[1]));

                return $value !== '' ? $value : null;
            }
        }

        return null;
    }
}
