<?php

declare(strict_types=1);

namespace B18Retro\Middleware;

use B18Retro\Exception\ApiException;
use B18Retro\Service\PortalPage;
use B18Retro\Support\Envelope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;
use Slim\Interfaces\ErrorHandlerInterface;
use Slim\Psr7\Response;
use Throwable;

/**
 * Converts every uncaught exception into the unified API envelope (or a minimal HTML
 * page under /wap) without leaking stack traces or internals.
 */
final class JsonErrorHandler implements ErrorHandlerInterface
{
    public function __construct(private readonly PortalPage $portal)
    {
    }

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): ResponseInterface {
        $path = $request->getUri()->getPath();
        $isApi = $path === '/api' || str_starts_with($path, '/api/');

        if ($exception instanceof ApiException) {
            $status = $exception->getStatus();
            $code = $exception->getErrorCode();
            $message = $exception->getMessage();
            if ($status >= 500) {
                error_log(sprintf('[b18-retro] %s %s -> %d %s: %s', $request->getMethod(), $path, $status, $code, $message));
            }
        } elseif ($exception instanceof HttpException) {
            $status = $exception->getCode() ?: 500;
            if ($status < 400 || $status > 599) {
                $status = 500;
            }
            [$code, $message] = match ($status) {
                404 => ['not_found', '请求的资源不存在'],
                405 => ['method_not_allowed', '请求方法不被允许'],
                400 => ['bad_request', '请求格式错误'],
                413 => ['payload_too_large', '请求体过大'],
                default => ['http_error', '请求无法完成'],
            };
        } else {
            if ($logErrors) {
                $detail = $logErrorDetails ? (string) $exception : $exception->getMessage();
                error_log(sprintf('[b18-retro] Unhandled %s at %s %s: %s', get_class($exception), $request->getMethod(), $path, $detail));
            } else {
                error_log(sprintf('[b18-retro] Unhandled %s at %s %s', get_class($exception), $request->getMethod(), $path));
            }
            $status = 500;
            $code = 'internal_error';
            $message = '服务内部错误';
        }

        if ($isApi) {
            return Envelope::error($code, $message, $status);
        }

        return $this->htmlError($status, $message);
    }

    private function htmlError(int $status, string $message): ResponseInterface
    {
        $response = (new Response($status))->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($this->portal->errorPage($status, $message));

        return $response;
    }
}
