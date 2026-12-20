<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/FakeHttpClient.php';

use B18Retro\App;
use B18Retro\Service\FieldCipher;
use B18Retro\Support\HttpTransportException;
use Firebase\JWT\JWT;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

final class Harness
{
    public \Slim\App $app;
    public FakeHttpClient $http;
    public string $dbPath;
    public string $secret;
    public string $fieldKey;
    /** @var array<string, string> */
    public array $channelKeysRaw;
    /** @var array<string, string> */
    public array $channelKeysB64;

    /**
     * @param array<string, mixed> $overrides
     */
    public function __construct(array $overrides = [], ?FakeHttpClient $http = null)
    {
        $this->http = $http ?? new FakeHttpClient();
        $this->dbPath = sys_get_temp_dir() . '/b18-retro-test-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->secret = str_repeat('j', 40);
        $this->fieldKey = base64_encode(random_bytes(32));
        $this->channelKeysRaw = [
            'nds' => random_bytes(32),
            'java' => random_bytes(32),
            's60' => random_bytes(32),
        ];
        $this->channelKeysB64 = array_map('base64_encode', $this->channelKeysRaw);

        $config = [
            'db' => ['path' => $this->dbPath],
            'session' => ['ttl' => 7200],
            'jwt' => ['secret' => $this->secret, 'ttl' => 1800],
            'crypto' => ['field_key' => $this->fieldKey],
            'channel_keys' => $this->channelKeysB64,
            'exam' => [
                'base_url' => 'https://exam.test',
                'api_key' => 'exam-key',
                'timeout' => 10,
            ],
            'flarum' => [
                'base_url' => 'https://forum.test',
                'api_key' => 'flarum-key',
                'admin_user_id' => '1',
                'timeout' => 10,
                'invite_mode' => 'attribute',
                'invite_field' => 'fof-doorkey',
                'cache_ttl' => 900,
            ],
            'rate_limit' => [
                'handshake' => 1000,
                'exam' => 1000,
                'wap' => 1000,
                'window' => 60,
            ],
        ];
        $config = array_replace_recursive($config, $overrides);
        $this->app = App::create($config, null, $this->http);
    }

    public function __destruct()
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->dbPath . $suffix);
        }
    }

    public function pdo(): PDO
    {
        return new PDO('sqlite:' . $this->dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function sessionRow(string $sessionId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM exam_session WHERE session_id = :id');
        $stmt->execute([':id' => $sessionId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     */
    public function send(string $method, string $path, ?array $json = null, array $headers = [], array $server = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server + ['REMOTE_ADDR' => '127.0.0.1']);
        if ($json !== null) {
            $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream($body === false ? '{}' : $body));
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app->handle($request);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $server
     * @param array<string, string> $headers
     */
    public function sendForm(string $method, string $path, array $fields = [], array $server = [], array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server + ['REMOTE_ADDR' => '127.0.0.1']);
        $request = $request
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Symbian; Nokia N8)')
            ->withBody((new StreamFactory())->createStream(http_build_query($fields)));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app->handle($request);
    }

    /**
     * @return array{token: string, expires_in: int, server_time: int}
     */
    public function handshake(string $channel = 'nds', string $nonce = '0123456789abcdef'): array
    {
        $cipher = new FieldCipher($this->channelKeysRaw[$channel]);
        $response = $this->send('POST', '/api/wap/v1/auth/handshake', [
            'channel' => $channel,
            'client_nonce_enc' => $cipher->encrypt($nonce),
        ]);
        $body = decode_json($response);
        assert_same(200, $response->getStatusCode(), 'handshake status');
        assert_true(($body['ok'] ?? false) === true, 'handshake ok');
        assert_true(is_string($body['data']['token'] ?? null), 'handshake token string');
        assert_same(1800, $body['data']['expires_in'] ?? null, 'handshake expires_in');
        assert_true(is_int($body['data']['server_time'] ?? null), 'handshake server_time');

        return $body['data'];
    }

    public function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }
}

$GLOBALS['tests'] = [];

function test(string $name, callable $fn): void
{
    $GLOBALS['tests'][] = [$name, $fn];
}

function fail_test(string $message): never
{
    throw new RuntimeException($message);
}

function assert_true(bool $condition, string $message = ''): void
{
    if (!$condition) {
        fail_test($message !== '' ? $message : 'Expected true');
    }
}

function assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        fail_test(($message !== '' ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        fail_test(($message !== '' ? $message . ': ' : '') . "missing '{$needle}' in " . substr($haystack, 0, 500));
    }
}

function assert_not_contains(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        fail_test(($message !== '' ? $message . ': ' : '') . "unexpected '{$needle}' present");
    }
}

function assert_array_has_key(string $key, array $array, string $message = ''): void
{
    if (!array_key_exists($key, $array)) {
        fail_test(($message !== '' ? $message . ': ' : '') . "missing key '{$key}'");
    }
}

function assert_array_not_has_key(string $key, array $array, string $message = ''): void
{
    if (array_key_exists($key, $array)) {
        fail_test(($message !== '' ? $message . ': ' : '') . "unexpected key '{$key}'");
    }
}

/**
 * @return array<string, mixed>
 */
function decode_json(ResponseInterface $response): array
{
    $raw = (string) $response->getBody();
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        fail_test('Response is not JSON: ' . substr($raw, 0, 500));
    }

    return $decoded;
}

/**
 * @return array<string, mixed>
 */
function assert_error_envelope(ResponseInterface $response, int $status, string $code): array
{
    assert_same($status, $response->getStatusCode(), "error status for {$code}");
    assert_contains('application/json', $response->getHeaderLine('Content-Type'), 'error content type');
    $body = decode_json($response);
    assert_same(false, $body['ok'] ?? null, 'error ok=false');
    assert_same($code, $body['data']['error']['code'] ?? null, 'error code');
    assert_true(is_string($body['data']['error']['message'] ?? null), 'error message');

    return $body;
}

/**
 * @return array<string, string>
 */
