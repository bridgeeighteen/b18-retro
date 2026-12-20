<?php

declare(strict_types=1);

namespace B18Retro\Routes;

use B18Retro\Exception\ApiException;
use B18Retro\Middleware\RateLimitMiddleware;
use B18Retro\Repository\RateLimitRepository;
use B18Retro\Service\Flarum;
use B18Retro\Service\ForumPortalSession;
use B18Retro\Service\ForumPostReader;
use B18Retro\Service\LearnResourceProvider;
use B18Retro\Service\PortalPage;
use B18Retro\Service\WebFlowToken;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Routing\RouteCollectorProxy;

/**
 * HTTP adapter for the server-rendered, zero-JavaScript WAP portal.
 * Page shells, templates, escaping and safe-output policy live in PortalPage.
 */
final class WapRoutes
{
    public function __construct(
        private readonly Flarum $flarum,
        private readonly ForumPostReader $postReader,
        private readonly PortalPage $portal,
        private readonly LearnResourceProvider $learnProvider,
        private readonly ForumPortalSession $forumSessions,
        private readonly WebFlowToken $flow,
        private readonly RateLimitRepository $limits,
        private readonly int $wapLimit = 120,
        private readonly int $rateWindow = 60,
    ) {
    }

    public function register(App $app): void
    {
        $app->get('/', [$this, 'root']);

        $portal = $this->portal;
        $rateLimitResponder = static function (int $resetIn, int $limit) use ($portal): ResponseInterface {
            $response = (new Response(429))->withHeader('Content-Type', 'text/html; charset=utf-8');
            $response->getBody()->write($portal->errorPage(429, '请求过于频繁，请稍后重试'));

            return $response;
        };

        $group = $app->group('/wap', function (RouteCollectorProxy $group): void {
            $group->get('', [$this, 'home']);
            $group->get('/', [$this, 'home']);
            $group->get('/forum', [$this, 'forumIndex']);
            $group->get('/forum/posts/{id:[0-9]+}', [$this, 'forumPost']);
            $group->get('/forum/login', [$this, 'loginForm']);
            $group->post('/forum/login', [$this, 'login']);
            $group->post('/forum/logout', [$this, 'logout']);
            $group->get('/forum/new', [$this, 'newDiscussionForm']);
            $group->post('/forum/new', [$this, 'createDiscussion']);
            $group->post('/forum/reply', [$this, 'reply']);
            $group->get('/learn', [$this, 'learn']);
        });
        $group->add(new RateLimitMiddleware($this->limits, 'wap', $this->wapLimit, $this->rateWindow, false, $rateLimitResponder));
    }

    public function root(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->redirect('/wap/');
    }

    public function home(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->html($this->portal->home());
    }

    public function forumIndex(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->forumSessions->current($request);
        $viewer = $this->viewer($session);
        $csrfToken = $session !== null ? $this->forumSessions->csrfToken($session) : '';

        try {
            $discussions = $this->flarum->listDiscussions(20);
        } catch (ApiException $e) {
            return $this->html(
                $this->portal->forumIndexError($e->getMessage()),
                $this->normalizeStatus($e->getStatus()),
            );
        }

        return $this->html($this->portal->forumIndex($discussions, $viewer, $csrfToken));
    }

    public function forumPost(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $postId = (int) $args['id'];
        $session = $this->forumSessions->current($request);
        $viewer = $this->viewer($session);
        $csrfToken = $session !== null ? $this->forumSessions->csrfToken($session) : '';

        try {
            $thread = $this->postReader->readThread($postId);
        } catch (ApiException $e) {
            return $this->html(
                $this->portal->forumPostError($e->getMessage()),
                $this->normalizeStatus($e->getStatus()),
            );
        }

        return $this->html($this->portal->forumThread($thread, $viewer, $csrfToken));
    }

    public function loginForm(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $next = $this->safeNext($this->queryString($query, 'next'));

        if ($this->forumSessions->current($request) !== null) {
            return $this->redirect($next);
        }

        $form = $this->flow->timedForm('forum-login');

        return $this->html($this->portal->forumLogin(null, '', $next, $form['ts'], $form['token']));
    }

    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $post = $this->form($request);
        $identification = $this->field($post, 'identification');
        $password = $this->field($post, 'password', false);
        $next = $this->safeNext($this->field($post, 'next'));

