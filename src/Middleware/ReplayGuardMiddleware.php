<?php

declare(strict_types=1);

namespace B18Retro\Middleware;

use B18Retro\Repository\JtiRepository;
use B18Retro\Support\Envelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every JWT is single-use. INSERT OR IGNORE on the primary key is the atomic replay check.
 */
final class ReplayGuardMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly JtiRepository $jtis)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $claims = $request->getAttribute('jwt');
        if (!is_array($claims) || !isset($claims['jti'], $claims['exp']) || !is_string($claims['jti']) || !is_int($claims['exp'])) {
            return Envelope::error('invalid_token', '令牌声明无效', 401);
        }

        if (!$this->jtis->consume($claims['jti'], $claims['exp'])) {
            return Envelope::error('replay_detected', '令牌已被使用，请重新 handshake', 409);
        }

        return $handler->handle($request);
    }
}
