<?php

declare(strict_types=1);

namespace B18Retro\Routes;

use B18Retro\Exception\ApiException;
use B18Retro\Exception\CryptoException;
use B18Retro\Middleware\RateLimitMiddleware;
use B18Retro\Repository\RateLimitRepository;
use B18Retro\Service\ChannelKeyRing;
use B18Retro\Service\TokenService;
use B18Retro\Support\Envelope;
use B18Retro\Support\JsonBody;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;

final class AuthRoutes
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly ChannelKeyRing $channelKeyRing,
        private readonly RateLimitRepository $limits,
        private readonly int $handshakeLimit = 60,
        private readonly int $rateWindow = 60,
        private readonly string $version = '0.1.0',
    ) {
    }

    public function register(App $app): void
    {
        $app->get('/api/wap/v1/health', [$this, 'health']);

        $route = $app->post('/api/wap/v1/auth/handshake', [$this, 'handshake']);
        $route->add(new RateLimitMiddleware($this->limits, 'handshake', $this->handshakeLimit, $this->rateWindow, false));
    }

    public function health(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Envelope::success([
            'status' => 'ok',
            'service' => 'b18-retro',
            'version' => $this->version,
            'server_time' => time(),
        ]);
    }

    public function handshake(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = JsonBody::parse($request);
        $channel = JsonBody::string($body, 'channel');
        $nonceEnc = JsonBody::string($body, 'client_nonce_enc');

        if (!is_string($channel) || $channel === '') {
            throw new ApiException(422, 'unknown_channel', '未知或未配置的客户端通道');
        }
        if (!is_string($nonceEnc) || $nonceEnc === '') {
            throw new ApiException(422, 'validation_error', 'client_nonce_enc 不能为空');
        }
        if (strlen($nonceEnc) > 8192) {
            throw new ApiException(422, 'validation_error', 'client_nonce_enc 过长');
        }

        try {
            $nonce = $this->channelKeyRing->unsealNonce($channel, $nonceEnc);
        } catch (CryptoException $e) {
            throw new ApiException(400, 'handshake_failed', '无法解封 client_nonce_enc', [], $e);
        }

        $nonceLength = strlen($nonce);
        if ($nonceLength < 1 || $nonceLength > 256) {
            throw new ApiException(400, 'handshake_failed', 'client_nonce 长度无效');
        }

        // Anonymous device id used for rate-limit identity and audit; exam sessions are
        // bound to their unguessable session_id plus the client channel, not to this subject.
        $subject = 'dev_' . bin2hex(random_bytes(16));
        $issued = $this->tokens->issue($subject, $channel);

        return Envelope::success([
            'token' => $issued['token'],
            'expires_in' => $issued['expires_in'],
            'server_time' => $issued['issued_at'],
        ]);
    }
}
