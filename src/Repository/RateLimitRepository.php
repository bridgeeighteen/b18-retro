<?php

declare(strict_types=1);

namespace B18Retro\Repository;

use PDO;

final class RateLimitRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Increment the counter for the current fixed window.
     *
     * @return array{hits: int, window_start: int, reset_at: int}
     */
    public function hit(string $bucket, int $windowSeconds, ?int $now = null): array
    {
        $now ??= time();
        $windowSeconds = max(1, $windowSeconds);
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;

        $stmt = $this->pdo->prepare(
            'INSERT INTO rate_limit (bucket, window_start, hits) VALUES (:bucket, :window_start, 1)
             ON CONFLICT(bucket, window_start) DO UPDATE SET hits = hits + 1
             RETURNING hits'
        );
        $stmt->execute([':bucket' => $bucket, ':window_start' => $windowStart]);
        $hits = (int) $stmt->fetchColumn();

        return [
            'hits' => $hits,
            'window_start' => $windowStart,
            'reset_at' => $windowStart + $windowSeconds,
        ];
    }

    public function cleanupBefore(int $windowStart): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM rate_limit WHERE window_start < :before');
        $stmt->execute([':before' => $windowStart]);

        return $stmt->rowCount();
    }
}
