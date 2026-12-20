<?php

declare(strict_types=1);

namespace B18Retro\Service;

/**
 * Deep module for the legacy WAP portal and its safe-output policy.
 *
 * Visual language: dcms classic mobile portal DNA (flat framed lists, coloured
 * section title bars, compact divider feeds, plain bordered forms) rendered in the
 * original Bridge Eighteen crimson palette.
 *
 * The inline CSS is intentionally legacy-safe: no CSS custom properties, no grid,
 * no flexbox, no clamp(), no oklch() or calc() in the emitted stylesheet. Mutable
 * design tokens are substituted in PHP so the browser receives plain hex/px CSS
 * that Symbian WebKit and other older browsers can render.
 */
final class PortalPage
{
    public const CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'";

    private const NAV_ITEMS = [
        'home' => ['href' => '/wap/', 'icon' => 'home', 'label' => '首页', 'hint' => '门户'],
        'exam' => ['href' => '/wap/exam', 'icon' => 'exam', 'label' => '入站测试', 'hint' => 'API'],
        'forum' => ['href' => '/wap/forum', 'icon' => 'forum', 'label' => '社区论坛', 'hint' => '讨论'],
        'learn' => ['href' => '/wap/learn', 'icon' => 'book', 'label' => '学习资源', 'hint' => '筹备中'],
    ];

