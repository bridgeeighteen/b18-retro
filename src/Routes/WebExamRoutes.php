<?php

declare(strict_types=1);

namespace B18Retro\Routes;

use B18Retro\Exception\ApiException;
use B18Retro\Exception\FlarumException;
use B18Retro\Middleware\RateLimitMiddleware;
use B18Retro\Repository\RateLimitRepository;
use B18Retro\Service\ExamAttempt;
use B18Retro\Service\PortalPage;
use B18Retro\Service\WebFlowToken;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Routing\RouteCollectorProxy;

/**
 * Server-rendered, zero-JavaScript WAP exam flow.
 *
 * Uses ordinary HTML forms, hidden flow tokens and query parameters instead of
 * cookies or JavaScript, so Symbian / feature-phone browsers can register, answer
 * and submit directly. It reuses the same ExamAttempt lifecycle module as the API.
 */
final class WebExamRoutes
{
    public function __construct(
        private readonly ExamAttempt $attempts,
        private readonly WebFlowToken $flow,
        private readonly PortalPage $portal,
        private readonly RateLimitRepository $limits,
        private readonly int $limit = 120,
        private readonly int $window = 60,
    ) {
    }

    public function register(App $app): void
    {
        $portal = $this->portal;
        $rateLimitResponder = static function (int $resetIn, int $limit) use ($portal): ResponseInterface {
            $response = (new Response(429))->withHeader('Content-Type', 'text/html; charset=utf-8');
            $response->getBody()->write($portal->errorPage(429, '请求过于频繁，请稍后重试'));

            return $response;
        };

        $group = $app->group('/wap/exam', function (RouteCollectorProxy $group): void {
            $group->get('', [$this, 'showRegistration']);
            $group->get('/', [$this, 'showRegistration']);
            $group->post('/register', [$this, 'registerCandidate']);
            $group->get('/paper', [$this, 'paper']);
            $group->post('/submit', [$this, 'submit']);
            $group->get('/status', [$this, 'status']);
        });
        $group->add(new RateLimitMiddleware($this->limits, 'exam-web', $this->limit, $this->window, false, $rateLimitResponder));
    }

    public function showRegistration(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $form = $this->flow->registrationForm();

        return $this->html($this->portal->exam([], null, $form['ts'], $form['token']));
    }

    public function registerCandidate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $post = $this->form($request);
        $values = [
            'channel' => $this->field($post, 'channel'),
            'username' => $this->field($post, 'username'),
            'email' => $this->field($post, 'email'),
            'categories' => $this->field($post, 'categories'),
        ];

        if (!$this->flow->verifyRegistration($this->field($post, 'form_ts'), $this->field($post, 'form_token'))) {
            return $this->registrationError($values, '表单已过期或校验失败，请重新提交。', 400);
        }

        $channel = $values['channel'] === 'matrix' ? 'matrix' : ($values['channel'] === 'forum' ? 'forum' : $values['channel']);
        $email = $values['email'] === '' ? null : $values['email'];
        $passwordRaw = $this->field($post, 'password');
        $password = $passwordRaw === '' ? null : $passwordRaw;
        $categories = $this->parseCategories($values['categories']);

        try {
            $registered = $this->attempts->register(
                'web_' . bin2hex(random_bytes(8)),
                ExamAttempt::WEB_CLIENT_CHANNEL,
                $channel,
                $values['username'],
                $email,
                $password,
                $categories,
            );
        } catch (ApiException $e) {
            if ($e->getStatus() === 422) {
                return $this->registrationError($values, $e->getMessage(), 422);
            }

            return $this->html($this->portal->examError($e->getStatus(), $e->getMessage()), $e->getStatus());
        }

        $sessionId = $registered['session_id'];
        $location = '/wap/exam/paper?' . http_build_query([
            'session_id' => $sessionId,
            'token' => $this->flow->sessionToken($sessionId),
        ]);

        $redirect = (new Response(302))->withHeader('Location', $location);
        $redirect->getBody()->write(
            '<!DOCTYPE html><html><body><p><a href="' . htmlspecialchars($location, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">继续进入入站测试</a></p></body></html>',
        );

        return $redirect;
    }

