-- Migration 003: Add collection membership tracking to photos and photo_stats_daily
ALTER TABLE photos
    ADD COLUMN IF NOT EXISTS collections_synced_at DATETIME NULL AFTER first_seen_at;

ALTER TABLE photo_stats_daily
    ADD COLUMN IF NOT EXISTS collections_total INT UNSIGNED NULL DEFAULT NULL AFTER downloads_delta,
    ADD COLUMN IF NOT EXISTS collections_delta INT NOT NULL DEFAULT 0 AFTER collections_total;
