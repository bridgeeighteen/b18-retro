<?php

declare(strict_types=1);

namespace B18Retro\Service;

use B18Retro\Exception\ApiException;
use B18Retro\Exception\CryptoException;
use B18Retro\Exception\UpstreamException;
use PDO;

/**
 * Deep module for one exam attempt lifecycle.
 *
 * The HTTP routes translate requests and responses; this module owns registration
 * validation, session persistence, channel binding, paper state, submission result
 * interpretation, credential/password sealing, and the resumable forum enrollment
 * state machine. The SQLite schema remains an implementation detail.
 */
final class ExamAttempt
{
    private const STATUS_REGISTERED = 'registered';
    private const STATUS_PASSED = 'passed';
    private const STATUS_FORUM_CREATED = 'forum_created';
    private const STATUS_PENDING_ACTIVATION = 'pending_activation';
    private const STATUS_COMPLETED = 'completed';
    private const STATUS_FAILED = 'failed';
    public const WEB_CLIENT_CHANNEL = 'wap';

    public function __construct(
        private readonly PDO $pdo,
        private readonly B18ExamClient $exam,
        private readonly Flarum $flarum,
        private readonly FieldCipher $fieldCipher,
        private readonly ChannelKeyRing $channelKeyRing,
        private readonly PaperService $papers,
        private readonly int $sessionTtlSeconds = 7200,
    ) {
    }

    /**
     * @return array{session_id: string, channel: string, status: string}
     */
    public function register(
        string $subject,
        string $clientChannel,
        mixed $channel,
        mixed $username,
        mixed $email,
        mixed $password,
        mixed $categoriesRaw,
    ): array {
        if (!is_string($channel) || !in_array($channel, ['forum', 'matrix'], true)) {
            throw new ApiException(422, 'validation_error', 'channel 必须是 forum 或 matrix');
        }

        if (!is_string($username)) {
            throw new ApiException(422, 'validation_error', '字段 username 必须是字符串');
        }
        $username = trim($username);
        if ($username === '' || strlen($username) > 64) {
            throw new ApiException(422, 'validation_error', 'username 不能为空且不能超过 64 字节');
        }

        if ($email !== null && !is_string($email)) {
            throw new ApiException(422, 'validation_error', '字段 email 必须是字符串');
        }
        $email = is_string($email) ? trim($email) : null;
        if ($channel === 'forum' && ($email === null || $email === '')) {
            throw new ApiException(422, 'validation_error', 'forum 通道必须提供 email');
        }
        if ($email !== null && $email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new ApiException(422, 'validation_error', 'email 格式无效');
        }
        if ($email === '') {
            $email = null;
        }

        if ($password !== null && !is_string($password)) {
            throw new ApiException(422, 'validation_error', '字段 password 必须是字符串');
        }
        $passwordHash = '';
        $passwordEnc = null;
        if ($channel === 'forum') {
            if (!is_string($password) || strlen($password) < 8 || strlen($password) > 256) {
                throw new ApiException(422, 'validation_error', 'forum 通道的 password 长度须为 8–256 字节');
            }
            $hash = password_hash($password, PASSWORD_ARGON2ID);
            if ($hash === false) {
                throw new \RuntimeException('Argon2id password hashing failed');
            }
            $passwordHash = $hash;
            $passwordEnc = $this->fieldCipher->encrypt($password);
        }

        if ($categoriesRaw === null) {
            $categoriesRaw = [];
        }
        if (!is_array($categoriesRaw)) {
            throw new ApiException(422, 'validation_error', 'categories 必须是字符串数组');
        }
        $categories = [];
        foreach ($categoriesRaw as $category) {
            if (!is_string($category) || trim($category) === '' || strlen($category) > 64) {
                throw new ApiException(422, 'validation_error', 'categories 的元素必须是非空字符串');
            }
            $categories[] = trim($category);
        }
        if (count($categories) > 20) {
            throw new ApiException(422, 'validation_error', 'categories 最多 20 项');
        }

        $registered = $this->exam->registerCandidate(
            $channel,
            $clientChannel,
            $username,
            $email,
            $categories,
        );

        $now = time();
        $sessionId = 'exs_' . bin2hex(random_bytes(16));
        $stmt = $this->pdo->prepare(
            'INSERT INTO exam_session (
                session_id, channel, client_channel, subject, candidate_id, username, email,
                password_hash, password_enc, paper_id, status, created_at, expires_at, updated_at
             ) VALUES (
                :session_id, :channel, :client_channel, :subject, :candidate_id, :username, :email,
                :password_hash, :password_enc, :paper_id, :status, :created_at, :expires_at, :updated_at
             )'
        );
        $stmt->execute([
            ':session_id' => $sessionId,
            ':channel' => $channel,
            ':client_channel' => $clientChannel,
            ':subject' => $subject,
            ':candidate_id' => $registered['candidate_id'],
            ':username' => $username,
            ':email' => $email,
            ':password_hash' => $passwordHash,
            ':password_enc' => $passwordEnc,
            ':paper_id' => $registered['paper_id'],
            ':status' => self::STATUS_REGISTERED,
            ':created_at' => $now,
            ':expires_at' => $now + $this->sessionTtlSeconds,
            ':updated_at' => $now,
        ]);