function hidden_fields(string $html): array
{
    $fields = [];
    if (preg_match_all('/<input\b[^>]*type="hidden"[^>]*>/i', $html, $tags) > 0) {
        foreach ($tags[0] as $tag) {
            if (preg_match('/name="([^"]+)"/', $tag, $name) === 1 && preg_match('/value="([^"]*)"/', $tag, $value) === 1) {
                $fields[$name[1]] = html_entity_decode($value[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
    }

    return $fields;
}

/**
 * @return array<string, mixed>
 */
function jwt_payload(string $token): array
{
    $parts = explode('.', $token);
    assert_same(3, count($parts), 'JWT segments');
    $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
    $decoded = json_decode((string) $payload, true);
    assert_true(is_array($decoded), 'JWT payload JSON');

    return $decoded;
}

/**
 * @return array{count: int, questions: list<array{id: int, stem: string, options: array<string, string>}>}
 */
function parse_paper_binary(string $bin): array
{
    $offset = 0;
    $read = static function (int $bytes) use (&$offset, $bin): string {
        $chunk = substr($bin, $offset, $bytes);
        if (strlen($chunk) !== $bytes) {
            fail_test('Binary paper truncated at offset ' . $offset);
        }
        $offset += $bytes;

        return $chunk;
    };
    $u16 = static function () use ($read): int {
        return unpack('v', $read(2))[1];
    };
    $u32 = static function () use ($read): int {
        return unpack('V', $read(4))[1];
    };
    $u8 = static function () use ($read): int {
        return unpack('C', $read(1))[1];
    };

    $count = $u16();
    $questions = [];
    for ($i = 0; $i < $count; $i++) {
        $id = $u32();
        $stem = $read($u16());
        $optionCount = $u8();
        $options = [];
        for ($j = 0; $j < $optionCount; $j++) {
            $key = $read($u8());
            $text = $read($u16());
            $options[$key] = $text;
        }
        $questions[] = ['id' => $id, 'stem' => $stem, 'options' => $options];
    }
    assert_same(strlen($bin), $offset, 'binary paper fully consumed');

    return ['count' => $count, 'questions' => $questions];
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

test('health, security headers and routing errors use the unified envelope', function (): void {
    $h = new Harness();
    $res = $h->send('GET', '/api/wap/v1/health');
    assert_same(200, $res->getStatusCode(), 'health status');
    $body = decode_json($res);
    assert_same(true, $body['ok'] ?? null, 'health ok');
    assert_same('ok', $body['data']['status'] ?? null, 'health status field');
    assert_same('b18-retro', $body['data']['service'] ?? null, 'health service');
    assert_same("default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'", $res->getHeaderLine('Content-Security-Policy'), 'CSP');
    assert_same('no-store', $res->getHeaderLine('Cache-Control'), 'cache-control');
    assert_same('nosniff', $res->getHeaderLine('X-Content-Type-Options'), 'nosniff');

    $notFound = $h->send('GET', '/api/wap/v1/does-not-exist');
    assert_error_envelope($notFound, 404, 'not_found');
    assert_same("default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'", $notFound->getHeaderLine('Content-Security-Policy'), 'CSP on errors');

    $method = $h->send('POST', '/api/wap/v1/health', []);
    assert_error_envelope($method, 405, 'method_not_allowed');
});

test('handshake validates nonce, issues minimal JWT and does not reveal secrets', function (): void {
    $h = new Harness();
    $data = $h->handshake('nds', 'nonce-abcdef-123456');
    $payload = jwt_payload($data['token']);
    assert_same('nds', $payload['ch'] ?? null, 'JWT ch');
    assert_true(is_string($payload['sub'] ?? null) && str_starts_with($payload['sub'], 'dev_'), 'JWT sub is device id');
    assert_true(is_string($payload['jti'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $payload['jti']) === 1, 'JWT jti format');
    assert_same(1800, ($payload['exp'] ?? 0) - ($payload['iat'] ?? 0), 'JWT TTL');
    assert_true(array_key_exists('sid', $payload) && $payload['sid'] === null, 'JWT sid null before registration');
    assert_same('HS256', json_decode(base64_decode(strtr(explode('.', $data['token'])[0], '-_', '+/'), true), true)['alg'] ?? null, 'JWT alg');

    $bad = $h->send('POST', '/api/wap/v1/auth/handshake', [
        'channel' => 'nds',
        'client_nonce_enc' => 'not-valid-ciphertext',
    ]);
    assert_error_envelope($bad, 400, 'handshake_failed');

    $unknown = $h->send('POST', '/api/wap/v1/auth/handshake', [
        'channel' => 'dreamcast',
        'client_nonce_enc' => 'AAAA',
    ]);
    assert_error_envelope($unknown, 422, 'unknown_channel');

    $invalidJson = $h->send('POST', '/api/wap/v1/auth/handshake', null, ['Content-Type' => 'application/json']);
    assert_error_envelope($invalidJson, 400, 'invalid_json');
});

test('forum flow: register, replay guard, paper JSON, ownership, submit and Flarum login token', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(201, ['candidate_id' => 7, 'paper_id' => 5]));
    $h->http->on('GET /api/v1/candidates/7/paper', FakeHttpClient::json(200, [
        'paper_id' => 5,
        'duration_minutes' => 20,
        'questions' => [
            [
                'id' => 1,
                'question' => "请选择 **正确** 项\n\n<script>alert(1)</script>",
                'options' => ['A' => '甲', 'B' => '乙'],
                'answer' => ['A'],
                'explanation' => 'TOP-SECRET-EXPLANATION',
            ],
            [
                'id' => 2,
                'question' => '第二题 [x](javascript:alert(1))',
                'choices' => [['key' => 'A', 'text' => '苹果'], ['key' => 'B', 'text' => '香蕉']],
                'correct_answer' => ['B'],
            ],
        ],
    ]));
    $h->http->on('POST /api/users', function (string $method, string $url, array $headers, ?string $body): \B18Retro\Support\HttpResponse {
        return FakeHttpClient::json(201, ['data' => ['id' => '42', 'type' => 'users', 'attributes' => ['username' => 'zhangsan', 'isActivated' => true]]]);
    });
    $h->http->on('GET /api/users/42', FakeHttpClient::json(200, ['data' => ['id' => '42', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $h->http->on('POST /api/token', function (string $method, string $url, array $headers, ?string $body): \B18Retro\Support\HttpResponse {
        $json = json_decode((string) $body, true);
        if (($json['password'] ?? null) !== 's3cret-pass' || ($json['identification'] ?? null) !== 'zhangsan') {
            return FakeHttpClient::json(401, ['errors' => [['detail' => 'bad credentials']]]);
        }

        return FakeHttpClient::json(200, ['token' => 'flarum-login-token-xyz', 'userId' => '42']);
    });
    $h->http->on('POST /api/v1/candidates/7/submissions', FakeHttpClient::json(200, [
        'passed' => true,
        'credential' => 'INVITE-CODE-001',
        'credential_type' => 'invitation_code',
    ]));
    $h->http->on('GET /api/v1/candidates/7', FakeHttpClient::json(200, [
        'candidate_id' => 7,
        'status' => 'passed',
        'passed' => true,
        'credential' => 'SHOULD-NOT-LEAK',
        'answers' => ['1' => ['A']],
    ]));

    // Register
    $t1 = $h->handshake()['token'];
    $reg = $h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'forum',
        'username' => 'zhangsan',
        'email' => 'zhangsan@example.com',
        'password' => 's3cret-pass',
        'categories' => ['IT', 'ACGN'],
    ], $h->bearer($t1));
    assert_same(200, $reg->getStatusCode(), 'register status');
    $regBody = decode_json($reg);
    assert_same(true, $regBody['ok'] ?? null, 'register ok');
    $sid = $regBody['data']['session_id'] ?? '';
    assert_true(is_string($sid) && preg_match('/^exs_[a-f0-9]{32}$/', $sid) === 1, 'session id format');
    assert_same('forum', $regBody['data']['channel'] ?? null, 'register channel');
    assert_same('registered', $regBody['data']['status'] ?? null, 'register status field');
    assert_not_contains('candidate_id', (string) $reg->getBody(), 'register must not expose candidate_id');
    assert_not_contains('"7"', (string) $reg->getBody(), 'register must not expose candidate id value');

    $row = $h->sessionRow($sid);
    assert_true($row !== null, 'session row exists');
    assert_same(7, (int) $row['candidate_id'], 'stored candidate id');
    assert_true(str_starts_with((string) $row['subject'], 'dev_'), 'subject stored');
    assert_true(str_starts_with((string) $row['password_hash'], '$argon2id$'), 'password stored as argon2id hash');
    assert_not_contains('s3cret-pass', (string) $row['password_hash'], 'hash is not plaintext');
    assert_true(is_string($row['password_enc']) && $row['password_enc'] !== '', 'password_enc stored');
    assert_not_contains('s3cret-pass', (string) $row['password_enc'], 'password_enc is encrypted');
    assert_same('s3cret-pass', (new FieldCipher(FieldCipher::decodeBase64Key($h->fieldKey)))->decrypt($row['password_enc']), 'password_enc decrypts');

    $upstreamReg = $h->http->lastRequest('POST', '/api/v1/candidates');
    assert_true($upstreamReg !== null, 'b18 register called');
    $upstreamRegBody = json_decode((string) $upstreamReg['body'], true);
    assert_same('forum', $upstreamRegBody['channel'] ?? null, 'b18 channel');
    assert_same('zhangsan', $upstreamRegBody['username'] ?? null, 'b18 username');
    assert_same('zhangsan@example.com', $upstreamRegBody['email'] ?? null, 'b18 email');
    assert_same(['IT', 'ACGN'], $upstreamRegBody['categories'] ?? null, 'b18 categories');
    assert_array_not_has_key('password', $upstreamRegBody, 'password not forwarded to b18-exam');
    assert_same('Bearer exam-key', $upstreamReg['headers']['Authorization'] ?? null, 'b18 auth header');
    assert_contains('b18-retro/', (string) ($upstreamReg['headers']['User-Agent'] ?? ''), 'b18 UA');
    assert_contains('(channel=nds)', (string) ($upstreamReg['headers']['User-Agent'] ?? ''), 'b18 UA channel');
    assert_same(10, $upstreamReg['timeout'], 'b18 timeout');

    // Replay: the same JWT must fail and must not reach the upstream.
    $replay = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t1));
    assert_error_envelope($replay, 409, 'replay_detected');

    // Paper JSON
    $t2 = $h->handshake()['token'];
    $paper = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));
    assert_same(200, $paper->getStatusCode(), 'paper status');
    $paperBody = decode_json($paper);
    $pdata = $paperBody['data'];
    assert_same($sid, $pdata['session_id'] ?? null, 'paper session id');
    assert_same(5, $pdata['paper_id'] ?? null, 'paper id');
    assert_same(20, $pdata['duration_minutes'] ?? null, 'duration');
    assert_same(2, count($pdata['questions'] ?? []), 'question count');
    $q1 = $pdata['questions'][0];
    $q2 = $pdata['questions'][1];
    assert_contains('<strong>正确</strong>', $q1['question_html'], 'markdown bold');
    assert_contains('&lt;script&gt;', $q1['question_html'], 'raw html escaped');
    assert_not_contains('<script>', $q1['question_html'], 'no script tag');
    assert_not_contains('TOP-SECRET-EXPLANATION', (string) $paper->getBody(), 'explanation stripped');
    assert_contains('javascript%3A', $q2['question_html'], 'javascript URL sanitized');
    assert_not_contains('href="javascript:', $q2['question_html'], 'javascript href absent');
    assert_same(['A' => '甲', 'B' => '乙'], $q1['options'], 'question 1 options');
    assert_same(['A' => '苹果', 'B' => '香蕉'], $q2['options'], 'question 2 options');
    foreach (['answer', 'correct_answer', 'explanation', 'correct'] as $forbidden) {
        assert_array_not_has_key($forbidden, $q1, 'stripped field ' . $forbidden);
        assert_array_not_has_key($forbidden, $q2, 'stripped field ' . $forbidden);
    }
    assert_not_contains('candidate_id', (string) $paper->getBody(), 'paper must not expose candidate_id');
    $paperReq = $h->http->lastRequest('GET', '/api/v1/candidates/7/paper');
    assert_contains('channel=forum', (string) ($paperReq['query'] ?? ''), 'paper upstream channel query');

    // Channel binding: a token from another client channel cannot read the session,
    // while a fresh handshake on the same channel can (tokens are single-use).
    $otherToken = $h->handshake('java')['token'];
    $foreign = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($otherToken));
    assert_error_envelope($foreign, 404, 'session_not_found');

    // Local stale paper check (no upstream call).
    $beforeSubmitCalls = $h->http->count('POST', '/api/v1/candidates/7/submissions');
    $tStale = $h->handshake()['token'];
    $stale = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 999,
        'answers' => ['1' => ['A']],
    ], $h->bearer($tStale));
    assert_error_envelope($stale, 409, 'stale_paper');
    assert_same($beforeSubmitCalls, $h->http->count('POST', '/api/v1/candidates/7/submissions'), 'stale paper not sent upstream');

    // Submit forum
    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 5,
        'answers' => ['1' => ['A'], '2' => ['B']],
    ], $h->bearer($t3));
    assert_same(200, $submit->getStatusCode(), 'submit status: ' . (string) $submit->getBody());
    $submitBody = decode_json($submit);
    assert_same(true, $submitBody['data']['passed'] ?? null, 'submit passed');
    assert_same(42, $submitBody['data']['forum_user_id'] ?? null, 'forum user id');
    assert_same('flarum-login-token-xyz', $submitBody['data']['login_token'] ?? null, 'login token');
    assert_not_contains('INVITE-CODE-001', (string) $submit->getBody(), 'invitation code never returned for forum');
    assert_array_not_has_key('credential', $submitBody['data'], 'no credential field in forum response');

    $upSub = $h->http->lastRequest('POST', '/api/v1/candidates/7/submissions');
    assert_true($upSub !== null, 'b18 submit called');
    $upSubBody = json_decode((string) $upSub['body'], true);
    assert_same(5, $upSubBody['paper_id'] ?? null, 'upstream paper_id');
    assert_same(['1' => ['A'], '2' => ['B']], $upSubBody['answers'] ?? null, 'upstream answers');
    assert_contains('"answers":{', (string) $upSub['body'], 'answers encoded as JSON object');
    assert_contains('(channel=nds)', (string) ($upSub['headers']['User-Agent'] ?? ''), 'submit UA');

    $flarumCreate = $h->http->lastRequest('POST', '/api/users');
    assert_true($flarumCreate !== null, 'Flarum create called');
    assert_same('Token flarum-key; userId=1', $flarumCreate['headers']['Authorization'] ?? null, 'Flarum API key header');
    assert_same('application/json', $flarumCreate['headers']['Content-Type'] ?? null, 'Flarum content type');
    assert_array_not_has_key('X-CSRF-Token', $flarumCreate['headers'], 'no CSRF token needed with API key');
    $flarumBody = json_decode((string) $flarumCreate['body'], true);
    $attrs = $flarumBody['data']['attributes'] ?? [];
    assert_same('zhangsan', $attrs['username'] ?? null, 'Flarum username');
    assert_same('zhangsan@example.com', $attrs['email'] ?? null, 'Flarum email');
    assert_same('s3cret-pass', $attrs['password'] ?? null, 'Flarum receives user password');
    assert_same('INVITE-CODE-001', $attrs['fof-doorkey'] ?? null, 'FoF Doorman invite field');
    assert_array_not_has_key('fof-doorkey', $flarumBody['data']['relationships'] ?? [], 'no guessed relationship');
    $tokenReq = $h->http->lastRequest('POST', '/api/token');
    assert_true($tokenReq !== null, 'Flarum token called');
    assert_array_not_has_key('Authorization', $tokenReq['headers'], 'token endpoint is public');

    $completed = $h->sessionRow($sid);
    assert_same('completed', $completed['status'], 'session completed');
    assert_same(42, (int) $completed['forum_user_id'], 'stored forum user id');
    assert_same(1, (int) $completed['passed'], 'stored passed');
    assert_same(null, $completed['password_enc'], 'password_enc cleared');
    assert_not_contains('INVITE-CODE-001', (string) $completed['credential'], 'stored credential is encrypted');

    // Resubmission must not call b18-exam again.
    $t4 = $h->handshake()['token'];
    $again = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 5,
        'answers' => ['1' => ['A']],
    ], $h->bearer($t4));
    assert_error_envelope($again, 409, 'already_submitted');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/7/submissions'), 'b18 submit is never repeated');

    // Status forwards sanitized upstream data; accepts legacy query token.
    $t5 = $h->handshake()['token'];
    $status = $h->send('GET', '/api/wap/v1/exam/status?session_id=' . $sid . '&X-B18-Token=' . rawurlencode($t5));
    assert_same(200, $status->getStatusCode(), 'status endpoint status');
    $statusBody = decode_json($status);
    assert_same($sid, $statusBody['data']['session_id'] ?? null, 'status session_id');
    assert_same('completed', $statusBody['data']['local_status'] ?? null, 'status local_status');
    assert_same('passed', $statusBody['data']['status'] ?? null, 'status upstream status');
    assert_array_not_has_key('candidate_id', $statusBody['data'], 'status hides candidate_id');
    assert_array_not_has_key('credential', $statusBody['data'], 'status hides credential');
    assert_array_not_has_key('answers', $statusBody['data'], 'status hides answers');
    assert_not_contains('SHOULD-NOT-LEAK', (string) $status->getBody(), 'status hides credential value');
});

test('matrix flow: text/bin paper formats, credential encrypted with channel key, no Flarum calls', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 8, 'paper_id' => 6]));
    $h->http->on('GET /api/v1/candidates/8/paper', FakeHttpClient::json(200, [
        'data' => [
            'paper_id' => 6,
            'duration_minutes' => 15,
            'questions' => [
                ['id' => 11, 'stem' => '矩阵 **题**', 'options' => ['A' => '一', 'B' => '二']],
                ['id' => 12, 'text' => '第二题', 'options' => ['选项甲', '选项乙']],
            ],
        ],
    ]));
    $h->http->on('POST /api/v1/candidates/8/submissions', FakeHttpClient::json(200, [
        'data' => ['passed' => true, 'registration_token' => 'MATRIX-REG-TOKEN-123'],
    ]));

    $t1 = $h->handshake()['token'];
    $reg = $h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'matrix',
        'username' => 'alice:matrix.org',
        'categories' => ['IT'],
    ], $h->bearer($t1));
    assert_same(200, $reg->getStatusCode(), 'matrix register status: ' . (string) $reg->getBody());
    $sid = decode_json($reg)['data']['session_id'];
    $row = $h->sessionRow($sid);
    assert_same('matrix', $row['channel'], 'session matrix channel');
    assert_same('', $row['password_hash'], 'matrix has no password hash');
    assert_same(null, $row['password_enc'], 'matrix has no password_enc');
    assert_true($row['email'] === null, 'matrix email optional');
    $matrixRegBody = json_decode((string) $h->http->lastRequest('POST', '/api/v1/candidates')['body'], true);
    assert_same('matrix', $matrixRegBody['channel'] ?? null, 'matrix channel forwarded');
    assert_array_not_has_key('email', $matrixRegBody, 'no empty email forwarded');
    assert_array_not_has_key('password', $matrixRegBody, 'no password forwarded');

    $t2 = $h->handshake()['token'];
    $text = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid . '&format=text', null, $h->bearer($t2));
    assert_same(200, $text->getStatusCode(), 'text paper status');
    assert_contains('text/plain', $text->getHeaderLine('Content-Type'), 'text content type');
    $textBody = (string) $text->getBody();
    assert_contains("矩阵 题\nA. 一\nB. 二", $textBody, 'text paper first question');
    assert_contains("第二题\nA. 选项甲\nB. 选项乙", $textBody, 'text paper second question');
    assert_not_contains('<p>', $textBody, 'text format has no HTML');

    $t3 = $h->handshake()['token'];
    $bin = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid . '&format=bin', null, $h->bearer($t3));
    assert_same(200, $bin->getStatusCode(), 'binary paper status');
    assert_same('application/octet-stream', $bin->getHeaderLine('Content-Type'), 'binary content type');
    $parsed = parse_paper_binary((string) $bin->getBody());
    assert_same(2, $parsed['count'], 'binary question count');
    assert_same(11, $parsed['questions'][0]['id'], 'binary q1 id');
    assert_same('矩阵 题', $parsed['questions'][0]['stem'], 'binary q1 stem');
    assert_same(['A' => '一', 'B' => '二'], $parsed['questions'][0]['options'], 'binary q1 options');
    assert_same(12, $parsed['questions'][1]['id'], 'binary q2 id');
    assert_same(['A' => '选项甲', 'B' => '选项乙'], $parsed['questions'][1]['options'], 'binary q2 auto options');

    $t4 = $h->handshake()['token'];
    $badFormat = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid . '&format=xml', null, $h->bearer($t4));
    assert_error_envelope($badFormat, 422, 'unsupported_format');

    $t5 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 6,
        'answers' => ['11' => ['A'], '12' => ['A', 'B']],
    ], $h->bearer($t5));
    assert_same(200, $submit->getStatusCode(), 'matrix submit status: ' . (string) $submit->getBody());
    $data = decode_json($submit)['data'];
    assert_same(true, $data['passed'] ?? null, 'matrix passed');
    assert_same('matrix_registration_token', $data['credential_type'] ?? null, 'matrix credential type');
    assert_true(is_string($data['credential_enc'] ?? null) && $data['credential_enc'] !== '', 'matrix credential_enc present');
    assert_array_not_has_key('login_token', $data, 'matrix has no login_token');
    assert_array_not_has_key('forum_user_id', $data, 'matrix has no forum_user_id');
    assert_not_contains('MATRIX-REG-TOKEN-123', (string) $submit->getBody(), 'matrix token never plaintext in response');

    $clientCipher = new FieldCipher($h->channelKeysRaw['nds']);
    assert_same('MATRIX-REG-TOKEN-123', $clientCipher->decrypt($data['credential_enc']), 'credential_enc decrypts with channel key');
    $wrongCipher = new FieldCipher($h->channelKeysRaw['java']);
    $wrongFailed = false;
    try {
        $wrongCipher->decrypt($data['credential_enc']);
    } catch (\Throwable) {
        $wrongFailed = true;
    }
    assert_true($wrongFailed, 'wrong channel key cannot decrypt');

    $row = $h->sessionRow($sid);
    assert_same('completed', $row['status'], 'matrix session completed');
    assert_not_contains('MATRIX-REG-TOKEN-123', (string) $row['credential'], 'stored matrix credential encrypted');
    assert_same('MATRIX-REG-TOKEN-123', (new FieldCipher(FieldCipher::decodeBase64Key($h->fieldKey)))->decrypt($row['credential']), 'stored credential decrypts with field key');

    foreach ($h->http->requests as $request) {
        assert_true(!str_starts_with($request['path'], '/api/users') && $request['path'] !== '/api/token', 'matrix flow must not call Flarum: ' . $request['path']);
    }

    $t6 = $h->handshake()['token'];
    $paperAgain = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t6));
    assert_error_envelope($paperAgain, 409, 'already_submitted');
});