    public function paper(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $sessionId = $this->queryString($query, 'session_id');
        $token = $this->queryString($query, 'token');

        if (!$this->flow->verifySession($sessionId, $token)) {
            return $this->html($this->portal->examError(400, '链接无效或已过期，请重新登记。'), 400);
        }

        try {
            $paper = $this->attempts->getPaper($sessionId, ExamAttempt::WEB_CLIENT_CHANNEL);
        } catch (ApiException $e) {
            return $this->html($this->portal->examError($e->getStatus(), $e->getMessage(), $sessionId, $token), $e->getStatus());
        }

        return $this->html($this->portal->examPaper($sessionId, $token, $paper));
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $post = $this->form($request);
        $sessionId = $this->field($post, 'session_id');
        $token = $this->field($post, 'token');

        if (!$this->flow->verifySession($sessionId, $token)) {
            return $this->html($this->portal->examError(400, '表单校验失败，请重新登记。'), 400);
        }

        $answers = $post['answers'] ?? null;
        if (!is_array($answers) || $answers === []) {
            try {
                $paper = $this->attempts->getPaper($sessionId, ExamAttempt::WEB_CLIENT_CHANNEL);
            } catch (ApiException $e) {
                return $this->html($this->portal->examError($e->getStatus(), $e->getMessage(), $sessionId, $token), $e->getStatus());
            }

            return $this->html($this->portal->examPaper($sessionId, $token, $paper, [], '请至少选择一题的答案后再交卷。'), 422);
        }

        try {
            $result = $this->attempts->submitForWeb($sessionId, $post['paper_id'] ?? null, $answers);
        } catch (ApiException $e) {
            if ($e->getStatus() === 422) {
                try {
                    $paper = $this->attempts->getPaper($sessionId, ExamAttempt::WEB_CLIENT_CHANNEL);
                } catch (ApiException $reloadError) {
                    return $this->html($this->portal->examError($reloadError->getStatus(), $reloadError->getMessage(), $sessionId, $token), $reloadError->getStatus());
                }

                return $this->html($this->portal->examPaper($sessionId, $token, $paper, $answers, $e->getMessage()), 422);
            }

            if ($e instanceof FlarumException) {
                $paperId = isset($post['paper_id']) && is_numeric($post['paper_id']) ? (int) $post['paper_id'] : 0;

                return $this->html(
                    $this->portal->examRetryForm($sessionId, $token, $paperId, $answers, $e->getMessage()),
                    $e->getStatus(),
                );
            }

            return $this->html($this->portal->examError($e->getStatus(), $e->getMessage(), $sessionId, $token), $e->getStatus());
        }

        return $this->html($this->portal->examResult($sessionId, $token, $result));
    }

    public function status(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $sessionId = $this->queryString($query, 'session_id');
        $token = $this->queryString($query, 'token');

        if (!$this->flow->verifySession($sessionId, $token)) {
            return $this->html($this->portal->examError(400, '链接无效或已过期，请重新登记。'), 400);
        }

        try {
            $status = $this->attempts->forumStatus($sessionId, ExamAttempt::WEB_CLIENT_CHANNEL);
        } catch (ApiException $e) {
            return $this->html($this->portal->examError($e->getStatus(), $e->getMessage(), $sessionId, $token), $e->getStatus());
        }

        return $this->html($this->portal->examStatus($status, $sessionId, $token));
    }

    private function registrationError(array $values, string $error, int $status): ResponseInterface
    {
        $form = $this->flow->registrationForm();

        return $this->html($this->portal->exam($values, $error, $form['ts'], $form['token']), $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function form(ServerRequestInterface $request): array
    {
        $raw = (string) $request->getBody();
        if (strlen($raw) > 131072) {
            throw new ApiException(413, 'payload_too_large', '请求体过大');
        }
        if ($raw === '') {
            return [];
        }
        parse_str($raw, $data);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function field(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param array<string, mixed> $query
     */
    private function queryString(array $query, string $key): string
    {
        $value = $query[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return list<string>
     */
    private function parseCategories(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[,，]+/u', $raw);
        if ($parts === false) {
            return [];
        }
        $categories = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $categories[] = $part;
            }
        }

        return $categories;
    }

    private function html(string $body, int $status = 200): ResponseInterface
    {
        $response = (new Response($status))->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($body);

        return $response;
    }
}
