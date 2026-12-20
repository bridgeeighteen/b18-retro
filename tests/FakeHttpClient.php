<?php

declare(strict_types=1);

use B18Retro\Support\HttpClientInterface;
use B18Retro\Support\HttpResponse;

final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, path: string, query: string, headers: array<string, string>, body: ?string, timeout: int}> */
    public array $requests = [];

    /** @var array<string, HttpResponse|callable> */
    private array $routes = [];

    public function on(string $methodAndPath, HttpResponse|callable $response): void
    {
        $this->routes[self::normalizeKey($methodAndPath)] = $response;
    }

    private static function normalizeKey(string $methodAndPath): string
    {
        $parts = explode(' ', trim($methodAndPath), 2);

        return strtoupper($parts[0] ?? '') . ' ' . ($parts[1] ?? '');
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): HttpResponse
    {
        $method = strtoupper($method);
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'path' => $path,
            'query' => $query,
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
        ];

        $key = self::normalizeKey($method . ' ' . $path);
        if (!isset($this->routes[$key])) {
            return self::json(404, ['errors' => [['detail' => 'Fake route not configured: ' . $key]]]);
        }
        $response = $this->routes[$key];
        if (is_callable($response)) {
            $response = $response($method, $url, $headers, $body);
        }
        if (!$response instanceof HttpResponse) {
            throw new RuntimeException('Fake route must return HttpResponse: ' . $key);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(int $status, array $data): HttpResponse
    {
        return new HttpResponse($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    public static function raw(int $status, string $body): HttpResponse
    {
        return new HttpResponse($status, $body);
    }

    public function count(string $method, string $path): int
    {
        $n = 0;
        foreach ($this->requests as $request) {
            if ($request['method'] === strtoupper($method) && $request['path'] === $path) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function requestsFor(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $r): bool => $r['method'] === strtoupper($method) && $r['path'] === $path,
        ));
    }

    public function lastRequest(string $method, string $path): ?array
    {
        $items = $this->requestsFor($method, $path);

        return $items === [] ? null : $items[count($items) - 1];
    }
}