test('upstream 409 codes are mapped verbatim and submissions are not retried', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 9, 'paper_id' => 7]));
    $h->http->on('GET /api/v1/candidates/9/paper', FakeHttpClient::json(200, [
        'paper_id' => 7,
        'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/9/submissions', FakeHttpClient::json(409, [
        'error' => ['code' => 'stale_paper', 'message' => '试卷已过期'],
    ]));

    $t1 = $h->handshake()['token'];
    $reg = $h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'matrix', 'username' => 'bob', 'categories' => [],
    ], $h->bearer($t1));
    $sid = decode_json($reg)['data']['session_id'];

    $t2 = $h->handshake()['token'];
    $paper = $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));
    assert_same(200, $paper->getStatusCode(), 'paper fetched');

    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 7,
        'answers' => ['1' => ['A']],
    ], $h->bearer($t3));
    assert_error_envelope($submit, 409, 'stale_paper');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/9/submissions'), 'one attempt, no auto retry');

    // Session remains retryable (upstream rejected, not marked submitted) and no_paper can be detected.
    $h->http->on('POST /api/v1/candidates/9/submissions', function (): \B18Retro\Support\HttpResponse {
        throw new HttpTransportException('timed out', true);
    });
    $t4 = $h->handshake()['token'];
    $timeout = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 7,
        'answers' => ['1' => ['A']],
    ], $h->bearer($t4));
    assert_error_envelope($timeout, 504, 'upstream_timeout');

    // Alternate upstream shape: {"error":"time_violation"}.
    $h->http->on('POST /api/v1/candidates/9/submissions', FakeHttpClient::json(409, ['error' => 'time_violation']));
    $t5 = $h->handshake()['token'];
    $violation = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid,
        'paper_id' => 7,
        'answers' => ['1' => ['A']],
    ], $h->bearer($t5));
    assert_error_envelope($violation, 409, 'time_violation');
});

test('failed exam returns passed=false and no Flarum call', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 20, 'paper_id' => 21]));
    $h->http->on('GET /api/v1/candidates/20/paper', FakeHttpClient::json(200, [
        'paper_id' => 21, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/20/submissions', FakeHttpClient::json(200, ['passed' => false]));

    $t1 = $h->handshake()['token'];
    $reg = $h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'forum', 'username' => 'failuser', 'email' => 'fail@example.com', 'password' => 'failpass123', 'categories' => [],
    ], $h->bearer($t1));
    $sid = decode_json($reg)['data']['session_id'];
    $t2 = $h->handshake()['token'];
    $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));
    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 21, 'answers' => ['1' => ['A']],
    ], $h->bearer($t3));
    assert_same(200, $submit->getStatusCode(), 'failed submit status');
    assert_same(['passed' => false], decode_json($submit)['data'], 'failed data');
    assert_same('failed', $h->sessionRow($sid)['status'], 'failed status stored');
    assert_same(0, count(array_filter($h->http->requests, static fn ($r) => str_starts_with($r['path'], '/api/users') || $r['path'] === '/api/token')), 'no Flarum calls on failure');
});

test('pending email activation flow and /exam/forum-status polling', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 10, 'paper_id' => 8]));
    $h->http->on('GET /api/v1/candidates/10/paper', FakeHttpClient::json(200, [
        'paper_id' => 8, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/10/submissions', FakeHttpClient::json(200, ['passed' => true, 'invitation_code' => 'INV-PENDING']));
    $h->http->on('POST /api/users', FakeHttpClient::json(201, ['data' => ['id' => '43', 'type' => 'users', 'attributes' => ['isActivated' => false]]]));
    $activated = false;
    $h->http->on('GET /api/users/43', function () use (&$activated): \B18Retro\Support\HttpResponse {
        return FakeHttpClient::json(200, ['data' => ['id' => '43', 'type' => 'users', 'attributes' => ['isActivated' => $activated]]]);
    });
    $h->http->on('POST /api/token', FakeHttpClient::json(200, ['token' => 'should-not-be-called']));

    $t1 = $h->handshake()['token'];
    $sid = decode_json($h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'forum', 'username' => 'pendinguser', 'email' => 'pending@example.com', 'password' => 'pending-pass-1', 'categories' => [],
    ], $h->bearer($t1)))['data']['session_id'];
    $t2 = $h->handshake()['token'];
    $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));

    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 8, 'answers' => ['1' => ['A']],
    ], $h->bearer($t3));
    assert_same(200, $submit->getStatusCode(), 'pending submit status: ' . (string) $submit->getBody());
    $data = decode_json($submit)['data'];
    assert_same(true, $data['passed'] ?? null, 'pending passed');
    assert_same(43, $data['forum_user_id'] ?? null, 'pending forum_user_id');
    assert_same('pending_email_activation', $data['forum_status'] ?? null, 'pending forum_status');
    assert_array_not_has_key('login_token', $data, 'no login_token before activation');
    assert_contains('激活', (string) ($data['message'] ?? ''), 'pending message');
    assert_same(0, $h->http->count('POST', '/api/token'), 'token endpoint not called when unactivated');

    $row = $h->sessionRow($sid);
    assert_same('pending_activation', $row['status'], 'stored pending status');
    assert_same('pending_email_activation', $row['forum_status'], 'stored forum status');
    assert_same(43, (int) $row['forum_user_id'], 'stored forum user id');
    assert_same(null, $row['password_enc'], 'password cleared after registration');

    $t4 = $h->handshake()['token'];
    $again = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 8, 'answers' => ['1' => ['A']],
    ], $h->bearer($t4));
    assert_error_envelope($again, 409, 'already_submitted');

    $t5 = $h->handshake()['token'];
    $statusPending = $h->send('GET', '/api/wap/v1/exam/forum-status?session_id=' . $sid, null, $h->bearer($t5));
    assert_same(200, $statusPending->getStatusCode(), 'forum-status pending status');
    $pendingData = decode_json($statusPending)['data'];
    assert_same(false, $pendingData['is_activated'] ?? null, 'pending not activated');
    assert_same('pending_email_activation', $pendingData['forum_status'] ?? null, 'pending forum-status field');

    $activated = true;
    $t6 = $h->handshake()['token'];
    $statusActive = $h->send('GET', '/api/wap/v1/exam/forum-status?session_id=' . $sid, null, $h->bearer($t6));
    assert_same(200, $statusActive->getStatusCode(), 'forum-status active status');
    $activeData = decode_json($statusActive)['data'];
    assert_same(true, $activeData['is_activated'] ?? null, 'activated true');
    assert_same('activated', $activeData['forum_status'] ?? null, 'activated forum_status');
    $row = $h->sessionRow($sid);
    assert_same('completed', $row['status'], 'session completed after activation');
    assert_same('activated', $row['forum_status'], 'stored forum_status activated');
});

test('Flarum failure after a passed submission is resumable without resubmitting to b18-exam', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 11, 'paper_id' => 9]));
    $h->http->on('GET /api/v1/candidates/11/paper', FakeHttpClient::json(200, [
        'paper_id' => 9, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/11/submissions', FakeHttpClient::json(200, ['passed' => true, 'invitation_code' => 'INV-RESUME']));

    $failUsers = true;
    $h->http->on('POST /api/users', function () use (&$failUsers): \B18Retro\Support\HttpResponse {
        if ($failUsers) {
            return FakeHttpClient::json(500, ['errors' => [['detail' => 'temporary outage']]]);
        }

        return FakeHttpClient::json(201, ['data' => ['id' => '44', 'type' => 'users', 'attributes' => ['isActivated' => true]]]);
    });
    $h->http->on('GET /api/users/44', FakeHttpClient::json(200, ['data' => ['id' => '44', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $h->http->on('POST /api/token', FakeHttpClient::json(200, ['token' => 'resumed-login-token']));

    $t1 = $h->handshake()['token'];
    $sid = decode_json($h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'forum', 'username' => 'resumeuser', 'email' => 'resume@example.com', 'password' => 'resume-pass-1', 'categories' => [],
    ], $h->bearer($t1)))['data']['session_id'];
    $t2 = $h->handshake()['token'];
    $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));

    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 9, 'answers' => ['1' => ['A']],
    ], $h->bearer($t3));
    assert_error_envelope($submit, 502, 'flarum_error');
    $row = $h->sessionRow($sid);
    assert_same('passed', $row['status'], 'credential persisted after Flarum failure');
    assert_true($row['credential'] !== null && $row['forum_user_id'] === null, 'forum user not created yet');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/11/submissions'), 'one upstream submission');

    $failUsers = false;
    $t4 = $h->handshake()['token'];
    $retry = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 9, 'answers' => ['1' => ['A']],
    ], $h->bearer($t4));
    assert_same(200, $retry->getStatusCode(), 'resume status: ' . (string) $retry->getBody());
    $retryData = decode_json($retry)['data'];
    assert_same(true, $retryData['passed'] ?? null, 'resume passed');
    assert_same(44, $retryData['forum_user_id'] ?? null, 'resume forum user');
    assert_same('resumed-login-token', $retryData['login_token'] ?? null, 'resume login token');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/11/submissions'), 'upstream submission still called once');
    assert_same(2, $h->http->count('POST', '/api/users'), 'Flarum create attempted again only after failure');
});

