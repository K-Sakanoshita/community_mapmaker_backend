CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    userid VARCHAR(64) NOT NULL,
    userid_normalized VARCHAR(64) NOT NULL,
    email VARCHAR(255) NULL,
    email_normalized VARCHAR(255) NULL,
    password_hash VARCHAR(255) NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    role VARCHAR(32) NOT NULL DEFAULT 'user',
    email_verified_at DATETIME NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_users_userid_normalized (userid_normalized),
    UNIQUE KEY uq_users_email_normalized (email_normalized),
    KEY idx_users_status (status),
    KEY idx_users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE userid_aliases (
    userid_normalized VARCHAR(64) NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    CONSTRAINT fk_userid_aliases_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE osm_identities (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    osm_subject VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    osm_display_name VARCHAR(255) NULL,
    UNIQUE KEY uq_osm_identities_subject (osm_subject),
    CONSTRAINT fk_osm_identities_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose VARCHAR(32) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_auth_tokens_hash (token_hash),
    KEY idx_auth_tokens_user_purpose (user_id, purpose),
    KEY idx_auth_tokens_expires_at (expires_at),
    CONSTRAINT fk_auth_tokens_user FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_rate_limits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    action_key VARCHAR(64) NOT NULL,
    subject_hash CHAR(64) NOT NULL,
    window_started_at DATETIME NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_auth_rate_limit (action_key, subject_hash),
    KEY idx_auth_rate_limits_updated_at (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE activities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    app_key VARCHAR(64) NOT NULL,
    activity_key VARCHAR(128) NOT NULL,
    form_key VARCHAR(64) NULL,
    osmid VARCHAR(64) NOT NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    data_json JSON NOT NULL,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_activities_app_activity (app_key, activity_key),
    KEY idx_activities_app_osmid (app_key, osmid),
    KEY idx_activities_app_active_lon_lat (app_key, is_deleted, longitude, latitude),
    KEY idx_activities_app_updated (app_key, updated_at),
    KEY idx_activities_app_active_id (app_key, is_deleted, id),
    KEY idx_activities_created_by (created_by_user_id, created_at),
    KEY idx_activities_updated_by (updated_by_user_id, updated_at),
    CONSTRAINT fk_activities_created_by FOREIGN KEY (created_by_user_id)
        REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_activities_updated_by FOREIGN KEY (updated_by_user_id)
        REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE projects (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    app_key VARCHAR(64) NOT NULL,
    project_name VARCHAR(255) NOT NULL,
    frontend_url VARCHAR(2048) NULL,
    frontend_public TINYINT(1) NOT NULL DEFAULT 0,
    recruiting TINYINT(1) NOT NULL DEFAULT 0,
    page_rendering_json JSON NULL,
    schema_json JSON NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    deleted_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_projects_app_key (app_key),
    KEY idx_projects_created_by (created_by_user_id),
    CONSTRAINT fk_projects_created_by FOREIGN KEY (created_by_user_id)
        REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_projects (
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    role VARCHAR(32) NOT NULL DEFAULT 'editor',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, project_id),
    KEY idx_user_projects_project (project_id, role),
    CONSTRAINT fk_user_projects_user FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_projects_project FOREIGN KEY (project_id)
        REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_user_id BIGINT UNSIGNED NULL,
    action VARCHAR(64) NOT NULL,
    target_type VARCHAR(32) NOT NULL,
    target_id BIGINT UNSIGNED NULL,
    detail_json JSON NULL,
    created_at DATETIME NOT NULL,
    KEY idx_admin_audit_admin_created (admin_user_id, created_at),
    KEY idx_admin_audit_target (target_type, target_id),
    CONSTRAINT fk_admin_audit_admin FOREIGN KEY (admin_user_id)
        REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_apps (
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    app_name VARCHAR(255) NOT NULL,
    allowed_origin VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    redirect_uri VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    app_key VARCHAR(64) NOT NULL,
    scopes JSON NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    KEY idx_external_apps_origin (allowed_origin, enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_app_grants (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY uq_external_grants_app_user (client_id, user_id),
    CONSTRAINT fk_external_grants_app FOREIGN KEY (client_id) REFERENCES external_apps(client_id) ON DELETE CASCADE,
    CONSTRAINT fk_external_grants_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_app_keys (
    key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    grant_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('code', 'token') NOT NULL,
    challenge CHAR(43) CHARACTER SET ascii COLLATE ascii_bin NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_external_keys_grant_expiry (grant_id, expires_at),
    CONSTRAINT fk_external_keys_grant FOREIGN KEY (grant_id) REFERENCES external_app_grants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO external_apps (client_id, app_name, allowed_origin, redirect_uri, app_key, scopes)
VALUES
    ('machi-scrapbook', 'まちのスクラップブック', 'https://machi-scrapbook.openacrossbase.net', 'https://machi-scrapbook.openacrossbase.net/oauth/callback/', 'machi-scrapbook', '["batch:create","batch:update","batch:delete"]'),
    ('playgrounds', '遊具のある公園マップ', 'https://playgrounds.openacrossbase.net', 'https://playgrounds.openacrossbase.net/oauth/callback/', 'playgrounds', '["activities:create","activities:update","activities:delete"]')
ON DUPLICATE KEY UPDATE client_id = external_apps.client_id;
CREATE TABLE IF NOT EXISTS mcp_change_plans (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    plan_json JSON NOT NULL,
    result_json JSON NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_mcp_plan_expiry (expires_at),
    CONSTRAINT fk_mcp_plan_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_mcp_plan_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mcp_activity_sources (
    project_id BIGINT UNSIGNED NOT NULL,
    source_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_key VARCHAR(512) NOT NULL,
    activity_key VARCHAR(128) NOT NULL,
    PRIMARY KEY (project_id, source_hash),
    CONSTRAINT fk_mcp_source_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
