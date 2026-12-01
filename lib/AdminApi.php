<?php
declare(strict_types=1);

namespace CommunityMapMaker\Auth;

require_once __DIR__ . '/ConsoleSession.php';

use Throwable;

final class AdminApi
{
    public static function requireAdmin(array $container, bool $allowApiToken = false): array
    {
        // Long-lived API tokens are accepted only where the caller opts in
        // (the activity import endpoints). Everywhere else an API token
        // changes nothing: Basic credentials or the console session decide.
        if ($allowApiToken && Http::bearerRequested()) {
            try {
                $user = self::apiTokenUser($container);
            } catch (Throwable) {
                $user = null;
            }
            if ($user === null) self::unauthorized();
            if (($user['role'] ?? 'user') !== 'admin') {
                Http::respond(403, ['status' => 'error', 'code' => 'admin_required']);
            }
            return $user;
        }
        $credentials = Http::basicCredentials();
        try {
            $user = $credentials === null ? ConsoleSession::user($container)
                : $container['auth']->authenticate($credentials[0], $credentials[1]);
        } catch (Throwable) {
            $user = null;
        }
        if ($user === null) self::unauthorized();
        if (($user['role'] ?? 'user') !== 'admin') {
            Http::respond(403, ['status' => 'error', 'code' => 'admin_required']);
        }
        return $user;
    }

    /**
     * Resolve an `Authorization: Bearer <64 hex>` API token to its account.
     *
     * Tokens are configured outside Git in config.php as
     * auth.admin_api_tokens: a list of ['token_hash' => <sha256 hex of the
     * token>, 'user_id' => <account id>, 'label' => <name>]. Only the hash
     * is stored, comparisons are constant-time, and removing an entry
     * revokes that token. The account must still exist, be active and hold
     * an admin role at call time; writes are attributed to that account.
     */
    public static function apiTokenUser(array $container): ?array
    {
        $token = Http::bearerToken();
        if ($token === null) return null;
        $entries = $container['auth_config']['admin_api_tokens'] ?? [];
        if (!is_array($entries)) return null;
        $presented = hash('sha256', $token);
        foreach ($entries as $entry) {
            if (!is_array($entry)) continue;
            $hash = (string)($entry['token_hash'] ?? '');
            $userId = (int)($entry['user_id'] ?? 0);
            if ($hash === '' || $userId < 1) continue;
            if (!hash_equals($hash, $presented)) continue;
            $user = $container['user_repo']->findById($userId);
            if (!$user || ($user['status'] ?? '') !== 'active') return null;
            if (!in_array($user['role'] ?? 'user', ['user', 'admin'], true)) return null;
            return [
                'id' => (int)$user['id'],
                'userid' => (string)$user['userid'],
                'status' => 'active',
                'role' => (string)($user['role'] ?? 'user'),
                'api_token_label' => (string)($entry['label'] ?? ''),
            ];
        }
        return null;
    }

    public static function userId(array $input = []): int
    {
        $id = (int)($_GET['id'] ?? $input['id'] ?? 0);
        if ($id < 1) throw new ValidationException(['id' => 'User ID is required.']);
        return $id;
    }

    public static function run(callable $callback): never
    {
        try {
            [$status, $payload] = $callback();
            Http::respond((int)$status, (array)$payload);
        } catch (ValidationException $error) {
            Http::respond(422, ['status' => 'error', 'code' => 'validation_failed', 'errors' => $error->errors]);
        } catch (DuplicateIdentityException) {
            Http::respond(409, ['status' => 'error', 'code' => 'identity_already_registered']);
        } catch (AdminUserNotFoundException) {
            Http::respond(404, ['status' => 'error', 'code' => 'user_not_found']);
        } catch (AdminUserDeletedException) {
            Http::respond(409, ['status' => 'error', 'code' => 'user_deleted']);
        } catch (LastAdminException) {
            Http::respond(409, ['status' => 'error', 'code' => 'last_active_admin']);
        } catch (RateLimitExceededException) {
            header('Retry-After: 60');
            Http::respond(429, ['status' => 'error', 'code' => 'rate_limit_exceeded']);
        } catch (Throwable $error) {
            $requestId = bin2hex(random_bytes(8));
            error_log(sprintf('Admin API error [%s]: %s', $requestId, $error->getMessage()));
            Http::respond(500, ['status' => 'error', 'code' => 'server_error', 'request_id' => $requestId]);
        }
    }

    private static function unauthorized(): never
    {
        if (($_SERVER['HTTP_X_CONSOLE_SESSION'] ?? '') !== '1') {
            header('WWW-Authenticate: Basic realm="Community Map Maker Admin"');
        }
        Http::respond(401, ['status' => 'error', 'code' => 'authentication_required']);
    }
}
