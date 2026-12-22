-- Migration 004: Add photo_tags and featured_topics tables for Tag/Topic Rollups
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
