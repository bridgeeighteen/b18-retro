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

try {
    $db = new Database($path);
    $tables = $db->pdo()->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
        ->fetchAll(PDO::FETCH_COLUMN);
    fwrite(STDOUT, "Initialized SQLite database at {$path}\n");
    fwrite(STDOUT, 'Tables: ' . implode(', ', $tables) . "\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database initialization failed: ' . $e->getMessage() . "\n");
    exit(1);
}
