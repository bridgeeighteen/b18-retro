<?php

declare(strict_types=1);

namespace B18Retro\Support;

use Slim\Psr7\Response;

/**
 * Unified JSON envelope: { "ok": true, "data": {...} } / { "ok": false, "data": { "error": {...} } }.
 */
final class Envelope
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function success(array $data, int $status = 200, array $headers = []): Response
    {
        return self::json(['ok' => true, 'data' => $data], $status, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function error(string $code, string $message, int $status, array $headers = []): Response
    {
        return self::json([
            'ok' => false,
            'data' => [
                'error' => [
                    'code' => $code,
                    'message' => $message,
                ],
            ],
        ], $status, $headers);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public static function json(array $payload, int $status = 200, array $headers = []): Response
    {
        $response = self::withHeaders(new Response($status), ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $json = '{"ok":false,"data":{"error":{"code":"encoding_error","message":"响应编码失败"}}}';
            $response = $response->withStatus(500);
        }
        $response->getBody()->write($json);

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function raw(string $body, string $contentType, int $status = 200, array $headers = []): Response
    {
        $response = self::withHeaders(new Response($status), ['Content-Type' => $contentType] + $headers);
        $response->getBody()->write($body);

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function withHeaders(Response $response, array $headers): Response
    {
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
