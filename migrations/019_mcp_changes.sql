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