    public function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * One URL scheme allowlist for portal links and sanitized fallback HTML.
     * Returns the trimmed URL when allowed, null otherwise.
     */
    public function safeUrl(string $url, bool $allowMailto = false): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }
        $pattern = $allowMailto ? '#^(https?://|mailto:|/)#i' : '#^(https?://|/)#i';

        return preg_match($pattern, $url) === 1 ? $url : null;
    }

    public function home(): string
    {
        $body = $this->panel(
            'home',
            '十八桥 · 老旧设备门户',
            '<p class="lead">面向塞班、Java ME、Nintendo DS 等老旧设备的只读门户与入站测试中转层。</p>'
            . '<div class="tag-row">'
            . '<span class="tag">' . $this->icon('code') . '零 JavaScript</span>'
            . '<span class="tag">' . $this->icon('server') . '服务端渲染</span>'
            . '<span class="tag">' . $this->icon('shield') . '单次 JWT</span>'
            . '<span class="tag">' . $this->icon('phone') . '老旧设备友好</span>'
            . '</div>',
        )
            . '<h2 class="section-heading">' . $this->icon('route') . '频道入口</h2>'
            . '<div class="entry-list">'
            . $this->entryCard('/wap/exam', 'exam', '入站测试', '通过测试后获得社区邀请或 Matrix 注册凭证。')
            . $this->entryCard('/wap/forum', 'forum', '社区论坛', '阅读十八桥社区的最新讨论。')
            . $this->entryCard('/wap/learn', 'book', '学习资源', '学习资源正在建设中，敬请期待。')
            . '</div>';

        return $this->page('门户首页', $body, 'home');
    }

    /**
     * @param array<string, mixed> $values Previously submitted registration values.
     */
    public function exam(array $values = [], ?string $error = null, string $formTs = '', string $formToken = ''): string
    {
        $channel = ($values['channel'] ?? 'forum') === 'matrix' ? 'matrix' : 'forum';
        $username = is_string($values['username'] ?? null) ? $values['username'] : '';
        $email = is_string($values['email'] ?? null) ? $values['email'] : '';
        $categories = is_string($values['categories'] ?? null) ? $values['categories'] : '';

        $errorHtml = ($error !== null && $error !== '')
            ? '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($error) . '</div>'
            : '';

        $form = '<div class="panel">'
            . '<div class="panel-head"><div class="panel-heading"><span class="panel-icon">' . $this->icon('exam') . '</span>'
            . '<h1>入站测试 · 登记</h1></div></div>'
            . '<div class="panel-body">'
            . $errorHtml
            . '<p class="lead">填写登记信息，直接在本页完成入站测试。测试通过后，forum 通道将自动注册论坛账号；matrix 通道将发放注册凭证。</p>'
            . '<form method="post" action="/wap/exam/register" accept-charset="UTF-8">'
            . '<input type="hidden" name="form_ts" value="' . $this->escape($formTs) . '">'
            . '<input type="hidden" name="form_token" value="' . $this->escape($formToken) . '">'
            . '<div class="form-row">'
            . '<span class="form-label">测试通道</span>'
            . '<div class="choice-group">'
            . '<label class="choice"><input type="radio" name="channel" value="forum"' . ($channel === 'forum' ? ' checked' : '') . '> 论坛账号（forum）</label>'
            . '<label class="choice"><input type="radio" name="channel" value="matrix"' . ($channel === 'matrix' ? ' checked' : '') . '> Matrix 注册凭证</label>'
            . '</div>'
            . '<p class="form-hint">forum 需要邮箱和密码；matrix 邮箱与密码可留空。</p>'
            . '</div>'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-username">用户名</label>'
            . '<input class="form-input" id="f-username" type="text" name="username" value="' . $this->escape($username) . '" maxlength="64">'
            . '</div>'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-email">邮箱</label>'
            . '<input class="form-input" id="f-email" type="text" name="email" value="' . $this->escape($email) . '" maxlength="254">'
            . '<p class="form-hint">forum 通道必填。</p>'
            . '</div>'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-password">密码</label>'
            . '<input class="form-input" id="f-password" type="password" name="password" value="" maxlength="256">'
            . '<p class="form-hint">forum 通道必填，长度 8–256 字节；matrix 通道可留空。</p>'
            . '</div>'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-categories">分类</label>'
            . '<input class="form-input" id="f-categories" type="text" name="categories" value="' . $this->escape($categories) . '" maxlength="400">'
            . '<p class="form-hint">可选，用逗号分隔，例如：IT, ACGN。</p>'
            . '</div>'
            . '<div class="form-actions"><input type="submit" class="btn btn-primary" value="开始入站测试"></div>'
            . '</form>'
            . '</div>'
            . '</div>';

        $steps = $this->panel(
            'exam',
            '流程说明',
            '<p class="lead">入站测试通过 API 完成，适配塞班、Java ME 与 Nintendo DS 客户端。</p>'
            . '<ol class="step-list">'
            . $this->step(1, '建立会话', 'POST /api/wap/v1/auth/handshake', '用通道密钥封装的 client_nonce 换取一次性 JWT。')
            . $this->step(2, '登记候选人', 'POST /api/wap/v1/exam/register', '提交论坛或 Matrix 通道登记信息，获取 session_id。')
            . $this->step(3, '获取试卷', 'GET /api/wap/v1/exam/paper', '获取题目；支持 format=json|text|bin。')
            . $this->step(4, '交卷与分流', 'POST /api/wap/v1/exam/submit', '交卷。forum 通道通过后自动注册论坛；matrix 通道返回加密的注册凭证。')
            . '</ol>'
            . '<div class="callout">'
            . '<span class="callout-icon">' . $this->icon('warning') . '</span>'
            . '<div>'
            . '<p>每个 JWT 只能使用一次；再次请求前请重新 handshake。网页表单会自动维护测试会话，无需手工填写 session_id。</p>'
            . '<p>交卷请求不要自动重试，可先调用 <code>GET /api/wap/v1/exam/status</code> 确认状态。</p>'
            . '</div>'
            . '</div>',
        );

        return $this->page('入站测试', $form . $steps, 'exam');
    }

    /**
     * @param array{paper_id?: int|null, duration_minutes?: int, questions?: list<array<string, mixed>>} $paper
     * @param array<int|string, mixed> $selectedAnswers
     */
    public function examPaper(string $sessionId, string $token, array $paper, array $selectedAnswers = [], ?string $error = null): string
    {
        $questions = isset($paper['questions']) && is_array($paper['questions']) ? $paper['questions'] : [];
        if ($questions === []) {
            $body = '<div class="empty-state">'
                . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
                . '<h1>试卷暂无题目</h1><p>请稍后重新获取试卷。</p>'
                . '<div class="result-actions"><a class="btn btn-primary" href="/wap/exam">返回入站测试</a></div>'
                . '</div>';

            return $this->page('入站测试 · 答题', $this->panel('exam', '入站测试 · 答题', $body), 'exam');
        }

        $paperId = isset($paper['paper_id']) && is_numeric($paper['paper_id']) ? (int) $paper['paper_id'] : 0;
        $duration = isset($paper['duration_minutes']) ? (int) $paper['duration_minutes'] : 0;

        $body = ($error !== null && $error !== '')
            ? '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($error) . '</div>'
            : '';
        $body .= '<form method="post" action="/wap/exam/submit" accept-charset="UTF-8">'
            . '<input type="hidden" name="session_id" value="' . $this->escape($sessionId) . '">'
            . '<input type="hidden" name="token" value="' . $this->escape($token) . '">'
            . '<input type="hidden" name="paper_id" value="' . $paperId . '">'
            . '<p class="form-hint exam-duration">'
            . ($duration > 0 ? '考试时长：' . $duration . ' 分钟。' : '')
            . '选择题，可勾选一项或多项。</p>'
            . '<div class="question-list">';

        foreach ($questions as $index => $question) {
            if (!is_array($question)) {
                continue;
            }
            $questionId = isset($question['id']) && is_numeric($question['id']) ? (int) $question['id'] : ($index + 1);
            $stem = isset($question['question_html']) && is_string($question['question_html']) ? $question['question_html'] : '';
            $options = isset($question['options']) && is_array($question['options']) ? $question['options'] : [];
            $rawSelected = $selectedAnswers[$questionId] ?? ($selectedAnswers[(string) $questionId] ?? []);
            if (is_string($rawSelected) || is_int($rawSelected)) {
                $rawSelected = [$rawSelected];
            }
            if (!is_array($rawSelected)) {
                $rawSelected = [];
            }
            $selected = [];
            foreach ($rawSelected as $selectedValue) {
                if (is_string($selectedValue) || is_int($selectedValue)) {
                    $selected[] = (string) $selectedValue;
                }
            }

            $body .= '<div class="question">'
                . '<p class="question-title">第 ' . ($index + 1) . ' 题</p>'
                . '<div class="question-stem">' . $stem . '</div>'
                . '<div class="option-list">';

            foreach ($options as $key => $text) {
                $optionKey = (string) $key;
                $inputId = 'q' . $questionId . '_' . preg_replace('/[^A-Za-z0-9]/', '', $optionKey);
                $checked = in_array($optionKey, $selected, true) ? ' checked' : '';
                $body .= '<label class="option" for="' . $this->escape($inputId) . '">'
                    . '<input type="checkbox" id="' . $this->escape($inputId) . '" name="answers[' . $questionId . '][]" value="' . $this->escape($optionKey) . '"' . $checked . '>'
                    . '<span class="option-key">' . $this->escape($optionKey) . '.</span> '
                    . $this->escape((string) $text)
                    . '</label>';
            }

            $body .= '</div></div>';
        }

        $body .= '</div>'
            . '<div class="form-actions">'
            . '<input type="submit" class="btn btn-primary" value="交卷">'
            . ' <a class="btn" href="/wap/exam">放弃并返回</a>'
            . '</div>'
            . '</form>';

        return $this->page('入站测试 · 答题', $this->panel('exam', '入站测试 · 答题', $body), 'exam');
    }

    /**
     * @param array<string, mixed> $result
     */
    public function examResult(string $sessionId, string $token, array $result): string
    {
        $passed = ($result['passed'] ?? false) === true;
        $statusUrl = '/wap/exam/status?' . http_build_query(['session_id' => $sessionId, 'token' => $token]);

        if (!$passed) {
            $body = '<div class="empty-state">'
                . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
                . '<h1>未通过入站测试</h1>'
                . '<p>本次测试未通过，请重新登记后再试。</p>'
                . '<div class="result-actions"><a class="btn btn-primary" href="/wap/exam">重新登记</a> <a class="btn" href="/wap/">返回首页</a></div>'
                . '</div>';

            return $this->page('入站测试结果', $this->panel('exam', '入站测试 · 结果', $body), 'exam');
        }

        if (isset($result['registration_token']) && is_string($result['registration_token'])) {
            $body = '<p class="lead">测试通过，已获得 Matrix 注册凭证。</p>'
                . '<p class="form-hint">请在 Matrix homeserver 的注册流程中使用下面的凭证完成注册。</p>'
                . '<div class="form-row"><p class="form-label">Matrix 注册凭证</p>'
                . '<div class="token-box">' . $this->escape($result['registration_token']) . '</div></div>'
                . '<div class="result-actions"><a class="btn btn-primary" href="/wap/">返回首页</a> <a class="btn" href="/wap/forum">前往社区论坛</a></div>';

            return $this->page('入站测试结果', $this->panel('exam', '入站测试 · 结果', $body), 'exam');
        }

        if (isset($result['login_token']) && is_string($result['login_token'])) {
            $forumUserId = isset($result['forum_user_id']) ? (int) $result['forum_user_id'] : 0;
            $body = '<p class="lead">测试通过，已自动完成论坛注册。</p>'
                . ($forumUserId > 0 ? '<p class="meta"><span>' . $this->icon('user') . '论坛用户 ID：' . $forumUserId . '</span></p>' : '')
                . '<div class="form-row"><p class="form-label">论坛访问令牌（login_token）</p>'
                . '<div class="token-box">' . $this->escape($result['login_token']) . '</div></div>'
                . '<p class="form-hint">客户端可将其作为 Flarum 访问令牌使用；请妥善保存，不要公开分享。</p>'
                . '<div class="result-actions"><a class="btn btn-primary" href="/wap/forum">进入社区论坛</a> <a class="btn" href="/wap/">返回首页</a></div>';

            return $this->page('入站测试结果', $this->panel('exam', '入站测试 · 结果', $body), 'exam');
        }

        if (($result['forum_status'] ?? '') === 'pending_email_activation') {
            $message = isset($result['message']) && is_string($result['message']) && $result['message'] !== ''
                ? $result['message']
                : '请查收邮箱并完成激活，激活后可使用同一账号登录论坛。';
            $forumUserId = isset($result['forum_user_id']) ? (int) $result['forum_user_id'] : 0;
            $body = '<div class="empty-state">'
                . '<span class="empty-icon">' . $this->icon('message') . '</span>'
                . '<h1>等待邮箱激活</h1>'
                . '<p>' . $this->escape($message) . '</p>'
                . ($forumUserId > 0 ? '<p class="meta"><span>' . $this->icon('user') . '论坛用户 ID：' . $forumUserId . '</span></p>' : '')
                . '<div class="result-actions"><a class="btn btn-primary" href="' . $this->escape($statusUrl) . '">刷新激活状态</a> <a class="btn" href="/wap/forum">前往社区论坛</a></div>'
                . '</div>';

            return $this->page('入站测试结果', $this->panel('exam', '入站测试 · 结果', $body), 'exam');
        }

        $body = '<p class="lead">测试已通过。</p>'
            . '<div class="result-actions"><a class="btn btn-primary" href="/wap/">返回首页</a></div>';

        return $this->page('入站测试结果', $this->panel('exam', '入站测试 · 结果', $body), 'exam');
    }

    /**
     * @param array<string, mixed> $status
     */
    public function examStatus(array $status, string $sessionId, string $token): string
    {
        $activated = ($status['is_activated'] ?? null) === true;
        $forumUserId = isset($status['forum_user_id']) ? (int) $status['forum_user_id'] : 0;
        $statusUrl = '/wap/exam/status?' . http_build_query(['session_id' => $sessionId, 'token' => $token]);

        if ($activated) {
            $body = '<div class="empty-state">'
                . '<span class="empty-icon">' . $this->icon('check') . '</span>'
                . '<h1>论坛账号已激活</h1>'
                . '<p>可以使用同一账号登录十八桥社区论坛。</p>'
                . ($forumUserId > 0 ? '<p class="meta"><span>' . $this->icon('user') . '论坛用户 ID：' . $forumUserId . '</span></p>' : '')
                . '<div class="result-actions"><a class="btn btn-primary" href="/wap/forum">进入社区论坛</a> <a class="btn" href="/wap/">返回首页</a></div>'
                . '</div>';

            return $this->page('论坛账号状态', $this->panel('forum', '论坛账号状态', $body), 'exam');
        }

        $message = isset($status['message']) && is_string($status['message']) && $status['message'] !== ''
            ? $status['message']
            : '请查收邮箱并完成激活，激活后可使用同一账号登录论坛。';
        $body = '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('message') . '</span>'
            . '<h1>等待邮箱激活</h1>'
            . '<p>' . $this->escape($message) . '</p>'
            . ($forumUserId > 0 ? '<p class="meta"><span>' . $this->icon('user') . '论坛用户 ID：' . $forumUserId . '</span></p>' : '')
            . '<div class="result-actions"><a class="btn btn-primary" href="' . $this->escape($statusUrl) . '">刷新激活状态</a> <a class="btn" href="/wap/forum">前往社区论坛</a></div>'
            . '</div>';

        return $this->page('论坛账号状态', $this->panel('forum', '论坛账号状态', $body), 'exam');
    }

    /**
     * Resume form shown when b18-exam already accepted the submission but the local
     * Flarum enrollment/token step failed. Re-posting reuses the stored session and
     * never calls b18-exam submissions again.
     *
     * @param array<int|string, mixed> $answers
     */
    public function examRetryForm(string $sessionId, string $token, int $paperId, array $answers, string $message): string
    {
        $hiddenAnswers = '';
        foreach ($answers as $questionId => $selected) {
            if (!is_array($selected)) {
                $selected = is_string($selected) || is_int($selected) ? [$selected] : [];
            }
            foreach ($selected as $value) {
                if (is_string($value) || is_int($value)) {
                    $hiddenAnswers .= '<input type="hidden" name="answers[' . (int) $questionId . '][]" value="' . $this->escape((string) $value) . '">';
                }
            }
        }

        $body = '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($message) . '</div>'
            . '<p class="lead">测试已通过，但论坛注册尚未完成。可以重试完成本地注册，不会重复调用 b18-exam。</p>'
            . '<form method="post" action="/wap/exam/submit" accept-charset="UTF-8">'
            . '<input type="hidden" name="session_id" value="' . $this->escape($sessionId) . '">'
            . '<input type="hidden" name="token" value="' . $this->escape($token) . '">'
            . '<input type="hidden" name="paper_id" value="' . $paperId . '">'
            . $hiddenAnswers
            . '<div class="form-actions">'
            . '<input type="submit" class="btn btn-primary" value="重试完成注册">'
            . ' <a class="btn" href="/wap/exam">返回入站测试</a>'
            . '</div>'
            . '</form>';

        return $this->page('入站测试 · 完成注册', $this->panel('exam', '入站测试 · 完成注册', $body), 'exam');
    }

    public function examError(int $status, string $message, ?string $sessionId = null, ?string $token = null): string
    {
        $actions = '';
        if ($sessionId !== null && $sessionId !== '' && $token !== null && $token !== '') {
            $query = http_build_query(['session_id' => $sessionId, 'token' => $token]);
            $actions .= '<a class="btn btn-primary" href="/wap/exam/paper?' . $this->escape($query) . '">重新获取试卷</a> '
                . '<a class="btn" href="/wap/exam/status?' . $this->escape($query) . '">查看账号状态</a> ';
        }
        $actions .= '<a class="btn" href="/wap/exam">返回入站测试</a>';

        $body = '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
            . '<h1>操作未完成</h1>'
            . '<p>' . $this->escape($message) . '</p>'
            . '<div class="result-actions">' . $actions . '</div>'
            . '</div>';

        return $this->page('入站测试', $this->panel('warning', '入站测试 · 无法继续', $body), 'exam');
    }

    /**
     * @param list<FlarumDiscussion> $discussions
     * @param array{forum_user_id: int, username: string, session_key: string}|null $viewer
     */
    public function forumIndex(array $discussions, ?array $viewer = null, string $csrfToken = '', ?string $error = null): string
    {
        $body = $this->accountBar($viewer, $csrfToken, '/wap/forum', true);
        $body .= ($error !== null && $error !== '')
            ? '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($error) . '</div>'
            : '';
        $body .= '<div class="toolbar">'
            . '<p class="toolbar-note">来自十八桥社区的最新讨论 · ' . count($discussions) . ' 条</p>'
            . '<a class="btn" href="/wap/forum">' . $this->icon('refresh') . '刷新列表</a>'
            . '</div>';

        if ($discussions === []) {
            $body .= '<div class="empty-state">'
                . '<span class="empty-icon">' . $this->icon('forum') . '</span>'
                . '<p class="empty-lead">暂无讨论。</p>'
                . '</div>';

            return $this->page('社区论坛', $this->panel('forum', '社区论坛', $body), 'forum');
        }

        $items = '';
        foreach ($discussions as $discussion) {
            $title = $this->escape($discussion->title);
            if ($discussion->firstPostId !== null) {
                $titleHtml = '<a href="/wap/forum/posts/' . $discussion->firstPostId . '">' . $title . '</a>';
            } else {
                $titleHtml = '<span class="plain-title">' . $title . '</span>';
            }
            $meta = '<p class="meta">'
                . '<span>' . $this->icon('chat') . '回复 ' . $discussion->commentCount . '</span>'
                . ($discussion->lastPostedAt !== null
                    ? '<span>' . $this->icon('time') . $this->escape($this->formatTime($discussion->lastPostedAt)) . '</span>'
                    : '')
                . '</p>';
            $items .= '<li class="topic">'
                . '<span class="topic-icon">' . $this->icon('forum') . '</span>'
                . '<div class="topic-main">'
                . '<h2 class="topic-title">' . $titleHtml . '</h2>'
                . $meta
                . '</div>'
                . '</li>';
        }

        $body .= '<ul class="topic-list">' . $items . '</ul>';

        return $this->page('社区论坛', $this->panel('forum', '社区论坛', $body), 'forum');
    }

    public function forumIndexError(string $message): string
    {
        $body = $this->panel(
            'forum',
            '社区论坛',
            '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
            . '<h1>论坛暂时无法访问</h1>'
            . '<p>' . $this->escape($message) . '</p>'
            . '<a class="btn btn-primary" href="/wap/forum">' . $this->icon('refresh') . '重新加载</a>'
            . '</div>',
        );

        return $this->page('社区论坛', $body, 'forum');
    }

    /**
     * @param array{root: ForumPostView, posts: list<ForumPostView>} $thread
     * @param array{forum_user_id: int, username: string, session_key: string}|null $viewer
     */
    public function forumThread(array $thread, ?array $viewer, string $csrfToken, ?string $error = null, string $replyDraft = ''): string
    {
        $root = $thread['root'];
        $posts = $thread['posts'];
        $discussionId = $root->discussionId;

        $body = $this->accountBar($viewer, $csrfToken, '/wap/forum/posts/' . $root->id, true);
        $body .= '<div class="post-header">'
            . '<h1>' . $this->escape($root->title) . '</h1>'
            . '<p class="meta"><span>' . $this->icon('chat') . count($posts) . ' 条帖子</span></p>'
            . '</div>';
        $body .= '<div class="thread-posts">';

        foreach ($posts as $post) {
            $meta = '<p class="thread-post-meta">';
            if ($post->number !== null) {
                $meta .= '<span class="thread-post-number">#' . $post->number . '</span> ';
            }
            if ($post->author !== null && $post->author !== '') {
                $meta .= '<strong>' . $this->escape($post->author) . '</strong> ';
            }
            if ($post->createdAt !== null && $post->createdAt !== '') {
                $meta .= '<span>' . $this->escape($this->formatTime($post->createdAt)) . '</span> ';
            }
            if ($post->editedAt !== null && $post->editedAt !== '') {
                $meta .= '<span>· 编辑于 ' . $this->escape($this->formatTime($post->editedAt)) . '</span>';
            }
            $meta .= '</p>';

            $body .= '<article class="thread-post" id="post-' . $post->id . '">'
                . $meta
                . '<div class="post-content">' . $post->html . '</div>'
                . '</article>';
        }

        $body .= '</div>';

        if ($discussionId !== null) {
            $next = '/wap/forum/posts/' . $root->id;
            if ($viewer !== null) {
                $errorHtml = ($error !== null && $error !== '')
                    ? '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($error) . '</div>'
                    : '';
                $body .= '<div class="reply-box">'
                    . '<h2>回复讨论</h2>'
                    . $errorHtml
                    . '<form method="post" action="/wap/forum/reply" accept-charset="UTF-8">'
                    . '<input type="hidden" name="csrf_token" value="' . $this->escape($csrfToken) . '">'
                    . '<input type="hidden" name="discussion_id" value="' . $discussionId . '">'
                    . '<input type="hidden" name="post_id" value="' . $root->id . '">'
                    . '<div class="form-row">'
                    . '<label class="form-label" for="reply-content">回复内容</label>'
                    . '<textarea class="form-input form-textarea" id="reply-content" name="content" rows="5">' . $this->escape($replyDraft) . '</textarea>'
                    . '<p class="form-hint">支持 Markdown 语法，例如 **加粗**、列表与链接。</p>'
                    . '</div>'
                    . '<div class="form-actions"><input type="submit" class="btn btn-primary" value="发表回复"></div>'
                    . '</form>'
                    . '</div>';
            } else {
                $loginUrl = '/wap/forum/login?' . http_build_query(['next' => $next]);
                $body .= '<div class="reply-box guest-prompt">'
                    . '<h2>参与讨论</h2>'
                    . '<p>登录后即可回复讨论或发起新讨论。</p>'
                    . '<div class="result-actions">'
                    . '<a class="btn btn-primary" href="' . $this->escape($loginUrl) . '">登录论坛</a> '
                    . '<a class="btn" href="/wap/exam">参加入站测试</a>'
                    . '</div>'
                    . '</div>';
            }
        }

        $body .= '<div class="post-actions">'
            . '<a class="btn" href="/wap/forum">' . $this->icon('arrowLeft') . '返回论坛列表</a>'
            . '</div>';

        return $this->page($root->title, $this->panel('forum', '社区论坛 · 讨论', $body), 'forum');
    }

    /**
     * Backwards-compatible single-post wrapper.
     */
    public function forumPost(ForumPostView $view): string
    {
        return $this->forumThread(['root' => $view, 'posts' => [$view]], null, '');
    }

    public function forumLogin(
        ?string $error = null,
        string $identification = '',
        string $next = '/wap/forum',
        string $formTs = '',
        string $formToken = '',
    ): string {
        $errorHtml = ($error !== null && $error !== '')
            ? '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($error) . '</div>'
            : '';
        $body = $errorHtml
            . '<p class="lead">使用十八桥社区论坛账号登录后，即可回复讨论与发起新讨论。</p>'
            . '<form method="post" action="/wap/forum/login" accept-charset="UTF-8">'
            . '<input type="hidden" name="form_ts" value="' . $this->escape($formTs) . '">'
            . '<input type="hidden" name="form_token" value="' . $this->escape($formToken) . '">'
            . '<input type="hidden" name="next" value="' . $this->escape($next) . '">'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-identification">用户名或邮箱</label>'
            . '<input class="form-input" id="f-identification" type="text" name="identification" value="' . $this->escape($identification) . '" maxlength="254">'
            . '</div>'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-login-password">密码</label>'
            . '<input class="form-input" id="f-login-password" type="password" name="password" value="" maxlength="256">'
            . '</div>'
            . '<div class="form-actions"><input type="submit" class="btn btn-primary" value="登录论坛"></div>'
            . '</form>'
            . '<p class="form-hint">还没有论坛账号？<a href="/wap/exam">参加入站测试</a>，通过后会自动注册论坛账号。</p>';

        return $this->page('登录社区论坛', $this->panel('forum', '登录社区论坛', $body), 'forum');
    }

    public function newDiscussionForm(
        string $csrfToken = '',
        ?string $error = null,
        string $title = '',
        string $content = '',
    ): string {
        $errorHtml = ($error !== null && $error !== '')
            ? '<div class="form-error">' . $this->icon('warning') . ' ' . $this->escape($error) . '</div>'
            : '';
        $body = $errorHtml
            . '<p class="lead">发起一个新讨论，内容支持 Markdown。</p>'
            . '<form method="post" action="/wap/forum/new" accept-charset="UTF-8">'
            . '<input type="hidden" name="csrf_token" value="' . $this->escape($csrfToken) . '">'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-discussion-title">标题</label>'
            . '<input class="form-input" id="f-discussion-title" type="text" name="title" value="' . $this->escape($title) . '" maxlength="80">'
            . '</div>'
            . '<div class="form-row">'
            . '<label class="form-label" for="f-discussion-content">正文</label>'
            . '<textarea class="form-input form-textarea" id="f-discussion-content" name="content" rows="8">' . $this->escape($content) . '</textarea>'
            . '</div>'
            . '<div class="form-actions">'
            . '<input type="submit" class="btn btn-primary" value="发布讨论"> '
            . '<a class="btn" href="/wap/forum">返回论坛列表</a>'
            . '</div>'
            . '</form>';

        return $this->page('发起新讨论', $this->panel('forum', '发起新讨论', $body), 'forum');
    }

    public function forumActionError(string $message, bool $showLogin = false, string $next = '/wap/forum'): string
    {
        $loginUrl = '/wap/forum/login?' . http_build_query(['next' => $next]);
        $actions = ($showLogin ? '<a class="btn btn-primary" href="' . $this->escape($loginUrl) . '">登录论坛</a> ' : '')
            . '<a class="btn' . ($showLogin ? '' : ' btn-primary') . '" href="/wap/forum">返回社区论坛</a>';

        $body = '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
            . '<h1>操作未完成</h1>'
            . '<p>' . $this->escape($message) . '</p>'
            . '<div class="result-actions">' . $actions . '</div>'
            . '</div>';

        return $this->page('社区论坛', $this->panel('warning', '社区论坛 · 无法完成', $body), 'forum');
    }

    /**
     * @param array{forum_user_id: int, username: string, session_key: string}|null $viewer
     */
    private function accountBar(?array $viewer, string $csrfToken, string $next, bool $allowNewDiscussion): string
    {
        if ($viewer === null) {
            $loginUrl = '/wap/forum/login?' . http_build_query(['next' => $next]);

            return '<div class="account-bar">'
                . '<span class="account-status">' . $this->icon('user') . '未登录 · 登录后可回复与发起新讨论</span>'
                . '<span class="account-actions"><a class="btn btn-small btn-primary" href="' . $this->escape($loginUrl) . '">登录论坛</a></span>'
                . '</div>';
        }

        $actions = '';
        if ($allowNewDiscussion) {
            $actions .= '<a class="btn btn-small btn-primary" href="/wap/forum/new">' . $this->icon('message') . '发起新讨论</a> ';
        }
        $actions .= '<form method="post" action="/wap/forum/logout" class="inline-form">'
            . '<input type="hidden" name="csrf_token" value="' . $this->escape($csrfToken) . '">'
            . '<input type="submit" class="btn btn-small" value="退出登录">'
            . '</form>';

        return '<div class="account-bar">'
            . '<span class="account-status">' . $this->icon('user') . '已登录：<strong>' . $this->escape($viewer['username']) . '</strong></span>'
            . '<span class="account-actions">' . $actions . '</span>'
            . '</div>';
    }

    public function forumPostError(string $message): string
    {
        $body = $this->panel(
            'forum',
            '社区论坛',
            '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
            . '<h1>无法读取帖子</h1>'
            . '<p>' . $this->escape($message) . '</p>'
            . '<a class="btn btn-primary" href="/wap/forum">' . $this->icon('arrowLeft') . '返回论坛列表</a>'
            . '</div>',
        );

        return $this->page('帖子不存在', $body, 'forum');
    }

    /**
     * @param array<int, mixed>|null $resources
     */
    public function learn(?array $resources): string
    {
        if ($resources === null || $resources === []) {
            return $this->learnPlaceholder();
        }

        $items = '';
        $count = 0;
        foreach ($resources as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            $title = isset($resource['title']) && is_string($resource['title']) ? $resource['title'] : '';
            $url = isset($resource['url']) && is_string($resource['url']) ? $this->safeUrl($resource['url']) : null;
            if ($title === '' || $url === null) {
                continue;
            }
            $items .= '<a class="resource-item" href="' . $this->escape($url) . '">'
                . $this->icon('book')
                . '<span>' . $this->escape($title) . '</span>'
                . $this->icon('external')
                . '</a>';
            $count++;
        }

        if ($items === '') {
            return $this->learnPlaceholder();
        }

        $body = $this->panel(
            'book',
            '学习资源',
            '<p class="toolbar-note resource-count">共 ' . $count . ' 项资源</p>'
            . '<div class="resource-list">' . $items . '</div>',
        );

        return $this->page('学习资源', $body, 'learn');
    }

    public function errorPage(int $status, string $message): string
    {
        $body = $this->panel(
            'warning',
            '访问出错',
            '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('warning') . '</span>'
            . '<p class="error-message">错误 ' . $status . '：' . $this->escape($message) . '</p>'
            . '<a class="btn btn-primary" href="/wap/">' . $this->icon('home') . '返回首页</a>'
            . '</div>',
        );

        return $this->page('错误 ' . $status, $body, null);
    }

    private function learnPlaceholder(): string
    {
        $body = $this->panel(
            'book',
            '学习资源',
            '<div class="empty-state">'
            . '<span class="empty-icon">' . $this->icon('book') . '</span>'
            . '<p class="empty-lead">学习资源正在建设中，敬请期待。</p>'
            . '</div>',
        );

        return $this->page('学习资源', $body, 'learn');
    }

    private function entryCard(string $href, string $icon, string $title, string $description): string
    {
        return '<div class="entry-card">'
            . '<div class="entry-icon">' . $this->icon($icon) . '</div>'
            . '<div class="entry-body">'
            . '<h2><a href="' . $href . '">' . $this->escape($title) . '</a></h2>'
            . '<p>' . $this->escape($description) . '</p>'
            . '</div>'
            . '<a class="entry-arrow" href="' . $href . '" aria-label="进入' . $this->escape($title) . '">' . $this->icon('arrowRight') . '</a>'
            . '</div>';
    }

    private function step(int $number, string $title, string $endpoint, string $description): string
    {
        return '<li class="step">'
            . '<span class="step-num">' . $number . '</span>'
            . '<div class="step-body">'
            . '<h2>' . $this->escape($title) . '</h2>'
            . '<p><code>' . $this->escape($endpoint) . '</code></p>'
            . '<p>' . $this->escape($description) . '</p>'
            . '</div>'
            . '</li>';
    }

    private function panel(string $icon, string $title, string $bodyHtml): string
    {
        return '<div class="panel">'
            . '<div class="panel-head">'
            . '<div class="panel-heading"><span class="panel-icon">' . $this->icon($icon) . '</span>'
            . '<h1>' . $this->escape($title) . '</h1></div>'
            . '</div>'
            . '<div class="panel-body">' . $bodyHtml . '</div>'
            . '</div>';
    }

    private function page(string $title, string $bodyHtml, ?string $active): string
    {
        $nav = '';
        foreach (self::NAV_ITEMS as $key => $item) {
            $isActive = $active === $key;
            $nav .= '<a class="nav-item' . ($isActive ? ' is-active' : '') . '" href="' . $item['href'] . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>'
                . '<span class="nav-icon">' . $this->icon($item['icon']) . '</span>'
                . '<span class="nav-label">' . $this->escape($item['label']) . '</span>'
                . '<span class="nav-hint">' . $this->escape($item['hint']) . '</span>'
                . '</a>';
        }

        $year = date('Y');

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="HandheldFriendly" content="true">'
            . '<meta name="MobileOptimized" content="width">'
            . '<title>' . $this->escape($title) . ' · 十八桥社区</title>'
            . '<meta name="theme-color" content="#c9334e">'
            . '<link rel="icon" href="/assets/favicon.ico" sizes="any">'
            . '<link rel="icon" type="image/png" sizes="16x16" href="/assets/favicon-16x16.png">'
            . '<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">'
            . '<link rel="icon" type="image/png" sizes="48x48" href="/assets/favicon-48x48.png">'
            . '<link rel="icon" type="image/png" sizes="64x64" href="/assets/favicon-64x64.png">'
            . '<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png">'
            . '<link rel="manifest" href="/assets/site.webmanifest">'
            . '<style>' . $this->style() . '</style>'
            . '</head><body>'
            . '<a class="skip-link" href="#main">跳到正文</a>'
            . '<div class="site-header">'
            . '<div class="shell header-inner">'
            . '<a class="brand" href="/wap/" aria-label="十八桥社区首页">'
            . '<img src="/assets/logo_text.png" alt="十八桥社区" width="2795" height="350">'
            . '</a>'
            . '</div>'
            . '</div>'
            . '<div class="shell layout">'
            . '<div class="sidebar" aria-label="门户导航">'
            . '<div class="side-card" role="navigation" aria-label="网站菜单">'
            . '<p class="side-title">' . $this->icon('route') . '网站菜单</p>'
            . '<div class="side-nav">' . $nav . '</div>'
            . '</div>'
            . '<div class="side-card side-note">'
            . '<p class="side-title">' . $this->icon('shield') . '轻量访问</p>'
            . '<div class="side-note-body">'
            . '<p>零 JavaScript、无外部资源，为塞班、Java ME 与 NDS 保留最轻的 HTML。</p>'
            . '<div class="badge-row">'
            . '<span class="badge">' . $this->icon('phone') . 'WAP</span>'
            . '<span class="badge">' . $this->icon('code') . '0 JS</span>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '<div id="main" class="main">' . $bodyHtml . '</div>'
            . '</div>'
            . '<div class="site-footer">'
            . '<div class="shell footer-inner">'
            . '<p class="footer-copy"><strong>十八桥社区</strong> · 老旧设备门户 · ' . $year . '</p>'
            . '<p class="footer-links">'
            . '<a href="/wap/exam">入站测试</a><span class="footer-sep">·</span>'
            . '<a href="/wap/forum">社区论坛</a><span class="footer-sep">·</span>'
            . '<a href="/wap/learn">学习资源</a>'
            . '</p>'
            . '</div>'
            . '</div>'
            . '</body></html>';
    }

    private function icon(string $name): string
    {
        return RemixIcon::render($name);
    }

    private function formatTime(string $value): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/', $value, $m) === 1) {
            return $m[1] . ' ' . $m[2];
        }

        return $value;
    }

    private function style(): string
    {
        $tokens = [
            'paper' => '#f4f0ea',
            'surface' => '#fffdf9',
            'surface-muted' => '#f8f4ee',
            'ink' => '#22252b',
            'ink-muted' => '#5f6570',
            'line' => '#e3dbd2',
            'line-strong' => '#cfc4b8',
            'header' => '#c9334e',
            'header-2' => '#ed556a',
            'header-deep' => '#c9334e',
            'header-text' => '#ffffff',
            'header-muted' => '#ffeef0',
            'link' => '#c9334e',
            'link-hover' => '#a8263e',
            'accent' => '#c9334e',
            'accent-deep' => '#a8263e',
            'accent-soft' => '#fdecef',
            'accent-line' => '#f4bac4',
            'code-bg' => '#f7f2f2',
            'code-ink' => '#c9334e',
            'white' => '#ffffff',
            'focus' => '#c9334e',
            'display' => '"Noto Sans CJK SC", "Source Han Sans SC", "PingFang SC", "Microsoft YaHei", "Nokia Sans S60", Tahoma, Arial, sans-serif',
            'body' => '"Noto Sans CJK SC", "Source Han Sans SC", "PingFang SC", "Microsoft YaHei", "Nokia Sans S60", Tahoma, Arial, sans-serif',
            'mono' => '"DejaVu Sans Mono", Consolas, "Courier New", monospace',
        ];

        $css = <<<'CSS'
/* dcms-inspired legacy WAP portal · flat bordered lists, compact section bars, plain forms.
 * Palette preserved: primary #c9334e · secondary #ed556a · paper #f4f0ea · ink #22252b
 * legacy-safe baseline: no CSS custom properties, no grid/flex, no oklch/clamp/calc, no gap.
 * White text always sits on crimson stops (#c9334e / #a8263e) for >= 4.5:1 contrast;
 * #ed556a is kept for accent borders and decorative marks only.
 */
html, body { margin: 0; padding: 0; overflow-x: hidden; }
body {
  background: {{paper}};
  color: {{ink}};
  font-family: {{body}};
  font-size: 15px;
  line-height: 1.65;
  -webkit-text-size-adjust: 100%;
  -ms-text-size-adjust: 100%;
  -webkit-tap-highlight-color: {{accent-soft}};
}
*, *:before, *:after { -webkit-box-sizing: border-box; box-sizing: border-box; }
a { color: {{link}}; text-decoration: none; }
a:hover { color: {{link-hover}}; text-decoration: underline; }
a:focus { outline: 2px solid {{focus}}; outline-offset: 2px; }
a:focus-visible { outline: 2px solid {{focus}}; outline-offset: 2px; }
img { max-width: 100%; height: auto; border: 0; }
.icon { width: 1.1em; height: 1.1em; display: inline-block; vertical-align: -0.16em; }
code, kbd {
  font-family: {{mono}};
  font-size: 0.88em;
  background: {{code-bg}};
  color: {{code-ink}};
  border: 1px solid {{line}};
  -webkit-border-radius: 3px;
  border-radius: 3px;
  padding: 0 4px;
  word-wrap: break-word;
  overflow-wrap: anywhere;
}
.skip-link { position: absolute; left: -9999px; top: 0; z-index: 10; background: {{surface}}; color: {{ink}}; padding: 8px 12px; border: 1px solid {{accent}}; }
.skip-link:focus { left: 12px; top: 12px; }
.shell { width: auto; max-width: 1040px; margin: 0 auto; padding-left: 12px; padding-right: 12px; }

/* Header: plain surface bar with the dcms-style coloured title underline */
.site-header { background: {{surface}}; border: 0; border-bottom: 3px solid {{header}}; padding: 0; }
.header-inner { padding: 12px 0; overflow: hidden; zoom: 1; }
.brand { display: inline-block; background: transparent; border: 0; padding: 0; text-decoration: none; }
.brand:hover { text-decoration: none; }
.brand img { display: block; width: 180px; height: 23px; }

/* Layout: single column baseline (Symbian / phones), table layout on wide screens */
.layout { padding: 12px 0 24px; overflow: hidden; zoom: 1; }
.sidebar { margin-bottom: 14px; }
.side-card {
  background: {{surface}};
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 5px;
  -moz-border-radius: 5px;
  border-radius: 5px;
  margin-bottom: 14px;
  overflow: hidden;
}
.side-title {
  margin: 0;
  padding: 8px 12px;
  background: {{header}};
  background-image: -webkit-gradient(linear, left top, right top, from({{header}}), to({{header-deep}}));
  background-image: -webkit-linear-gradient(left, {{header}} 0%, {{header-deep}} 100%);
  background-image: linear-gradient(90deg, {{header}} 0%, {{header-deep}} 100%);
  color: {{header-text}};
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0.06em;
}
.side-title .icon { margin-right: 5px; vertical-align: middle; }
.side-nav { padding: 2px 8px; overflow: hidden; zoom: 1; }
.nav-item {
  display: block;
  width: auto;
  margin: 0;
  padding: 10px 8px 10px 9px;
  border: 0;
  border-left: 3px solid transparent;
  border-bottom: 1px solid {{line}};
  -webkit-border-radius: 0;
  border-radius: 0;
  color: {{ink}};
  font-size: 15px;
  font-weight: 600;
  line-height: 1.35;
  text-decoration: none;
}
.nav-item:last-child { border-bottom: 0; }
.nav-item:hover { background: {{surface-muted}}; color: {{link}}; text-decoration: none; }
.nav-item:active { background: {{accent-soft}}; }
.nav-item.is-active { background: {{accent-soft}}; border-left-color: {{accent}}; color: {{accent-deep}}; }
.nav-icon { display: inline-block; width: 22px; color: {{link}}; vertical-align: middle; }
.nav-icon .icon { width: 18px; height: 18px; vertical-align: middle; }
.nav-item.is-active .nav-icon { color: {{accent-deep}}; }
.nav-label { display: inline-block; vertical-align: middle; }
.nav-hint { display: none; }
.side-note { display: none; }
.side-note-body { padding: 10px 12px; color: {{ink-muted}}; font-size: 13px; }
.side-note-body p { margin: 0 0 10px; }
.badge-row { margin: 0; }
.badge {
  display: inline-block;
  margin: 0 6px 6px 0;
  padding: 3px 7px;
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 3px;
  border-radius: 3px;
  background: {{surface-muted}};
  color: {{ink-muted}};
  font-family: {{mono}};
  font-size: 12px;
  line-height: 1.5;
  white-space: nowrap;
}
.badge .icon { margin-right: 4px; vertical-align: middle; }
.main { min-width: 0; }

/* Panels: dcms-style coloured section bar over a flat framed body */
.panel {
  background: {{surface}};
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 5px;
  -moz-border-radius: 5px;
  border-radius: 5px;
  margin-bottom: 16px;
  overflow: hidden;
}
.panel-head {
  padding: 8px 12px;
  background: {{header}};
  background-image: -webkit-gradient(linear, left top, right bottom, from({{header}}), to({{header-deep}}));
  background-image: -webkit-linear-gradient(120deg, {{header}} 0%, {{header-deep}} 100%);
  background-image: linear-gradient(120deg, {{header}} 0%, {{header-deep}} 100%);
  color: {{header-text}};
  border-bottom: 0;
  overflow: hidden;
  zoom: 1;
}
.panel-heading { overflow: hidden; zoom: 1; }
.panel-icon {
  float: left;
  width: 26px;
  height: 26px;
  line-height: 26px;
  margin-right: 10px;
  text-align: center;
  background: {{accent-deep}};
  border: 1px solid {{header-2}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  color: {{header-text}};
}
.panel-icon .icon { width: 15px; height: 15px; vertical-align: middle; }
.panel-heading h1 {
  margin: 0;
  font-family: {{display}};
  font-size: 18px;
  font-weight: 700;
  line-height: 26px;
  letter-spacing: 0.02em;
  color: {{header-text}};
  word-wrap: break-word;
  overflow-wrap: anywhere;
}
.panel-body { padding: 14px 12px; }

/* Shared content */
.lead { margin: 0 0 14px; font-family: {{display}}; font-size: 15px; line-height: 1.7; color: {{ink}}; }
.lead:last-child { margin-bottom: 0; }
.tag-row { margin: 0; }
.tag {
  display: inline-block;
  margin: 0 6px 6px 0;
  padding: 3px 8px;
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 3px;
  border-radius: 3px;
  background: {{surface-muted}};
  color: {{ink-muted}};
  font-size: 12px;
  line-height: 1.5;
  white-space: nowrap;
}
.tag .icon { margin-right: 4px; }
.section-heading {
  margin: 0 0 10px;
  padding: 7px 12px;
  background: {{header}};
  background-image: -webkit-gradient(linear, left top, right top, from({{header}}), to({{header-deep}}));
  background-image: -webkit-linear-gradient(left, {{header}} 0%, {{header-deep}} 100%);
  background-image: linear-gradient(90deg, {{header}} 0%, {{header-deep}} 100%);
  color: {{header-text}};
  font-family: {{display}};
  font-size: 14px;
  font-weight: 700;
  line-height: 1.4;
  letter-spacing: 0.05em;
  -webkit-border-radius: 4px;
  border-radius: 4px;
  word-wrap: break-word;
  overflow-wrap: anywhere;
}
.section-heading .icon { margin-right: 6px; color: {{header-text}}; }
.btn {
  display: inline-block;
  padding: 9px 14px;
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{surface}};
  color: {{ink}};
  font-family: {{body}};
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  text-align: center;
  text-decoration: none;
  white-space: nowrap;
  cursor: pointer;
}
.btn .icon { vertical-align: middle; margin-right: 4px; }
.btn:hover { background: {{surface-muted}}; border-color: {{link}}; color: {{link}}; text-decoration: none; }
.btn:active { background: {{accent-soft}}; }
.btn:focus { outline: 2px solid {{focus}}; outline-offset: 2px; }
.btn-primary { background: {{accent}}; border-color: {{accent-deep}}; color: {{white}}; }
.btn-primary:hover { background: {{accent-deep}}; border-color: {{accent-deep}}; color: {{white}}; }
.btn:disabled, .btn[aria-disabled="true"] { opacity: 0.55; cursor: not-allowed; }
.toolbar { margin-bottom: 12px; overflow: hidden; zoom: 1; }
.toolbar-note {
  margin: 0 0 8px;
  padding: 6px 10px;
  border-left: 3px solid {{accent-line}};
  background: {{surface-muted}};
  color: {{ink-muted}};
  font-size: 13px;
  line-height: 1.45;
}
.resource-count { margin-bottom: 10px; }

/* Home entries: one dcms-style framed list instead of floating cards */
.entry-list {
  margin: 0 0 18px;
  background: {{surface}};
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 5px;
  -moz-border-radius: 5px;
  border-radius: 5px;
  overflow: hidden;
}
.entry-card {
  position: relative;
  min-height: 0;
  margin: 0;
  padding: 12px;
  background: {{surface}};
  border: 0;
  border-top: 1px solid {{line}};
  -webkit-border-radius: 0;
  border-radius: 0;
  overflow: hidden;
  zoom: 1;
}
.entry-card:first-child { border-top: 0; }
.entry-card:hover { background: {{surface-muted}}; }
.entry-icon {
  float: left;
  width: 36px;
  height: 36px;
  line-height: 36px;
  margin-right: 12px;
  text-align: center;
  background: {{accent-soft}};
  border: 1px solid {{accent-line}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  color: {{accent-deep}};
}
.entry-icon .icon { width: 18px; height: 18px; vertical-align: middle; }
.entry-body { margin-left: 48px; margin-right: 34px; min-height: 36px; }
.entry-body h2 { margin: 0 0 2px; font-family: {{display}}; font-size: 16px; line-height: 1.4; word-wrap: break-word; overflow-wrap: anywhere; }
.entry-body h2 a { color: {{ink}}; }
.entry-body h2 a:hover { color: {{accent-deep}}; }
.entry-body p { margin: 0; color: {{ink-muted}}; font-size: 13px; line-height: 1.5; }
.entry-arrow {
  position: absolute;
  right: 10px;
  top: 50%;
  width: 28px;
  height: 28px;
  line-height: 28px;
  margin-top: -14px;
  text-align: center;
  border: 0;
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: transparent;
  color: {{link}};
  text-decoration: none;
}
.entry-arrow:hover { background: {{accent-soft}}; color: {{accent-deep}}; text-decoration: none; }
.entry-arrow .icon { vertical-align: middle; }

/* Exam steps */
.step-list { list-style: none; margin: 0; padding: 0; }
.step { padding: 12px 0; border-top: 1px solid {{line}}; overflow: hidden; zoom: 1; }
.step:first-child { padding-top: 0; border-top: 0; }
.step:last-child { padding-bottom: 0; }
.step-num {
  float: left;
  width: 26px;
  height: 26px;
  line-height: 26px;
  margin-right: 10px;
  text-align: center;
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{header}};
  color: {{header-text}};
  font-family: {{mono}};
  font-size: 12px;
  font-weight: 700;
}
.step-body { margin-left: 36px; }
.step-body h2 { margin: 0 0 3px; font-family: {{body}}; font-size: 15px; font-weight: 700; line-height: 1.4; }
.step-body p { margin: 3px 0 0; color: {{ink-muted}}; font-size: 13px; }
.step-body p:first-of-type { margin-top: 0; }
.callout {
  margin-top: 16px;
  padding: 12px;
  border: 1px solid {{accent-line}};
  border-left: 4px solid {{accent}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{accent-soft}};
  overflow: hidden;
  zoom: 1;
}
.callout-icon { float: left; width: 24px; color: {{accent-deep}}; }
.callout-icon .icon { vertical-align: middle; }
.callout > div { margin-left: 28px; }
.callout p { margin: 0; color: {{ink}}; font-size: 13px; }
.callout p + p { margin-top: 6px; }

/* Forum listing */
.topic-list { list-style: none; margin: 0; padding: 0; }
.topic { padding: 12px 0; border-top: 1px solid {{line}}; overflow: hidden; zoom: 1; }
.topic:first-child { padding-top: 0; border-top: 0; }
.topic:last-child { padding-bottom: 0; }
.topic-icon {
  float: left;
  width: 30px;
  height: 30px;
  line-height: 30px;
  margin-right: 10px;
  text-align: center;
  border: 1px solid {{accent-line}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{accent-soft}};
  color: {{accent-deep}};
}
.topic-icon .icon { vertical-align: middle; }
.topic-main { margin-left: 40px; }
.topic-title { margin: 0; font-family: {{display}}; font-size: 16px; font-weight: 700; line-height: 1.4; word-wrap: break-word; overflow-wrap: anywhere; }
.topic-title a { color: {{link}}; }
.topic-title a:hover { color: {{accent-deep}}; }
.topic-title .plain-title { color: {{ink}}; }
.meta { margin: 3px 0 0; color: {{ink-muted}}; font-size: 12px; }
.meta span { display: inline-block; margin-right: 10px; max-width: 100%; word-wrap: break-word; }
.meta .icon { width: 13px; height: 13px; margin-right: 4px; }

/* Post article */
.post-header { padding-bottom: 12px; margin-bottom: 14px; border-bottom: 1px solid {{line}}; }
.post-header h1 { margin: 0 0 6px; font-family: {{display}}; font-size: 22px; line-height: 1.35; word-wrap: break-word; overflow-wrap: anywhere; }
.post-header .meta { margin-top: 0; }
.post-content { font-size: 15px; line-height: 1.8; word-wrap: break-word; overflow-wrap: anywhere; }
.post-content p { margin: 0 0 14px; }
.post-content h1, .post-content h2, .post-content h3 { margin: 18px 0 10px; font-family: {{display}}; line-height: 1.4; }
.post-content h1 { font-size: 20px; }
.post-content h2 { font-size: 17px; }
.post-content h3 { font-size: 15px; }
.post-content ul, .post-content ol { margin: 0 0 14px; padding-left: 22px; }
.post-content li { margin: 3px 0; }
.post-content blockquote {
  margin: 14px 0;
  padding: 10px 12px;
  border: 1px solid {{line}};
  border-left: 4px solid {{accent-line}};
  -webkit-border-radius: 0 4px 4px 0;
  border-radius: 0 4px 4px 0;
  background: {{surface-muted}};
  color: {{ink-muted}};
}
.post-content blockquote p { margin: 0; }
.post-content a { color: {{link}}; text-decoration: underline; }
.post-content a:hover { color: {{accent-deep}}; }
.post-content pre {
  margin: 0 0 14px;
  padding: 10px 12px;
  border: 1px solid {{line}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{code-bg}};
  overflow-x: auto;
  white-space: pre;
}
.post-content pre code { padding: 0; border: 0; background: transparent; }
.post-content hr { margin: 18px 0; border: 0; border-top: 1px solid {{line}}; }
.post-content img { border: 1px solid {{line}}; max-width: 100%; }
.post-actions { margin-top: 18px; padding-top: 14px; border-top: 1px solid {{line}}; }

/* Empty / error states */
.empty-state { padding: 24px 10px; text-align: center; }
.empty-icon {
  display: inline-block;
  width: 46px;
  height: 46px;
  line-height: 46px;
  text-align: center;
  border: 1px solid {{accent-line}};
  -webkit-border-radius: 5px;
  border-radius: 5px;
  background: {{accent-soft}};
  color: {{accent-deep}};
}
.empty-icon .icon { width: 22px; height: 22px; vertical-align: middle; }
.empty-state h1, .empty-state h2 { margin: 10px 0 0; font-family: {{display}}; font-size: 18px; line-height: 1.4; }
.empty-state p { margin: 10px auto 0; max-width: 46em; color: {{ink-muted}}; font-size: 14px; }
.empty-state .empty-lead { font-family: {{display}}; font-size: 16px; color: {{ink}}; }
.empty-state .btn { margin-top: 14px; }
.error-message { word-wrap: break-word; overflow-wrap: anywhere; }

/* Learning resources */
.resource-list { margin: 0; }
.resource-item {
  display: block;
  margin-bottom: 10px;
  padding: 10px 12px;
  border: 1px solid {{line}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{surface-muted}};
  color: {{link}};
  font-weight: 600;
  text-decoration: none;
  word-wrap: break-word;
  overflow-wrap: anywhere;
}
.resource-item:hover { border-color: {{accent-line}}; background: {{accent-soft}}; color: {{accent-deep}}; text-decoration: none; }
.resource-item .icon { margin-right: 6px; vertical-align: middle; }
.resource-item .icon:last-child { float: right; margin-right: 0; width: 14px; height: 14px; }

/* Web exam forms (no JavaScript; plain HTML form controls) */
.form-row { margin: 0 0 14px; }
.form-label { display: block; margin: 0 0 4px; color: {{ink}}; font-size: 14px; font-weight: 700; }
.form-input {
  display: block;
  width: 100%;
  max-width: 440px;
  padding: 8px 10px;
  border: 1px solid {{line-strong}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{white}};
  color: {{ink}};
  font-family: {{body}};
  font-size: 15px;
  line-height: 20px;
}
.form-input:focus { border-color: {{accent}}; outline: 2px solid {{focus}}; outline-offset: 1px; }
.form-hint { margin: 4px 0 0; color: {{ink-muted}}; font-size: 12px; line-height: 1.5; }
.choice-group { margin: 0; }
.choice { display: inline-block; margin: 0 14px 8px 0; color: {{ink}}; font-size: 15px; cursor: pointer; }
.choice input { margin-right: 4px; vertical-align: middle; }
.form-error {
  margin: 0 0 14px;
  padding: 10px 12px;
  border: 1px solid {{accent-line}};
  border-left: 4px solid {{accent}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{accent-soft}};
  color: {{accent-deep}};
  font-size: 14px;
}
.form-actions { margin-top: 16px; padding-top: 14px; border-top: 1px solid {{line}}; }
.question-list { margin: 0; }
.question { padding: 14px 0; border-top: 1px solid {{line}}; }
.question:first-child { padding-top: 0; border-top: 0; }
.question:last-child { padding-bottom: 0; }
.question-title { margin: 0 0 6px; color: {{ink-muted}}; font-family: {{mono}}; font-size: 12px; font-weight: 700; }
.question-stem { margin: 0 0 10px; color: {{ink}}; font-size: 15px; line-height: 1.7; word-wrap: break-word; overflow-wrap: anywhere; }
.question-stem p { margin: 0 0 8px; }
.question-stem p:last-child { margin-bottom: 0; }
.question-stem ul, .question-stem ol { margin: 0 0 8px; padding-left: 22px; }
.option-list { margin: 0; }
.option {
  display: block;
  margin: 0 0 8px;
  padding: 9px 10px;
  border: 1px solid {{line}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{surface-muted}};
  color: {{ink}};
  font-size: 15px;
  line-height: 1.5;
  cursor: pointer;
}
.option:hover { border-color: {{accent-line}}; background: {{accent-soft}}; }
.option input { margin-right: 8px; vertical-align: middle; }
.option-key { margin-right: 4px; color: {{accent-deep}}; font-family: {{mono}}; font-weight: 700; }
.exam-duration {
  margin: 0 0 12px;
  padding: 8px 10px;
  border: 1px solid {{accent-line}};
  border-left: 4px solid {{accent}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{accent-soft}};
}
.token-box {
  margin: 0 0 14px;
  padding: 10px 12px;
  border: 1px dashed {{accent-line}};
  -webkit-border-radius: 4px;
  border-radius: 4px;
  background: {{surface-muted}};
  color: {{ink}};
  font-family: {{mono}};
  font-size: 14px;
  line-height: 1.5;
  word-wrap: break-word;
  word-break: break-all;
}
.result-actions { margin-top: 18px; padding-top: 14px; border-top: 1px solid {{line}}; }
.result-actions .btn { margin: 0 8px 8px 0; }
.empty-state .result-actions { margin-top: 14px; padding-top: 0; border-top: 0; }
input.btn { -webkit-appearance: none; }
.form-textarea { max-width: 640px; min-height: 120px; line-height: 1.6; resize: vertical; }
.btn-small { padding: 4px 10px; font-size: 12px; line-height: 18px; }
.inline-form { display: inline; margin: 0; }
.account-bar {
  margin: 0 0 16px;
  padding: 8px 12px;
  border: 1px solid {{line}};
  -webkit-border-radius: 8px;
  border-radius: 8px;
  background: {{surface-muted}};
  overflow: hidden;
  zoom: 1;
  font-size: 13px;
}
.account-status { display: inline-block; color: {{ink-muted}}; vertical-align: middle; }
.account-status strong { color: {{ink}}; }
.account-status .icon { margin-right: 4px; vertical-align: middle; }
.account-actions { display: inline-block; float: right; text-align: right; }
.account-actions .btn { margin-left: 4px; }
.account-actions .btn .icon { margin-right: 4px; }
.thread-posts { margin: 0; }
.thread-post { padding: 16px 0; border-top: 1px solid {{line}}; }
.thread-post:first-child { padding-top: 0; border-top: 0; }
.thread-post:last-child { padding-bottom: 0; }
.thread-post-meta { margin: 0 0 8px; color: {{ink-muted}}; font-size: 12px; line-height: 1.5; }
.thread-post-meta strong { color: {{ink}}; font-size: 14px; }
.thread-post-number { float: right; font-family: {{mono}}; color: {{ink-muted}}; }
.reply-box { margin-top: 24px; padding-top: 16px; border-top: 1px solid {{line}}; }
.reply-box h2 { margin: 0 0 12px; font-family: {{display}}; font-size: 18px; line-height: 1.35; }
.guest-prompt { padding: 16px; border: 1px solid {{line}}; -webkit-border-radius: 8px; border-radius: 8px; background: {{surface-muted}}; }
.guest-prompt p { margin: 0 0 8px; color: {{ink-muted}}; font-size: 14px; }
.guest-prompt .result-actions { margin-top: 12px; padding-top: 0; border-top: 0; }

/* Footer: dcms-style coloured copy bar */
.site-footer { padding: 16px 0; background: {{header}}; color: {{header-muted}}; border-top: 4px solid {{header-2}}; font-size: 12px; line-height: 1.6; text-align: center; }
.footer-inner { overflow: hidden; zoom: 1; }
.footer-inner p { margin: 0 0 6px; }
.footer-copy strong { color: {{header-text}}; }
.footer-links a { color: {{header-muted}}; margin-right: 6px; }
.footer-links a:hover { color: {{white}}; }
.footer-sep { color: {{header-muted}}; margin-right: 6px; }

/* Wide screens: dcms-style two-column table layout (CSS 2.1, no grid/flex) */
@media (min-width: 861px) {
  .shell { padding-left: 16px; padding-right: 16px; }
  .header-inner { padding: 16px 0; }
  .brand img { width: 210px; height: 26px; }
  .layout { display: table; width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 0; padding: 18px 0 28px; }
  .sidebar { display: table-cell; width: 230px; vertical-align: top; padding-right: 20px; margin-bottom: 0; }
  .main { display: table-cell; vertical-align: top; }
  .side-nav { padding: 4px 8px; }
  .nav-hint { display: inline; float: right; margin-left: 8px; color: {{ink-muted}}; font-size: 12px; font-weight: 500; }
  .nav-item.is-active .nav-hint { color: {{accent-deep}}; }
  .side-note { display: block; }
  .panel-head { padding: 9px 16px; }
  .panel-body { padding: 18px 20px; }
  .entry-card { padding: 14px 16px; }
  .entry-body { margin-right: 44px; }
  .entry-arrow { right: 14px; }
  .toolbar { margin-bottom: 14px; }
  .toolbar-note { float: left; margin: 0; max-width: 70%; padding: 8px 0 0; border-left: 0; background: transparent; }
  .resource-count { float: none; max-width: none; padding-top: 0; margin-bottom: 12px; }
  .toolbar .btn { float: right; }
  .site-footer { text-align: left; }
  .footer-copy { float: left; margin: 0; }
  .footer-links { float: right; margin: 0; }
}

/* Narrow legacy screens (Symbian 240px / small feature phones) */
@media (max-width: 360px) {
  .shell { padding-left: 8px; padding-right: 8px; }
  .header-inner { padding: 10px 0; }
  .brand img { width: 160px; height: 20px; }
  .layout { padding: 10px 0 20px; }
  .side-nav { padding: 2px 6px; }
  .nav-item { padding: 9px 6px 9px 7px; font-size: 14px; }
  .panel-head { padding: 8px 10px; }
  .panel-heading h1 { font-size: 17px; }
  .panel-icon { margin-right: 8px; }
  .panel-body { padding: 12px 10px; }
  .section-heading { padding: 6px 10px; font-size: 13px; }
  .entry-card { padding: 10px; }
  .entry-icon { width: 32px; height: 32px; line-height: 32px; margin-right: 10px; }
  .entry-body { margin-left: 42px; margin-right: 28px; min-height: 32px; }
  .entry-body h2 { font-size: 15px; }
  .entry-body p { font-size: 12px; }
  .entry-arrow { right: 6px; width: 26px; }
  .btn { padding: 8px 10px; font-size: 13px; }
  .choice { display: block; margin-right: 0; }
  .post-header h1 { font-size: 19px; }
}
@media (prefers-reduced-motion: reduce) {
  .btn, .nav-item { -webkit-transition: none; transition: none; }
}
CSS;

        $replace = [];
        foreach ($tokens as $name => $value) {
            $replace['{{' . $name . '}}'] = $value;
        }

        return strtr($css, $replace);
    }
}
