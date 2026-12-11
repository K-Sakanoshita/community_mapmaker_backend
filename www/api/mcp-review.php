<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_runtime.php';
require_once CMM_PRIVATE_ROOT . '/lib/ConsoleSession.php';
require_once CMM_PRIVATE_ROOT . '/lib/McpChanges.php';
require_once CMM_PRIVATE_ROOT . '/lib/McpProtocol.php';

use CommunityMapMaker\Activity\ActivityNotFoundException;
use CommunityMapMaker\Activity\ActivityValidationException;
use CommunityMapMaker\Auth\ConsoleSession;
use CommunityMapMaker\Auth\Http;
use CommunityMapMaker\Auth\ProjectAccessDeniedException;
use CommunityMapMaker\Mcp\McpChanges;
use CommunityMapMaker\Mcp\McpProblem;
use CommunityMapMaker\Mcp\McpProtocol;

$container = require CMM_PRIVATE_ROOT . '/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    Http::respond(405, ['error' => 'method_not_allowed']);
}
if ($method === 'POST' && isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin') {
    Http::respond(403, ['error' => 'invalid_origin']);
}
$user = $method === 'POST' ? ConsoleSession::user($container) : ConsoleSession::pageUser($container);
$plan = $_GET['plan'] ?? '';
if (!is_string($plan) || !preg_match('/\A[a-f0-9]{32}\z/', $plan)) Http::respond(404, ['error' => 'preview_not_found']);
$nonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
if ($user === null) {
    if ($method === 'POST') Http::respond(401, ['error' => 'console_login_required']);
    http_response_code(401);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="ja"><meta charset="UTF-8"><title>CMM MCP</title>'
        . '<p><a href="../admin/">管理画面</a>で CMM にログインし、このページを開き直してください。</p></html>';
    exit;
}
$grant = McpProtocol::grant($container['mcp_config'], null, (int)$user['id']);
if ($grant === null) Http::respond(403, ['error' => 'mcp_write_not_granted']);
if ($method === 'POST') {
    $reviewUrl = parse_url($grant['review_url']);
    $origin = $reviewUrl['scheme'] . '://' . $reviewUrl['host'] . (isset($reviewUrl['port']) ? ':' . $reviewUrl['port'] : '');
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) Http::respond(403, ['error' => 'invalid_origin']);
}
$changes = new McpChanges($container, $user, $grant);
try {
    if ($method === 'POST') Http::respond(200, $changes->apply($plan));
    $review = $changes->review($plan);
} catch (ProjectAccessDeniedException) {
    Http::respond(403, ['error' => 'project_access_denied']);
} catch (ActivityNotFoundException | ActivityValidationException | McpProblem $error) {
    Http::respond(409, ['error' => 'preview_unavailable', 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('CMM MCP review failed: ' . get_class($error));
    Http::respond(500, ['error' => 'server_error']);
}
header('Content-Type: text/html; charset=UTF-8');
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>CMM 投稿の変更確認</title>
</head>
<body>
<main>
<h1>CMM 投稿の変更確認</h1>
<p><?= $escape($review['project_name'] . ' (' . $review['app'] . ')') ?></p>
<pre><?= $escape(json_encode($review['changes'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
<?php if ($review['result'] === null): ?>
<button type="button" id="apply">この変更を反映</button>
<p id="result" role="status"></p>
<script nonce="<?= $escape($nonce) ?>">
const button = document.getElementById('apply');
const result = document.getElementById('result');
button.addEventListener('click', async () => {
    button.disabled = true;
    try {
        const response = await fetch(location.pathname + location.search, {
            method: 'POST',
            headers: {'X-Console-Session': '1'},
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || data.error);
        result.textContent = '変更を反映しました。';
    } catch (error) {
        result.textContent = error.message;
        button.disabled = false;
    }
});
</script>
<?php else: ?>
<p>反映済みです。</p>
<pre><?= $escape(McpChanges::json($review['result'])) ?></pre>
<?php endif ?>
</main>
</body>
</html>
