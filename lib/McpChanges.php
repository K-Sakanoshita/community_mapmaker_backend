<?php
declare(strict_types=1);

namespace CommunityMapMaker\Mcp;

use CommunityMapMaker\Activity\ActivityNotFoundException;
use CommunityMapMaker\Activity\ActivityValidationException;
use RuntimeException;

final class McpChanges
{
    public function __construct(private array $services, private array $user, private array $grant)
    {
    }

    public function projects(): array
    {
        $projects = $this->services['project_access']->visibleConsoleProjects(
            $this->user, $this->services['project_service']->list(true)
        );
        return ['projects' => array_values(array_map(
            static fn(array $project): array => array_intersect_key($project, array_flip(['app_key', 'project_name', 'frontend_url', 'access_role'])),
            array_filter($projects, fn(array $project): bool => $project['id'] !== null && in_array($project['app_key'], $this->grant['projects'], true))
        ))];
    }

    public function schema(string $app): array
    {
        $this->project($app, false);
        return $this->services['activity_schema']->get($app);
    }

    public function search(string $app, array $args): array
    {
        $this->project($app, false);
        $activity = $this->services['activity'];
        if (isset($args['activity_id'])) {
            return ['items' => [$activity->find($app, $args['activity_id'])], 'next_cursor' => null];
        }
        $options = array_intersect_key($args, array_flip(['cursor', 'limit', 'filter']));
        return $activity->listBatch($app, $options + ['batch' => '1', 'limit' => 25]);
    }

    public function inspect(string $app, array $args): array
    {
        $page = $this->search($app, $args);
        $required = array_keys(array_filter($this->services['activity_schema']->get($app)['fields'],
            static fn(array $field): bool => ($field['required'] ?? false) === true));
        $issues = [];
        foreach ($page['items'] as $item) {
            $missing = array_values(array_filter($required, static fn(string $field): bool =>
                ($item[$field] ?? null) === null || $item[$field] === '' || $item[$field] === []));
            $coordinatesMissing = !isset($item['latitude'], $item['longitude']);
            if ($missing !== [] || $coordinatesMissing) {
                $issues[] = ['activity_id' => $item['id'], 'osmid' => $item['osmid'],
                    'missing_fields' => $missing, 'missing_stored_coordinates' => $coordinatesMissing];
            }
        }
        return ['scanned' => count($page['items']), 'issues' => $issues, 'next_cursor' => $page['next_cursor']];
    }

