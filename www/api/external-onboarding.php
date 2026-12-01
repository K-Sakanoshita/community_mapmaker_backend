<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_runtime.php';

use CommunityMapMaker\Auth\{ConsoleSession, ExternalAppException, Http, OsmIdentityAlreadyLinkedException,
    OsmIdentityRepository, ValidationException};

$container = require CMM_PRIVATE_ROOT . '/bootstrap.php';
require_once CMM_PRIVATE_ROOT . '/lib/OsmIdentityRepository.php';
$method = Http::requireMethods(['GET', 'POST']);
if (($_SERVER['HTTP_X_CONSOLE_SESSION'] ?? '') !== '1') {
    Http::respond(403, ['code' => 'console_header_required']);
}

Http::run(function () use ($container, $method): array {
    $request = ConsoleSession::externalAuthorization();
    if (!isset($request['pending_profile'])) throw new ExternalAppException('authorization_expired', 409);
    $user = ConsoleSession::user($container);
    $userId = $user === null ? null : (int)$user['id'];
    if ($userId !== $request['pending_user_id']) throw new ExternalAppException('osm_session_changed', 409);

    $apps = $container['external_apps'];
    $detail = $apps->onboardingDetails($request);
    if ($method === 'GET') {
        return [200, [
            'nonce' => $detail['nonce'],
            'app_name' => $detail['app_name'],
            'allowed_origin' => $detail['allowed_origin'],
            'project_name' => $detail['project_name'],
            'app_key' => $detail['app_key'],
            'osm_display_name' => $request['pending_profile']['display_name'],
            'current_userid' => $user['userid'] ?? null,
            'can_register' => $user === null && $detail['accepting_members']
                && ($container['auth_config']['registration_enabled'] ?? false) === true,
        ]];
    }

    $input = Http::jsonInput(8192);
    $nonce = $input['nonce'] ?? null;
    if (!is_string($nonce) || !hash_equals($request['nonce'], $nonce)) {
        throw new ExternalAppException('authorization_expired', 409);
    }
    $action = $input['action'] ?? null;
    if ($action === 'deny') {
        if (ConsoleSession::externalAuthorization($nonce) === null) {
            throw new ExternalAppException('authorization_expired', 409);
        }
        $redirect = $container['database']->run(fn() => $apps->consent($request, 0, false));
        return [200, ['redirect_uri' => $redirect]];
    }

    $profile = $request['pending_profile'];
    $identities = new OsmIdentityRepository($container['database']->pdo());
    $client = Http::clientIdentifier($container['auth_config']);
    if ($action === 'register' && $user === null) {
        try {
            $user = $container['auth']->registerOsm(
                ['app_key' => $detail['app_key'], 'privacy_acknowledged' => $input['privacy_acknowledged'] ?? null],
                $client, $profile, $identities, fn() => $apps->onboardingDetails($request, true)
            );
        } catch (ValidationException $error) {
            if (isset($error->errors['app_key'])) throw new ExternalAppException('project_registration_closed', 403);
            throw $error;
        } catch (OsmIdentityAlreadyLinkedException) {
            throw new ExternalAppException('osm_link_conflict', 409);
        }
        $userId = (int)$user['id'];
        $container['user_repo']->recordLogin($userId);
    } elseif ($action === 'link') {
        if ($user === null) {
            $identity = $input['identity'] ?? null;
            $password = $input['password'] ?? null;
            if (!is_string($identity) || !is_string($password) || strlen($password) > 4096) {
                throw new ExternalAppException('invalid_credentials', 401);
            }
            try {
                $user = $container['auth']->authenticateForOsmLink($identity, $password, $client);
            } catch (ValidationException) {
                $user = null;
            }
            if ($user === null) throw new ExternalAppException('invalid_credentials', 401);
            $userId = (int)$user['id'];
        }
        $container['database']->run(function () use ($apps, $request, $userId, $identities, $profile): void {
            $apps->onboardingDetails($request, true);
            if (!$identities->link($userId, $profile['subject'], $profile['display_name'])) {
                throw new ExternalAppException('osm_link_conflict', 409);
            }
            $apps->consentDetails($request, $userId);
        });
    } else {
        throw new ExternalAppException('invalid_request', 400);
    }

    unset($request['pending_profile'], $request['pending_user_id']);
    ConsoleSession::establish($container['user_repo']->findById($userId), 'osm', $request);
    return [200, ['consent' => true]];
});
