<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_runtime.php';
require_once CMM_PRIVATE_ROOT . '/lib/McpChanges.php';
require_once CMM_PRIVATE_ROOT . '/lib/McpProtocol.php';

use CommunityMapMaker\Auth\Http;
use CommunityMapMaker\Mcp\McpChanges;
use CommunityMapMaker\Mcp\McpProtocol;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// The operator endpoint on this path is a non-browser MCP transport.
if (isset($_SERVER['HTTP_ORIGIN'])) {
    http_response_code(403);
    echo '{"error":"invalid_origin"}';
    exit;
}
$container = require CMM_PRIVATE_ROOT . '/bootstrap.php';

$grant = McpProtocol::grant($container['mcp_config'], Http::bearerToken());
$user = $grant === null ? null : $container['user_repo']->findById($grant['user_id']);
if ($user === null || $user['status'] !== 'active' || !in_array($user['role'], ['user', 'admin'], true)) {
    header('WWW-Authenticate: Bearer realm="CMM MCP"');
    Http::respond(401, ['error' => 'invalid_token']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    Http::respond(405, ['error' => 'method_not_allowed']);
}
$version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
if ($version !== null && !in_array($version, McpProtocol::VERSIONS, true)) {
    Http::respond(400, McpProtocol::error(null, -32600, 'Unsupported MCP-Protocol-Version'));
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0])) !== 'application/json') {
    Http::respond(415, ['error' => 'expected_application_json']);
}
$raw = file_get_contents('php://input', false, null, 0, 262145);
if ($raw === false || strlen($raw) > 262144) Http::respond(413, ['error' => 'payload_too_large']);
try {
    $message = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    Http::respond(400, McpProtocol::error(null, -32700, 'Parse error'));
}
try {
    $server = new McpProtocol(new McpChanges($container, $user, $grant), $grant['write']);
    [$status, $response] = $server->dispatch($message);
    if ($response !== null) Http::respond($status, $response);
    header_remove('Content-Type');
    http_response_code($status);
} catch (Throwable $error) {
    error_log('CMM MCP failed: ' . get_class($error));
    Http::respond(500, McpProtocol::error(is_object($message) && (is_int($message->id ?? null) || is_string($message->id ?? null)) ? $message->id : null,
        -32603, 'Internal error'));
}
