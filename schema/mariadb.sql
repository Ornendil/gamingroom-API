CREATE TABLE IF NOT EXISTS gr_sessions (
    tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    date CHAR(10) NULL,
    last_updated BIGINT NULL,
    lnr TEXT NULL,
    navn TEXT NULL,
    computer VARCHAR(255) NULL,
    time_slot INT NULL,
    fra CHAR(5) NULL,
    til CHAR(5) NULL,
    PRIMARY KEY (tenant_slug, id),
    KEY id_sequence (id),
    KEY tenant_schedule (tenant_slug, date, computer, time_slot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS gr_rate_limits (
    bucket_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    requests_json LONGTEXT NOT NULL,
    expires_at BIGINT NOT NULL,
    KEY expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS gr_migrations (
    tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    source_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    row_count BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
