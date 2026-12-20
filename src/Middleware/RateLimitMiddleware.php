<?php

declare(strict_types=1);

namespace B18Retro\Middleware;

use B18Retro\Repository\RateLimitRepository;
use B18Retro\Support\Envelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Fixed-window SQLite rate limiter shared by PHP-FPM workers.
 * When a verified JWT is present the device subject is part of the key, otherwise
 * REMOTE_ADDR is used. X-Forwarded-For is intentionally ignored.
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly RateLimitRepository $limits,
        private readonly string $name,
        private readonly int $limit,
        private readonly int $windowSeconds = 60,
        private readonly bool $includeSubject = false,
        private readonly ?\Closure $exceededResponder = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $limit = max(1, $this->limit);
        $hits = 0;
        $resetAt = 0;

        // Always count by IP so a fresh handshake cannot bypass the limit by getting a new
        // subject. Authenticated routes additionally get a per-subject bucket.
        foreach ($this->identities($request) as $identity) {
            $bucket = $this->name . ':' . hash('sha256', $identity);
            $result = $this->limits->hit($bucket, $this->windowSeconds);
            $hits = max($hits, $result['hits']);
            $resetAt = max($resetAt, $result['reset_at']);
        }

        $remaining = max(0, $limit - $hits);
        $resetIn = max(1, $resetAt - time());

        if ($hits > $limit) {
            if ($this->exceededResponder !== null) {
                $custom = ($this->exceededResponder)($resetIn, $limit);
                if ($custom instanceof ResponseInterface) {
                    return $custom
                        ->withHeader('Retry-After', (string) $resetIn)
                        ->withHeader('X-RateLimit-Limit', (string) $limit)
                        ->withHeader('X-RateLimit-Remaining', '0');
                }
            }

            return Envelope::error('rate_limited', '请求过于频繁，请稍后重试', 429, [
                'Retry-After' => (string) $resetIn,
                'X-RateLimit-Limit' => (string) $limit,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        $response = $handler->handle($request);

        return $response
            ->withHeader('X-RateLimit-Limit', (string) $limit)
            ->withHeader('X-RateLimit-Remaining', (string) $remaining);
    }

    /**
     * @return list<string>
     */
    private function identities(ServerRequestInterface $request): array
    {
        $server = $request->getServerParams();
        $ip = isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : 'unknown';
        $identities = ['ip:' . $ip];

        if ($this->includeSubject) {
            $claims = $request->getAttribute('jwt');
            $subject = is_array($claims) && isset($claims['sub']) && is_string($claims['sub']) ? $claims['sub'] : null;
            if ($subject !== null && $subject !== '') {
                $identities[] = 'sub:' . $subject;
            }
        }

        return $identities;
    }
}
