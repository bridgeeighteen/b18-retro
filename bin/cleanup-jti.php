#!/usr/bin/env php
<?php

declare(strict_types=1);

use B18Retro\Support\Database;
use B18Retro\Support\EnvLoader;

require dirname(__DIR__) . '/vendor/autoload.php';

EnvLoader::load(dirname(__DIR__) . '/.env');

$path = getenv('DB_PATH');
if ($path === false || $path === '') {
    $path = dirname(__DIR__) . '/storage/gateway.sqlite';
}

if (!is_file($path)) {
    fwrite(STDOUT, "Database not found at {$path}; nothing to clean.\n");
    exit(0);
}

try {
    $db = new Database($path);
    $pdo = $db->pdo();
    $now = time();

    $statements = [
        'used_jti' => ['DELETE FROM used_jti WHERE expires_at < :now', 'expires_at'],
        'exam_session' => ['DELETE FROM exam_session WHERE expires_at < :now', 'expires_at'],
        'rate_limit' => ['DELETE FROM rate_limit WHERE window_start < :cutoff', 'window_start'],
        'forum_cache' => ['DELETE FROM forum_cache WHERE expires_at < :now', 'expires_at'],
        'forum_session' => ['DELETE FROM forum_session WHERE expires_at < :now', 'expires_at'],
    ];

    foreach ($statements as $table => $spec) {
        [$sql, $column] = $spec;
        $stmt = $pdo->prepare($sql);
        if ($column === 'window_start') {
            $stmt->execute([':cutoff' => $now - 86400]);
        } else {
            $stmt->execute([':now' => $now]);
        }
        fwrite(STDOUT, "{$table}: deleted {$stmt->rowCount()} expired row(s)\n");
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Cleanup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
