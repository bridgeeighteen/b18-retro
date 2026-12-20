<?php

declare(strict_types=1);

namespace B18Retro\Repository;

use PDO;

final class ForumCacheRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(string $key, ?int $now = null): ?string
    {
        $stmt = $this->pdo->prepare('SELECT html FROM forum_cache WHERE cache_key = :key AND expires_at >= :now');
        $stmt->execute([':key' => $key, ':now' => $now ?? time()]);
        $html = $stmt->fetchColumn();

        return is_string($html) ? $html : null;
    }

    public function put(string $key, string $html, int $ttlSeconds, ?int $now = null): void
    {
        $now ??= time();
        $expiresAt = $now + max(1, $ttlSeconds);
        $stmt = $this->pdo->prepare(
            'INSERT INTO forum_cache (cache_key, html, expires_at) VALUES (:key, :html, :expires_at)
             ON CONFLICT(cache_key) DO UPDATE SET html = excluded.html, expires_at = excluded.expires_at'
        );
        $stmt->execute([':key' => $key, ':html' => $html, ':expires_at' => $expiresAt]);
    }

    public function cleanupExpired(?int $now = null): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM forum_cache WHERE expires_at < :now');
        $stmt->execute([':now' => $now ?? time()]);

        return $stmt->rowCount();
    }
}
