-- Tracksplash Multi-Tenant MariaDB 11 Schema
-- All timestamps and stat_date values are stored in UTC.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,          -- PHP password_hash() (Argon2id / bcrypt)
    role ENUM('admin', 'user') NOT NULL DEFAULT 'user',
    unsplash_username VARCHAR(100) NULL UNIQUE,   -- Portfolio tracked for this account
    unsplash_access_key_enc TEXT NULL,            -- AES-256-GCM encrypted per-user Unsplash Access Key
    is_active TINYINT(1) NOT NULL DEFAULT 1,      -- Admin can suspend without deleting data
    must_change_password TINYINT(1) NOT NULL DEFAULT 0, -- Force reset on next login
    last_synced_at DATETIME NULL,                 -- Used by cron to schedule multi-user batches
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_sync_queue (is_active, last_synced_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,          -- SHA-256 hash of raw reset token
    created_by_admin_id INT UNSIGNED NULL,
    expires_at DATETIME NOT NULL,                 -- 24 hours from issue
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reset_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_reset_admin
        FOREIGN KEY (created_by_admin_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS photos (
    user_id INT UNSIGNED NOT NULL,
    photo_id VARCHAR(32) NOT NULL,                -- Unsplash photo ID
    slug VARCHAR(255) NOT NULL,
    description TEXT NULL,
    thumb_url VARCHAR(512) NOT NULL,
    unsplash_url VARCHAR(512) NOT NULL,
    uploaded_at DATETIME NOT NULL,                -- Unsplash created_at (UTC)
    first_seen_at DATETIME NOT NULL,
    collections_synced_at DATETIME NULL,          -- Last GET /photos/{id} collection sync (UTC)
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (user_id, photo_id),
    INDEX idx_user_uploaded (user_id, uploaded_at),
    CONSTRAINT fk_photos_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS photo_stats_daily (
    user_id INT UNSIGNED NOT NULL,
    photo_id VARCHAR(32) NOT NULL,
    stat_date DATE NOT NULL,                      -- UTC calendar date of snapshot
    views_total BIGINT UNSIGNED NOT NULL,
    downloads_total BIGINT UNSIGNED NOT NULL,
    likes_total INT UNSIGNED NOT NULL,
    views_delta INT NOT NULL DEFAULT 0,           -- Precomputed: today - previous snapshot
    downloads_delta INT NOT NULL DEFAULT 0,
    collections_total INT UNSIGNED NULL DEFAULT NULL,
    collections_delta INT NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, photo_id, stat_date),
    INDEX idx_user_stat_date (user_id, stat_date),
    CONSTRAINT fk_stats_photo
        FOREIGN KEY (user_id, photo_id) REFERENCES photos(user_id, photo_id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    ran_at DATETIME NOT NULL,
    photos_synced INT NOT NULL DEFAULT 0,
    api_calls_made INT NOT NULL DEFAULT 0,
    rate_limit_remaining INT NULL,
    status ENUM('success', 'partial', 'error') NOT NULL,
    error_message TEXT NULL,
    INDEX idx_user_ran_at (user_id, ran_at),
    CONSTRAINT fk_sync_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS photo_tags (
    user_id INT UNSIGNED NOT NULL,
    photo_id VARCHAR(32) NOT NULL,
    tag_slug VARCHAR(100) NOT NULL,
    tag_type ENUM('tag', 'topic') NOT NULL DEFAULT 'tag',
    tag_title VARCHAR(150) NOT NULL,
    PRIMARY KEY (user_id, photo_id, tag_type, tag_slug),
    INDEX idx_user_type_slug (user_id, tag_type, tag_slug),
    CONSTRAINT fk_photo_tags_photo
        FOREIGN KEY (user_id, photo_id) REFERENCES photos(user_id, photo_id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS featured_topics (
    topic_slug VARCHAR(100) NOT NULL PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    total_photos BIGINT UNSIGNED NOT NULL DEFAULT 0,
    unsplash_url VARCHAR(512) NULL,
    position INT UNSIGNED NOT NULL DEFAULT 0,
    fetched_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
