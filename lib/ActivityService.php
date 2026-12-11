<?php
declare(strict_types=1);

namespace CommunityMapMaker\Activity;

use CommunityMapMaker\Auth\TransactionManagerInterface;
use RuntimeException;

final class ActivityService
{
    private const RESERVED = [
        'app' => true, 'app_key' => true, 'id' => true, 'activity_key' => true,
        'is_deleted' => true, 'deleted_at' => true, 'updated_by_userid' => true, 'updated_by_osm_display_name' => true,
        'latitude' => true, 'longitude' => true,
        'form_key' => true, 'osmid' => true, 'created_at' => true, 'updated_at' => true,
    ];

    public function __construct(
        private ActivityRepositoryInterface $repository,
        private ActivitySchema $schema,
        private ?TransactionManagerInterface $transactions = null,
        private ?OsmCoordinateResolverInterface $coordinateResolver = null
    ) {
    }

    public function list(string $appKey, ?string $osmid = null, array $input = []): array
    {
        $this->schema->appConfig($appKey);
        if ($osmid !== null) $this->validateOsmid($osmid);
        $options = $this->listOptions($input);
        return $this->listOutput($this->repository->list($appKey, $osmid, $options), $options);
    }

    public function listBatch(string $appKey, array $input, bool $includeOsmIdentities = false): array
    {
        $this->schema->appConfig($appKey);
        foreach (['id', 'osmid', 'osmids', 'bbox', 'updated_since', 'summary'] as $parameter) {
            if (array_key_exists($parameter, $input)) {
                throw new ActivityValidationException([$parameter => 'Cannot combine with batch.']);
            }
        }
        if (($input['batch'] ?? null) !== '1' || ($input['format'] ?? 'json') !== 'json') {
            throw new ActivityValidationException(['batch' => 'Expected batch=1 with JSON output.']);
        }
        $options = $this->listOptions($input);
        $limit = $options['limit'] ?? 100;
        $options['batch'] = true;
        $options['include_osm_identities'] = $includeOsmIdentities;
        $options['limit'] = $limit + 1;
        if (array_key_exists('cursor', $input)) {
            $cursor = $input['cursor'];
            if (!is_string($cursor) || !preg_match('/\A[1-9][0-9]*\z/', $cursor)
                || filter_var($cursor, FILTER_VALIDATE_INT) === false) {
                throw new ActivityValidationException(['cursor' => 'Expected a positive integer cursor.']);
            }
            $options['before_id'] = (int)$cursor;
        }
        $rows = $this->repository->list($appKey, null, $options);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $items = array_map(function (array $row) use ($includeOsmIdentities): array {
            $item = $this->flatten($row);
            if ($includeOsmIdentities) {
                // Schema field names start with a letter or digit.
                $item['_created_by_osm_id'] = $row['created_by_osm_id'] ?? null;
                $item['_updated_by_osm_id'] = $row['updated_by_osm_id'] ?? null;
            }
            return $item;
        }, $rows);
        return [
            'items' => $items,
            'next_cursor' => $hasMore ? (string)$rows[count($rows) - 1]['id'] : null,
        ];
    }

    public function listSelected(string $appKey, array $input): array
    {
        $this->schema->appConfig($appKey);
        $osmids = array_key_exists('osmids', $input) ? $this->parseOsmids($input['osmids']) : null;
        $bbox = $osmids === null && array_key_exists('bbox', $input) ? $this->parseBbox($input['bbox']) : null;
        $options = $this->listOptions($input);
        return $this->listOutput($this->repository->searchRows($appKey, $bbox, $osmids, $options), $options);
    }

