<?php
declare(strict_types=1);

use CommunityMapMaker\Auth\AdminApi;
use CommunityMapMaker\Auth\Http;

require_once dirname(__DIR__) . '/lib/Http.php';
require_once dirname(__DIR__) . '/lib/AdminApi.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            '%s: expected %s, got %s',
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function assertNullValue(mixed $actual, string $message): void
{
    assertSameValue(null, $actual, $message);
}

final class StubUserRepository
{
    /** @param array<int, array> $users */
    public function __construct(private array $users) {}

    public function findById(int $id): ?array
    {
        return $this->users[$id] ?? null;
    }
}

$token = str_repeat('a1', 32); // 64 hex characters
$otherToken = str_repeat('b2', 32);
$users = [
    7 => ['id' => 7, 'userid' => 'api-admin', 'status' => 'active', 'role' => 'admin'],
    8 => ['id' => 8, 'userid' => 'plain-user', 'status' => 'active', 'role' => 'user'],
    9 => ['id' => 9, 'userid' => 'disabled-admin', 'status' => 'disabled', 'role' => 'admin'],
];
$container = [
    'auth_config' => [
        'admin_api_tokens' => [
            ['token_hash' => hash('sha256', $token), 'user_id' => 7, 'label' => 'test-automation'],
            ['token_hash' => hash('sha256', $otherToken), 'user_id' => 8, 'label' => 'non-admin'],
        ],
    ],
    'user_repo' => new StubUserRepository($users),
];

$originalServer = $_SERVER;
try {
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

    assertNullValue(AdminApi::apiTokenUser($container), 'No Authorization header must not resolve');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    $user = AdminApi::apiTokenUser($container);
    assertSameValue(7, $user['id'] ?? null, 'Valid token must resolve to its account');
    assertSameValue('admin', $user['role'] ?? null, 'Valid token account role must be returned');
    assertSameValue('test-automation', $user['api_token_label'] ?? null, 'Token label must be returned');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $otherToken;
    $user = AdminApi::apiTokenUser($container);
    assertSameValue('user', $user['role'] ?? null, 'Non-admin token resolves but keeps its non-admin role');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . str_repeat('c3', 32);
    assertNullValue(AdminApi::apiTokenUser($container), 'Unknown token must not resolve');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-hex-token';
    assertNullValue(AdminApi::apiTokenUser($container), 'Malformed token must not resolve');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('someone:secret');
    assertNullValue(AdminApi::apiTokenUser($container), 'Basic credentials must not resolve as a token');

    // A token bound to a disabled account must stop working.
    $disabledContainer = $container;
    $disabledContainer['auth_config']['admin_api_tokens'] = [
        ['token_hash' => hash('sha256', $token), 'user_id' => 9, 'label' => 'disabled'],
    ];
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    assertNullValue(AdminApi::apiTokenUser($disabledContainer), 'Disabled account token must not resolve');

    // No tokens configured at all.
    $emptyContainer = ['auth_config' => [], 'user_repo' => new StubUserRepository($users)];
    assertNullValue(AdminApi::apiTokenUser($emptyContainer), 'Unconfigured tokens must not resolve');
} finally {
    $_SERVER = $originalServer;
}

echo "AdminApiTokenTest: OK\n";
