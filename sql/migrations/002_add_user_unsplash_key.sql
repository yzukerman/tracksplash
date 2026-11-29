-- Migration 002: Add per-user encrypted Unsplash Access Key column to users
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS unsplash_access_key_enc TEXT NULL AFTER unsplash_username;
