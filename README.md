# Tracksplash

A lightweight, multi-tenant Unsplash Photo Performance Tracker built with vanilla PHP 8.3 (PDO, strict types, PSR-12) and MariaDB 11, designed for IONOS Linux Shared Hosting.

## Status & Progress

- **Phase 1 — Foundation, Auth & Sync (Complete & Deployed):**
  - Docker Compose local environment (`php:8.3-apache` + `mariadb:11`, UTC)
  - 5-table multi-tenant MariaDB schema (`sql/schema.sql` + `sql/migrations/002_add_user_unsplash_key.sql`)
  - Session authentication, Argon2id/bcrypt password hashing, CSRF protection, RBAC, and `app_env`-aware `Secure` cookies (`src/AuthService.php`)
  - AES-256-GCM encryption for per-user Unsplash Access Keys (`src/Crypto.php`)
  - Batched Unsplash API ingestion (`stats=true`, `per_page=30`, `X-Ratelimit-Remaining` tracking) with idempotent daily snapshots and Day-0 backfill protection (`src/UnsplashClient.php`, `src/SyncService.php`, `cron/sync.php`)
  - Automated SFTP deployment via GitHub Actions (`.github/workflows/deploy.yml`) verified live on IONOS with hourly cron active
- **Phase 2 — Analytics Service (Complete & Deployed):**
  - Strictly `user_id`-scoped `src/AnalyticsService.php` with `normalizeDateRange()`, `getPortfolioSummary()`, `getPeriodLeaderboard()`, `getNewPhotoCohorts()`, `getCohortLaunchCurve()`, `getPhotoDailyTrend()`, `getSyncHealth()`, and `getSyncLogs()`
  - Authenticated, tenant-isolated JSON API endpoints in `public/index.php` (`GET /api/photo-trend`, `GET /api/cohort-curve`)
  - Transactional MariaDB integration test suite (`tests/analytics_service_test.php`) verifying period isolation, velocity, cohort medians/badges, sync health, and multi-tenant isolation
- **Phase 3 — Dashboard, Cohorts, Photo Detail & Admin UI (Complete & Deployed):**
  - Admin user provisioning, account edits, encrypted per-user Unsplash Access Key rotation/clearing, self-demotion/deactivation guards, and password reset links/temp passwords (`src/AdminUserService.php`, `templates/admin_users.php`)
  - Enforced `must_change_password`, self-service password change (`/account/password`), and one-time 24h SHA-256 reset token redemption (`/reset-password`) in `src/AuthService.php`
  - Photography-first Tailwind + Alpine.js + Chart.js UI (`templates/layout.php`, `templates/dashboard.php`, `templates/cohorts.php`, `templates/photo_detail.php`, `templates/sync_log.php`, `public/assets/app.js`) with Portfolio KPI strip, New vs. Backlist split bar, sortable Period Delta Leaderboard, New Releases Spotlight cards with bar-color legend, dual-axis daily/cumulative trend charts, clickable Sync Health badge, and hoverable `(i)` metric explanation tooltips
  - Non-destructive transactional Admin/Auth integration test suite (`tests/phase3_test.php`)