test('Flarum token issuance failure resumes without creating a duplicate user', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 12, 'paper_id' => 10]));
    $h->http->on('GET /api/v1/candidates/12/paper', FakeHttpClient::json(200, [
        'paper_id' => 10, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/12/submissions', FakeHttpClient::json(200, ['passed' => true, 'invitation_code' => 'INV-TOKEN']));
    $h->http->on('POST /api/users', FakeHttpClient::json(201, ['data' => ['id' => '45', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $h->http->on('GET /api/users/45', FakeHttpClient::json(200, ['data' => ['id' => '45', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $failToken = true;
    $h->http->on('POST /api/token', function () use (&$failToken): \B18Retro\Support\HttpResponse {
        if ($failToken) {
            return FakeHttpClient::json(500, ['errors' => [['detail' => 'token service down']]]);
        }

        return FakeHttpClient::json(200, ['token' => 'token-after-resume']);
    });

    $t1 = $h->handshake()['token'];
    $sid = decode_json($h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'forum', 'username' => 'tokenuser', 'email' => 'token@example.com', 'password' => 'token-pass-1', 'categories' => [],
    ], $h->bearer($t1)))['data']['session_id'];
    $t2 = $h->handshake()['token'];
    $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));

    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 10, 'answers' => ['1' => ['A']],
    ], $h->bearer($t3));
    assert_error_envelope($submit, 502, 'flarum_error');
    $row = $h->sessionRow($sid);
    assert_same('forum_created', $row['status'], 'forum_created recorded before token issuance');
    assert_same(45, (int) $row['forum_user_id'], 'forum user id persisted');
    assert_true($row['password_enc'] !== null, 'encrypted password retained for token retry');

    $failToken = false;
    $t4 = $h->handshake()['token'];
    $retry = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 10, 'answers' => ['1' => ['A']],
    ], $h->bearer($t4));
    assert_same(200, $retry->getStatusCode(), 'token retry status: ' . (string) $retry->getBody());
    assert_same('token-after-resume', decode_json($retry)['data']['login_token'] ?? null, 'token after resume');
    assert_same(1, $h->http->count('POST', '/api/users'), 'user created exactly once');
    assert_same(2, $h->http->count('POST', '/api/token'), 'token endpoint attempted twice');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/12/submissions'), 'upstream submission once');
    assert_same('completed', $h->sessionRow($sid)['status'], 'completed after token retry');
});

test('activation error from Flarum token endpoint is treated as pending activation', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 13, 'paper_id' => 11]));
    $h->http->on('GET /api/v1/candidates/13/paper', FakeHttpClient::json(200, [
        'paper_id' => 11, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/13/submissions', FakeHttpClient::json(200, ['passed' => true, 'invitation_code' => 'INV-ACT']));
    // Deliberately omit activation flags from the user object; /api/token reveals activation.
    $h->http->on('POST /api/users', FakeHttpClient::json(201, ['data' => ['id' => '46', 'type' => 'users', 'attributes' => []]]));
    $h->http->on('GET /api/users/46', FakeHttpClient::json(200, ['data' => ['id' => '46', 'type' => 'users', 'attributes' => []]]));
    $h->http->on('POST /api/token', FakeHttpClient::json(401, ['errors' => [['detail' => 'You must confirm your email address before you can log in.']]]));

    $t1 = $h->handshake()['token'];
    $sid = decode_json($h->send('POST', '/api/wap/v1/exam/register', [
        'channel' => 'forum', 'username' => 'actuser', 'email' => 'act@example.com', 'password' => 'act-pass-123', 'categories' => [],
    ], $h->bearer($t1)))['data']['session_id'];
    $t2 = $h->handshake()['token'];
    $h->send('GET', '/api/wap/v1/exam/paper?session_id=' . $sid, null, $h->bearer($t2));
    $t3 = $h->handshake()['token'];
    $submit = $h->send('POST', '/api/wap/v1/exam/submit', [
        'session_id' => $sid, 'paper_id' => 11, 'answers' => ['1' => ['A']],
    ], $h->bearer($t3));
    assert_same(200, $submit->getStatusCode(), 'activation submit status: ' . (string) $submit->getBody());
    $data = decode_json($submit)['data'];
    assert_same('pending_email_activation', $data['forum_status'] ?? null, 'token activation error maps to pending');
    assert_same('pending_activation', $h->sessionRow($sid)['status'], 'pending status stored');
});

test('WAP portal, Safe Mode forum rendering, cache and learn placeholder', function (): void {
    $h = new Harness();
    $h->http->on('GET /api/discussions', FakeHttpClient::json(200, [
        'data' => [
            [
                'id' => '5', 'type' => 'discussions',
                'attributes' => ['title' => '欢迎来到十八桥', 'commentCount' => 3, 'lastPostedAt' => '2026-12-01T10:00:00Z'],
                'relationships' => ['firstPost' => ['data' => ['type' => 'posts', 'id' => '101']]],
            ],
            [
                'id' => '6', 'type' => 'discussions',
                'attributes' => ['title' => '没有首帖的讨论', 'commentCount' => 0],
                'relationships' => [],
            ],
        ],
    ]));
    $h->http->on('GET /api/posts/101', FakeHttpClient::json(200, [
        'data' => [
            'id' => '101', 'type' => 'posts',
            'attributes' => [
                'content' => "# 标题\n\n你好 **世界** <script>alert(1)</script>\n\n[坏链接](javascript:alert(1))",
                'contentHtml' => '<p>UNTRUSTED-CONTENT-HTML <span onclick="evil()">x</span></p>',
                'editedAt' => '2026-12-02T10:00:00Z',
                'createdAt' => '2026-12-01T10:00:00Z',
            ],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
            ],
        ],
        'included' => [
            ['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']],
            ['id' => '5', 'type' => 'discussions', 'attributes' => ['title' => '欢迎来到十八桥']],
        ],
    ]));
    $h->http->on('GET /api/posts', FakeHttpClient::json(200, [
        'data' => [[
            'id' => '101', 'type' => 'posts',
            'attributes' => ['content' => 'root', 'contentHtml' => '<p>root</p>', 'number' => 1],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
            ],
        ]],
        'included' => [['id' => '9', 'type' => 'users', 'attributes' => ['displayName' => 'Alice']]],
    ]));

    $learn = $h->send('GET', '/wap/learn');
    assert_same(200, $learn->getStatusCode(), 'learn status');
    $learnHtml = (string) $learn->getBody();
    assert_contains('学习资源正在建设中，敬请期待。', $learnHtml, 'learn placeholder');
    assert_contains('href="/wap/exam"', $learnHtml, 'nav exam');
    assert_contains('href="/wap/forum"', $learnHtml, 'nav forum');
    assert_contains('href="/wap/learn"', $learnHtml, 'nav learn');
    assert_not_contains('<script', strtolower($learnHtml), 'no JS');
    assert_contains("default-src 'none'", $learn->getHeaderLine('Content-Security-Policy'), 'WAP CSP');

    $home = $h->send('GET', '/wap/');
    assert_same(200, $home->getStatusCode(), 'wap home status');
    assert_contains('href="/wap/learn"', (string) $home->getBody(), 'home nav');

    $exam = $h->send('GET', '/wap/exam');
    assert_same(200, $exam->getStatusCode(), 'wap exam status');
    assert_contains('/api/wap/v1/exam/submit', (string) $exam->getBody(), 'exam page docs');

    $root = $h->send('GET', '/');
    assert_same(302, $root->getStatusCode(), 'root redirect');
    assert_same('/wap/', $root->getHeaderLine('Location'), 'root redirect location');

    $forum = $h->send('GET', '/wap/forum');
    assert_same(200, $forum->getStatusCode(), 'forum index status');
    $forumHtml = (string) $forum->getBody();
    assert_contains('欢迎来到十八桥', $forumHtml, 'forum title');
    assert_contains('href="/wap/forum/posts/101"', $forumHtml, 'forum post link');
    assert_contains('没有首帖的讨论', $forumHtml, 'forum item without post');
    $discussionReq = $h->http->lastRequest('GET', '/api/discussions');
    assert_same('Token flarum-key; userId=1', $discussionReq['headers']['Authorization'] ?? null, 'discussion list auth');
    assert_contains('include=firstPost', (string) $discussionReq['query'], 'firstPost included');

    $post = $h->send('GET', '/wap/forum/posts/101');
    assert_same(200, $post->getStatusCode(), 'forum post status');
    $postHtml = (string) $post->getBody();
    assert_contains('<strong>世界</strong>', $postHtml, 'markdown rendered from content');
    assert_contains('&lt;script&gt;', $postHtml, 'raw HTML escaped by Safe Mode');
    assert_not_contains('<script>alert', $postHtml, 'no script tag in post');
    assert_not_contains('UNTRUSTED-CONTENT-HTML', $postHtml, 'contentHtml not used when content exists');
    assert_not_contains('onclick', $postHtml, 'no event handlers');
    assert_contains('javascript%3A', $postHtml, 'unsafe URL sanitized');
    assert_contains('Alice', $postHtml, 'author name');
    assert_contains('欢迎来到十八桥', $postHtml, 'discussion title');
    assert_not_contains('<script', strtolower($postHtml), 'no JS in WAP post');

    // Second request should use the SQLite HTML cache (no second Flarum call).
    $post2 = $h->send('GET', '/wap/forum/posts/101');
    assert_same(200, $post2->getStatusCode(), 'cached forum post status');
    assert_same(1, $h->http->count('GET', '/api/posts/101'), 'forum post HTML cached');

    $missing = $h->send('GET', '/wap/forum/posts/999');
    assert_same(404, $missing->getStatusCode(), 'missing post status');
    assert_contains('无法读取帖子', (string) $missing->getBody(), 'missing post page');
});

test('channel key ring owns unseal, seal and missing-channel policy', function (): void {
    $raw = ['nds' => random_bytes(32), 'java' => random_bytes(32)];
    $ring = new \B18Retro\Service\ChannelKeyRing($raw);
    $client = new FieldCipher($raw['nds']);

    $sealed = $ring->sealForClient('nds', 'matrix-token');
    assert_same('matrix-token', $client->decrypt($sealed), 'sealForClient uses the channel key');
    $sealedOther = $ring->sealForClient('java', 'matrix-token');
    $otherKeyRejected = false;
    try {
        $client->decrypt($sealedOther);
    } catch (\Throwable) {
        $otherKeyRejected = true;
    }
    assert_true($otherKeyRejected, 'a different channel key cannot decrypt');

    $nonceEnc = $client->encrypt('handshake-nonce');
    assert_same('handshake-nonce', $ring->unsealNonce('nds', $nonceEnc), 'unsealNonce decrypts with the channel key');

    $unknown = false;
    try {
        $ring->unsealNonce('dreamcast', $nonceEnc);
    } catch (\B18Retro\Exception\ApiException $e) {
        $unknown = $e->getStatus() === 422 && $e->getErrorCode() === 'unknown_channel';
    }
    assert_true($unknown, 'unknown client channel is a 422');

    $missing = false;
    try {
        $ring->sealForClient('dreamcast', 'secret');
    } catch (\B18Retro\Exception\ApiException $e) {
        $missing = $e->getStatus() === 500 && $e->getErrorCode() === 'channel_key_missing';
    }
    assert_true($missing, 'missing channel key for Matrix seal is a 500');
});

test('Flarum module owns JSON:API interpretation and returns domain results', function (): void {
    $http = new FakeHttpClient();
    $http->on('POST /api/users', FakeHttpClient::json(201, [
        'data' => ['id' => '77', 'type' => 'users', 'attributes' => ['is_activated' => 1]],
    ]));
    $http->on('GET /api/users/9', FakeHttpClient::json(200, [
        'data' => ['id' => '9', 'type' => 'users', 'attributes' => ['isEmailConfirmed' => false]],
    ]));
    $http->on('GET /api/users/77', FakeHttpClient::json(200, [
        'data' => ['id' => '77', 'type' => 'users', 'attributes' => ['isActivated' => true]],
    ]));
    $http->on('POST /api/token', FakeHttpClient::json(200, ['token' => 'token-77', 'userId' => '77']));
    $http->on('GET /api/posts/101', FakeHttpClient::json(200, [
        'data' => [
            'id' => '101', 'type' => 'posts',
            'attributes' => ['content' => '**hi**', 'contentHtml' => '<p><strong>hi</strong></p>', 'edited_at' => '2026-12-02T10:00:00Z', 'created_at' => '2026-12-01T10:00:00Z'],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
            ],
        ],
        'included' => [
            ['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']],
            ['id' => '5', 'type' => 'discussions', 'attributes' => ['title' => '欢迎']],
        ],
    ]));
    $http->on('GET /api/discussions', FakeHttpClient::json(200, [
        'data' => [[
            'id' => '5', 'type' => 'discussions',
            'attributes' => ['title' => '欢迎', 'commentCount' => 3, 'last_posted_at' => '2026-12-01T10:00:00Z'],
            'relationships' => [],
        ]],
        'included' => [
            ['id' => '101', 'type' => 'posts', 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '5']]]],
        ],
    ]));

    $flarum = new \B18Retro\Service\Flarum($http, 'https://forum.test', 'flarum-key', '1', 'b18-retro/test (flarum)', 10);

    $created = $flarum->createUser('alice', 'alice@example.com', 'pw-123456', 'INV-1');
    assert_same(77, $created->id, 'createUser returns domain user id');
    assert_same(true, $created->isActivated, 'activation variant is_activated parsed');
    $createReq = $http->lastRequest('POST', '/api/users');
    assert_same('Token flarum-key; userId=1', $createReq['headers']['Authorization'] ?? null, 'Flarum auth header');
    $createBody = json_decode((string) $createReq['body'], true);
    assert_same('INV-1', $createBody['data']['attributes']['fof-doorkey'] ?? null, 'invite field owned by Flarum module');

    $user = $flarum->getUser(9);
    assert_same(9, $user->id, 'getUser id');
    assert_same(false, $user->isActivated, 'isEmailConfirmed variant parsed');

    $outcome = $flarum->loginOrPending(77, 'alice', 'pw-123456');
    assert_same('completed', $outcome->forumStatus, 'login outcome status');
    assert_same('token-77', $outcome->loginToken, 'login outcome token');

    $post = $flarum->getPost(101);
    assert_same(101, $post->id, 'post id');
    assert_same('**hi**', $post->content, 'post content');
    assert_same('Alice', $post->author, 'post author from included');
    assert_same('欢迎', $post->discussionTitle, 'post discussion title from included');
    assert_same('2026-12-02T10:00:00Z', $post->editedAt, 'edited_at fallback parsed');

    $discussions = $flarum->listDiscussions();
    assert_same(1, count($discussions), 'discussion count');
    assert_same(5, $discussions[0]->id, 'discussion id');
    assert_same(101, $discussions[0]->firstPostId, 'first post id resolved from included');
    assert_same(3, $discussions[0]->commentCount, 'comment count');
    assert_same('2026-12-01T10:00:00Z', $discussions[0]->lastPostedAt, 'last_posted_at fallback parsed');
});

