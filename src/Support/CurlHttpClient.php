<?php

declare(strict_types=1);

namespace B18Retro\Support;

/**
 * Small HTTP client for upstream JSON APIs. Uses ext-curl when present and falls back
 * to PHP streams. TLS verification is always on and redirects are never followed.
 */
final class CurlHttpClient implements HttpClientInterface
{
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): HttpResponse
    {
        $method = strtoupper($method);
        $timeout = max(1, $timeout);

        if (function_exists('curl_init')) {
            return $this->requestWithCurl($method, $url, $headers, $body, $timeout);
        }

        return $this->requestWithStreams($method, $url, $headers, $body, $timeout);
    }

    /**
     * @param array<string, string> $headers
     */
    private function requestWithCurl(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new HttpTransportException('Unable to initialize HTTP transport');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            $timedOut = $errno === CURLE_OPERATION_TIMEDOUT;
            throw new HttpTransportException(
                $timedOut ? 'Upstream request timed out' : ('Upstream transport error: ' . $error),
                $timedOut,
            );
        }

        return new HttpResponse($status, (string) $raw, $responseHeaders);
    }

    /**
     * @param array<string, string> $headers
     */
    private function requestWithStreams(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $http = [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'protocol_version' => 1.1,
        ];
        if ($body !== null) {
            $http['content'] = $body;
        }

        $context = stream_context_create(['http' => $http, 'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ]]);

        $raw = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        if ($raw === false) {
            $last = error_get_last();
            $message = $last['message'] ?? 'Upstream transport error';
            $timedOut = stripos($message, 'timed out') !== false;
            throw new HttpTransportException($message, $timedOut);
        }

        $status = 0;
        $parsedHeaders = [];
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
                $parsedHeaders = [];
                continue;
            }
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsedHeaders[strtolower(trim($name))] = trim($value);
            }
        }

        return new HttpResponse($status, $raw, $parsedHeaders);
    }
}