        if (!$this->flow->verifyTimedForm('forum-login', $this->field($post, 'form_ts'), $this->field($post, 'form_token'))) {
            return $this->loginError($identification, $next, '表单已过期或校验失败，请重新提交。', 400);
        }
        if ($identification === '' || $password === '') {
            return $this->loginError($identification, $next, '请输入用户名/邮箱和密码。', 422);
        }

        try {
            $auth = $this->flarum->login($identification, $password);
        } catch (ApiException $e) {
            return $this->loginError($identification, $next, $e->getMessage(), $this->normalizeStatus($e->getStatus()));
        }

        $sessionKey = $this->forumSessions->create($auth->userId, $auth->username, $auth->token);

        return $this->redirect($next, $this->forumSessions->cookieHeader($sessionKey));
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->forumSessions->current($request);
        if ($session === null) {
            return $this->redirect('/wap/forum', $this->forumSessions->clearCookieHeader());
        }

        $post = $this->form($request);
        if (!$this->forumSessions->verifyCsrf($session, $this->field($post, 'csrf_token'))) {
            return $this->html($this->portal->forumActionError('操作校验失败，请重新登录后再试。', true), 400);
        }

        $this->forumSessions->destroy($session['session_key']);

        return $this->redirect('/wap/forum', $this->forumSessions->clearCookieHeader());
    }

    public function newDiscussionForm(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->forumSessions->current($request);
        if ($session === null) {
            return $this->redirect('/wap/forum/login?' . http_build_query(['next' => '/wap/forum/new']));
        }

        return $this->html($this->portal->newDiscussionForm($this->forumSessions->csrfToken($session)));
    }

    public function createDiscussion(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->forumSessions->current($request);
        $post = $this->form($request);
        $title = $this->field($post, 'title');
        $content = $this->field($post, 'content', false);

        if ($session === null) {
            return $this->html($this->portal->forumActionError('请先登录论坛后再发起新讨论。', true, '/wap/forum/new'), 401);
        }
        if (!$this->forumSessions->verifyCsrf($session, $this->field($post, 'csrf_token'))) {
            return $this->html($this->portal->forumActionError('操作校验失败，请重新提交。'), 400);
        }

        $validationError = $this->validateDiscussionInput($title, $content);
        if ($validationError !== null) {
            return $this->html(
                $this->portal->newDiscussionForm($this->forumSessions->csrfToken($session), $validationError, $title, $content),
                422,
            );
        }

        try {
            $created = $this->flarum->createDiscussion($session['token'], $title, $content);
        } catch (ApiException $e) {
            $status = $this->normalizeStatus($e->getStatus());
            if ($e->getStatus() === 401) {
                return $this->html($this->portal->forumActionError($e->getMessage(), true, '/wap/forum/new'), 401);
            }
            if ($e->getStatus() === 422 || $e->getStatus() === 403) {
                return $this->html(
                    $this->portal->newDiscussionForm($this->forumSessions->csrfToken($session), $e->getMessage(), $title, $content),
                    $status,
                );
            }

            return $this->html($this->portal->forumActionError($e->getMessage()), $status);
        }

        $location = $created['first_post_id'] !== null
            ? '/wap/forum/posts/' . $created['first_post_id']
            : '/wap/forum';

        return $this->redirect($location);
    }

    public function reply(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->forumSessions->current($request);
        $post = $this->form($request);
        $discussionId = (int) $this->field($post, 'discussion_id');
        $rootPostId = (int) $this->field($post, 'post_id');
        $content = $this->field($post, 'content', false);
        $next = $rootPostId > 0 ? '/wap/forum/posts/' . $rootPostId : '/wap/forum';

        if ($session === null) {
            return $this->html($this->portal->forumActionError('请先登录论坛后再回复。', true, $next), 401);
        }
        if (!$this->forumSessions->verifyCsrf($session, $this->field($post, 'csrf_token'))) {
            return $this->html($this->portal->forumActionError('操作校验失败，请重新提交。'), 400);
        }

        $validationError = null;
        if ($discussionId <= 0) {
            $validationError = '缺少讨论 ID，请返回讨论页重试。';
        } elseif (trim($content) === '') {
            $validationError = '回复内容不能为空。';
        } elseif (strlen($content) > 63000) {
            $validationError = '回复内容过长，请精简后再提交。';
        }

        $csrfToken = $this->forumSessions->csrfToken($session);
        if ($validationError !== null) {
            return $this->replyErrorPage($rootPostId, $session, $csrfToken, $validationError, $content, $discussionId > 0 ? 422 : 400);
        }

        try {
            $newPostId = $this->flarum->createReply($session['token'], $discussionId, $content);
        } catch (ApiException $e) {
            $status = $this->normalizeStatus($e->getStatus());
            if ($e->getStatus() === 401) {
                return $this->html($this->portal->forumActionError($e->getMessage(), true, $next), 401);
            }

            return $this->replyErrorPage($rootPostId, $session, $csrfToken, $e->getMessage(), $content, $status);
        }

        $location = $rootPostId > 0
            ? '/wap/forum/posts/' . $rootPostId . '#post-' . $newPostId
            : '/wap/forum/posts/' . $newPostId;

        return $this->redirect($location);
    }

    public function learn(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->html($this->portal->learn($this->learnProvider->listResources()));
    }

    private function replyErrorPage(
        int $rootPostId,
        array $session,
        string $csrfToken,
        string $error,
        string $draft,
        int $status,
    ): ResponseInterface {
        if ($rootPostId > 0) {
            try {
                $thread = $this->postReader->readThread($rootPostId);

                return $this->html(
                    $this->portal->forumThread($thread, $this->viewer($session), $csrfToken, $error, $draft),
                    $status,
                );
            } catch (ApiException) {
                // Fall through to the generic forum error page when the thread cannot be loaded.
            }
        }

        return $this->html($this->portal->forumActionError($error), $status);
    }

    private function loginError(string $identification, string $next, string $message, int $status): ResponseInterface
    {
        $form = $this->flow->timedForm('forum-login');

        return $this->html($this->portal->forumLogin($message, $identification, $next, $form['ts'], $form['token']), $status);
    }

    private function validateDiscussionInput(string $title, string $content): ?string
    {
        if (trim($title) === '') {
            return '标题不能为空。';
        }
        if (function_exists('mb_strlen') && mb_strlen($title, 'UTF-8') > 80) {
            return '标题不能超过 80 个字符。';
        }
        if (!function_exists('mb_strlen') && strlen($title) > 240) {
            return '标题过长。';
        }
        if (trim($content) === '') {
            return '正文不能为空。';
        }
        if (strlen($content) > 63000) {
            return '正文过长，请精简后再提交。';
        }

        return null;
    }

    /**
     * @param array{session_key: string, forum_user_id: int, username: string, token: string}|null $session
     * @return array{forum_user_id: int, username: string, session_key: string}|null
     */
    private function viewer(?array $session): ?array
    {
        if ($session === null) {
            return null;
        }

        return [
            'forum_user_id' => $session['forum_user_id'],
            'username' => $session['username'],
            'session_key' => $session['session_key'],
        ];
    }

    private function safeNext(string $next): string
    {
        $next = trim($next);
        if ($next === '' || preg_match('/[\x00-\x1F\x7F]/', $next) === 1 || str_starts_with($next, '//')) {
            return '/wap/forum';
        }
        if ($next === '/wap/forum' || str_starts_with($next, '/wap/forum/') || str_starts_with($next, '/wap/forum?')) {
            return $next;
        }

        return '/wap/forum';
    }

    /**
     * @return array<string, mixed>
     */
    private function form(ServerRequestInterface $request): array
    {
        $raw = (string) $request->getBody();
        if ($raw === '') {
            return [];
        }
        if (strlen($raw) > 131072) {
            throw new ApiException(413, 'payload_too_large', '请求体过大');
        }
        parse_str($raw, $data);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function field(array $data, string $key, bool $trim = true): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value)) {
            return '';
        }

        return $trim ? trim($value) : $value;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function queryString(array $query, string $key): string
    {
        $value = $query[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    private function normalizeStatus(int $status): int
    {
        return ($status >= 400 && $status < 600) ? $status : 502;
    }

    private function redirect(string $location, ?string $cookieHeader = null): ResponseInterface
    {
        $response = (new Response(302))->withHeader('Location', $location);
        if ($cookieHeader !== null) {
            $response = $response->withHeader('Set-Cookie', $cookieHeader);
        }
        $response->getBody()->write(
            '<!DOCTYPE html><html><body><p><a href="' . htmlspecialchars($location, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">继续</a></p></body></html>',
        );

        return $response;
    }

    private function html(string $body, int $status = 200): ResponseInterface
    {
        $response = (new Response($status))->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($body);

        return $response;
    }
}