    private function listOptions(array $input): array
    {
        $options = [];
        if (array_key_exists('userid', $input)) {
            $userid = $input['userid'];
            if (!is_string($userid) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{2,63}\z/', $userid)) {
                throw new ActivityValidationException(['userid' => 'Expected a valid user ID.']);
            }
            $options['userid'] = strtolower($userid);
        }
        if (array_key_exists('filter', $input)) {
            if (!is_array($input['filter']) || count($input['filter']) > 256) {
                throw new ActivityValidationException(['filter' => 'Expected up to 256 field=value filters.']);
            }
            foreach ($input['filter'] as $key => $value) {
                if (!is_string($key) || isset(self::RESERVED[$key]) || !is_string($value)) {
                    throw new ActivityValidationException(['filter' => 'Expected a custom field name and a scalar value.']);
                }
                $this->schema->assertKey($key, 'field');
            }
            $options['filter'] = $input['filter'];
        }
        if (array_key_exists('limit', $input)) {
            $value = $input['limit'];
            if (!(is_string($value) || is_int($value)) || !preg_match('/\A[1-9][0-9]{0,2}\z/', (string)$value) || (int)$value > 100) {
                throw new ActivityValidationException(['limit' => 'Expected an integer between 1 and 100.']);
            }
            $options['limit'] = (int)$value;
        }
        if (array_key_exists('summary', $input)) {
            if (!in_array($input['summary'], ['0', '1', 0, 1], true)) {
                throw new ActivityValidationException(['summary' => 'Expected 0 or 1.']);
            }
            $options['summary'] = (string)$input['summary'] === '1';
        }
        if (array_key_exists('updated_since', $input)) {
            $value = $input['updated_since'];
            if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value)) {
                throw new ActivityValidationException(['updated_since' => 'Expected an RFC3339 datetime with a timezone.']);
            }
            try {
                $date = new \DateTimeImmutable($value);
            } catch (\Exception) {
                throw new ActivityValidationException(['updated_since' => 'Expected a valid datetime.']);
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                throw new ActivityValidationException(['updated_since' => 'Expected a valid datetime.']);
            }
            $date = $date->setTimezone(new \DateTimeZone('UTC'));
            // Stored timestamps have second precision; round a fractional cutoff up.
            if ($date->format('u') !== '000000') $date = $date->modify('+1 second');
            $options['updated_since'] = $date->format('Y-m-d H:i:s');
        }
        return $options;
    }

    private function listOutput(array $rows, array $options): array
    {
        return array_map(function (array $row) use ($options): array {
            $flat = $this->flatten($row);
            return ($options['summary'] ?? false)
                ? array_intersect_key($flat, array_flip(['id', 'osmid', 'created_at', 'updated_at', 'latitude', 'longitude', 'form_key', 'name', 'updated_by_userid', 'updated_by_osm_display_name']))
                : $flat;
        }, $rows);
    }

    private function parseOsmids(mixed $value): array
    {
        if (!is_string($value) && !is_array($value)) throw new ActivityValidationException(['osmids' => 'Expected a string or list of strings.']);
        if (is_array($value) && (!array_is_list($value) || count(array_filter($value, 'is_string')) !== count($value))) {
            throw new ActivityValidationException(['osmids' => 'Expected a list of strings.']);
        }
        $items = is_array($value) ? $value : [$value];
        $ids = [];
        foreach ($items as $item) {
            foreach (explode(',', $item) as $part) {
                $part = trim($part);
                if ($part !== '') $ids[$part] = true;
            }
        }
        if (count($ids) > 1000) throw new ActivityValidationException(['osmids' => 'At most 1000 OSM IDs may be searched.']);
        foreach (array_keys($ids) as $id) $this->validateOsmid($id);
        return array_keys($ids);
    }

    private function parseBbox(mixed $value): array
    {
        if (!is_string($value)) throw new ActivityValidationException(['bbox' => 'Expected west,south,east,north.']);
        $parts = explode(',', $value);
        if (count($parts) !== 4) throw new ActivityValidationException(['bbox' => 'Expected west,south,east,north.']);
        $bounds = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || !is_numeric($part) || !is_finite((float)$part)) {
                throw new ActivityValidationException(['bbox' => 'Expected finite numeric bounds.']);
            }
            $bounds[] = (float)$part;
        }
        [$west, $south, $east, $north] = $bounds;
        if ($west < -180 || $west > 180 || $east < -180 || $east > 180 || $south < -90 || $south > 90 || $north < -90 || $north > 90 || $west >= $east || $south >= $north) {
            throw new ActivityValidationException(['bbox' => 'Bounds must be within longitude/latitude ranges and ordered west < east, south < north.']);
        }
        return $bounds;
    }

    public function find(string $appKey, string $activityKey): array
    {
        $this->schema->appConfig($appKey);
        $this->schema->assertKey($activityKey, 'activity');
        $row = $this->repository->find($appKey, $activityKey);
        if ($row === null) throw new ActivityNotFoundException('Activity not found.');
        return $this->flatten($row);
    }

    /** Validate and normalize a complete Activity payload without writing it. */
    public function previewWrite(string $appKey, array $input): array
    {
        [$formKey, $osmid, $data, $coordinates] = $this->parts($appKey, $input, false);
        return ['osmid' => $osmid, 'form_key' => $formKey] + ($coordinates ?? []) + $data;
    }

    public function create(array $input, bool $migration = false, ?int $actorUserId = null): array
    {
        $appKey = $this->appFrom($input);
        $activityKey = trim((string)($input['id'] ?? $input['activity_key'] ?? ''));
        $generated = $activityKey === '';
        if ($generated) $activityKey = $this->generateKey($appKey);
        $this->schema->assertKey($activityKey, 'activity');
        [$formKey, $osmid, $data, $coordinates] = $this->parts($appKey, $input, $migration);
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->flatten($this->repository->create($appKey, $activityKey, $formKey, $osmid, $data, $actorUserId, $coordinates));
            } catch (DuplicateActivityException $error) {
                if (!$generated || $attempt >= 2) throw $error;
                $activityKey = $this->generateKey($appKey);
            }
        }
    }

    public function update(string $activityKey, array $input, bool $migration = false, ?int $actorUserId = null): array
    {
        $appKey = $this->appFrom($input);
        $this->schema->assertKey($activityKey, 'activity');
        if (isset($input['id']) && (string)$input['id'] !== $activityKey) {
            throw new ActivityValidationException(['id' => 'Activity ID cannot be changed.']);
        }
        $existing = $this->repository->find($appKey, $activityKey);
        if ($existing === null) throw new ActivityNotFoundException('Activity not found.');
        [$formKey, $osmid, $data, $coordinates] = $this->parts($appKey, $input, $migration);
        $schemaFields = (array)($this->schema->get($appKey)['fields'] ?? []);
        foreach ((array)$existing['data'] as $field => $value) {
            if (!isset(self::RESERVED[$field]) && !array_key_exists($field, $schemaFields) && !array_key_exists($field, $data)) {
                $data[$field] = $value;
            }
        }
        $row = $this->repository->update($appKey, $activityKey, $formKey, $osmid, $data, $actorUserId, $coordinates);
        if ($row === null) throw new ActivityNotFoundException('Activity not found.');
        return $this->flatten($row);
    }

    public function delete(string $appKey, string $activityKey): void
    {
        $this->schema->appConfig($appKey);
        $this->schema->assertKey($activityKey, 'activity');
        if (!$this->repository->delete($appKey, $activityKey)) {
            throw new ActivityNotFoundException('Activity not found.');
        }
    }

    public function batch(string $appKey, array $creates, array $updates, array $deletes, ?int $actorUserId = null, ?callable $externalAuthorization = null): array
    {
        $this->schema->appConfig($appKey);
        $total = count($creates) + count($updates) + count($deletes);
        if ($total > 1000) {
            throw new ActivityValidationException(['batch' => 'At most 1000 changes can be saved at once.']);
        }
        if ($this->transactions === null) {
            throw new RuntimeException('Batch saving requires transaction support.');
        }

        foreach ($creates as $index => $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new ActivityValidationException(['creates.' . $index => 'Each new activity must be a JSON object.']);
            }
        }
        foreach ($updates as $index => $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new ActivityValidationException(['updates.' . $index => 'Each updated activity must be a JSON object.']);
            }
            $key = trim((string)($item['id'] ?? $item['activity_key'] ?? ''));
            if ($key === '') {
                throw new ActivityValidationException(['updates.' . $index . '.id' => 'Activity ID is required.']);
            }
        }
        foreach ($deletes as $index => $key) {
            if (!is_string($key) || trim($key) === '') {
                throw new ActivityValidationException(['deletes.' . $index => 'Activity ID is required.']);
            }
        }

        return $this->transactions->run(function () use ($appKey, $creates, $updates, $deletes, $actorUserId, $externalAuthorization): array {
            $access = $externalAuthorization === null ? null : $externalAuthorization();
            $actorUserId = $access?->userId ?? $actorUserId;
            $results = ['created' => [], 'updated' => [], 'deleted' => []];
            foreach ($creates as $item) {
                $item['app'] = $appKey;
                $results['created'][] = $this->create($item, false, $actorUserId);
            }
            foreach ($updates as $item) {
                $item['app'] = $appKey;
                $key = trim((string)($item['id'] ?? $item['activity_key']));
                $access?->assertCanChange($key);
                $results['updated'][] = $this->update($key, $item, false, $actorUserId);
            }
            foreach ($deletes as $key) {
                $key = trim($key);
                $access?->assertCanChange($key);
                $this->delete($appKey, $key);
                $results['deleted'][] = $key;
            }
            return $results;
        });
    }

    public function import(string $appKey, array $rows, bool $dryRun = true, ?array $previewFields = null, ?int $actorUserId = null, bool $resolveCoordinates = false): array
    {
        $this->schema->appConfig($appKey);
        if (count($rows) > 5000) throw new ActivityValidationException(['rows' => 'At most 5000 activities can be imported at once.']);
        $prepared = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new ActivityValidationException(['rows.' . $index => 'Each activity must be a JSON object.']);
            }
            $row['app'] = $appKey;
            try {
                $activityKey = trim((string)($row['id'] ?? $row['activity_key'] ?? ''));
                if ($activityKey === '') throw new ActivityValidationException(['id' => 'Activity ID is required for import.']);
                $this->schema->assertKey($activityKey, 'activity');
                if (isset($seen[$activityKey])) throw new ActivityValidationException(['id' => 'Activity ID is duplicated in this import.']);
                $seen[$activityKey] = true;
                $existing = $this->repository->findForImport($appKey, $activityKey);
                if (!array_key_exists('osmid', $row) && $existing !== null) $row['osmid'] = $existing['osmid'];
                [$formKey, $osmid, $data, $coordinates] = $this->parts($appKey, $row, true, $dryRun ? $previewFields : null);
                $hasFormKey = array_key_exists('form_key', $row);
                $prepared[] = compact('activityKey', 'formKey', 'osmid', 'data', 'coordinates', 'hasFormKey', 'existing');
            } catch (ActivityValidationException $error) {
                throw new ActivityValidationException(['rows.' . $index => $error->errors]);
            }
        }

        $lookup = $resolveCoordinates && $this->coordinateResolver !== null ? $this->fillImportCoordinates($prepared) : null;
        $created = 0;
        $updated = 0;
        $apply = function () use ($appKey, $prepared, $dryRun, $actorUserId, &$created, &$updated): void {
            foreach ($prepared as $item) {
                $existing = $item['existing'];
                $existing === null ? $created++ : $updated++;
                if ($dryRun) continue;
                if ($existing !== null) {
                    $data = array_replace((array)$existing['data'], $item['data']);
                    $formKey = $item['hasFormKey'] ? $item['formKey'] : $existing['form_key'];
                    $coordinates = $item['coordinates'];
                    if ((int)($existing['is_deleted'] ?? 0) === 1) {
                        $this->repository->restoreForImport($appKey, $item['activityKey'], $formKey, $item['osmid'], $data, $actorUserId, $coordinates);
                    } else {
                        $this->repository->update($appKey, $item['activityKey'], $formKey, $item['osmid'], $data, $actorUserId, $coordinates);
                    }
                } else {
                    $this->repository->create($appKey, $item['activityKey'], $item['formKey'], $item['osmid'], $item['data'], $actorUserId, $item['coordinates']);
                }
            }
        };
        if (!$dryRun && $this->transactions !== null) $this->transactions->run($apply);
        else $apply();
        return ['valid' => count($prepared), 'created' => $created, 'updated' => $updated, 'dry_run' => $dryRun]
            + ($lookup === null ? [] : ['coordinate_lookup'=>$lookup]);
    }

    private function fillImportCoordinates(array &$prepared): array
    {
        $targets = []; $preserved = 0;
        foreach ($prepared as $index => &$item) {
            if ($item['coordinates'] !== null && $item['coordinates']['latitude'] !== null) continue;
            $existing = $item['existing'];
            if ($existing !== null && $existing['osmid'] === $item['osmid']
                && isset($existing['latitude'], $existing['longitude'])) {
                $item['coordinates'] = ['latitude'=>(float)$existing['latitude'], 'longitude'=>(float)$existing['longitude']];
                $preserved++; continue;
            }
            $targets[$index] = $item['osmid'];
        }
        unset($item);
        $points = $this->coordinateResolver->resolve(array_values(array_unique($targets)));
        $filled = 0; $unresolved = [];
        foreach ($targets as $index => $osmid) {
            if (isset($points[$osmid])) { $prepared[$index]['coordinates'] = $points[$osmid]; $filled++; }
            else {
                // An OSM ID change must not retain coordinates for the previous feature.
                $prepared[$index]['coordinates'] = ['latitude'=>null,'longitude'=>null];
                $unresolved[] = ['row'=>$index, 'osmid'=>$osmid];
            }
        }
        return ['filled'=>$filled, 'preserved'=>$preserved, 'unresolved'=>$unresolved];
    }

    private function appFrom(array $input): string
    {
        $appKey = trim((string)($input['app'] ?? $input['app_key'] ?? ''));
        $this->schema->appConfig($appKey);
        return $appKey;
    }

    private function parts(string $appKey, array $input, bool $migration, ?array $fieldDefinitions = null): array
    {
        $formKey = isset($input['form_key']) && $input['form_key'] !== '' ? trim((string)$input['form_key']) : null;
        if ($formKey !== null) $this->schema->assertKey($formKey, 'form');
        $osmid = trim((string)($input['osmid'] ?? ''));
        $this->validateOsmid($osmid);
        $data = [];
        foreach ($input as $key => $value) {
            if (!is_string($key) || isset(self::RESERVED[$key])) continue;
            $data[$key] = $value;
        }
        if (count($data) > 256) throw new ActivityValidationException(['data' => 'At most 256 fields are allowed.']);
        $this->schema->validate($appKey, $data, $migration, $fieldDefinitions);
        return [$formKey, $osmid, $data, $this->coordinates($input)];
    }

    /** null means omitted; an explicit pair of nulls clears the snapshot. */
    private function coordinates(array $input): ?array
    {
        $hasLatitude = array_key_exists('latitude', $input);
        $hasLongitude = array_key_exists('longitude', $input);
        if (!$hasLatitude && !$hasLongitude) return null;
        if (!$hasLatitude || !$hasLongitude || (($input['latitude'] === null) !== ($input['longitude'] === null))) {
            throw new ActivityValidationException(['coordinates' => 'Latitude and longitude must be supplied together.']);
        }
        if ($input['latitude'] === null && $input['longitude'] === null) {
            return ['latitude' => null, 'longitude' => null];
        }
        $result = [];
        foreach (['latitude' => 90, 'longitude' => 180] as $field => $limit) {
            $value = $input[$field];
            if (!(is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
                || !is_finite((float)$value) || (float)$value < -$limit || (float)$value > $limit) {
                throw new ActivityValidationException([$field => sprintf('Expected a finite number between -%d and %d.', $limit, $limit)]);
            }
            $result[$field] = round((float)$value, 7);
        }
        return $result;
    }

    private function validateOsmid(string $osmid): void
    {
        if ($osmid === '') throw new ActivityValidationException(['osmid' => 'OSM ID is required.']);
        if (!preg_match('/\A(?:node|way|relation)\/[1-9][0-9]{0,18}\z/', $osmid)) {
            throw new ActivityValidationException(['osmid' => 'OSM ID must look like node/123, way/456, or relation/789.']);
        }
    }

    private function generateKey(string $appKey): string
    {
        $config = $this->schema->appConfig($appKey);
        $prefix = trim((string)($config['id_prefix'] ?? $appKey));
        $this->schema->assertKey($prefix, 'activity');
        return $prefix . '/' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
    }

    private function flatten(array $row): array
    {
        $flat = [
            'id' => (string)$row['activity_key'],
            'osmid' => (string)$row['osmid'],
            'latitude' => isset($row['latitude']) ? (float)$row['latitude'] : null,
            'longitude' => isset($row['longitude']) ? (float)$row['longitude'] : null,
            'created_at' => (string)$row['created_at'],
            'updated_at' => (string)$row['updated_at'],
            'updated_by_userid' => isset($row['updated_by_userid']) ? (string)$row['updated_by_userid'] : null,
            'updated_by_osm_display_name' => $row['updated_by_osm_display_name'] ?? null,
        ];
        if ($row['form_key'] !== null && $row['form_key'] !== '') $flat['form_key'] = (string)$row['form_key'];
        foreach ((array)$row['data'] as $key => $value) {
            if (!isset(self::RESERVED[$key])) $flat[$key] = $value;
        }
        return $flat;
    }
}

final class ActivityNotFoundException extends RuntimeException
{
}