    public function preview(string $app, array $rows): array
    {
        $project = $this->project($app, true);
        $projectId = (int)$project['id'];
        $changes = [];
        $seenSources = [];
        $seenActivities = [];
        $issues = [];
        $schema = $this->services['activity_schema']->get($app);
        $fields = $this->fields($schema['fields']);

        foreach ($rows as $index => $row) {
            try {
                $input = json_decode(self::json($row['fields']), true, 64, JSON_THROW_ON_ERROR);
                foreach (['osmid', 'form_key'] as $key) {
                    if (isset($input[$key]) && !is_string($input[$key])) {
                        throw new McpProblem($key . ' must be a string.');
                    }
                }
                $source = $row['source_key'] ?? null;
                if ($source !== null && ($source !== trim($source) || trim($source) === '')) {
                    throw new McpProblem('Use a stable source_key without leading or trailing whitespace.');
                }
                $id = $row['activity_id'] ?? null;
                if (array_diff_key($input, $fields) !== []) {
                    throw new McpProblem('Unknown fields: ' . implode(', ', array_keys(array_diff_key($input, $fields))));
                }
                $mapped = $this->mappedActivity($projectId, $source);
                if ($mapped !== null && $id !== null && $id !== $mapped) {
                    throw new McpProblem('The source is already linked to a different activity.');
                }
                $id = $mapped ?? $id;
                if ($id === null && ($row['create'] ?? false) !== true) {
                    throw new McpProblem('Choose an existing activity_id or explicitly set create=true.');
                }
                $current = $id === null ? [] : $this->services['activity']->find($app, $id);
                $id = $current['id'] ?? null;
                if (($id !== null && isset($seenActivities[$id])) || ($source !== null && isset($seenSources[$source]))) {
                    throw new McpProblem('Duplicate activity or source in this preview.');
                }
                if ($id !== null) $seenActivities[$id] = true;
                if ($source !== null) $seenSources[$source] = true;
                $before = array_intersect_key($current, $fields);
                if (isset($input['osmid']) && $id !== null && trim($input['osmid']) !== $before['osmid']
                    && !array_key_exists('latitude', $input) && !array_key_exists('longitude', $input)) {
                    $input += ['latitude' => null, 'longitude' => null];
                }
                $after = $this->services['activity']->previewWrite($app, $input + $before);
                $diff = [];
                foreach ($after as $key => $value) {
                    if (($before[$key] ?? null) !== $value) {
                        $diff[$key] = ['before' => $before[$key] ?? null, 'after' => $value];
                    }
                }
                $changes[] = [
                    'row' => $index + 1,
                    'operation' => $id === null ? 'create' : ($diff === [] ? ($mapped === null && $source !== null ? 'link' : 'unchanged') : 'update'),
                    'activity_id' => $id,
                    'source_key' => $source,
                    'source_before' => $mapped,
                    'source_note' => $row['source_note'] ?? null,
                    'before_hash' => self::fingerprint($current),
                    'diff' => $diff,
                    'payload' => $after,
                ];
            } catch (ActivityValidationException $error) {
                $issues[] = ['row' => $index + 1, 'fields' => $error->errors];
            } catch (ActivityNotFoundException) {
                $issues[] = ['row' => $index + 1, 'message' => 'The selected or previously linked activity no longer exists.'];
            } catch (McpProblem $error) {
                $issues[] = ['row' => $index + 1, 'message' => $error->getMessage()];
            }
        }

        $preview = ['app' => $app, 'project_name' => $project['project_name'], 'changes' => self::visibleChanges($changes), 'issues' => $issues];
        if ($issues !== [] || !array_filter($changes, static fn(array $change): bool => $change['operation'] !== 'unchanged')) {
            return $preview;
        }
        $id = bin2hex(random_bytes(16));
        $this->query('DELETE FROM mcp_change_plans WHERE expires_at < UTC_TIMESTAMP() LIMIT 100');
        $this->query(
            'INSERT INTO mcp_change_plans (id, project_id, user_id, plan_json, expires_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)',
            [$id, $projectId, $this->user['id'], self::json([
                'app' => $app, 'project_name' => $project['project_name'], 'changes' => $changes,
                'schema_hash' => self::fingerprint($schema),
            ])]
        );
        return $preview + ['plan_id' => $id, 'review_url' => $this->grant['review_url'] . '?plan=' . $id, 'expires_in' => 3600];
    }

    public function review(string $id): array
    {
        $row = $this->plan($id);
        $plan = json_decode($row['plan_json'], true, 64, JSON_THROW_ON_ERROR);
        $this->project($plan['app'], true, (int)$row['project_id']);
        return [
            'app' => $plan['app'], 'project_name' => $plan['project_name'],
            'changes' => self::visibleChanges($plan['changes']),
            'result' => $row['result_json'] === null ? null : json_decode($row['result_json'], true, 64, JSON_THROW_ON_ERROR),
        ];
    }

    public function apply(string $id): array
    {
        $this->services['database']->pdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return $this->services['database']->run(function () use ($id): array {
            // Lock project before plan so concurrent approvals share a consistent lock order.
            $row = $this->plan($id);
            $plan = json_decode($row['plan_json'], true, 64, JSON_THROW_ON_ERROR);
            $app = $plan['app'];
            $projectId = (int)$row['project_id'];
            $this->project($app, true, $projectId, true);
            $row = $this->plan($id, true);
            if ($row['result_json'] !== null) {
                return json_decode($row['result_json'], true, 64, JSON_THROW_ON_ERROR);
            }
            if (self::fingerprint($this->services['activity_schema']->get($app)) !== $plan['schema_hash']) {
                throw new McpProblem('Project fields changed. Generate a new preview.');
            }
            $activity = $this->services['activity'];
            $result = [];
            foreach ($plan['changes'] as $change) {
                $source = $change['source_key'];
                if ($this->mappedActivity($projectId, $source, true) !== $change['source_before']) {
                    throw new McpProblem('The source linkage changed. Generate a new preview.');
                }
                $activityId = $change['activity_id'];
                if ($activityId !== null) {
                    $this->query('SELECT id FROM activities WHERE app_key = ? AND activity_key = ? AND is_deleted = 0 FOR UPDATE', [$app, $activityId]);
                    // The locking read above is paired with a READ COMMITTED transaction below.
                    if (self::fingerprint($activity->find($app, $activityId)) !== $change['before_hash']) {
                        throw new McpProblem('An activity changed. Generate a new preview.');
                    }
                }
                $payload = ['app' => $app] + $change['payload'];
                if ($change['operation'] === 'create') {
                    $activityId = $activity->create($payload, false, (int)$this->user['id'])['id'];
                } elseif ($change['operation'] === 'update') {
                    $activity->update($activityId, $payload, false, (int)$this->user['id']);
                }
                if ($source !== null && $change['source_before'] === null) {
                    $this->query('INSERT INTO mcp_activity_sources (project_id, source_hash, source_key, activity_key) VALUES (?, ?, ?, ?)',
                        [$projectId, hash('sha256', $source), $source, $activityId]);
                }
                $result[] = ['row' => $change['row'], 'activity_id' => $activityId, 'operation' => $change['operation']];
            }
            $receipt = ['app' => $app, 'applied' => $result];
            $this->services['audit_logs']->record((int)$this->user['id'], 'mcp.activities.apply', 'project', $projectId, [
                'plan_id' => $id,
                'activities' => array_map(static fn(array $item, array $change): array => $item + [
                    'source_key' => $change['source_key'], 'source_note' => $change['source_note'],
                    'fields' => array_keys($change['diff']),
                ], $result, $plan['changes']),
            ]);
            $this->query('UPDATE mcp_change_plans SET result_json = ? WHERE id = ?', [self::json($receipt), $id]);
            return $receipt;
        });
    }

