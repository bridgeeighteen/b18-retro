#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Prints fresh random values for .env. It does not write or modify any file.
 * Usage: php bin/generate-keys.php [channel,channel,...]
 */

$channels = ['nds', 'java', 's60'];
if (isset($argv[1]) && trim($argv[1]) !== '') {
    $channels = array_values(array_filter(array_map('trim', explode(',', $argv[1])), static fn ($v) => $v !== ''));
}

$key = static fn (): string => base64_encode(random_bytes(32));
$jwtSecret = base64_encode(random_bytes(48));

$channelKeys = [];
foreach ($channels as $channel) {
    $channelKeys[$channel] = $key();
}

fwrite(STDOUT, "JWT_SECRET={$jwtSecret}\n");
fwrite(STDOUT, 'FIELD_KEY=' . $key() . "\n");
fwrite(STDOUT, 'CHANNEL_KEYS=' . json_encode($channelKeys, JSON_UNESCAPED_SLASHES) . "\n");