test('exam attempt module guards no-paper, channel mismatch and forum-not-registered directly', function (): void {
    $http = new FakeHttpClient();
    $http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 30]));

    $db = new \B18Retro\Support\Database(':memory:');
    $examClient = new \B18Retro\Service\B18ExamClient($http, 'https://exam.test', 'exam-key', 'Authorization', 'Bearer', '0.1.0', 10);
    $flarum = new \B18Retro\Service\Flarum($http, 'https://forum.test', 'flarum-key', '1', 'b18-retro/test (flarum)', 10);
    $fieldCipher = new FieldCipher(random_bytes(32));
    $keyRing = new \B18Retro\Service\ChannelKeyRing(['nds' => random_bytes(32)]);
    $papers = new \B18Retro\Service\PaperService(new \B18Retro\Service\MarkdownPreparser());
    $attempts = new \B18Retro\Service\ExamAttempt($db->pdo(), $examClient, $flarum, $fieldCipher, $keyRing, $papers, 7200);

    $matrix = $attempts->register('dev_a', 'nds', 'matrix', 'matrix-user', null, null, []);
    assert_true(str_starts_with($matrix['session_id'], 'exs_'), 'module returns session id');
    assert_same('registered', $matrix['status'], 'module returns registered status');

    $wrongChannel = false;
    try {
        $attempts->getPaper($matrix['session_id'], 'java');
    } catch (\B18Retro\Exception\ApiException $e) {
        $wrongChannel = $e->getStatus() === 404 && $e->getErrorCode() === 'session_not_found';
    }
    assert_true($wrongChannel, 'wrong client channel guard');

    $noPaper = false;
    try {
        $attempts->submit($matrix['session_id'], 'nds', 5, ['1' => ['A']]);
    } catch (\B18Retro\Exception\ApiException $e) {
        $noPaper = $e->getStatus() === 409 && $e->getErrorCode() === 'no_paper';
    }
    assert_true($noPaper, 'no-paper guard');

    $channelMismatch = false;
    try {
        $attempts->forumStatus($matrix['session_id'], 'nds');
    } catch (\B18Retro\Exception\ApiException $e) {
        $channelMismatch = $e->getStatus() === 409 && $e->getErrorCode() === 'channel_mismatch';
    }
    assert_true($channelMismatch, 'forum-status channel mismatch guard');

    $forum = $attempts->register('dev_b', 'nds', 'forum', 'forum-user', 'forum@example.com', 'password123', ['IT']);
    $notRegistered = false;
    try {
        $attempts->forumStatus($forum['session_id'], 'nds');
    } catch (\B18Retro\Exception\ApiException $e) {
        $notRegistered = $e->getStatus() === 409 && $e->getErrorCode() === 'forum_not_registered';
    }
    assert_true($notRegistered, 'forum-not-registered guard');
    assert_same(2, $http->count('POST', '/api/v1/candidates'), 'no guarded call reached b18-exam');
});

test('forum post reader owns one cache TTL and fallback sanitization', function (): void {
    $http = new FakeHttpClient();
    $version = 0;
    $http->on('GET /api/posts/201', function () use (&$version): \B18Retro\Support\HttpResponse {
        $version++;

        return FakeHttpClient::json(200, [
            'data' => [
                'id' => '201', 'type' => 'posts',
                'attributes' => ['content' => 'version ' . $version . ' **body**', 'contentHtml' => '<p>fallback</p>', 'editedAt' => 'edit-' . $version],
                'relationships' => [],
            ],
        ]);
    });
    $http->on('GET /api/posts/202', FakeHttpClient::json(200, [
        'data' => [
            'id' => '202', 'type' => 'posts',
            'attributes' => [
                'content' => '',
                'contentHtml' => '<p onclick="evil()">SAFE <a href="javascript:alert(1)">bad</a> <a href="https://ok.test" onclick="x">good</a><script>x</script></p>',
                'editedAt' => 'e',
            ],
            'relationships' => [],
        ],
    ]));

    $db = new \B18Retro\Support\Database(':memory:');
    $flarum = new \B18Retro\Service\Flarum($http, 'https://forum.test', 'flarum-key', '1', 'b18-retro/test (flarum)', 10);
    $cache = new \B18Retro\Repository\ForumCacheRepository($db->pdo());
    $reader = new \B18Retro\Service\ForumPostReader(
        $flarum,
        new \B18Retro\Service\MarkdownPreparser(),
        $cache,
        new \B18Retro\Service\PortalPage(),
        900,
    );

    $first = $reader->read(201, 1000);
    assert_contains('<strong>body</strong>', $first->html, 'first fetch rendered');
    assert_contains('version 1', $first->html, 'first version content');
    $hit = $reader->read(201, 1100);
    assert_same($first->html, $hit->html, 'cache hit within TTL');
    assert_same(1, $http->count('GET', '/api/posts/201'), 'cache hit skips Flarum fetch');

    $expired = $reader->read(201, 2000);
    assert_contains('version 2', $expired->html, 'expired cache refetches');
    assert_same(2, $http->count('GET', '/api/posts/201'), 'single cache refetches after TTL');
    assert_same('edit-2', $expired->editedAt, 'editedAt projected from fresh fetch');

    $fallback = $reader->read(202, 1000);
    assert_contains('SAFE', $fallback->html, 'fallback html retained');
    assert_contains('<a href="https://ok.test">good</a>', $fallback->html, 'safe anchor kept without attributes');
    assert_not_contains('onclick', $fallback->html, 'event handlers stripped in fallback');
    assert_not_contains('javascript:', $fallback->html, 'javascript href stripped in fallback');
    assert_not_contains('<script', $fallback->html, 'script tags stripped in fallback');
});

test('portal page module owns shell, safe output policy and learn resources', function (): void {
    $portal = new \B18Retro\Service\PortalPage();
    assert_same("default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'", \B18Retro\Service\PortalPage::CSP, 'single CSP constant');
    assert_same(null, $portal->safeUrl('javascript:alert(1)'), 'javascript URL rejected');
    assert_same(null, $portal->safeUrl('mailto:x@example.com'), 'mailto rejected unless allowed');
    assert_same('mailto:x@example.com', $portal->safeUrl('mailto:x@example.com', true), 'mailto allowed for fallback anchors');
    assert_same('/wap/exam', $portal->safeUrl('/wap/exam'), 'relative URL allowed');

    $learn = $portal->learn([
        ['title' => '<b>Safe</b>', 'url' => 'https://ok.test/a?b=1&c=2'],
        ['title' => 'Bad', 'url' => 'javascript:alert(1)'],
        ['title' => 'Mail', 'url' => 'mailto:x@example.com'],
        ['title' => 'Relative', 'url' => '/wap/exam'],
    ]);
    assert_contains('&lt;b&gt;Safe&lt;/b&gt;', $learn, 'titles escaped');
    assert_contains('href="https://ok.test/a?b=1&amp;c=2"', $learn, 'safe external link');
    assert_contains('href="/wap/exam"', $learn, 'safe relative link');
    assert_not_contains('javascript:', $learn, 'unsafe learn URL filtered');
    assert_not_contains('mailto:', $learn, 'mailto filtered from learn links');
    assert_contains('href="/wap/learn"', $learn, 'shell nav included once');
    assert_contains('src="/assets/logo_text.png"', $learn, 'community wordmark referenced');
    assert_contains('rel="icon"', $learn, 'favicon links referenced');
    assert_contains('rel="manifest"', $learn, 'web manifest referenced');
    foreach ([
        'logo_text.png', 'favicon.ico', 'favicon-16x16.png', 'favicon-32x32.png', 'favicon-48x48.png',
        'favicon-64x64.png', 'apple-touch-icon.png', 'icon-192.png', 'icon-512.png', 'site.webmanifest',
    ] as $asset) {
        assert_true(is_file(dirname(__DIR__) . '/public/assets/' . $asset), 'asset exists: ' . $asset);
    }

    $home = $portal->home();
    preg_match('#<style>(.*?)</style>#s', $home, $styleMatch);
    $emittedCss = $styleMatch[1] ?? '';
    assert_true($emittedCss !== '', 'inline CSS emitted');
    assert_not_contains('{{', $emittedCss, 'all PHP tokens substituted in CSS');
    foreach (['var(', 'oklch(', 'clamp(', 'calc(', 'display:grid', 'display:grid;', 'display:flex', 'gap:', 'overflow-x: clip'] as $unsupported) {
        assert_not_contains($unsupported, $emittedCss, 'legacy CSS excludes ' . $unsupported);
    }
    assert_contains('background-image: -webkit-gradient(', $emittedCss, 'Symbian WebKit gradient fallback present');
    assert_contains('#c9334e', $emittedCss, 'primary palette color present');
    assert_contains('#ed556a', $emittedCss, 'secondary palette color present');
    assert_not_contains('#324a66', $emittedCss, 'old slate-blue hue removed');
    assert_not_contains('header-action', $home, 'header contains no action besides logo');
    assert_not_contains('header-kicker', $home, 'header contains no kicker besides logo');
    assert_contains('<div class="site-header"><div class="shell header-inner"><a class="brand"', $home, 'header holds only the logo');
    assert_not_contains('<article', $home, 'structural blocks avoid HTML5-only tags');
    assert_not_contains('<main', $home, 'structural blocks avoid HTML5-only tags');

    $error = $portal->errorPage(500, '<bad>');
    assert_contains('错误 500：&lt;bad&gt;', $error, 'error message escaped');
    assert_contains('href="/wap/forum"', $error, 'error page uses portal shell');
    assert_not_contains('<bad>', $error, 'raw error markup absent');

    // Generic HTML error pages now share the portal shell.
    $h = new Harness();
    $missing = $h->send('GET', '/wap/does-not-exist');
    assert_same(404, $missing->getStatusCode(), 'WAP 404 status');
    assert_contains('错误 404', (string) $missing->getBody(), 'WAP 404 page');
    assert_contains('href="/wap/learn"', (string) $missing->getBody(), 'WAP 404 uses portal shell');
});

test('configuration module owns defaults, coercion, invariants and one-time key decoding', function (): void {
    $fieldKey = random_bytes(32);
    $ndsKey = random_bytes(32);
    $raw = [
        'db' => ['path' => ':memory:'],
        'jwt' => ['secret' => str_repeat('j', 40)],
        'crypto' => ['field_key' => base64_encode($fieldKey)],
        'channel_keys' => ['nds' => base64_encode($ndsKey)],
        'exam' => ['base_url' => 'https://exam.test'],
        'flarum' => ['base_url' => 'https://forum.test', 'api_key' => 'flarum-key'],
    ];

    $config = \B18Retro\Support\Configuration::fromArray($raw);
    assert_same(false, $config->debug, 'debug default');
    assert_same(':memory:', $config->dbPath, 'db path');
    assert_same(7200, $config->sessionTtl, 'session ttl default');
    assert_same(1800, $config->jwtTtl, 'jwt ttl default');
    assert_same('b18-retro', $config->jwtIssuer, 'issuer default');
    assert_same($fieldKey, $config->fieldKey, 'field key decoded once');
    assert_same($ndsKey, $config->channelKeys['nds'], 'channel key decoded once');
    assert_same(10, $config->examTimeout, 'exam timeout default');
    assert_same(10, $config->flarumTimeout, 'flarum timeout default');
    assert_same('attribute', $config->flarumInviteMode, 'invite mode default');
    assert_same('fof-doorkey', $config->flarumInviteField, 'invite field default');
    assert_same(900, $config->flarumCacheTtl, 'cache ttl default');
    assert_same(60, $config->handshakeRateLimit, 'handshake limit default');
    assert_same(120, $config->examRateLimit, 'exam limit default');
    assert_same(120, $config->wapRateLimit, 'wap limit default');
    assert_same(60, $config->rateWindow, 'rate window default');

    $noDb = $raw;
    unset($noDb['db']);
    $defaultPath = \B18Retro\Support\Configuration::fromArray($noDb);
    assert_true(str_ends_with($defaultPath->dbPath, '/storage/gateway.sqlite'), 'default SQLite path lives in Configuration');

    $coerced = \B18Retro\Support\Configuration::fromArray(array_replace_recursive($raw, [
        'app' => ['debug' => '1'],
        'jwt' => ['ttl' => '900', 'issuer' => null],
        'session' => ['ttl' => null],
        'exam' => ['timeout' => '15'],
        'flarum' => ['cache_ttl' => '0'],
        'rate_limit' => ['handshake' => '7'],
    ]));
    assert_same(true, $coerced->debug, 'env boolean coerced');
    assert_same(900, $coerced->jwtTtl, 'env integer coerced');
    assert_same('b18-retro', $coerced->jwtIssuer, 'null falls back to default');
    assert_same(7200, $coerced->sessionTtl, 'null section value falls back');
    assert_same(15, $coerced->examTimeout, 'timeout string coerced');
    assert_same(0, $coerced->flarumCacheTtl, 'zero cache ttl allowed');
    assert_same(7, $coerced->handshakeRateLimit, 'rate limit string coerced');

    $assertInvalid = static function (array $candidate, string $needle): void {
        $thrown = false;
        try {
            \B18Retro\Support\Configuration::fromArray($candidate);
        } catch (\B18Retro\Exception\ConfigurationException $e) {
            $thrown = str_contains($e->getMessage(), $needle);
        }
        assert_true($thrown, 'expected configuration failure containing: ' . $needle);
    };

    $assertInvalid(array_replace_recursive($raw, ['jwt' => ['secret' => 'short']]), 'JWT_SECRET');
    $assertInvalid(array_replace_recursive($raw, ['crypto' => ['field_key' => 'not-base64']]), 'FIELD_KEY');
    $emptyChannelKeys = $raw;
    $emptyChannelKeys['channel_keys'] = [];
    $assertInvalid($emptyChannelKeys, 'At least one channel key');
    $assertInvalid(array_replace_recursive($raw, ['channel_keys' => ['nds' => 'not-base64']]), "Channel key for 'nds'");
    $assertInvalid(array_replace_recursive($raw, ['flarum' => ['invite_mode' => 'guess']]), 'FLARUM_INVITE_MODE');
    $assertInvalid(array_replace_recursive($raw, ['exam' => ['base_url' => 'http://exam.test']]), 'EXAM_BASE_URL');
    $assertInvalid(array_replace_recursive($raw, ['flarum' => ['api_key' => '']]), 'FLARUM_API_KEY');
    $assertInvalid(array_replace_recursive($raw, ['jwt' => ['ttl' => 'abc']]), 'JWT_TTL');
    $assertInvalid(array_replace_recursive($raw, ['rate_limit' => ['window' => 0]]), 'RATE_WINDOW');
});

