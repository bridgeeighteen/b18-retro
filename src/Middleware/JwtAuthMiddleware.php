<?php

declare(strict_types=1);

namespace B18Retro\Middleware;

use B18Retro\Exception\ApiException;
use B18Retro\Service\TokenService;
use B18Retro\Support\Envelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Accepts the JWT from Authorization: Bearer, X-B18-Token request header, or the
 * legacy X-B18-Token / token query parameter.
 */
final class JwtAuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly TokenService $tokens)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $token = self::extractToken($request);
        if ($token === null || $token === '') {
            return Envelope::error('missing_token', '缺少访问令牌', 401);
        }

        try {
            $claims = $this->tokens->verify($token);
        } catch (ApiException $e) {
            return Envelope::error($e->getErrorCode(), $e->getMessage(), $e->getStatus());
        }

        return $handler->handle($request->withAttribute('jwt', $claims));
    }

    public static function extractToken(ServerRequestInterface $request): ?string
    {
        $authorization = trim($request->getHeaderLine('Authorization'));
        if ($authorization !== '' && preg_match('/^Bearer\s+(.+)$/i', $authorization, $m)) {
            return trim($m[1]);
        }

        $headerToken = trim($request->getHeaderLine('X-B18-Token'));
        if ($headerToken !== '') {
            return $headerToken;
        }

        $query = $request->getQueryParams();
        foreach (['X-B18-Token', 'x-b18-token', 'token', 'access_token'] as $key) {
            if (isset($query[$key]) && is_string($query[$key]) && trim($query[$key]) !== '') {
                return trim($query[$key]);
            }
        }

        return null;
    }
}
