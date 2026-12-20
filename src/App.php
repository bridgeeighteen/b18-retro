<?php

declare(strict_types=1);

namespace B18Retro;

use B18Retro\Middleware\JsonErrorHandler;
use B18Retro\Middleware\SecurityHeadersMiddleware;
use B18Retro\Repository\ForumCacheRepository;
use B18Retro\Repository\JtiRepository;
use B18Retro\Repository\RateLimitRepository;
use B18Retro\Routes\AuthRoutes;
use B18Retro\Routes\ExamRoutes;
use B18Retro\Routes\WapRoutes;
use B18Retro\Routes\WebExamRoutes;
use B18Retro\Service\B18ExamClient;
use B18Retro\Service\ChannelKeyRing;
use B18Retro\Service\ExamAttempt;
use B18Retro\Service\FieldCipher;
use B18Retro\Service\Flarum;
use B18Retro\Service\ForumPortalSession;
use B18Retro\Service\ForumPostReader;
use B18Retro\Service\LearnResourceProvider;
use B18Retro\Service\MarkdownPreparser;
use B18Retro\Service\NullLearnResourceProvider;
use B18Retro\Service\PaperService;
use B18Retro\Service\PortalPage;
use B18Retro\Service\TokenService;
use B18Retro\Service\WebFlowToken;
use B18Retro\Support\Configuration;
use B18Retro\Support\CurlHttpClient;
use B18Retro\Support\Database;
use B18Retro\Support\HttpClientInterface;
use Slim\App as SlimApp;
use Slim\Factory\AppFactory;

final class App
{
    public const VERSION = '0.1.0';

    /**
     * Build the Slim application. Configuration owns defaults and invariants; callers may
     * pass a partial raw array (null entries fall back to defaults).
     *
     * @param array<string, mixed>|null $config
     */
    public static function create(
        ?array $config = null,
        ?LearnResourceProvider $learnProvider = null,
        ?HttpClientInterface $http = null,
    ): SlimApp {
        if ($config === null) {
            $config = require dirname(__DIR__) . '/config/services.php';
        }
        $config = Configuration::fromArray($config);

        $db = new Database($config->dbPath);
        $pdo = $db->pdo();

        $jtiRepository = new JtiRepository($pdo);
        $rateLimitRepository = new RateLimitRepository($pdo);
        $forumCache = new ForumCacheRepository($pdo);

        $fieldCipher = new FieldCipher($config->fieldKey);
        $channelKeyRing = new ChannelKeyRing($config->channelKeys);
        $tokens = new TokenService($config->jwtSecret, $config->jwtTtl, $config->jwtIssuer);

        $http ??= new CurlHttpClient();

        $exam = new B18ExamClient(
            $http,
            $config->examBaseUrl,
            $config->examApiKey,
            $config->examAuthHeader,
            $config->examAuthScheme,
            self::VERSION,
            $config->examTimeout,
        );

        $flarum = new Flarum(
            $http,
            $config->flarumBaseUrl,
            $config->flarumApiKey,
            $config->flarumAdminUserId,
            'b18-retro/' . self::VERSION . ' (flarum)',
            $config->flarumTimeout,
            $config->flarumInviteMode,
            $config->flarumInviteField,
            $config->flarumRelationshipName,
            $config->flarumRelationshipType,
        );

        $markdown = new MarkdownPreparser();
        $paperService = new PaperService($markdown);
        $attempts = new ExamAttempt(
            $pdo,
            $exam,
            $flarum,
            $fieldCipher,
            $channelKeyRing,
            $paperService,
            $config->sessionTtl,
        );
        $portal = new PortalPage();
        $flow = new WebFlowToken($config->jwtSecret);
        $postReader = new ForumPostReader(
            $flarum,
            new MarkdownPreparser(),
            $forumCache,
            $portal,
            $config->flarumCacheTtl,
        );
        $forumSessions = new ForumPortalSession($pdo, $fieldCipher, $flow, $config->flarumSessionTtl);
        $learn = $learnProvider ?? new NullLearnResourceProvider();

        $app = AppFactory::create();
        $app->addRoutingMiddleware();

        $errorMiddleware = $app->addErrorMiddleware($config->debug, true, true);
        $errorMiddleware->setDefaultErrorHandler(new JsonErrorHandler($portal));

        (new AuthRoutes(
            $tokens,
            $channelKeyRing,
            $rateLimitRepository,
            $config->handshakeRateLimit,
            $config->rateWindow,
            self::VERSION,
        ))->register($app);

        (new ExamRoutes(
            $tokens,
            $jtiRepository,
            $rateLimitRepository,
            $attempts,
            $paperService,
            $config->examRateLimit,
            $config->rateWindow,
        ))->register($app);

        (new WapRoutes(
            $flarum,
            $postReader,
            $portal,
            $learn,
            $forumSessions,
            $flow,
            $rateLimitRepository,
            $config->wapRateLimit,
            $config->rateWindow,
        ))->register($app);

        (new WebExamRoutes(
            $attempts,
            $flow,
            $portal,
            $rateLimitRepository,
            $config->examRateLimit,
            $config->rateWindow,
        ))->register($app);

        // Added last => outermost, so even error responses receive the security headers.
        $app->add(new SecurityHeadersMiddleware());

        return $app;
    }
}