test('WAP web exam forum flow works with plain HTML forms and no JavaScript', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 7, 'paper_id' => 5]));
    $h->http->on('GET /api/v1/candidates/7/paper', FakeHttpClient::json(200, [
        'paper_id' => 5,
        'duration_minutes' => 20,
        'questions' => [
            ['id' => 1, 'question' => "请选择 **正确** 项\n\n<script>alert(1)</script>", 'options' => ['A' => '甲', 'B' => '乙'], 'answer' => ['A']],
            ['id' => 2, 'question' => '第二题', 'options' => ['A' => '丙', 'B' => '丁']],
        ],
    ]));
    $h->http->on('POST /api/v1/candidates/7/submissions', FakeHttpClient::json(200, [
        'passed' => true, 'credential' => 'INV-WEB-001', 'credential_type' => 'invitation_code',
    ]));
    $h->http->on('POST /api/users', FakeHttpClient::json(201, ['data' => ['id' => '42', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $h->http->on('GET /api/users/42', FakeHttpClient::json(200, ['data' => ['id' => '42', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $h->http->on('POST /api/token', FakeHttpClient::json(200, ['token' => 'flarum-web-token', 'userId' => '42']));

    $form = $h->send('GET', '/wap/exam');
    assert_same(200, $form->getStatusCode(), 'web exam form status');
    $formHtml = (string) $form->getBody();
    assert_contains('<form method="post" action="/wap/exam/register"', $formHtml, 'plain HTML registration form');
    assert_not_contains('<script', strtolower($formHtml), 'no JavaScript in web exam');
    assert_contains('name="channel" value="forum"', $formHtml, 'forum channel choice');
    assert_contains('name="channel" value="matrix"', $formHtml, 'matrix channel choice');
    $hidden = hidden_fields($formHtml);
    assert_array_has_key('form_ts', $hidden, 'form timestamp hidden field');
    assert_array_has_key('form_token', $hidden, 'form CSRF hidden field');

    $badToken = $h->sendForm('POST', '/wap/exam/register', [
        'form_ts' => $hidden['form_ts'], 'form_token' => 'tampered',
        'channel' => 'forum', 'username' => 'webuser', 'email' => 'web@example.com', 'password' => 'webpass123', 'categories' => '',
    ]);
    assert_same(400, $badToken->getStatusCode(), 'bad registration token rejected');
    assert_contains('表单已过期或校验失败', (string) $badToken->getBody(), 'token error page');
    assert_same(0, $h->http->count('POST', '/api/v1/candidates'), 'bad form token does not reach upstream');

    $register = $h->sendForm('POST', '/wap/exam/register', [
        'form_ts' => $hidden['form_ts'], 'form_token' => $hidden['form_token'],
        'channel' => 'forum', 'username' => 'webuser', 'email' => 'web@example.com',
        'password' => 'webpass123', 'categories' => 'IT, ACGN',
    ]);
    assert_same(302, $register->getStatusCode(), 'register redirects to paper');
    $location = $register->getHeaderLine('Location');
    assert_contains('/wap/exam/paper?', $location, 'paper location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $sid = $query['session_id'] ?? '';
    $token = $query['token'] ?? '';
    assert_true(is_string($sid) && str_starts_with($sid, 'exs_'), 'session id issued');
    assert_true(is_string($token) && strlen($token) === 64, 'flow token issued');

    $row = $h->sessionRow($sid);
    assert_same('wap', $row['client_channel'], 'web client channel stored');
    assert_same('forum', $row['channel'], 'forum channel stored');
    $upReg = $h->http->lastRequest('POST', '/api/v1/candidates');
    $upRegBody = json_decode((string) $upReg['body'], true);
    assert_same('forum', $upRegBody['channel'] ?? null, 'b18 channel');
    assert_same(['IT', 'ACGN'], $upRegBody['categories'] ?? null, 'comma separated categories parsed');
    assert_contains('(channel=wap)', (string) ($upReg['headers']['User-Agent'] ?? ''), 'web channel UA');

    $paper = $h->send('GET', $location);
    assert_same(200, $paper->getStatusCode(), 'web paper page status');
    $paperHtml = (string) $paper->getBody();
    assert_contains('<form method="post" action="/wap/exam/submit"', $paperHtml, 'plain HTML answer form');
    assert_not_contains('<script', strtolower($paperHtml), 'no JavaScript on paper page');
    assert_contains('name="answers[1][]"', $paperHtml, 'checkbox answer input');
    assert_contains('value="A"', $paperHtml, 'option value');
    assert_contains('&lt;script&gt;', $paperHtml, 'question HTML escaped by Safe Mode');
    assert_contains('考试时长：20 分钟', $paperHtml, 'duration shown');
    $paperHidden = hidden_fields($paperHtml);
    assert_same($sid, $paperHidden['session_id'] ?? null, 'paper hidden session');
    assert_same($token, $paperHidden['token'] ?? null, 'paper hidden flow token');
    assert_same('5', $paperHidden['paper_id'] ?? null, 'paper hidden paper id');

    // Empty answers re-render the paper form instead of calling upstream.
    $emptySubmit = $h->sendForm('POST', '/wap/exam/submit', ['session_id' => $sid, 'token' => $token, 'paper_id' => '5']);
    assert_same(422, $emptySubmit->getStatusCode(), 'empty answers status');
    assert_contains('请至少选择一题', (string) $emptySubmit->getBody(), 'empty answers error');
    assert_contains('name="answers[1][]"', (string) $emptySubmit->getBody(), 'paper form re-rendered');
    assert_same(0, $h->http->count('POST', '/api/v1/candidates/7/submissions'), 'empty answers do not reach upstream');

    $submit = $h->sendForm('POST', '/wap/exam/submit', [
        'session_id' => $sid, 'token' => $token, 'paper_id' => '5',
        'answers' => ['1' => ['A'], '2' => ['B']],
    ]);
    assert_same(200, $submit->getStatusCode(), 'web submit status: ' . substr((string) $submit->getBody(), 0, 400));
    $resultHtml = (string) $submit->getBody();
    assert_contains('测试通过，已自动完成论坛注册。', $resultHtml, 'passed heading');
    assert_contains('flarum-web-token', $resultHtml, 'login token shown');
    assert_contains('论坛用户 ID：42', $resultHtml, 'forum user id shown');
    assert_not_contains('INV-WEB-001', $resultHtml, 'invitation code not exposed');
    assert_not_contains('<script', strtolower($resultHtml), 'no JavaScript on result page');

    $row = $h->sessionRow($sid);
    assert_same('completed', $row['status'], 'web session completed');
    assert_same(42, (int) $row['forum_user_id'], 'forum user id stored');
    assert_same(null, $row['password_enc'], 'password cleared after registration');
    $flarumCreate = json_decode((string) $h->http->lastRequest('POST', '/api/users')['body'], true);
    assert_same('webpass123', $flarumCreate['data']['attributes']['password'] ?? null, 'Flarum gets the web password');
    assert_same('INV-WEB-001', $flarumCreate['data']['attributes']['fof-doorkey'] ?? null, 'invite code passed to Flarum');

    $badPaper = $h->send('GET', '/wap/exam/paper?session_id=' . rawurlencode($sid) . '&token=bad');
    assert_same(400, $badPaper->getStatusCode(), 'bad flow token rejected on paper');
    assert_contains('链接无效或已过期', (string) $badPaper->getBody(), 'bad flow token message');
});

test('WAP web exam matrix flow returns a registration token on the server-rendered result page', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 8, 'paper_id' => 6]));
    $h->http->on('GET /api/v1/candidates/8/paper', FakeHttpClient::json(200, [
        'paper_id' => 6, 'duration_minutes' => 15,
        'questions' => [['id' => 11, 'question' => '矩阵题', 'options' => ['A' => '一', 'B' => '二']]],
    ]));
    $h->http->on('POST /api/v1/candidates/8/submissions', FakeHttpClient::json(200, [
        'passed' => true, 'registration_token' => 'MATRIX-WEB-TOKEN-1',
    ]));

    $formHtml = (string) $h->send('GET', '/wap/exam')->getBody();
    $hidden = hidden_fields($formHtml);
    $register = $h->sendForm('POST', '/wap/exam/register', [
        'form_ts' => $hidden['form_ts'], 'form_token' => $hidden['form_token'],
        'channel' => 'matrix', 'username' => 'matrix-web', 'email' => '', 'password' => '', 'categories' => '',
    ]);
    assert_same(302, $register->getStatusCode(), 'matrix web register redirect');
    $location = $register->getHeaderLine('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $sid = $query['session_id'] ?? '';
    $token = $query['token'] ?? '';

    $paper = $h->send('GET', $location);
    assert_same(200, $paper->getStatusCode(), 'matrix paper page status');
    assert_contains('name="answers[11][]"', (string) $paper->getBody(), 'matrix checkbox rendered');

    $submit = $h->sendForm('POST', '/wap/exam/submit', [
        'session_id' => $sid, 'token' => $token, 'paper_id' => '6',
        'answers' => ['11' => ['A']],
    ]);
    assert_same(200, $submit->getStatusCode(), 'matrix web submit status: ' . substr((string) $submit->getBody(), 0, 400));
    $resultHtml = (string) $submit->getBody();
    assert_contains('测试通过，已获得 Matrix 注册凭证。', $resultHtml, 'matrix result heading');
    assert_contains('MATRIX-WEB-TOKEN-1', $resultHtml, 'matrix token shown to web user');
    assert_not_contains('<script', strtolower($resultHtml), 'no JavaScript on matrix result');

    $row = $h->sessionRow($sid);
    assert_same('matrix', $row['channel'], 'matrix web session channel');
    assert_same('wap', $row['client_channel'], 'matrix web client channel');
    assert_same('completed', $row['status'], 'matrix web session completed');
    assert_same('', $row['password_hash'], 'matrix web has no password');
    foreach ($h->http->requests as $request) {
        assert_true(!str_starts_with($request['path'], '/api/users') && $request['path'] !== '/api/token', 'matrix web flow never calls Flarum');
    }
    $upReg = json_decode((string) $h->http->lastRequest('POST', '/api/v1/candidates')['body'], true);
    assert_same('matrix', $upReg['channel'] ?? null, 'matrix channel forwarded');
    assert_array_not_has_key('email', $upReg, 'empty email omitted');
    assert_array_not_has_key('password', $upReg, 'password omitted');
});

test('WAP web exam pending activation can be refreshed from the status page', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 10, 'paper_id' => 8]));
    $h->http->on('GET /api/v1/candidates/10/paper', FakeHttpClient::json(200, [
        'paper_id' => 8, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/10/submissions', FakeHttpClient::json(200, ['passed' => true, 'invitation_code' => 'INV-WEB-PENDING']));
    $h->http->on('POST /api/users', FakeHttpClient::json(201, ['data' => ['id' => '43', 'type' => 'users', 'attributes' => ['isActivated' => false]]]));
    $activated = false;
    $h->http->on('GET /api/users/43', function () use (&$activated): \B18Retro\Support\HttpResponse {
        return FakeHttpClient::json(200, ['data' => ['id' => '43', 'type' => 'users', 'attributes' => ['isActivated' => $activated]]]);
    });
    $h->http->on('POST /api/token', FakeHttpClient::json(200, ['token' => 'should-not-be-called']));

    $formHtml = (string) $h->send('GET', '/wap/exam')->getBody();
    $hidden = hidden_fields($formHtml);
    $register = $h->sendForm('POST', '/wap/exam/register', [
        'form_ts' => $hidden['form_ts'], 'form_token' => $hidden['form_token'],
        'channel' => 'forum', 'username' => 'webpending', 'email' => 'webpending@example.com',
        'password' => 'webpending123', 'categories' => '',
    ]);
    $location = $register->getHeaderLine('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $sid = $query['session_id'] ?? '';
    $token = $query['token'] ?? '';

    $submit = $h->sendForm('POST', '/wap/exam/submit', [
        'session_id' => $sid, 'token' => $token, 'paper_id' => '8', 'answers' => ['1' => ['A']],
    ]);
    assert_same(200, $submit->getStatusCode(), 'pending web submit status');
    $resultHtml = (string) $submit->getBody();
    assert_contains('等待邮箱激活', $resultHtml, 'pending result heading');
    assert_contains('刷新激活状态', $resultHtml, 'status refresh action');
    assert_same(1, preg_match('#href="(/wap/exam/status\?[^"]+)"#', $resultHtml, $statusMatch), 'status link present');
    $statusUrl = html_entity_decode($statusMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $pendingPage = $h->send('GET', $statusUrl);
    assert_same(200, $pendingPage->getStatusCode(), 'status page pending status');
    assert_contains('等待邮箱激活', (string) $pendingPage->getBody(), 'status page still pending');

    $activated = true;
    $activePage = $h->send('GET', $statusUrl);
    assert_same(200, $activePage->getStatusCode(), 'status page active status');
    $activeHtml = (string) $activePage->getBody();
    assert_contains('论坛账号已激活', $activeHtml, 'activated heading');
    assert_contains('进入社区论坛', $activeHtml, 'forum link after activation');
    assert_same('completed', $h->sessionRow($sid)['status'], 'web session completed after activation');
    assert_same(0, $h->http->count('POST', '/api/token'), 'no Flarum token requested for pending account');
});

test('WAP web exam offers a retry form when Flarum enrollment fails after passing', function (): void {
    $h = new Harness();
    $h->http->on('POST /api/v1/candidates', FakeHttpClient::json(200, ['candidate_id' => 11, 'paper_id' => 9]));
    $h->http->on('GET /api/v1/candidates/11/paper', FakeHttpClient::json(200, [
        'paper_id' => 9, 'duration_minutes' => 20,
        'questions' => [['id' => 1, 'question' => '题', 'options' => ['A' => '甲']]],
    ]));
    $h->http->on('POST /api/v1/candidates/11/submissions', FakeHttpClient::json(200, ['passed' => true, 'invitation_code' => 'INV-WEB-RETRY']));
    $failUsers = true;
    $h->http->on('POST /api/users', function () use (&$failUsers): \B18Retro\Support\HttpResponse {
        if ($failUsers) {
            return FakeHttpClient::json(500, ['errors' => [['detail' => 'temporary outage']]]);
        }

        return FakeHttpClient::json(201, ['data' => ['id' => '44', 'type' => 'users', 'attributes' => ['isActivated' => true]]]);
    });
    $h->http->on('GET /api/users/44', FakeHttpClient::json(200, ['data' => ['id' => '44', 'type' => 'users', 'attributes' => ['isActivated' => true]]]));
    $h->http->on('POST /api/token', FakeHttpClient::json(200, ['token' => 'web-retry-token']));

    $formHtml = (string) $h->send('GET', '/wap/exam')->getBody();
    $hidden = hidden_fields($formHtml);
    $register = $h->sendForm('POST', '/wap/exam/register', [
        'form_ts' => $hidden['form_ts'], 'form_token' => $hidden['form_token'],
        'channel' => 'forum', 'username' => 'webretry', 'email' => 'webretry@example.com',
        'password' => 'webretry123', 'categories' => '',
    ]);
    parse_str((string) parse_url($register->getHeaderLine('Location'), PHP_URL_QUERY), $query);
    $sid = $query['session_id'] ?? '';
    $token = $query['token'] ?? '';

    $fields = ['session_id' => $sid, 'token' => $token, 'paper_id' => '9', 'answers' => ['1' => ['A']]];
    $first = $h->sendForm('POST', '/wap/exam/submit', $fields);
    assert_same(502, $first->getStatusCode(), 'Flarum failure status');
    $retryHtml = (string) $first->getBody();
    assert_contains('重试完成注册', $retryHtml, 'retry button rendered');
    assert_contains('测试已通过，但论坛注册尚未完成', $retryHtml, 'retry explanation rendered');
    assert_contains('name="answers[1][]"', $retryHtml, 'answers preserved in retry form');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/11/submissions'), 'upstream submission called once');
    assert_same('passed', $h->sessionRow($sid)['status'], 'credential persisted after failure');

    $failUsers = false;
    $retry = $h->sendForm('POST', '/wap/exam/submit', $fields);
    assert_same(200, $retry->getStatusCode(), 'web retry status: ' . substr((string) $retry->getBody(), 0, 300));
    assert_contains('web-retry-token', (string) $retry->getBody(), 'retry result token');
    assert_same(1, $h->http->count('POST', '/api/v1/candidates/11/submissions'), 'b18-exam never re-submitted');
    assert_same(2, $h->http->count('POST', '/api/users'), 'Flarum user create attempted twice only');
    assert_same('completed', $h->sessionRow($sid)['status'], 'session completed after retry');
});

test('WAP forum login, reply, new discussion and logout use the Flarum user API', function (): void {
    $h = new Harness();

    $postsByDiscussion = [
        5 => [[
            'id' => '101', 'type' => 'posts',
            'attributes' => [
                'content' => '你好 **世界**',
                'contentHtml' => '<p>你好 <strong>世界</strong></p>',
                'createdAt' => '2026-12-19T10:00:00Z',
                'number' => 1,
            ],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
            ],
        ]],
        6 => [],
    ];

    $h->http->on('GET /api/discussions', FakeHttpClient::json(200, [
        'data' => [[
            'id' => '5', 'type' => 'discussions',
            'attributes' => ['title' => '欢迎来到十八桥', 'commentCount' => 1, 'lastPostedAt' => '2026-12-19T10:00:00Z'],
            'relationships' => ['firstPost' => ['data' => ['type' => 'posts', 'id' => '101']]],
        ]],
    ]));
    $h->http->on('GET /api/posts/101', FakeHttpClient::json(200, [
        'data' => [
            'id' => '101', 'type' => 'posts',
            'attributes' => [
                'content' => '你好 **世界**',
                'contentHtml' => '<p>你好 <strong>世界</strong></p>',
                'createdAt' => '2026-12-19T10:00:00Z',
                'number' => 1,
            ],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
            ],
        ],
        'included' => [
            ['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']],
            ['id' => '5', 'type' => 'discussions', 'attributes' => ['title' => '欢迎来到十八桥']],
        ],
    ]));
    $h->http->on('GET /api/posts/301', FakeHttpClient::json(200, [
        'data' => [
            'id' => '301', 'type' => 'posts',
            'attributes' => [
                'content' => '正文 **内容**',
                'contentHtml' => '<p>正文 <strong>内容</strong></p>',
                'createdAt' => '2026-12-19T12:00:00Z',
                'number' => 1,
            ],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '6']],
            ],
        ],
        'included' => [
            ['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']],
            ['id' => '6', 'type' => 'discussions', 'attributes' => ['title' => '新的讨论']],
        ],
    ]));
    $h->http->on('GET /api/posts', function (string $method, string $url, array $headers, ?string $body) use (&$postsByDiscussion): \B18Retro\Support\HttpResponse {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $discussionId = (int) ($query['filter']['discussion'] ?? 0);

        return FakeHttpClient::json(200, [
            'data' => $postsByDiscussion[$discussionId] ?? [],
            'included' => [['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']]],
        ]);
    });
    $h->http->on('POST /api/token', function (string $method, string $url, array $headers, ?string $body): \B18Retro\Support\HttpResponse {
        $json = json_decode((string) $body, true);
        if (($json['identification'] ?? '') !== 'alice' || ($json['password'] ?? '') !== 'secret123') {
            return FakeHttpClient::json(401, ['errors' => [['detail' => 'Bad credentials']]]);
        }

        return FakeHttpClient::json(200, ['token' => 'user-token-alice', 'userId' => 42]);
    });
    $h->http->on('GET /api/users/42', FakeHttpClient::json(200, [
        'data' => ['id' => '42', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice', 'isActivated' => true]],
    ]));
    $h->http->on('POST /api/posts', function (string $method, string $url, array $headers, ?string $body) use (&$postsByDiscussion): \B18Retro\Support\HttpResponse {
        if (($headers['Authorization'] ?? '') !== 'Token user-token-alice') {
            return FakeHttpClient::json(401, ['errors' => [['detail' => 'Not authenticated']]]);
        }
        $json = json_decode((string) $body, true);
        $discussionId = (int) ($json['data']['relationships']['discussion']['data']['id'] ?? 0);
        $content = (string) ($json['data']['attributes']['content'] ?? '');
        $postsByDiscussion[$discussionId][] = [
            'id' => '202', 'type' => 'posts',
            'attributes' => ['content' => $content, 'createdAt' => '2026-12-19T11:00:00Z', 'number' => 2],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $discussionId]],
            ],
        ];

        return FakeHttpClient::json(201, ['data' => ['id' => '202', 'type' => 'posts']]);
    });
    $h->http->on('POST /api/discussions', function (string $method, string $url, array $headers, ?string $body) use (&$postsByDiscussion): \B18Retro\Support\HttpResponse {
        if (($headers['Authorization'] ?? '') !== 'Token user-token-alice') {
            return FakeHttpClient::json(401, ['errors' => [['detail' => 'Not authenticated']]]);
        }
        $json = json_decode((string) $body, true);
        $content = (string) ($json['data']['attributes']['content'] ?? '');
        $postsByDiscussion[6] = [[
            'id' => '301', 'type' => 'posts',
            'attributes' => ['content' => $content, 'createdAt' => '2026-12-19T12:00:00Z', 'number' => 1],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '6']],
            ],
        ]];

        return FakeHttpClient::json(201, [
            'data' => [
                'id' => '6', 'type' => 'discussions',
                'relationships' => ['firstPost' => ['data' => ['type' => 'posts', 'id' => '301']]],
            ],
        ]);
    });

    // Guest views: login prompt, no reply form.
    $guestForum = $h->send('GET', '/wap/forum');
    assert_same(200, $guestForum->getStatusCode(), 'guest forum status');
    $guestForumHtml = (string) $guestForum->getBody();
    assert_contains('未登录', $guestForumHtml, 'guest account bar');
    assert_contains('登录论坛', $guestForumHtml, 'guest login link');
    assert_not_contains('href="/wap/forum/new"', $guestForumHtml, 'guest cannot open new discussion form');

    $guestThread = $h->send('GET', '/wap/forum/posts/101');
    assert_same(200, $guestThread->getStatusCode(), 'guest thread status');
    $guestThreadHtml = (string) $guestThread->getBody();
    assert_contains('参与讨论', $guestThreadHtml, 'guest reply prompt');
    assert_contains('/wap/forum/login?next=', $guestThreadHtml, 'login link with next');
    assert_not_contains('<form method="post" action="/wap/forum/reply"', $guestThreadHtml, 'guest sees no reply form');
    assert_contains('你好 <strong>世界</strong>', $guestThreadHtml, 'thread renders post markdown');

    // Login form + invalid credentials.
    $loginPage = $h->send('GET', '/wap/forum/login?next=' . rawurlencode('/wap/forum/posts/101'));
    assert_same(200, $loginPage->getStatusCode(), 'login page status');
    $loginHtml = (string) $loginPage->getBody();
    assert_contains('<form method="post" action="/wap/forum/login"', $loginHtml, 'login form action');
    $loginHidden = hidden_fields($loginHtml);
    assert_array_has_key('form_ts', $loginHidden, 'login timestamp token');
    assert_array_has_key('form_token', $loginHidden, 'login form token');
    assert_same('/wap/forum/posts/101', $loginHidden['next'] ?? null, 'login next preserved');

    $badLogin = $h->sendForm('POST', '/wap/forum/login', [
        'form_ts' => $loginHidden['form_ts'], 'form_token' => $loginHidden['form_token'],
        'next' => '/wap/forum/posts/101', 'identification' => 'alice', 'password' => 'wrong',
    ]);
    assert_same(401, $badLogin->getStatusCode(), 'invalid login status');
    assert_contains('用户名或密码错误', (string) $badLogin->getBody(), 'invalid login message');
    assert_same('', $badLogin->getHeaderLine('Set-Cookie'), 'no cookie on failed login');

    // Valid login sets HttpOnly cookie and redirects to next.
    $login = $h->sendForm('POST', '/wap/forum/login', [
        'form_ts' => $loginHidden['form_ts'], 'form_token' => $loginHidden['form_token'],
        'next' => '/wap/forum/posts/101', 'identification' => 'alice', 'password' => 'secret123',
    ]);
    assert_same(302, $login->getStatusCode(), 'login redirect status');
    assert_same('/wap/forum/posts/101', $login->getHeaderLine('Location'), 'login redirects to next');
    $setCookie = $login->getHeaderLine('Set-Cookie');
    assert_contains('forum_session=', $setCookie, 'session cookie set');
    assert_contains('HttpOnly', $setCookie, 'cookie is HttpOnly');
    assert_same(1, preg_match('/forum_session=([a-f0-9]{64})/', $setCookie, $cookieMatch), 'session cookie format');
    $cookie = 'forum_session=' . $cookieMatch[1];
    $cookieHeader = ['Cookie' => $cookie];

    $stmt = $h->pdo()->query("SELECT * FROM forum_session");
    $rows = $stmt->fetchAll();
    assert_same(1, count($rows), 'forum session row stored');
    assert_not_contains('user-token-alice', (string) $rows[0]['token_enc'], 'Flarum token encrypted at rest');
    $fieldCipher = new FieldCipher(FieldCipher::decodeBase64Key($h->fieldKey));
    assert_same('user-token-alice', $fieldCipher->decrypt((string) $rows[0]['token_enc']), 'stored forum token decrypts');

    // Logged-in thread shows account bar + reply form.
    $thread = $h->send('GET', '/wap/forum/posts/101', null, $cookieHeader);
    assert_same(200, $thread->getStatusCode(), 'logged-in thread status');
    $threadHtml = (string) $thread->getBody();
    assert_contains('已登录', $threadHtml, 'logged-in account bar');
    assert_contains('alice', $threadHtml, 'logged-in username');
    assert_contains('<form method="post" action="/wap/forum/reply"', $threadHtml, 'reply form present');
    $threadHidden = hidden_fields($threadHtml);
    assert_same('5', $threadHidden['discussion_id'] ?? null, 'reply discussion id hidden');
    assert_same('101', $threadHidden['post_id'] ?? null, 'reply root post id hidden');
    assert_true(isset($threadHidden['csrf_token']) && $threadHidden['csrf_token'] !== '', 'reply csrf token present');

    // Invalid CSRF does not call Flarum.
    $badReply = $h->sendForm('POST', '/wap/forum/reply', [
        'csrf_token' => 'bad', 'discussion_id' => '5', 'post_id' => '101', 'content' => '不应提交',
    ], [], $cookieHeader);
    assert_same(400, $badReply->getStatusCode(), 'bad reply csrf status');
    assert_contains('操作校验失败', (string) $badReply->getBody(), 'bad reply csrf message');
    assert_same(0, $h->http->count('POST', '/api/posts'), 'bad csrf does not post to Flarum');

    // Empty reply re-renders with error and does not call Flarum.
    $emptyReply = $h->sendForm('POST', '/wap/forum/reply', [
        'csrf_token' => $threadHidden['csrf_token'], 'discussion_id' => '5', 'post_id' => '101', 'content' => '   ',
    ], [], $cookieHeader);
    assert_same(422, $emptyReply->getStatusCode(), 'empty reply status');
    assert_contains('回复内容不能为空', (string) $emptyReply->getBody(), 'empty reply message');
    assert_same(0, $h->http->count('POST', '/api/posts'), 'empty reply does not post to Flarum');

    // Valid reply uses the user token, not the admin key.
    $reply = $h->sendForm('POST', '/wap/forum/reply', [
        'csrf_token' => $threadHidden['csrf_token'], 'discussion_id' => '5', 'post_id' => '101', 'content' => '这是 **回复** 内容',
    ], [], $cookieHeader);
    assert_same(302, $reply->getStatusCode(), 'reply redirect status: ' . substr((string) $reply->getBody(), 0, 300));
    assert_same('/wap/forum/posts/101#post-202', $reply->getHeaderLine('Location'), 'reply redirects to new post anchor');
    $replyReq = $h->http->lastRequest('POST', '/api/posts');
    assert_same('Token user-token-alice', $replyReq['headers']['Authorization'] ?? null, 'reply uses Flarum user token');
    $replyBody = json_decode((string) $replyReq['body'], true);
    assert_same('posts', $replyBody['data']['type'] ?? null, 'reply post type');
    assert_same('这是 **回复** 内容', $replyBody['data']['attributes']['content'] ?? null, 'reply content forwarded');
    assert_same('5', $replyBody['data']['relationships']['discussion']['data']['id'] ?? null, 'reply discussion relation');

    $threadAfterReply = $h->send('GET', '/wap/forum/posts/101', null, $cookieHeader);
    assert_same(200, $threadAfterReply->getStatusCode(), 'thread after reply status');
    $threadAfterHtml = (string) $threadAfterReply->getBody();
    assert_contains('这是 <strong>回复</strong> 内容', $threadAfterHtml, 'new reply rendered in thread');
    assert_contains('2 条帖子', $threadAfterHtml, 'thread post count updated');
    assert_contains('id="post-202"', $threadAfterHtml, 'reply anchor rendered');

    // Logged-in forum index has account bar and new discussion button.
    $forumLogged = $h->send('GET', '/wap/forum', null, $cookieHeader);
    $forumLoggedHtml = (string) $forumLogged->getBody();
    assert_contains('已登录', $forumLoggedHtml, 'forum index account bar');
    assert_contains('href="/wap/forum/new"', $forumLoggedHtml, 'new discussion link');
    assert_contains('action="/wap/forum/logout"', $forumLoggedHtml, 'logout form');

    // New discussion form + POST.
    $newPage = $h->send('GET', '/wap/forum/new', null, $cookieHeader);
    assert_same(200, $newPage->getStatusCode(), 'new discussion form status');
    $newHtml = (string) $newPage->getBody();
    assert_contains('<form method="post" action="/wap/forum/new"', $newHtml, 'new discussion form');
    $newHidden = hidden_fields($newHtml);
    assert_true(isset($newHidden['csrf_token']) && $newHidden['csrf_token'] !== '', 'new discussion csrf');

    $create = $h->sendForm('POST', '/wap/forum/new', [
        'csrf_token' => $newHidden['csrf_token'], 'title' => '新的讨论', 'content' => '正文 **内容**',
    ], [], $cookieHeader);
    assert_same(302, $create->getStatusCode(), 'new discussion redirect status: ' . substr((string) $create->getBody(), 0, 300));
    assert_same('/wap/forum/posts/301', $create->getHeaderLine('Location'), 'new discussion redirects to first post');
    $discussionReq = $h->http->lastRequest('POST', '/api/discussions');
    assert_same('Token user-token-alice', $discussionReq['headers']['Authorization'] ?? null, 'new discussion uses user token');
    $discussionBody = json_decode((string) $discussionReq['body'], true);
    assert_same('discussions', $discussionBody['data']['type'] ?? null, 'new discussion type');
    assert_same('新的讨论', $discussionBody['data']['attributes']['title'] ?? null, 'new discussion title');
    assert_same('正文 **内容**', $discussionBody['data']['attributes']['content'] ?? null, 'new discussion content');

    $newThread = $h->send('GET', '/wap/forum/posts/301', null, $cookieHeader);
    assert_same(200, $newThread->getStatusCode(), 'new discussion thread status');
    assert_contains('新的讨论', (string) $newThread->getBody(), 'new discussion title rendered');
    assert_contains('正文 <strong>内容</strong>', (string) $newThread->getBody(), 'new discussion body rendered');

    // Logout destroys session and clears cookie.
    $logout = $h->sendForm('POST', '/wap/forum/logout', ['csrf_token' => $newHidden['csrf_token']], [], $cookieHeader);
    assert_same(302, $logout->getStatusCode(), 'logout redirect status');
    assert_same('/wap/forum', $logout->getHeaderLine('Location'), 'logout redirect location');
    assert_contains('Max-Age=0', $logout->getHeaderLine('Set-Cookie'), 'logout clears cookie');
    assert_same(0, (int) $h->pdo()->query('SELECT COUNT(*) FROM forum_session')->fetchColumn(), 'forum session deleted');

    $afterLogout = $h->send('GET', '/wap/forum', null, $cookieHeader);
    assert_contains('未登录', (string) $afterLogout->getBody(), 'old cookie no longer logged in');

    // Guest POST reply is rejected before reaching Flarum.
    $guestReply = $h->sendForm('POST', '/wap/forum/reply', [
        'csrf_token' => 'x', 'discussion_id' => '5', 'post_id' => '101', 'content' => 'guest',
    ]);
    assert_same(401, $guestReply->getStatusCode(), 'guest reply status');
    assert_contains('请先登录论坛后再回复', (string) $guestReply->getBody(), 'guest reply message');
    assert_same(1, $h->http->count('POST', '/api/posts'), 'only one valid reply reached Flarum');
});

