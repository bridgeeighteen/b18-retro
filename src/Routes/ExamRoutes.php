<?php

declare(strict_types=1);

namespace B18Retro\Routes;

use B18Retro\Exception\ApiException;
use B18Retro\Middleware\JwtAuthMiddleware;
use B18Retro\Middleware\RateLimitMiddleware;
use B18Retro\Middleware\ReplayGuardMiddleware;
use B18Retro\Repository\JtiRepository;
use B18Retro\Repository\RateLimitRepository;
use B18Retro\Service\ExamAttempt;
use B18Retro\Service\PaperService;
use B18Retro\Service\TokenService;
use B18Retro\Support\Envelope;
use B18Retro\Support\JsonBody;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * HTTP adapter for the exam attempt lifecycle: request parsing, auth middleware,
 * session-id resolution, format selection and envelope wrapping live here.
 */
final class ExamRoutes
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly JtiRepository $jtis,
        private readonly RateLimitRepository $limits,
        private readonly ExamAttempt $attempts,
        private readonly PaperService $papers,
        private readonly int $examLimit = 120,
        private readonly int $rateWindow = 60,
    ) {
    }

    public function register(App $app): void
    {
        $group = $app->group('/api/wap/v1/exam', function (RouteCollectorProxy $group): void {
            $group->post('/register', [$this, 'registerCandidate']);
            $group->get('/paper', [$this, 'getPaper']);
            $group->post('/submit', [$this, 'submit']);
            $group->get('/status', [$this, 'status']);
            $group->get('/forum-status', [$this, 'forumStatus']);
        });

        // Execution order (last added runs first): JwtAuth -> RateLimit -> ReplayGuard -> handler.
        $group->add(new ReplayGuardMiddleware($this->jtis));
        $group->add(new RateLimitMiddleware($this->limits, 'exam', $this->examLimit, $this->rateWindow, true));
        $group->add(new JwtAuthMiddleware($this->tokens));
    }

    public function registerCandidate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $this->claims($request);
        $body = JsonBody::parse($request);

        $data = $this->attempts->register(
            $claims['sub'],
            $claims['ch'],
            $body['channel'] ?? null,
            array_key_exists('username', $body) ? $body['username'] : '',
            $body['email'] ?? null,
            $body['password'] ?? null,
            $body['categories'] ?? [],
        );

        return Envelope::success($data);
    }

    public function getPaper(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $this->claims($request);
        $sessionId = $this->resolveSessionId($request, $claims, null);
        $query = $request->getQueryParams();
        $format = $query['format'] ?? 'json';
        if (!is_string($format) || !in_array($format, ['json', 'text', 'bin'], true)) {
            throw new ApiException(422, 'unsupported_format', 'format 仅支持 json、text、bin');
        }

        $paper = $this->attempts->getPaper($sessionId, $claims['ch']);

        if ($format === 'text') {
            return Envelope::raw($this->papers->toText($paper), 'text/plain; charset=utf-8');
        }
        if ($format === 'bin') {
            return Envelope::raw($this->papers->toBinary($paper), 'application/octet-stream');
        }

        return Envelope::success($this->papers->toJsonPayload($paper, $sessionId));
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $this->claims($request);
        $body = JsonBody::parse($request);
        $sessionId = $this->resolveSessionId($request, $claims, $body);

        $data = $this->attempts->submit(
            $sessionId,
            $claims['ch'],
            $body['paper_id'] ?? null,
            $body['answers'] ?? null,
        );

        return Envelope::success($data);
    }

    public function status(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $this->claims($request);
        $sessionId = $this->resolveSessionId($request, $claims, null);

        return Envelope::success($this->attempts->status($sessionId, $claims['ch']));
    }

    public function forumStatus(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $claims = $this->claims($request);
        $sessionId = $this->resolveSessionId($request, $claims, null);

        return Envelope::success($this->attempts->forumStatus($sessionId, $claims['ch']));
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(ServerRequestInterface $request): array
    {
        $claims = $request->getAttribute('jwt');
        if (!is_array($claims) || !isset($claims['sub'], $claims['ch']) || !is_string($claims['sub']) || !is_string($claims['ch'])) {
            throw new ApiException(401, 'invalid_token', '令牌无效');
        }

        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed>|null $body
     */
    private function resolveSessionId(ServerRequestInterface $request, array $claims, ?array $body): string
    {
        $sessionId = null;
        if ($body !== null && isset($body['session_id']) && is_string($body['session_id'])) {
            $sessionId = trim($body['session_id']);
        }
        if (($sessionId === null || $sessionId === '') && isset($claims['sid']) && is_string($claims['sid'])) {
            $sessionId = trim($claims['sid']);
        }
        if ($sessionId === null || $sessionId === '') {
            $header = trim($request->getHeaderLine('X-B18-Session'));
            if ($header !== '') {
                $sessionId = $header;
            }
        }
        if ($sessionId === null || $sessionId === '') {
            $query = $request->getQueryParams();
            if (isset($query['session_id']) && is_string($query['session_id'])) {
                $sessionId = trim($query['session_id']);
            }
        }
        if ($sessionId === null || $sessionId === '') {
            throw new ApiException(422, 'session_required', '缺少 session_id');
        }

        return $sessionId;
    }
}