    private function project(string $app, bool $write, ?int $expectedId = null, bool $lock = false): array
    {
        if (!in_array($app, $this->grant['projects'], true) || ($write && !$this->grant['write'])) {
            throw new McpProblem('This operation is unavailable for this project.');
        }
        $project = $this->query(
            'SELECT id, project_name FROM projects WHERE app_key = ? AND enabled = 1 AND is_deleted = 0' . ($lock ? ' FOR UPDATE' : ''), [$app]
        )->fetch();
        if ($project === false || ($expectedId !== null && (int)$project['id'] !== $expectedId)) {
            throw new McpProblem('Project is unavailable.');
        }
        $user = $this->user;
        if ($lock) {
            $user = $this->query('SELECT id, role, status FROM users WHERE id = ? FOR UPDATE', [$user['id']])->fetch();
            if (!$user || $user['status'] !== 'active') throw new McpProblem('Account is unavailable.');
            $this->query('SELECT role FROM user_projects WHERE project_id = ? AND user_id = ? FOR UPDATE', [$project['id'], $user['id']]);
        }
        $this->services['project_access']->assertCanUseSpreadsheet($user, $app);
        if ($write) $this->services['project_access']->assertCanWrite($user, $app);
        return $project;
    }

    private function fields(array $schemaFields): array
    {
        $fields = array_fill_keys(['osmid', 'form_key', 'latitude', 'longitude'], true);
        return $fields + array_diff_key($schemaFields,
            array_flip(['app', 'app_key', 'id', 'activity_key', 'is_deleted', 'deleted_at', 'created_at', 'updated_at', 'updated_by_userid', 'updated_by_osm_display_name']));
    }

    private function mappedActivity(int $project, ?string $source, bool $lock = false): ?string
    {
        if ($source === null) return null;
        $value = $this->query('SELECT activity_key FROM mcp_activity_sources WHERE project_id = ? AND source_hash = ?'
            . ($lock ? ' FOR UPDATE' : ''), [$project, hash('sha256', $source)])->fetchColumn();
        return $value === false ? null : (string)$value;
    }

    private function plan(string $id, bool $lock = false): array
    {
        $row = $this->query('SELECT project_id, plan_json, result_json FROM mcp_change_plans WHERE id = ? AND user_id = ? AND expires_at >= UTC_TIMESTAMP()'
            . ($lock ? ' FOR UPDATE' : ''), [$id, $this->user['id']])->fetch();
        if ($row === false) throw new McpProblem('Preview was not found or expired.');
        return $row;
    }

    private function query(string $sql, array $args = []): \PDOStatement
    {
        $statement = $this->services['database']->pdo()->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    private static function visibleChanges(array $changes): array
    {
        return array_map(static fn(array $change): array => array_diff_key($change, array_flip(['payload', 'before_hash', 'source_before'])), $changes);
    }

    private static function fingerprint(array $data): string
    {
        ksort($data);
        return hash('sha256', self::json($data));
    }

    public static function json(mixed $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}

final class McpProblem extends RuntimeException
{
}