test('Flarum 1.x compatibility: isEmailConfirmed login, contentHtml fallback and discussion include fallback', function (): void {
    $h = new Harness();
    $h->http->on('GET /api/posts/101', FakeHttpClient::json(200, [
        'data' => [
            'id' => '101', 'type' => 'posts',
            'attributes' => [
                // Flarum 1.x PostSerializer omits raw `content` when the actor cannot edit;
                // contentHtml is the only payload available in that case.
                'contentHtml' => '<h2>旧版标题</h2><p>正文 <a href="https://ok.test" onclick="evil()">链接</a></p><blockquote><p>引用</p></blockquote><pre><code class="language-php">echo 1;</code></pre><script>alert(1)</script>',
                'createdAt' => '2026-12-19T10:00:00Z',
                'editedAt' => null,
                'number' => 1,
                'contentType' => 'comment',
            ],
            'relationships' => [
                'user' => ['data' => ['type' => 'users', 'id' => '9']],
                'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
            ],
        ],
        'included' => [
            ['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']],
            ['id' => '5', 'type' => 'discussions', 'attributes' => ['title' => '欢迎来到十八桥']],
        ],
    ]));
    // Simulate a deployment where filter[discussion] is rejected; the module should
    // fall back to GET /api/discussions/{id}?include=posts,posts.user (Flarum 1.x shape).
    $h->http->on('GET /api/posts', FakeHttpClient::json(400, ['errors' => [['code' => 'invalid_parameter', 'detail' => 'Invalid filter']]]));
    $h->http->on('GET /api/discussions/5', FakeHttpClient::json(200, [
        'data' => ['id' => '5', 'type' => 'discussions', 'attributes' => ['title' => '欢迎来到十八桥']],
        'included' => [
            ['id' => '9', 'type' => 'users', 'attributes' => ['username' => 'alice', 'displayName' => 'Alice']],
            ['id' => '10', 'type' => 'users', 'attributes' => ['username' => 'bob', 'displayName' => 'bob']],
            [
                'id' => '101', 'type' => 'posts',
                'attributes' => ['number' => 1, 'contentType' => 'comment', 'contentHtml' => '<p>root</p>', 'createdAt' => '2026-12-19T10:00:00Z'],
                'relationships' => [
                    'user' => ['data' => ['type' => 'users', 'id' => '9']],
                    'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
                ],
            ],
            [
                'id' => '102', 'type' => 'posts',
                'attributes' => ['number' => 2, 'contentType' => 'comment', 'content' => '旧版回复 **内容**', 'createdAt' => '2026-12-19T10:05:00Z'],
                'relationships' => [
                    'user' => ['data' => ['type' => 'users', 'id' => '10']],
                    'discussion' => ['data' => ['type' => 'discussions', 'id' => '5']],
                ],
            ],
            [
                'id' => '103', 'type' => 'posts',
                'attributes' => ['number' => 3, 'contentType' => 'discussionRenamed', 'content' => '{"title":"old"}', 'createdAt' => '2026-12-19T10:06:00Z'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '5']]],
            ],
        ],
    ]));
    $h->http->on('POST /api/token', function (string $method, string $url, array $headers, ?string $body): \B18Retro\Support\HttpResponse {
        $json = json_decode((string) $body, true);
        if (($json['identification'] ?? '') !== 'alice' || ($json['password'] ?? '') !== 'secret123') {
            return FakeHttpClient::json(401, ['errors' => [['detail' => 'Bad credentials']]]);
        }

        return FakeHttpClient::json(200, ['token' => 'legacy-user-token', 'userId' => 42]);
    });
    $h->http->on('GET /api/users/42', FakeHttpClient::json(200, [
        'data' => ['id' => '42', 'type' => 'users', 'attributes' => [
            // Flarum 1.x exposes isEmailConfirmed instead of 2.x's isActivated.
            'username' => 'legacy_alice', 'displayName' => 'Legacy Alice', 'isEmailConfirmed' => true,
        ]],
    ]));

    $flarum = new \B18Retro\Service\Flarum($h->http, 'https://forum.test', 'flarum-key', '1', 'b18-retro/test (flarum)', 10);
    $auth = $flarum->login('alice', 'secret123');
    assert_same('legacy-user-token', $auth->token, '1.x login token parsed');
    assert_same(42, $auth->userId, '1.x login user id parsed');
    assert_same('legacy_alice', $auth->username, '1.x username parsed');

    $thread = $h->send('GET', '/wap/forum/posts/101');
    assert_same(200, $thread->getStatusCode(), '1.x fallback thread status: ' . substr((string) $thread->getBody(), 0, 400));
    $html = (string) $thread->getBody();
    assert_contains('<h2>旧版标题</h2>', $html, '1.x contentHtml heading preserved');
    assert_contains('<blockquote><p>引用</p></blockquote>', $html, '1.x contentHtml blockquote preserved');
    assert_contains('<pre><code>echo 1;</code></pre>', $html, '1.x contentHtml code block preserved');
    assert_contains('<a href="https://ok.test">链接</a>', $html, '1.x fallback keeps safe anchor without attributes');
    assert_not_contains('onclick', $html, '1.x fallback strips event handlers');
    assert_not_contains('<script', strtolower($html), '1.x fallback strips scripts');
    assert_contains('旧版回复 <strong>内容</strong>', $html, 'reply loaded through discussion include fallback');
    assert_contains('bob', $html, 'fallback included user author parsed');
    assert_contains('2 条帖子', $html, 'event posts filtered from thread count');

    $fallbackReq = $h->http->lastRequest('GET', '/api/discussions/5');
    assert_true($fallbackReq !== null, 'discussion include fallback requested');
    assert_contains('include=posts,posts.user', urldecode((string) ($fallbackReq['query'] ?? '')), 'posts and posts.user included');
});

