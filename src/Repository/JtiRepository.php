<?php

declare(strict_types=1);

namespace B18Retro\Repository;

use PDO;

final class JtiRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Atomically consume a jti. Returns false when it was already used.
     */
    public function consume(string $jti, int $expiresAt): bool
    {
        $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO used_jti (jti, expires_at) VALUES (:jti, :expires_at)');
        $stmt->execute([':jti' => $jti, ':expires_at' => $expiresAt]);

        return $stmt->rowCount() === 1;
    }

    public function cleanupExpired(?int $now = null): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM used_jti WHERE expires_at < :now');
        $stmt->execute([':now' => $now ?? time()]);

        return $stmt->rowCount();
    }
}
