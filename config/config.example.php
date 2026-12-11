<?php
declare(strict_types=1);

// Copy this file to config.php. Keep real credentials outside Git.
return [
    'db' => [
        'dsn' => getenv('CMM_DB_DSN') ?: 'mysql:host=localhost;dbname=community_mapmaker;charset=utf8mb4',
        'user' => getenv('CMM_DB_USER') ?: '',
        'password' => getenv('CMM_DB_PASSWORD') ?: '',
    ],
    'mcp' => [
        'review_url' => 'https://api.example.jp/community-mapmaker-backend/api/mcp-review.php',
        'tokens' => [
            // SHA-256 of a random 64-hex bearer token => project-scoped grant.
            // See docs/mcp.md for provisioning and client registration.
        ],
    ],
    'auth' => [
        'registration_enabled' => true,
        'email_verification' => true,
        'verification_token_ttl_seconds' => 86400,
        'password_reset_token_ttl_seconds' => 3600,
        'resend_cooldown_seconds' => 60,
        'password_min_length' => 8,
        'allow_insecure_local_urls' => false,
        'verification_url' => 'https://api.example.jp/verify-email.html',
        'password_reset_url' => 'https://api.example.jp/reset-password.html',
        'rate_limit_secret' => getenv('CMM_RATE_LIMIT_SECRET') ?: '',
        // Optional: long-lived API tokens for trusted automation. A token may
        // call ONLY the activity import endpoints (api/activity-import.php and
        // api/activity-import-csv.php) and acts as the named admin account.
        // Generate a token:  php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
        // Store only its hash: php -r 'echo hash("sha256", "TOKEN"), PHP_EOL;'
        // Remove an entry to revoke that token.
        'admin_api_tokens' => [
            // ['token_hash' => '<sha256 hex>', 'user_id' => 1, 'label' => 'automation'],
        ],
        'osm_oauth' => [
            'client_id' => getenv('CMM_OSM_CLIENT_ID') ?: '',
            'client_secret' => getenv('CMM_OSM_CLIENT_SECRET') ?: '',
            'redirect_uri' => getenv('CMM_OSM_REDIRECT_URI') ?: '',
        ],
        // Same-origin requests are allowed automatically. List other website origins here.
        'allowed_origins' => [
            'https://example.jp',
        ],
        'trust_proxy_headers' => false,
        'rate_limits' => [
            'register_client' => ['limit' => 5, 'window_seconds' => 3600],
            'register_email' => ['limit' => 5, 'window_seconds' => 3600],
            'register_userid' => ['limit' => 5, 'window_seconds' => 3600],
            'resend_client' => ['limit' => 10, 'window_seconds' => 3600],
            'resend_email' => ['limit' => 5, 'window_seconds' => 3600],
            'reset_client' => ['limit' => 10, 'window_seconds' => 3600],
            'reset_email' => ['limit' => 5, 'window_seconds' => 3600],
        ],
    ],
    'activity' => [
        'max_payload_bytes' => 262144,
        // GD + cURL required. Keep the writable cache outside the Web document root.
        'thumbnail' => [
            'cache_ttl' => 86400,
            'max_entries' => 1000,
            // 'cache_dir' => '/private/writable/thumbnail-cache',
        ],
        // Public park page metadata. Keep the cache outside the Web document root.
        'park_lookup' => [
            'endpoint' => getenv('CMM_OVERPASS_URL') ?: 'https://overpass-api.de/api/interpreter',
            'cache_ttl' => 86400,
            // 'cache_dir' => '/private/writable/osm-park-cache',
        ],
        // CSV coordinate lookup only; a trusted Overpass endpoint, never supplied by clients.
        'coordinate_lookup' => [
            'endpoint' => getenv('CMM_OVERPASS_URL') ?: 'https://overpass-api.de/api/interpreter',
            'cache_ttl' => 86400,
            'budget_seconds' => 20,
            'osm_api_fallback' => true, // Read-only OSM API when Overpass is unavailable.
            // 'cache_dir' => '/private/writable/osm-coordinate-cache',
        ],
        'apps' => [
            'playgrounds' => [
                'id_prefix' => 'Playgrounds',
                'schema_file' => getenv('CMM_PLAYGROUNDS_ACTIVITY_SCHEMA') ?: __DIR__ . '/activity-schemas/playgrounds.json',
                // Until #1 adds anonymous posting, writes require an active account.
                'write_auth_required' => true,
            ],
        ],
    ],
    'mail' => [
        // Also used as the envelope sender (bounce address). Authorize the
        // sending server in this domain's SPF, or configure aligned DKIM.
        'from_address' => 'noreply@example.jp',
        'from_name' => 'Community Map Maker',
        'site_name' => 'Community Map Maker',
    ],
];
