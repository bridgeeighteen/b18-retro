<?php

declare(strict_types=1);

namespace B18Retro\Support;

use B18Retro\Exception\ApiException;
use JsonException;
use Psr\Http\Message\ServerRequestInterface;

final class JsonBody
{
    private const MAX_BYTES = 131072; // 128 KiB; exam submissions are small.

    /**
     * @return array<string, mixed>
     */
    public static function parse(ServerRequestInterface $request, bool $allowEmpty = false): array
    {
        $raw = (string) $request->getBody();
        if (trim($raw) === '') {
            if ($allowEmpty) {
                return [];
            }
            throw new ApiException(400, 'invalid_json', '请求体不能为空');
        }
        if (strlen($raw) > self::MAX_BYTES) {
            throw new ApiException(413, 'payload_too_large', '请求体过大');
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ApiException(400, 'invalid_json', '请求体不是合法的 JSON', [], $e);
        }

        if (!is_array($decoded)) {
            throw new ApiException(400, 'invalid_json', '请求体必须是 JSON 对象');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function string(array $data, string $key, ?string $default = null): ?string
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        if (!is_string($data[$key])) {
            throw new ApiException(422, 'validation_error', "字段 {$key} 必须是字符串");
        }

        return $data[$key];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $key, ?int $default = null): ?int
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        if (is_int($data[$key])) {
            return $data[$key];
        }
        if (is_string($data[$key]) && preg_match('/^\d+$/', $data[$key])) {
            return (int) $data[$key];
        }

        throw new ApiException(422, 'validation_error', "字段 {$key} 必须是整数");
    }
}
