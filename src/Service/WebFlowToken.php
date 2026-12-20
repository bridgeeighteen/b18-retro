<?php

declare(strict_types=1);

namespace B18Retro\Service;

/**
 * Stateless CSRF / flow tokens for the no-JavaScript WAP exam forms.
 *
 * Forms carry the token in hidden fields (and paper/status links in the query string),
 * so old browsers do not need cookies, JavaScript or PHP sessions.
 */
final class WebFlowToken
{
    private const REGISTRATION_WINDOW_SECONDS = 14400; // 4 hours to finish reading/submitting the form.
    private readonly string $key;

    public function __construct(string $baseSecret)
    {
        $this->key = hash('sha256', 'b18-retro/web-flow|' . $baseSecret, true);
    }

    /**
     * @return array{ts: string, token: string}
     */
    public function registrationForm(?int $now = null): array
    {
        return $this->timedForm('web-exam/register', $now);
    }

    public function verifyRegistration(string $ts, string $token, ?int $now = null): bool
    {
        return $this->verifyTimedForm('web-exam/register', $ts, $token, $now);
    }

    /**
     * @return array{ts: string, token: string}
     */
    public function timedForm(string $scope, ?int $now = null): array
    {
        $ts = (string) ($now ?? time());

        return [
            'ts' => $ts,
            'token' => $this->timedToken($scope, $ts),
        ];
    }

    public function verifyTimedForm(string $scope, string $ts, string $token, ?int $now = null): bool
    {
        if ($ts === '' || $token === '' || preg_match('/^\d+$/', $ts) !== 1) {
            return false;
        }
        $now ??= time();
        $issuedAt = (int) $ts;
        if ($issuedAt > $now + 300 || ($now - $issuedAt) > self::REGISTRATION_WINDOW_SECONDS) {
            return false;
        }

        return hash_equals($this->timedToken($scope, $ts), $token);
    }

    public function forumSessionToken(string $sessionKey): string
    {
        return hash_hmac('sha256', 'b18-retro/forum/csrf|' . $sessionKey, $this->key);
    }

    public function verifyForumSessionToken(string $sessionKey, string $token): bool
    {
        if ($sessionKey === '' || $token === '') {
            return false;
        }

        return hash_equals($this->forumSessionToken($sessionKey), $token);
    }

    public function sessionToken(string $sessionId): string
    {
        return hash_hmac('sha256', 'b18-retro/web-exam/session|' . $sessionId, $this->key);
    }

    public function verifySession(string $sessionId, string $token): bool
    {
        if ($sessionId === '' || $token === '') {
            return false;
        }

        return hash_equals($this->sessionToken($sessionId), $token);
    }

    private function timedToken(string $scope, string $ts): string
    {
        return hash_hmac('sha256', 'b18-retro/' . $scope . '|' . $ts, $this->key);
    }
}
