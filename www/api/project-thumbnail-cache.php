<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_runtime.php';

use CommunityMapMaker\Activity\ActivityApi;
use CommunityMapMaker\Activity\ActivityValidationException;
use CommunityMapMaker\Auth\Http;

$container = require CMM_PRIVATE_ROOT . '/bootstrap.php';
require_once CMM_PRIVATE_ROOT . '/lib/ActivityApi.php';
Http::requireMethods(['POST']);

ActivityApi::run(function () use ($container): array {
    $input = Http::jsonInput(8192);
    $app = $input['app'] ?? null;
    if (!is_string($app) || trim($app) === '') {
        throw new ActivityValidationException(['app' => 'A non-empty string is required.']);
    }
    $app = trim($app);
    $user = ActivityApi::requireAuthentication($container);
    $container['project_service']->find($app);
    $container['project_access']->assertCanManage($user, $app);
    return [200, ['status' => 'ok', 'deleted' => $container['thumbnail']->clearProject($app)]];
});
