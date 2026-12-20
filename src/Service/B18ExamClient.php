<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\UpstreamException;
use B18Retro\Support\HttpClientInterface;
use B18Retro\Support\HttpResponse;
use B18Retro\Support\HttpTransportException;

/**
 * b18-exam API wrapper. The gateway is the only party that ever sees candidate_id.
 */
final class B18ExamClient
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $apiKey = '',
        private readonly string $authHeader = 'Authorization',
        private readonly string $authScheme = 'Bearer',
        private readonly string $version = '0.1.0',
        private readonly int $timeout = 10,
    ) {
    }

    /**
     * @param list<string> $categories
     * @return array{candidate_id: int, paper_id: ?int, data: array<string, mixed>}
     */
    public function registerCandidate(
        string $channel,
        string $clientChannel,
        string $username,
        ?string $email,
        array $categories,
    ): array {
        $payload = [
            'channel' => $channel,
            'username' => $username,
            'categories' => array_values($categories),
        ];
        if ($email !== null && $email !== '') {
            $payload['email'] = $email;
        }

        $data = $this->request('POST', '/api/v1/candidates', $payload, $clientChannel);
        $candidate = isset($data['candidate']) && is_array($data['candidate']) ? $data['candidate'] : $data;
        $candidateIdRaw = $candidate['candidate_id'] ?? $candidate['id'] ?? $data['candidate_id'] ?? null;
        if (!is_numeric($candidateIdRaw) || (int) $candidateIdRaw <= 0) {
            throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 未返回有效的候选人 ID');
        }
        $paperIdRaw = $data['paper_id'] ?? $candidate['paper_id'] ?? ($data['paper']['id'] ?? null);

        return [
            'candidate_id' => (int) $candidateIdRaw,
            'paper_id' => is_numeric($paperIdRaw) ? (int) $paperIdRaw : null,
            'data' => $data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPaper(int $candidateId, string $channel, string $clientChannel): array
    {
        $path = '/api/v1/candidates/' . $candidateId . '/paper?' . http_build_query(['channel' => $channel]);

        return $this->request('GET', $path, null, $clientChannel);
    }

    /**
     * @param array<string, list<string>> $answers
     * @return array<string, mixed>
     */
    public function submit(
        int $candidateId,
        string $channel,
        string $clientChannel,
        int $paperId,
        array $answers,
    ): array {
        $normalized = [];
        foreach ($answers as $questionId => $selected) {
            $normalized[(string) $questionId] = array_values($selected);
        }
        // b18-exam already knows the exam channel from candidate registration;
        // the submission body stays identical for forum and matrix candidates.
        $payload = [
            'paper_id' => $paperId,
            'answers' => (object) $normalized,
        ];

        return $this->request('POST', '/api/v1/candidates/' . $candidateId . '/submissions', $payload, $clientChannel);
    }

    /**
     * @return array<string, mixed>
     */
    public function getStatus(int $candidateId, string $channel, string $clientChannel): array
    {
        $path = '/api/v1/candidates/' . $candidateId . '?' . http_build_query(['channel' => $channel]);

        return $this->request('GET', $path, null, $clientChannel);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload, string $clientChannel): array
    {
        $url = $this->url($path);
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => sprintf('b18-retro/%s (channel=%s)', $this->version, preg_replace('/[^A-Za-z0-9_.-]/', '', $clientChannel) ?: 'unknown'),
        ];
        if ($this->apiKey !== '') {
            $value = trim($this->authScheme . ' ' . $this->apiKey);
            $headers[$this->authHeader] = $value;
        }
        $body = null;
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new UpstreamException(500, 'encoding_error', '无法编码 b18-exam 请求');
            }
            $body = $encoded;
        }

        try {
            $response = $this->http->request($method, $url, $headers, $body, $this->timeout);
        } catch (HttpTransportException $e) {
            if ($e->isTimeout()) {
                throw new UpstreamException(504, 'upstream_timeout', 'b18-exam 请求超时', 0, '');
            }
            throw new UpstreamException(502, 'upstream_unavailable', 'b18-exam 暂时不可用', 0, '');
        }

        if (!$response->isSuccessful()) {
            $this->throwMappedError($response);
        }

        $json = $response->json();
        if ($json === null) {
            throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 返回了无法解析的响应', $response->getStatus(), '');
        }

        return $this->unwrap($json);
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    private function unwrap(array $json): array
    {
        if (isset($json['data']) && is_array($json['data']) && !array_is_list($json['data'])) {
            return $json['data'];
        }

        return $json;
    }

    private function url(string $path): string
    {
        $base = rtrim($this->baseUrl, '/');
        if (str_ends_with($base, '/api/v1') && str_starts_with($path, '/api/v1/')) {
            $path = substr($path, strlen('/api/v1'));
        }

        return $base . $path;
    }

    /**
     * Maps upstream errors to the gateway envelope. 409 business codes such as
     * time_violation / stale_paper / no_paper are preserved verbatim.
     */
    private function throwMappedError(HttpResponse $response): never
    {
        $status = $response->getStatus();
        $json = $response->json();
        [$upstreamCode, $upstreamMessage] = $this->extractError($json);
        $upstreamCode = $this->sanitizeCode($upstreamCode);
        $message = $upstreamMessage !== '' ? $upstreamMessage : 'b18-exam 拒绝了请求';

        if ($status === 409) {
            throw new UpstreamException(409, $upstreamCode !== '' ? $upstreamCode : 'conflict', $message, $status, $upstreamCode);
        }
        if ($status === 422) {
            throw new UpstreamException(422, $upstreamCode !== '' ? $upstreamCode : 'upstream_validation_failed', $message, $status, $upstreamCode);
        }
        if (in_array($status, [400, 404], true)) {
            throw new UpstreamException($status, $upstreamCode !== '' ? $upstreamCode : 'upstream_rejected', $message, $status, $upstreamCode);
        }

        // 401/403 are gateway-level misconfiguration, not something the legacy client can fix.
        $code = match (true) {
            $status === 401, $status === 403 => 'upstream_auth_failed',
            $status === 429 => 'upstream_rate_limited',
            default => 'upstream_error',
        };
        $clientStatus = $status === 429 ? 503 : 502;
        $clientMessage = match (true) {
            $status === 401, $status === 403 => '中转层无法通过 b18-exam 认证',
            $status === 429 => 'b18-exam 请求过于频繁，请稍后重试',
            default => 'b18-exam 服务异常',
        };

        throw new UpstreamException($clientStatus, $code, $clientMessage, $status, $upstreamCode);
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array{0: string, 1: string}
     */
    private function extractError(?array $json): array
    {
        if ($json === null) {
            return ['', ''];
        }

        $code = '';
        $message = '';
        $error = $json['error'] ?? null;
        if (is_array($error)) {
            $code = is_string($error['code'] ?? null) ? $error['code'] : (is_string($error['type'] ?? null) ? $error['type'] : '');
            $message = is_string($error['message'] ?? null) ? $error['message'] : (is_string($error['detail'] ?? null) ? $error['detail'] : '');
        } elseif (is_string($error)) {
            if (preg_match('/^[a-z0-9_.-]{1,64}$/i', trim($error)) === 1) {
                $code = trim($error);
            } else {
                $message = $error;
            }
        }
        if ($code === '' && is_string($json['code'] ?? null)) {
            $code = $json['code'];
        }
        if ($code === '' && is_string($json['error_code'] ?? null)) {
            $code = $json['error_code'];
        }
        if ($message === '' && is_string($json['message'] ?? null)) {
            $message = $json['message'];
        }
        if ($message === '' && is_string($json['detail'] ?? null)) {
            $message = $json['detail'];
        }
        $errors = $json['errors'] ?? null;
        if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
            if ($code === '' && is_string($errors[0]['code'] ?? null)) {
                $code = $errors[0]['code'];
            }
            if ($message === '' && is_string($errors[0]['detail'] ?? null)) {
                $message = $errors[0]['detail'];
            } elseif ($message === '' && is_string($errors[0]['title'] ?? null)) {
                $message = $errors[0]['title'];
            }
        }

        return [$code, $message];
    }

    private function sanitizeCode(string $code): string
    {
        $code = strtolower(trim($code));

        return preg_match('/^[a-z0-9_.-]{1,64}$/', $code) ? $code : '';
    }
}
