<?php
declare(strict_types=1);

use CommunityMapMaker\Auth\AuthService;
use CommunityMapMaker\Auth\AdminUserRepository;
use CommunityMapMaker\Auth\AdminUserService;
use CommunityMapMaker\Auth\AuditLogRepository;
use CommunityMapMaker\Auth\Database;
use CommunityMapMaker\Auth\Http;
use CommunityMapMaker\Auth\NativeMailer;
use CommunityMapMaker\Auth\ProjectAccessService;
use CommunityMapMaker\Auth\RateLimiter;
use CommunityMapMaker\Auth\TokenRepository;
use CommunityMapMaker\Auth\UserRepository;
use CommunityMapMaker\Activity\ActivityRepository;
use CommunityMapMaker\Activity\ActivitySchema;
use CommunityMapMaker\Activity\ActivityService;
use CommunityMapMaker\Activity\CsvActivityImport;
use CommunityMapMaker\Activity\ProjectRepository;
use CommunityMapMaker\Activity\ProjectService;

require_once __DIR__ . '/lib/Contracts.php';
require_once __DIR__ . '/lib/Database.php';
require_once __DIR__ . '/lib/UserRepository.php';
require_once __DIR__ . '/lib/AdminUserRepository.php';
require_once __DIR__ . '/lib/AuditLogRepository.php';
require_once __DIR__ . '/lib/TokenRepository.php';
require_once __DIR__ . '/lib/RateLimiter.php';
require_once __DIR__ . '/lib/NativeMailer.php';
require_once __DIR__ . '/lib/AuthService.php';
require_once __DIR__ . '/lib/ConsoleSession.php';
require_once __DIR__ . '/lib/AdminUserService.php';
require_once __DIR__ . '/lib/ProjectAccessService.php';
require_once __DIR__ . '/lib/Http.php';
require_once __DIR__ . '/lib/ExternalApps.php';
require_once __DIR__ . '/lib/ActivityRepository.php';
require_once __DIR__ . '/lib/ProjectRepository.php';
require_once __DIR__ . '/lib/ActivitySchema.php';
require_once __DIR__ . '/lib/ActivityService.php';
require_once __DIR__ . '/lib/OsmCoordinateResolver.php';
require_once __DIR__ . '/lib/ProjectService.php';
require_once __DIR__ . '/lib/OsmParkResolver.php';
require_once __DIR__ . '/lib/ParkPageService.php';
require_once __DIR__ . '/lib/CsvActivityImport.php';
require_once __DIR__ . '/lib/ThumbnailService.php';

try {
    $configFile = getenv('CMM_AUTH_CONFIG') ?: __DIR__ . '/config/config.php';
    if (!is_file($configFile)) {
        throw new RuntimeException('Backend config is missing. Copy config/config.example.php to config/config.php.');
    }
    $config = require $configFile;
    if (!is_array($config)) throw new RuntimeException('Backend config must return an array.');

    $authConfig = (array)($config['auth'] ?? []);
    $database = null;
    $databaseConfig = (array)($config['db'] ?? []);
    Http::prepare($authConfig, defined('CMM_EXTERNAL_APP_CORS')
        ? static function (string $origin) use (&$database, $databaseConfig): bool {
            $database ??= new Database($databaseConfig);
            return (new CommunityMapMaker\Auth\ExternalApps($database->pdo()))->allowsOrigin($origin);
        } : null);
    $database ??= new Database($databaseConfig);
    $userRepo = new UserRepository($database->pdo());
    $projectRepo = new ProjectRepository($database->pdo());
    $adminUserRepo = new AdminUserRepository($database->pdo());
    $authService = new AuthService(
        $userRepo,
        new TokenRepository($database->pdo()),
        new RateLimiter($database->pdo(), (string)($authConfig['rate_limit_secret'] ?? '')),
        $database,
        new NativeMailer((array)($config['mail'] ?? [])),
        $authConfig,
        $projectRepo,
        $adminUserRepo
    );

    $activityConfig = (array)($config['activity'] ?? []);
    $activitySchema = new ActivitySchema((array)($activityConfig['apps'] ?? []), $projectRepo);
    $activityRepo = new ActivityRepository($database->pdo());
    $activityService = new ActivityService(
        $activityRepo,
        $activitySchema,
        $database,
        new CommunityMapMaker\Activity\OsmCoordinateResolver((array)($activityConfig['coordinate_lookup'] ?? []))
    );
    $projectService = new ProjectService(
        $projectRepo,
        $activitySchema
    );
    $auditLogs = new AuditLogRepository($database->pdo());
    $adminUsers = new AdminUserService($adminUserRepo, $authService, $auditLogs, $database);
    $projectAccess = new ProjectAccessService($adminUserRepo);

    return [
        'auth' => $authService,
        'user_repo' => $userRepo,
        'mcp_config' => (array)($config['mcp'] ?? []),
        'auth_config' => $authConfig,
        'admin_users' => $adminUsers,
        'project_access' => $projectAccess,
        'database' => $database,
        'external_apps' => new CommunityMapMaker\Auth\ExternalApps($database->pdo()),
        'audit_logs' => $auditLogs,
        'activity' => $activityService,
        'activity_schema' => $activitySchema,
        'activity_config' => $activityConfig,
        'thumbnail' => new CommunityMapMaker\Activity\ThumbnailService((array)($activityConfig['thumbnail'] ?? [])),
        'project_repo' => $projectRepo,
        'project_service' => $projectService,
        'park_page' => new CommunityMapMaker\Activity\ParkPageService(
            $projectService,
            new CommunityMapMaker\Activity\OsmParkResolver((array)($activityConfig['park_lookup'] ?? [])),
            [$activityRepo, 'publicParkSummary']
        ),
        'csv_activity_import' => new CsvActivityImport($activitySchema),
    ];
} catch (Throwable $error) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $requestId = bin2hex(random_bytes(8));
    error_log(sprintf('Backend bootstrap error [%s]: %s', $requestId, $error->getMessage()));
    Http::respond(500, ['status' => 'error', 'code' => 'server_error', 'request_id' => $requestId]);
}