test('rate limiting, expired tokens and invalid tokens', function (): void {
    $h = new Harness(['rate_limit' => ['handshake' => 2, 'window' => 60]]);
    $d1 = $h->handshake();
    $d2 = $h->handshake();
    assert_true($d1['token'] !== $d2['token'], 'fresh token each handshake');
    $cipher = new FieldCipher($h->channelKeysRaw['nds']);
    $third = $h->send('POST', '/api/wap/v1/auth/handshake', [
        'channel' => 'nds', 'client_nonce_enc' => $cipher->encrypt('another-nonce-123'),
    ]);
    $rateBody = assert_error_envelope($third, 429, 'rate_limited');
    assert_true((int) $third->getHeaderLine('Retry-After') >= 1, 'Retry-After header');
    assert_same('2', $third->getHeaderLine('X-RateLimit-Limit'), 'rate limit header');

    $now = time();
    $expiredToken = JWT::encode([
        'sub' => 'dev_expired', 'ch' => 'nds', 'sid' => null, 'jti' => bin2hex(random_bytes(16)),
        'iat' => $now - 3600, 'exp' => $now - 10, 'iss' => 'b18-retro',
    ], $h->secret, 'HS256');
    $expired = $h->send('GET', '/api/wap/v1/exam/paper?session_id=exs_x', null, $h->bearer($expiredToken));
    assert_error_envelope($expired, 401, 'token_expired');

    $invalid = $h->send('GET', '/api/wap/v1/exam/paper?session_id=exs_x', null, ['Authorization' => 'Bearer not-a-jwt']);
    assert_error_envelope($invalid, 401, 'invalid_token');

    $missing = $h->send('GET', '/api/wap/v1/exam/paper?session_id=exs_x');
    assert_error_envelope($missing, 401, 'missing_token');
});

// ---------------------------------------------------------------------------

$passed = 0;
$failed = 0;
foreach ($GLOBALS['tests'] as [$name, $fn]) {
    try {
        $fn();
        $passed++;
        fwrite(STDOUT, "PASS  {$name}\n");
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "FAIL  {$name}\n      " . get_class($e) . ': ' . $e->getMessage() . "\n      at " . $e->getFile() . ':' . $e->getLine() . "\n");
    }
}
fwrite(STDOUT, sprintf("\n%d passed, %d failed\n", $passed, $failed));
exit($failed === 0 ? 0 : 1);