        return [
            'session_id' => $sessionId,
            'channel' => $channel,
            'status' => self::STATUS_REGISTERED,
        ];
    }

    /**
     * Returns the normalized paper (questions + effective paper id) for presentation.
     *
     * @return array{
     *   paper_id: ?int,
     *   duration_minutes: int,
     *   questions: list<array{id: int, question_html: string, question_text: string, options: array<string, string>}>
     * }
     */
    public function getPaper(string $sessionId, string $clientChannel): array
    {
        $session = $this->loadSession($sessionId, $clientChannel);
        if (in_array($session['status'], [
            self::STATUS_PASSED,
            self::STATUS_FORUM_CREATED,
            self::STATUS_PENDING_ACTIVATION,
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
        ], true)) {
            throw new ApiException(409, 'already_submitted', '测试会话已交卷，不能再次获取试卷');
        }

        $upstream = $this->exam->getPaper((int) $session['candidate_id'], $session['channel'], $session['client_channel']);
        $paper = $this->papers->normalize($upstream);
        $effectivePaperId = $paper['paper_id'] ?? ($session['paper_id'] !== null ? (int) $session['paper_id'] : null);
        if ($paper['paper_id'] !== null && (int) $paper['paper_id'] !== (int) ($session['paper_id'] ?? 0)) {
            $this->updatePaperId($sessionId, $paper['paper_id']);
        }
        $paper['paper_id'] = $effectivePaperId;

        return $paper;
    }

    /**
     * @return array<string, mixed> Response data for the /exam/submit envelope.
     */
    public function submit(string $sessionId, string $clientChannel, mixed $paperIdRaw, mixed $answersRaw): array
    {
        return $this->submitInternal($sessionId, $clientChannel, $paperIdRaw, $answersRaw, false);
    }

    /**
     * Server-rendered WAP frontend variant: same lifecycle, but a passing Matrix attempt
     * returns the plaintext registration token because the browser page itself is the
     * trusted delivery surface (no pre-shared client channel key exists in the browser).
     *
     * @return array<string, mixed>
     */
    public function submitForWeb(string $sessionId, mixed $paperIdRaw, mixed $answersRaw): array
    {
        return $this->submitInternal($sessionId, self::WEB_CLIENT_CHANNEL, $paperIdRaw, $answersRaw, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function submitInternal(string $sessionId, string $clientChannel, mixed $paperIdRaw, mixed $answersRaw, bool $forWeb): array
    {
        $paperId = $this->parsePositivePaperId($paperIdRaw);
        $answers = $this->normalizeAnswers($answersRaw);

        $session = $this->loadSession($sessionId, $clientChannel);
        $status = (string) $session['status'];

        if (in_array($status, [
            self::STATUS_COMPLETED,
            self::STATUS_PENDING_ACTIVATION,
            self::STATUS_FAILED,
        ], true)) {
            throw new ApiException(409, 'already_submitted', '测试会话已交卷');
        }

        // The upstream submission succeeded previously, but Flarum registration/token issuance
        // did not finish. Resume only the forum orchestration; never re-submit to b18-exam.
        $alreadyAtUpstream = in_array($status, [self::STATUS_PASSED, self::STATUS_FORUM_CREATED], true)
            || ((int) ($session['passed'] ?? 0) === 1 && $session['credential'] !== null);
        if ($alreadyAtUpstream) {
            if ($session['channel'] !== 'forum' || (int) ($session['passed'] ?? 0) !== 1 || $session['credential'] === null) {
                throw new ApiException(409, 'already_submitted', '测试会话已交卷');
            }

            return $this->finalizeForumSubmission($session);
        }

        $sessionPaperId = $session['paper_id'] !== null ? (int) $session['paper_id'] : null;
        if ($sessionPaperId === null) {
            throw new ApiException(409, 'no_paper', '尚未获取试卷，请先调用 GET /exam/paper');
        }
        if ($sessionPaperId !== $paperId) {
            throw new ApiException(409, 'stale_paper', 'paper_id 已过期，请重新获取试卷');
        }

        $result = $this->exam->submit(
            (int) $session['candidate_id'],
            $session['channel'],
            $session['client_channel'],
            $paperId,
            $answers,
        );

        $passed = $this->extractPassed($result);
        if (!$passed) {
            $this->markFailed($sessionId);

            return ['passed' => false];
        }

        $credential = $this->extractCredential($result);
        if ($credential === '' && $session['channel'] === 'matrix') {
            throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 未返回 Matrix 注册凭证');
        }
        $credentialType = $this->extractCredentialType($result, $session['channel']);

        // Persist the encrypted credential before any Flarum call so a Flarum failure never
        // causes the upstream submission to be repeated.
        $this->markPassed($sessionId, $this->fieldCipher->encrypt($credential), $credentialType);
        $session = $this->findSession($sessionId) ?? $session;

        if ($session['channel'] === 'matrix') {
            if ($forWeb) {
                $this->markCompleted($sessionId);

                return [
                    'passed' => true,
                    'credential_type' => 'matrix_registration_token',
                    'registration_token' => $credential,
                ];
            }

            // Matrix credential is encrypted with the pre-shared channel key so the client
            // can decrypt it and complete registration on its own homeserver.
            $credentialEnc = $this->channelKeyRing->sealForClient((string) $session['client_channel'], $credential);
            $this->markCompleted($sessionId);

            return [
                'passed' => true,
                'credential_type' => 'matrix_registration_token',
                'credential_enc' => $credentialEnc,
            ];
        }

        return $this->finalizeForumSubmission($session);
    }

    /**
     * @return array<string, mixed> Response data for the /exam/status envelope.
     */
    public function status(string $sessionId, string $clientChannel): array
    {
        $session = $this->loadSession($sessionId, $clientChannel);
        $upstream = $this->exam->getStatus((int) $session['candidate_id'], $session['channel'], $session['client_channel']);
        $data = $this->stripSensitiveFields($upstream);
        $data['session_id'] = $sessionId;
        $data['channel'] = $session['channel'];
        $data['local_status'] = $session['status'];
        if (!isset($data['status']) || !is_string($data['status'])) {
            $data['status'] = $session['status'];
        }
        if (!array_key_exists('passed', $data) && $session['passed'] !== null) {
            $data['passed'] = (bool) $session['passed'];
        }

        return $data;
    }

    /**
     * @return array<string, mixed> Response data for the /exam/forum-status envelope.
     */
    public function forumStatus(string $sessionId, string $clientChannel): array
    {
        $session = $this->loadSession($sessionId, $clientChannel);
        if ($session['channel'] !== 'forum') {
            throw new ApiException(409, 'channel_mismatch', '该测试会话不是 forum 通道');
        }
        $forumUserId = $session['forum_user_id'] !== null ? (int) $session['forum_user_id'] : null;
        if ($forumUserId === null) {
            throw new ApiException(409, 'forum_not_registered', '尚未完成论坛注册');
        }

        $user = $this->flarum->getUser($forumUserId);
        if ($user->isActivated === true) {
            $this->updateForumStatus($sessionId, 'activated', self::STATUS_COMPLETED);
            $this->clearPassword($sessionId);

            return [
                'session_id' => $sessionId,
                'forum_user_id' => $forumUserId,
                'forum_status' => 'activated',
                'is_activated' => true,
            ];
        }
        if ($user->isActivated === false) {
            $newStatus = in_array($session['status'], [self::STATUS_COMPLETED, self::STATUS_PENDING_ACTIVATION], true)
                ? $session['status']
                : self::STATUS_PENDING_ACTIVATION;
            $this->updateForumStatus($sessionId, 'pending_email_activation', $newStatus);

            return [
                'session_id' => $sessionId,
                'forum_user_id' => $forumUserId,
                'forum_status' => 'pending_email_activation',
                'is_activated' => false,
                'message' => '请查收邮箱并完成激活，激活后可使用同一账号登录论坛。',
            ];
        }

        return [
            'session_id' => $sessionId,
            'forum_user_id' => $forumUserId,
            'forum_status' => $session['forum_status'] ?? 'unknown',
            'is_activated' => null,
        ];
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function finalizeForumSubmission(array $session): array
    {
        $sessionId = (string) $session['session_id'];
        $credentialPlain = '';
        if (is_string($session['credential']) && $session['credential'] !== '') {
            try {
                $credentialPlain = $this->fieldCipher->decrypt($session['credential']);
            } catch (CryptoException $e) {
                throw new ApiException(500, 'credential_decryption_failed', '无法解密暂存的注册凭证', [], $e);
            }
        }

        $password = null;
        if (is_string($session['password_enc']) && $session['password_enc'] !== '') {
            try {
                $password = $this->fieldCipher->decrypt($session['password_enc']);
            } catch (CryptoException $e) {
                throw new ApiException(500, 'credential_decryption_failed', '无法解密暂存的注册密码', [], $e);
            }
        }

        if ($session['forum_user_id'] === null) {
            if ($password === null) {
                throw new ApiException(409, 'password_unavailable', '缺少注册密码，请重新登记');
            }
            if (!is_string($session['email']) || $session['email'] === '') {
                throw new ApiException(409, 'email_required', '缺少论坛注册邮箱');
            }
            $created = $this->flarum->createUser(
                (string) $session['username'],
                $session['email'],
                $password,
                $credentialPlain,
            );
            $this->markForumCreated($sessionId, $created->id);
            $session['forum_user_id'] = $created->id;
            $session['status'] = self::STATUS_FORUM_CREATED;
        }

        $forumUserId = (int) $session['forum_user_id'];

        if ($password === null) {
            // Defensive path: account exists but the encrypted password was already cleared.
            $user = $this->flarum->getUser($forumUserId);
            if ($user->isActivated !== true) {
                $this->markPendingActivation($sessionId, $forumUserId);

                return [
                    'passed' => true,
                    'forum_user_id' => $forumUserId,
                    'forum_status' => 'pending_email_activation',
                    'message' => '请查收邮箱并完成激活，激活后可使用同一账号登录论坛。',
                ];
            }
            throw new ApiException(409, 'password_unavailable', '账号已激活，请直接在论坛登录或使用忘记密码功能');
        }

        $outcome = $this->flarum->loginOrPending($forumUserId, (string) $session['username'], $password);

        if ($outcome->isPendingActivation()) {
            $this->markPendingActivation($sessionId, $forumUserId);
            $this->clearPassword($sessionId);

            return [
                'passed' => true,
                'forum_user_id' => $forumUserId,
                'forum_status' => 'pending_email_activation',
                'message' => '请查收邮箱并完成激活，激活后可使用同一账号登录论坛。',
            ];
        }

        $this->markCompleted($sessionId, $forumUserId);
        $this->clearPassword($sessionId);

        return [
            'passed' => true,
            'forum_user_id' => $forumUserId,
            'login_token' => $outcome->loginToken,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSession(string $sessionId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM exam_session WHERE session_id = :session_id');
        $stmt->execute([':session_id' => $sessionId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * A fresh handshake issues a new anonymous subject, so the session is bound to the
     * unguessable session_id capability plus the client channel (platform) key type,
     * not to a single JWT lifetime. This lets clients silently re-handshake mid-exam.
     *
     * @return array<string, mixed>
     */
    private function loadSession(string $sessionId, string $clientChannel): array
    {
        $session = $this->findSession($sessionId);
        if ($session === null || !hash_equals((string) $session['client_channel'], $clientChannel)) {
            // Do not reveal whether a session id exists for another channel.
            throw new ApiException(404, 'session_not_found', '测试会话不存在');
        }
        if ((int) $session['expires_at'] < time()) {
            throw new ApiException(410, 'session_expired', '测试会话已过期，请重新登记');
        }

        return $session;
    }

    private function updatePaperId(string $sessionId, int $paperId): void
    {
        $stmt = $this->pdo->prepare('UPDATE exam_session SET paper_id = :paper_id, updated_at = :now WHERE session_id = :session_id');
        $stmt->execute([':paper_id' => $paperId, ':now' => time(), ':session_id' => $sessionId]);
    }

    private function markPassed(string $sessionId, string $credentialEncrypted, string $credentialType): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE exam_session
             SET status = :status, passed = 1, credential = :credential, credential_type = :credential_type, updated_at = :now
             WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':status' => self::STATUS_PASSED,
            ':credential' => $credentialEncrypted,
            ':credential_type' => $credentialType,
            ':now' => time(),
            ':session_id' => $sessionId,
        ]);
    }

    private function markFailed(string $sessionId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE exam_session SET status = :status, passed = 0, updated_at = :now WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':status' => self::STATUS_FAILED,
            ':now' => time(),
            ':session_id' => $sessionId,
        ]);
    }

    private function markForumCreated(string $sessionId, int $forumUserId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE exam_session
             SET status = :status, forum_user_id = :forum_user_id, forum_status = :forum_status, updated_at = :now
             WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':status' => self::STATUS_FORUM_CREATED,
            ':forum_user_id' => $forumUserId,
            ':forum_status' => 'created',
            ':now' => time(),
            ':session_id' => $sessionId,
        ]);
    }

    private function markPendingActivation(string $sessionId, int $forumUserId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE exam_session
             SET status = :status, forum_user_id = :forum_user_id, forum_status = :forum_status, updated_at = :now
             WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':status' => self::STATUS_PENDING_ACTIVATION,
            ':forum_user_id' => $forumUserId,
            ':forum_status' => 'pending_email_activation',
            ':now' => time(),
            ':session_id' => $sessionId,
        ]);
    }

    private function markCompleted(string $sessionId, ?int $forumUserId = null): void
    {
        if ($forumUserId !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE exam_session
                 SET status = :status, forum_user_id = :forum_user_id, forum_status = :forum_status, updated_at = :now
                 WHERE session_id = :session_id'
            );
            $stmt->execute([
                ':status' => self::STATUS_COMPLETED,
                ':forum_user_id' => $forumUserId,
                ':forum_status' => 'completed',
                ':now' => time(),
                ':session_id' => $sessionId,
            ]);

            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE exam_session SET status = :status, updated_at = :now WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':status' => self::STATUS_COMPLETED,
            ':now' => time(),
            ':session_id' => $sessionId,
        ]);
    }

    private function updateForumStatus(string $sessionId, string $forumStatus, ?string $status = null): void
    {
        if ($status !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE exam_session SET forum_status = :forum_status, status = :status, updated_at = :now WHERE session_id = :session_id'
            );
            $stmt->execute([
                ':forum_status' => $forumStatus,
                ':status' => $status,
                ':now' => time(),
                ':session_id' => $sessionId,
            ]);

            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE exam_session SET forum_status = :forum_status, updated_at = :now WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':forum_status' => $forumStatus,
            ':now' => time(),
            ':session_id' => $sessionId,
        ]);
    }

    private function clearPassword(string $sessionId): void
    {
        $stmt = $this->pdo->prepare('UPDATE exam_session SET password_enc = NULL, updated_at = :now WHERE session_id = :session_id');
        $stmt->execute([':now' => time(), ':session_id' => $sessionId]);
    }

    private function parsePositivePaperId(mixed $raw): int
    {
        if (is_int($raw)) {
            $paperId = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', $raw)) {
            $paperId = (int) $raw;
        } elseif ($raw === null) {
            throw new ApiException(422, 'validation_error', 'paper_id 必须是正整数');
        } else {
            throw new ApiException(422, 'validation_error', '字段 paper_id 必须是整数');
        }

        if ($paperId <= 0) {
            throw new ApiException(422, 'validation_error', 'paper_id 必须是正整数');
        }

        return $paperId;
    }

    /**
     * @return array<string, list<string>>
     */
    private function normalizeAnswers(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            throw new ApiException(422, 'validation_error', 'answers 必须是非空对象');
        }

        $answers = [];
        foreach ($raw as $questionId => $selected) {
            $key = trim((string) $questionId);
            if ($key === '' || strlen($key) > 32) {
                throw new ApiException(422, 'validation_error', 'answers 的题号无效');
            }
            if (is_string($selected)) {
                $selected = [$selected];
            }
            if (!is_array($selected)) {
                throw new ApiException(422, 'validation_error', 'answers 的每个值必须是选项数组');
            }
            $values = [];
            foreach ($selected as $value) {
                if (!is_string($value) || strlen($value) > 32) {
                    throw new ApiException(422, 'validation_error', '答案选项必须是字符串');
                }
                $values[] = $value;
            }
            $answers[$key] = array_values(array_unique($values));
        }

        return $answers;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function extractPassed(array $result): bool
    {
        if (array_key_exists('passed', $result)) {
            $parsed = filter_var($result['passed'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 返回的 passed 字段无效');
            }

            return $parsed;
        }
        if (($result['status'] ?? null) === 'passed') {
            return true;
        }
        if (($result['status'] ?? null) === 'failed') {
            return false;
        }

        throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 未返回判卷结果');
    }

    /**
     * @param array<string, mixed> $result
     */
    private function extractCredential(array $result): string
    {
        foreach (['credential', 'invitation_code', 'registration_token'] as $key) {
            if (!array_key_exists($key, $result) || $result[$key] === null) {
                continue;
            }
            if (!is_string($result[$key])) {
                throw new UpstreamException(502, 'upstream_invalid_response', 'b18-exam 返回的注册凭证格式无效');
            }

            return $result[$key];
        }

        return '';
    }

    /**
     * @param array<string, mixed> $result
     */
    private function extractCredentialType(array $result, string $channel): string
    {
        $type = $result['credential_type'] ?? null;
        if (is_string($type) && preg_match('/^[a-z0-9_]{1,64}$/', $type)) {
            return $type;
        }
        if (isset($result['registration_token'])) {
            return 'registration_token';
        }
        if (isset($result['invitation_code'])) {
            return 'invitation_code';
        }

        return $channel === 'matrix' ? 'matrix_registration_token' : 'invitation_code';
    }

    /**
     * Remove candidate ids and any credential/answer fields from a forwarded upstream payload.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function stripSensitiveFields(array $data): array
    {
        $blocked = [
            'candidate_id', 'candidateId', 'id', 'credential', 'invitation_code', 'registration_token',
            'credential_enc', 'credential_type', 'answers', 'password', 'password_hash', 'password_enc',
        ];
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, $blocked, true)) {
                continue;
            }
            $out[$key] = is_array($value) ? $this->stripSensitiveFields($value) : $value;
        }

        return $out;
    }
}
