<?php

declare(strict_types=1);

use B18Retro\App;
use B18Retro\Service\PortalPage;
use B18Retro\Support\EnvLoader;

// Let the PHP built-in dev server serve public/assets/* directly. Under Nginx/FPM
// static files are handled by Nginx; this branch only fires for `php -S -t public public/index.php`.
if (PHP_SAPI === 'cli-server') {
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_string($requestPath) && $requestPath !== '/') {
        $assetFile = realpath(__DIR__ . $requestPath);
        $publicRoot = realpath(__DIR__);
        if ($assetFile !== false && $publicRoot !== false && str_starts_with($assetFile, $publicRoot . DIRECTORY_SEPARATOR) && is_file($assetFile)) {
            return false;
        }
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

EnvLoader::load(dirname(__DIR__) . '/.env');

try {
    $config = require dirname(__DIR__) . '/config/services.php';
    $app = App::create($config);
    $app->run();
} catch (Throwable $e) {
    error_log('[b18-retro] Bootstrap failure: ' . $e);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Content-Security-Policy: ' . PortalPage::CSP);
    }
    echo json_encode([
        'ok' => false,
        'data' => [
            'error' => [
                'code' => 'bootstrap_failed',
                'message' => '服务暂时不可用',
            ],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
