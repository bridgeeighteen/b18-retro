<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\ApiException;
use B18Retro\Exception\FlarumException;
use B18Retro\Support\HttpClientInterface;
use B18Retro\Support\HttpResponse;
use B18Retro\Support\HttpTransportException;

/**
 * Deep Flarum module: owns transport, JSON:API interpretation, activation signals,
 * error mapping, enrollment operations, read-only forum queries and authenticated
 * user interactions (login, replies, new discussions).
 *
 * Callers receive domain results (FlarumUser, FlarumPost, FlarumDiscussion,
 * FlarumLoginOutcome, FlarumAuthSession) instead of raw JSON:API arrays.
 */
final class Flarum
{
    public const INVITE_MODES = ['attribute', 'relationship', 'both', 'none'];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $adminUserId,
        private readonly string $userAgent,
        private readonly int $timeout = 10,
        private readonly string $inviteMode = 'attribute',
        private readonly string $inviteField = 'fof-doorkey',
        private readonly string $relationshipName = 'doorkey',
        private readonly string $relationshipType = 'fof-doorkeys',
    ) {
    }

    /**
     * Create a Flarum user. Callers persist the returned id before attempting token
     * issuance so a retry never creates a duplicate account.
     */
    public function createUser(string $username, string $email, string $password, string $invitationCode): FlarumUser
    {
        $payload = [
            'data' => [
                'type' => 'users',
                'attributes' => [
                    'username' => $username,
                    'email' => $email,
                    'password' => $password,
                ],
            ],
        ];

        $code = trim($invitationCode);
        if ($code !== '') {
            if (in_array($this->inviteMode, ['attribute', 'both'], true)) {
                $payload['data']['attributes'][$this->inviteField] = $code;
            }
            if (in_array($this->inviteMode, ['relationship', 'both'], true)) {
                $payload['data']['relationships'][$this->relationshipName] = [
                    'data' => [
                        'type' => $this->relationshipType,
                        'id' => $code,
                    ],
                ];
            }
        }

        $json = $this->request('POST', '/api/users', $payload, true);

        return $this->parseUser($json);
    }

    public function getUser(int $forumUserId): FlarumUser
    {
        $json = $this->request('GET', '/api/users/' . $forumUserId, null, true);

        return $this->parseUser($json);
    }

    public function loginOrPending(int $forumUserId, string $username, string $password): FlarumLoginOutcome
    {
        $user = $this->getUser($forumUserId);
        if ($user->isActivated === false) {
            return new FlarumLoginOutcome(FlarumLoginOutcome::PENDING_EMAIL_ACTIVATION, null, false);
        }

        try {
            $token = $this->issueToken($username, $password);

            return new FlarumLoginOutcome(FlarumLoginOutcome::COMPLETED, $token, true);
        } catch (FlarumException $e) {
            if ($this->looksLikeActivationError($e)) {
                return new FlarumLoginOutcome(FlarumLoginOutcome::PENDING_EMAIL_ACTIVATION, null, false);
            }
            throw $e;
        }
    }

    public function issueToken(string $username, string $password): string
    {
        $json = $this->request('POST', '/api/token', [
            'identification' => $username,
            'password' => $password,
        ], false);

        $token = $json['token'] ?? ($json['data']['token'] ?? ($json['access_token'] ?? null));
        if (!is_string($token) || $token === '') {
            throw new FlarumException(502, 'flarum_invalid_response', 'Flarum 未返回访问令牌');
        }

        return $token;
    }

    /**
     * Authenticate a forum user with username/email + password. The returned
     * token is a Flarum user access token; it must never be used as an admin key.
     */
    public function login(string $identification, string $password): FlarumAuthSession
    {
        try {
            $json = $this->request('POST', '/api/token', [
                'identification' => $identification,
                'password' => $password,
                'remember' => true,
            ], false);
        } catch (FlarumException $e) {
            if (in_array($e->getUpstreamStatus(), [401, 403], true)) {
                throw new ApiException(401, 'invalid_credentials', '用户名或密码错误，或账号尚未激活。', [], $e);
            }
            throw $e;
        }

        $token = $json['token'] ?? ($json['data']['token'] ?? ($json['access_token'] ?? null));
        $userId = $json['userId'] ?? ($json['data']['userId'] ?? null);
        if (!is_string($token) || $token === '' || !is_numeric($userId) || (int) $userId <= 0) {
            throw new FlarumException(502, 'flarum_invalid_response', 'Flarum 未返回有效的登录会话');
        }

        $user = $this->getUser((int) $userId);
        $username = $user->username ?? $user->displayName ?? $identification;

        return new FlarumAuthSession($token, (int) $userId, $username, $user->displayName);
    }

    /**
     * @return list<FlarumPost>
     */
    public function getDiscussionPosts(int $discussionId, int $limit = 50): array
    {
        $limit = max(1, min(50, $limit));
        $query = http_build_query([
            'filter' => ['discussion' => $discussionId],
            'sort' => 'number',
            'page[limit]' => $limit,
            'include' => 'user',
        ]);
        try {
            $json = $this->request('GET', '/api/posts?' . $query, null, true);
        } catch (FlarumException $e) {
            // Flarum 1.x supports filter[discussion], but older/custom deployments may
            // reject it. Fall back to ShowDiscussion's included `posts` relationship.
            if (in_array($e->getUpstreamStatus(), [400, 404, 405], true)) {
                return $this->getDiscussionPostsFromDiscussion($discussionId);
            }
            throw $e;
        }

        $includedUsers = self::includedUsers($json);
        $posts = [];
        $items = is_array($json['data'] ?? null) ? $json['data'] : [];
        foreach ($items as $item) {
            $post = $this->parsePostItem($item, $includedUsers, $discussionId);
            if ($post !== null) {
                $posts[] = $post;
            }
        }

        return $posts;
    }

    /**
     * Flarum 1.x fallback: GET /api/discussions/{id}?include=posts,posts.user.
     *
     * @return list<FlarumPost>
     */
    private function getDiscussionPostsFromDiscussion(int $discussionId): array
    {
        try {
            $json = $this->request('GET', '/api/discussions/' . $discussionId . '?include=posts,posts.user', null, true);
        } catch (FlarumException $e) {
            if ($e->getUpstreamStatus() === 404) {
                throw new ApiException(404, 'forum_not_found', '讨论不存在', [], $e);
            }
            throw $e;
        }

        $includedUsers = self::includedUsers($json);
        $posts = [];
        $included = is_array($json['included'] ?? null) ? $json['included'] : [];
        foreach ($included as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'posts') {
                continue;
            }
            $post = $this->parsePostItem($item, $includedUsers, $discussionId);
            if ($post !== null) {
                $posts[] = $post;
            }
        }

        usort($posts, static function (FlarumPost $a, FlarumPost $b): int {
            return ($a->number ?? PHP_INT_MAX) <=> ($b->number ?? PHP_INT_MAX);
        });

        return $posts;
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, array<string, mixed>>
     */
    private static function includedUsers(array $json): array
    {
        $users = [];
        $included = is_array($json['included'] ?? null) ? $json['included'] : [];
        foreach ($included as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'users') {
                continue;
            }
            $users[(string) ($item['id'] ?? '')] = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
        }

        return $users;
    }

    /**
     * @param mixed $item
     * @param array<string, array<string, mixed>> $includedUsers
     */
    private function parsePostItem(mixed $item, array $includedUsers, int $fallbackDiscussionId): ?FlarumPost
    {
        if (!is_array($item) || !is_numeric($item['id'] ?? null)) {
            return null;
        }
        $attributes = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
        $contentType = $attributes['contentType'] ?? ($attributes['content_type'] ?? 'comment');
        if (is_string($contentType) && $contentType !== '' && $contentType !== 'comment') {
            return null;
        }
        $relationships = is_array($item['relationships'] ?? null) ? $item['relationships'] : [];
        $author = null;
        $userId = $relationships['user']['data']['id'] ?? null;
        if ($userId !== null) {
            $author = self::firstString($includedUsers[(string) $userId] ?? [], ['displayName', 'username']);
        }
        $postDiscussionId = $relationships['discussion']['data']['id'] ?? $fallbackDiscussionId;
        $numberRaw = $attributes['number'] ?? null;
        $created = self::firstString($attributes, ['createdAt', 'created_at']);
        $edited = self::firstString($attributes, ['editedAt', 'edited_at']);

        return new FlarumPost(
            (int) $item['id'],
            is_string($attributes['content'] ?? null) ? $attributes['content'] : '',
            is_string($attributes['contentHtml'] ?? null)
                ? $attributes['contentHtml']
                : (is_string($attributes['content_html'] ?? null) ? $attributes['content_html'] : ''),
            $edited,
            $created,
            $author,
            null,
            is_numeric($postDiscussionId) ? (int) $postDiscussionId : $fallbackDiscussionId,
            is_numeric($numberRaw) ? (int) $numberRaw : null,
        );
    }

    public function createReply(string $userToken, int $discussionId, string $content): int
    {
        $payload = [
            'data' => [
                'type' => 'posts',
                'attributes' => ['content' => $content],
                'relationships' => [
                    'discussion' => [
                        'data' => ['type' => 'discussions', 'id' => (string) $discussionId],
                    ],
                ],
            ],
        ];
        $json = $this->request('POST', '/api/posts', $payload, false, $userToken);
        $id = $json['data']['id'] ?? null;
        if (!is_numeric($id) || (int) $id <= 0) {
            throw new FlarumException(502, 'flarum_invalid_response', 'Flarum 未返回新回复 ID');
        }

        return (int) $id;
    }

    /**
     * @return array{discussion_id: int, first_post_id: ?int}
     */
    public function createDiscussion(string $userToken, string $title, string $content): array
    {
        $payload = [
            'data' => [
                'type' => 'discussions',
                'attributes' => [
                    'title' => $title,
                    'content' => $content,
                ],
            ],
        ];
        $json = $this->request('POST', '/api/discussions', $payload, false, $userToken);
        $data = $json['data'] ?? null;
        if (!is_array($data) || !is_numeric($data['id'] ?? null) || (int) $data['id'] <= 0) {
            throw new FlarumException(502, 'flarum_invalid_response', 'Flarum 未返回新讨论 ID');
        }
        $discussionId = (int) $data['id'];
        $firstPostId = $data['relationships']['firstPost']['data']['id'] ?? null;

        if (!is_numeric($firstPostId)) {
            try {
                $show = $this->request('GET', '/api/discussions/' . $discussionId . '?include=firstPost', null, true);
                $showData = $show['data'] ?? null;
                if (is_array($showData)) {
                    $firstPostId = $showData['relationships']['firstPost']['data']['id'] ?? null;
                }
            } catch (\Throwable) {
                // The discussion exists; redirect to the forum list if its first post id is unavailable.
            }
        }

        return [
            'discussion_id' => $discussionId,
            'first_post_id' => is_numeric($firstPostId) ? (int) $firstPostId : null,
        ];
    }

    public function getPost(int $postId): FlarumPost
    {
        try {
            $json = $this->request('GET', '/api/posts/' . $postId . '?include=user,discussion', null, true);
        } catch (FlarumException $e) {
            if ($e->getUpstreamStatus() === 404) {
                throw new ApiException(404, 'post_not_found', '帖子不存在', [], $e);
            }
            throw $e;
        }

        $data = $json['data'] ?? null;
        if (!is_array($data)) {
            throw new ApiException(502, 'flarum_invalid_response', 'Flarum 返回的帖子格式无效');
        }
        $attributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];
        $relationships = is_array($data['relationships'] ?? null) ? $data['relationships'] : [];

        $includedUsers = [];
        $includedDiscussions = [];
        $includedList = is_array($json['included'] ?? null) ? $json['included'] : [];
        foreach ($includedList as $included) {
            if (!is_array($included)) {
                continue;
            }
            $type = $included['type'] ?? '';
            $id = (string) ($included['id'] ?? '');
            if ($type === 'users') {
                $includedUsers[$id] = is_array($included['attributes'] ?? null) ? $included['attributes'] : [];
            } elseif ($type === 'discussions') {
                $includedDiscussions[$id] = is_array($included['attributes'] ?? null) ? $included['attributes'] : [];
            }
        }

        $author = null;
        $userId = $relationships['user']['data']['id'] ?? null;
        if ($userId !== null) {
            $author = self::firstString($includedUsers[(string) $userId] ?? [], ['displayName', 'username']);
        }

        $discussionId = $relationships['discussion']['data']['id'] ?? null;
        $discussionTitle = null;
        if ($discussionId !== null) {
            $discussionTitle = self::firstString($includedDiscussions[(string) $discussionId] ?? [], ['title']);
        }

        $numberRaw = $attributes['number'] ?? null;

        return new FlarumPost(
            (int) ($data['id'] ?? $postId),
            is_string($attributes['content'] ?? null) ? $attributes['content'] : '',
            is_string($attributes['contentHtml'] ?? null)
                ? $attributes['contentHtml']
                : (is_string($attributes['content_html'] ?? null) ? $attributes['content_html'] : ''),
            self::firstString($attributes, ['editedAt', 'edited_at']),
            self::firstString($attributes, ['createdAt', 'created_at']),
            $author,
            $discussionTitle,
            is_numeric($discussionId) ? (int) $discussionId : null,
            is_numeric($numberRaw) ? (int) $numberRaw : null,
        );
    }

    /**
     * @return list<FlarumDiscussion>
     */
    public function listDiscussions(int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        $query = http_build_query([
            'sort' => '-lastPostedAt',
            'page[limit]' => $limit,
            'include' => 'firstPost',
        ]);
        try {
            $json = $this->request('GET', '/api/discussions?' . $query, null, true);
        } catch (FlarumException $e) {
            if ($e->getUpstreamStatus() === 404) {
                throw new ApiException(404, 'forum_not_found', '论坛不存在', [], $e);
            }
            throw $e;
        }

        $items = [];
        $discussions = is_array($json['data'] ?? null) ? $json['data'] : [];
        $included = is_array($json['included'] ?? null) ? $json['included'] : [];
        foreach ($discussions as $discussion) {
            if (!is_array($discussion)) {
                continue;
            }
            $attributes = is_array($discussion['attributes'] ?? null) ? $discussion['attributes'] : [];
            $relationships = is_array($discussion['relationships'] ?? null) ? $discussion['relationships'] : [];
            $firstPostId = $relationships['firstPost']['data']['id'] ?? null;
            if (!is_numeric($firstPostId)) {
                $firstPostId = self::findIncludedPostId($included, $discussion['id'] ?? null);
            }

            $id = $discussion['id'] ?? null;
            if (!is_numeric($id)) {
                continue;
            }
            $items[] = new FlarumDiscussion(
                (int) $id,
                is_string($attributes['title'] ?? null) ? $attributes['title'] : ('讨论 #' . $id),
                is_numeric($firstPostId) ? (int) $firstPostId : null,
                (int) ($attributes['commentCount'] ?? $attributes['comment_count'] ?? 0),
                self::firstString($attributes, ['lastPostedAt', 'last_posted_at']),
            );
        }

        return $items;
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     * @throws FlarumException
     */
    private function request(string $method, string $path, ?array $json = null, bool $withAuth = true, ?string $userToken = null): array
    {
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        if ($userToken !== null && $userToken !== '') {
            // Flarum user access token from /api/token (never the admin API key).
            $headers['Authorization'] = 'Token ' . $userToken;
        } elseif ($withAuth && $this->apiKey !== '') {
            // Exact Flarum admin API key format; skips CSRF for write requests.
            $headers['Authorization'] = 'Token ' . $this->apiKey . '; userId=' . $this->adminUserId;
        }

        $body = null;
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $encoded = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new FlarumException(500, 'encoding_error', '无法编码 Flarum 请求');
            }
            $body = $encoded;
        }

        try {
            $response = $this->http->request($method, $this->url($path), $headers, $body, $this->timeout);
        } catch (HttpTransportException $e) {
            if ($e->isTimeout()) {
                throw new FlarumException(504, 'flarum_timeout', 'Flarum 请求超时');
            }
            throw new FlarumException(502, 'flarum_unavailable', 'Flarum 暂时不可用');
        }

        if (!$response->isSuccessful()) {
            if ($userToken !== null && $userToken !== '') {
                $this->throwUserMappedError($response);
            }
            $this->throwMappedError($response);
        }

        $decoded = $response->json();
        if ($decoded === null) {
            throw new FlarumException(502, 'flarum_invalid_response', 'Flarum 返回了无法解析的响应', $response->getStatus());
        }

        return $decoded;
    }

    private function url(string $path): string
    {
        $base = rtrim($this->baseUrl, '/');
        if (str_ends_with($base, '/api') && str_starts_with($path, '/api/')) {
            $path = substr($path, 4);
        }

        return $base . $path;
    }

    private function throwMappedError(HttpResponse $response): never
    {
        $status = $response->getStatus();
        $json = $response->json();
        $upstreamCode = '';
        $message = '';

        if (is_array($json)) {
            $errors = $json['errors'] ?? null;
            if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
                $upstreamCode = is_string($errors[0]['code'] ?? null) ? $errors[0]['code'] : '';
                $message = is_string($errors[0]['detail'] ?? null)
                    ? $errors[0]['detail']
                    : (is_string($errors[0]['title'] ?? null) ? $errors[0]['title'] : '');
            }
            if ($message === '' && is_string($json['message'] ?? null)) {
                $message = $json['message'];
            }
            if ($upstreamCode === '' && is_string($json['code'] ?? null)) {
                $upstreamCode = $json['code'];
            }
        }

        $mapped = match (true) {
            $status === 404 => [404, 'flarum_not_found', $message !== '' ? $message : 'Flarum 资源不存在'],
            $status === 409 => [409, 'flarum_conflict', $message !== '' ? $message : 'Flarum 资源冲突'],
            $status === 422 => [422, 'flarum_validation_failed', $message !== '' ? $message : 'Flarum 拒绝了注册信息'],
            $status === 401, $status === 403 => [502, 'flarum_auth_failed', $message !== '' ? $message : '中转层无法通过 Flarum 认证'],
            $status === 429 => [503, 'flarum_rate_limited', 'Flarum 请求过于频繁，请稍后重试'],
            default => [502, 'flarum_error', $message !== '' ? $message : 'Flarum 服务异常'],
        };

        throw new FlarumException($mapped[0], $mapped[1], $mapped[2], $status, $upstreamCode);
    }

    private function throwUserMappedError(HttpResponse $response): never
    {
        $status = $response->getStatus();
        $json = $response->json();
        $upstreamCode = '';
        $message = '';

        if (is_array($json)) {
            $errors = $json['errors'] ?? null;
            if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
                $upstreamCode = is_string($errors[0]['code'] ?? null) ? $errors[0]['code'] : '';
                $message = is_string($errors[0]['detail'] ?? null)
                    ? $errors[0]['detail']
                    : (is_string($errors[0]['title'] ?? null) ? $errors[0]['title'] : '');
            }
            if ($message === '' && is_string($json['message'] ?? null)) {
                $message = $json['message'];
            }
            if ($upstreamCode === '' && is_string($json['code'] ?? null)) {
                $upstreamCode = $json['code'];
            }
        }

        $mapped = match (true) {
            $status === 401 => [401, 'forum_login_required', '登录状态已失效，请重新登录。'],
            $status === 403 => [403, 'forum_forbidden', $message !== '' ? $message : '没有权限执行此操作。'],
            $status === 404 => [404, 'forum_not_found', $message !== '' ? $message : '讨论不存在。'],
            $status === 422 => [422, 'forum_validation_failed', $message !== '' ? $message : '内容不符合论坛要求。'],
            $status === 429 => [429, 'forum_rate_limited', $message !== '' ? $message : '操作过于频繁，请稍后再试。'],
            default => [502, 'flarum_error', $message !== '' ? $message : 'Flarum 服务异常'],
        };

        throw new FlarumException($mapped[0], $mapped[1], $mapped[2], $status, $upstreamCode);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function parseUser(array $json): FlarumUser
    {
        $data = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
        $id = $data['id'] ?? null;
        if (!is_numeric($id) || (int) $id <= 0) {
            throw new FlarumException(502, 'flarum_invalid_response', 'Flarum 未返回有效的用户 ID');
        }
        $attributes = isset($data['attributes']) && is_array($data['attributes']) ? $data['attributes'] : [];
        $username = is_string($attributes['username'] ?? null) ? $attributes['username'] : null;
        $displayName = is_string($attributes['displayName'] ?? null)
            ? $attributes['displayName']
            : (is_string($attributes['display_name'] ?? null) ? $attributes['display_name'] : null);

        return new FlarumUser((int) $id, $this->extractActivation($attributes), $username, $displayName);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function extractActivation(array $attributes): ?bool
    {
        foreach (['isActivated', 'is_activated', 'isEmailConfirmed', 'is_email_confirmed'] as $key) {
            if (array_key_exists($key, $attributes)) {
                $value = $attributes[$key];
                if (is_bool($value)) {
                    return $value;
                }
                if (is_int($value) || is_string($value)) {
                    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                }
            }
        }

        return null;
    }

    private function looksLikeActivationError(FlarumException $e): bool
    {
        $status = $e->getUpstreamStatus();
        if ($status !== 401 && $status !== 403) {
            return false;
        }
        $message = strtolower($e->getMessage());
        foreach (['activat', 'confirm', 'email', 'not activated', 'not confirmed'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<mixed> $included
     */
    private static function findIncludedPostId(array $included, mixed $discussionId): ?int
    {
        foreach ($included as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'posts') {
                continue;
            }
            if ($discussionId === null || (string) ($item['relationships']['discussion']['data']['id'] ?? '') === (string) $discussionId) {
                return is_numeric($item['id'] ?? null) ? (int) $item['id'] : null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param list<string> $keys
     */
    private static function firstString(array $attributes, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($attributes[$key]) && is_string($attributes[$key]) && $attributes[$key] !== '') {
                return $attributes[$key];
            }
        }

        return null;
    }
}
