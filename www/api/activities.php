<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_runtime.php';

use CommunityMapMaker\Activity\ActivityApi;
use CommunityMapMaker\Activity\ActivityValidationException;
use CommunityMapMaker\Auth\Http;
use CommunityMapMaker\Auth\ResponseCompression;

require_once CMM_PRIVATE_ROOT . '/lib/ResponseCompression.php';
ResponseCompression::start();
define('CMM_EXTERNAL_APP_CORS', true);
$container = require CMM_PRIVATE_ROOT . '/bootstrap.php';
require_once CMM_PRIVATE_ROOT . '/lib/ActivityApi.php';

$method = Http::requireMethods(['GET', 'POST', 'PUT', 'DELETE']);

if ($method === 'GET') {
    ActivityApi::run(function () use ($container): array {
        $appKey = ActivityApi::appKey();
        $console = ($_SERVER['HTTP_X_CONSOLE_SESSION'] ?? '') === '1';
        if ($console) {
            $user = ActivityApi::requireAuthentication($container);
            $container['project_access']->assertCanUseSpreadsheet($user, $appKey);
        }
        if (array_key_exists('batch', $_GET) || array_key_exists('cursor', $_GET)) {
            foreach (['mode', 'score_min', 'attributes', 'match_mode', 'recent_only', 'photo_only', 'detail_only', 'research_mode', 'page', 'per_page'] as $parameter) {
                if (array_key_exists($parameter, $_GET)) throw new ActivityValidationException([$parameter => 'Unsupported Activity parameter.']);
            }
            return [200, $container['activity']->listBatch($appKey, $_GET, $console)];
        }
        $activityKey = ActivityApi::optionalActivityKey();
        if ($activityKey !== null) {
            foreach (['updated_since', 'limit', 'summary', 'userid', 'filter'] as $parameter) {
                if (array_key_exists($parameter, $_GET)) throw new ActivityValidationException([$parameter => 'Only supported for list requests.']);
            }
            return [200, $container['activity']->find($appKey, $activityKey)];
        }
        $unsupported = ['mode', 'score_min', 'attributes', 'match_mode', 'recent_only', 'photo_only', 'detail_only', 'research_mode', 'page', 'per_page'];
        foreach ($unsupported as $parameter) {
            if (array_key_exists($parameter, $_GET)) {
                throw new ActivityValidationException([$parameter => 'Unsupported Activity parameter.']);
            }
        }
        if (array_key_exists('osmids', $_GET) || array_key_exists('bbox', $_GET)) {
            if (array_key_exists('osmid', $_GET)) {
                throw new ActivityValidationException(['osmid' => 'Cannot combine osmid with osmids or bbox.']);
            }
            $rows = $container['activity']->listSelected($appKey, $_GET);
            if (strtolower((string)($_GET['format'] ?? 'json')) === 'csv') {
                outputCsv($rows, $container['activity_schema']->get($appKey));
            }
            return [200, $rows];
        }
        $osmid = isset($_GET['osmid']) ? trim((string)$_GET['osmid']) : null;
        $rows = $container['activity']->list($appKey, $osmid, $_GET);
        if (strtolower((string)($_GET['format'] ?? 'json')) === 'csv') {
            outputCsv($rows, $container['activity_schema']->get($appKey));
        }
        return [200, $rows];
    });
}

ActivityApi::run(function () use ($container, $method): array {
    $maxBytes = max(1024, (int)($container['activity_config']['max_payload_bytes'] ?? 262144));
    $input = $method === 'DELETE' ? [] : Http::jsonInput($maxBytes);
    $appKey = ActivityApi::appKey($input);
    $input['app'] = $appKey;
    if (Http::bearerRequested()) {
        return $container['database']->run(function () use ($container, $method, $input, $appKey): array {
            $operation = match ($method) { 'POST' => 'create', 'PUT' => 'update', 'DELETE' => 'delete' };
            $access = $container['external_apps']->writeAccess($appKey, ['activities:' . $operation]);
            if ($method === 'POST') return [201, $container['activity']->create($input, false, $access->userId)];
            $key = ActivityApi::activityKey($input);
            $access->assertCanChange($key);
            if ($method === 'PUT') return [200, $container['activity']->update($key, $input, false, $access->userId)];
            $container['activity']->delete($appKey, $key);
            return [200, ['status' => 'ok']];
        });
    }
    $user = $method === 'POST'
        ? ActivityApi::requireWriteAccess($container, $appKey)
        : ActivityApi::requireProjectWriteAccess($container, $appKey);
    $actorUserId = $user === null ? null : (int)$user['id'];

    if ($method === 'POST') {
        return [201, $container['activity']->create($input, false, $actorUserId)];
    }

    $activityKey = ActivityApi::activityKey($input);
    if ($method === 'PUT') {
        return [200, $container['activity']->update($activityKey, $input, false, $actorUserId)];
    }

    $container['activity']->delete($appKey, $activityKey);
    return [200, ['status' => 'ok']];
});

function outputCsv(array $rows, array $schema): never
{
    $fields = ['id', 'osmid', 'latitude', 'longitude', 'form_key', 'updated_by_userid'];
    if ((string)($_GET['summary'] ?? '0') === '1') {
        $fields = ['id', 'osmid', 'created_at', 'updated_at', 'latitude', 'longitude', 'form_key', 'name', 'updated_by_userid'];
    }
    foreach ((string)($_GET['summary'] ?? '0') === '1' ? [] : array_keys((array)$schema['fields']) as $field) {
        if (!in_array($field, $fields, true)) $fields[] = $field;
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="activities.csv"');
    echo "\xEF\xBB\xBF";
    $stream = fopen('php://output', 'wb');
    fputcsv($stream, $fields, ',', '"', '');
    foreach ($rows as $row) {
        $values = [];
        foreach ($fields as $field) {
            $value = $row[$field] ?? '';
            $values[] = is_array($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : $value;
        }
        fputcsv($stream, $values, ',', '"', '');
    }
    fclose($stream);
    exit;
}