- **Phase 4 — Deployment & Hardening (Complete):**
  - Security headers (`Content-Security-Policy`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`, `Cache-Control: no-store, private`, production `Strict-Transport-Security`, removed `X-Powered-By`) and production HTTPS redirect + safe exception handling (`public/index.php`, `public/.htaccess`)
  - Hardened session options (`use_only_cookies`, `use_strict_mode`, `HttpOnly`, `SameSite=Lax`, `app_env`-aware `Secure`), constant-time login failure verification, and CSRF token rotation on login (`src/AuthService.php`)
  - Non-blocking `flock()` overlap lock and per-user error isolation in `cron/sync.php`
  - End-to-end HTTP security & acceptance verification suite (`tests/phase4_security_test.php`) covering all 7 specification acceptance criteria

## Architecture

- **Backend:** Vanilla PHP 8.3 with PDO (`strict_types=1`), no Composer or framework dependencies.
- **Database:** MariaDB 11 (`sql/schema.sql` + incremental `sql/migrations/`).
- **Frontend:** Server-rendered PHP templates with Tailwind CSS, Alpine.js, and Chart.js via CDN (no Node.js build step).
- **Web Root Isolation:** Only `public/` is served by Apache (`mod_rewrite` with `RewriteBase /`). `config/`, `cron/`, `sql/`, `src/`, and `templates/` live strictly outside the document root.
- **Multi-Tenant Isolation:** Every photo, daily snapshot, and sync log is scoped by `user_id` from `$_SESSION['user_id']`. Per-user Unsplash Access Keys are encrypted at rest with AES-256-GCM (`src/Crypto.php`).

## Application Routes & JSON API

All analytics routes and `/api/*` endpoints require an active authenticated session (redirecting HTML routes to `/login`, returning HTTP `401` JSON on `/api/*`, and enforcing `/account/password` when `must_change_password = 1`) and strictly scope queries to `$_SESSION['user_id']`:

- `GET /` — Dashboard (Portfolio KPI Strip, New vs. Backlist split bar, data-gated `7D / 30D / 90D / All Data Available / Custom` date presets, relevance-filtered leaderboard, age filters, search, and sortable columns).
- `GET /cohorts` — New Releases Spotlight (30/60/90d recency window, Day 7/14/30 milestones, portfolio medians, and status cards).
- `GET /photo?id={photo_id}&days={7|30|90|all}&from={dashboard|cohorts}` — Photo Detail drill-down with Period vs. Lifetime metrics, age-gated `7D / 30D / 90D / All Data Available` toggles, `"Data available since"` indicator, dual-axis Chart.js trend (`Daily` / `Cumulative`), Day 1–30 launch curve, and context-aware breadcrumb/nav state (returns HTTP `404` if not owned by the signed-in user).
- `GET /sync-log?limit={30|100}` — User-scoped cron sync audit log and rate-limit history.
- `GET/POST /account/password` — Change own password (requires current password unless `must_change_password = 1`).
- `GET/POST /forgot-password` — Public forgot-password guidance and reset token/URL entry (linked from `/login`).
- `GET/POST /reset-password?token={token}` — Public one-time 24-hour reset token redemption.
- `GET/POST /admin/users` & `POST /admin/users/{id}/reset-password` — Admin-only (`403` for standard users) account provisioning, Unsplash portfolio/key management, activation toggles, and password resets.
- `GET /api/photo-trend?id={photo_id}&days={7|30|90|all}` — JSON time-series arrays (`dates`, `views_delta`, `downloads_delta`, `views_total`, `downloads_total`, `likes_total`) and `photo.first_stat_date` for Chart.js (`404` if unowned).
- `GET /api/cohort-curve?id={photo_id}` — JSON Day-1..Day-30 cumulative curve vs. portfolio median (`404` if unowned).

## Local Development (Docker Compose)

1. **Create local config:**
   ```bash
   cp config/config.example.php config/config.php
   ```
   Generate a 64-character hex `app_key` for AES-256-GCM encryption and set it in `config/config.php`:
   ```bash
   openssl rand -hex 32
   ```

2. **Start the stack (Apache + PHP 8.3 + MariaDB 11):**
   ```bash
   docker compose up -d --build
   ```
   The app is available at `http://localhost:8080`, and MariaDB automatically imports `sql/schema.sql` on first boot.

3. **Create an initial admin user:**
   ```bash
   docker compose exec web php cron/create_admin.php
   ```
   You can also pass flags non-interactively:
   ```bash
   docker compose exec web php cron/create_admin.php \
     --email=you@example.com \
     --password=your-secure-password \
     --unsplash=your_unsplash_username \
     --unsplash-key=your_unsplash_access_key
   ```

4. **Run the daily snapshot sync manually:**
   ```bash
   docker compose exec web php cron/sync.php
   ```

5. **Lint all PHP files:**
   ```bash
   docker compose exec web sh -c 'find src cron public templates tests -name "*.php" -print0 | xargs -0 -n1 php -l'
   ```

6. **Run integration & HTTP security test suites (non-destructive):**
   ```bash
   docker compose exec web php tests/analytics_service_test.php
   docker compose exec web php tests/phase3_test.php
   docker compose exec web php tests/phase4_security_test.php
   ```

## Production Setup (IONOS Shared Hosting)

1. **Domain & Document Root:** Point your IONOS domain or subdomain (e.g. `stats.yourdomain.com`) to `~/tracksplash/public`, set its PHP version to **PHP 8.3**, and enable **SSL/TLS + Force HTTPS**.
2. **Production Config & Database Credentials (server-only, never committed):**
   Create `config/config.php` directly on IONOS (via SSH or one-time SFTP upload, with permissions `chmod 600`) based on `config/config.example.php`:
   - `'app_env' => 'production'` (enables `Secure` session cookies over HTTPS)
   - `'app_url' => 'https://your-subdomain.yourdomain.com'`
   - `'app_key'` — generate a unique 64-character hex key (`openssl rand -hex 32`)
   - `'db'` — your IONOS Managed MariaDB host (e.g. `db50xxxxxxxx.hosting-data.io`), database name (`dbs...`), username (`o...` / `dbu...`), and password
   > **Note:** Database credentials live **only** in `config/config.php` on the server—do not put them in Git or GitHub Actions Secrets. GitHub Actions never overwrites `config/config.php`.
3. **Initialize Database & Admin Account:**
   - Import `sql/schema.sql` into your IONOS MariaDB database via **phpMyAdmin** in the IONOS Control Panel (or `mysql` over SSH).
   - Seed your initial admin user over SSH using the versioned PHP CLI binary (never plain `php` on IONOS, which points to legacy CGI; check `which php8.3 php8.3-cli`):
     ```bash
     /usr/bin/php8.3-cli ~/tracksplash/cron/create_admin.php
     ```
4. **Hourly Sync Cron (requires SSH `crontab -e`):**
   ```cron
   5 * * * * /usr/bin/php8.3-cli /full/path/to/tracksplash/cron/sync.php >> /full/path/to/tracksplash/logs/cron.log 2>&1
   ```
   *(Create `logs/` first and run `pwd` for the exact path. Do not use the IONOS Control Panel Cronjob Manager, which only hits HTTP URLs.)*

## CI/CD Deployment (GitHub Actions via SFTP)

Pushes to `main` (and manual `workflow_dispatch` runs) trigger [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml), which lints all PHP files, stages only deployable directories (`public/`, `src/`, `templates/`, `cron/`, `sql/`, `config/config.example.php`) into `./dist`, and uploads them via SFTP (`sftp_only: true`)—preserving `config/config.php` and `logs/` on the server.

### Required GitHub Secrets

For **password-only SFTP** (standard for IONOS SFTP sub-users), set these secrets via `gh secret set` or `https://github.com/yzukerman/tracksplash/settings/secrets/actions`:

```bash
gh secret set IONOS_SSH_HOST -R yzukerman/tracksplash
gh secret set IONOS_SSH_USER -R yzukerman/tracksplash
gh secret set IONOS_SSH_PORT -R yzukerman/tracksplash --body "22"
gh secret set IONOS_SFTP_PASSWORD -R yzukerman/tracksplash
gh secret set IONOS_DEPLOY_PATH -R yzukerman/tracksplash --body "./"
```

- `IONOS_DEPLOY_PATH` is relative to the SFTP user's landing directory (`./` if the SFTP user lands directly in the `tracksplash` root folder).
- If using an SSH key instead of a password, set `IONOS_SSH_PRIVATE_KEY` instead of `IONOS_SFTP_PASSWORD`.

Trigger a manual test deploy anytime with:
```bash
gh workflow run deploy.yml -R yzukerman/tracksplash
```
