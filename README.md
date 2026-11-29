# Tracksplash

A lightweight, multi-tenant Unsplash Photo Performance Tracker built with vanilla PHP 8.3 (PDO, strict types, PSR-12) and MariaDB 11, designed for IONOS Linux Shared Hosting.

## Architecture

- **Backend:** Vanilla PHP 8.3 with PDO (`strict_types=1`), no Composer or framework dependencies.
- **Database:** MariaDB 11 (`sql/schema.sql` + incremental `sql/migrations/`).
- **Frontend:** Server-rendered PHP templates with Tailwind CSS, Alpine.js, and Chart.js via CDN (no Node.js build step).
- **Web Root Isolation:** Only `public/` is served by Apache (`mod_rewrite`). `config/`, `cron/`, `sql/`, `src/`, and `templates/` live strictly outside the document root.
- **Multi-Tenant Isolation:** Every photo, daily snapshot, and sync log is scoped by `user_id` from `$_SESSION['user_id']`. Per-user Unsplash Access Keys are encrypted at rest with AES-256-GCM (`src/Crypto.php`).

## Local Development (Docker Compose)

1. **Create local config:**
   ```bash
   cp config/config.example.php config/config.php
   ```
   Generate a 64-character hex `app_key` for AES-256-GCM encryption and set it in `config/config.php`:
   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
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
   docker compose exec web sh -c 'find src cron public templates -name "*.php" -print0 | xargs -0 -n1 php -l'
   ```

## Production Setup (IONOS Shared Hosting)

1. Point your IONOS domain's Document Root to `~/tracksplash/public` and enable SSL/TLS (force HTTPS).
2. Create `~/tracksplash/config/config.php` on the server (`chmod 600`) with `'app_env' => 'production'`, your IONOS MariaDB credentials, and a generated `app_key`.
3. Import `sql/schema.sql` into your IONOS MariaDB database, then run `create_admin.php` over SSH using the versioned PHP CLI binary (e.g. `/usr/bin/php8.3` or `/usr/bin/php8.3-cli`).
4. Configure server-side hourly cron via `crontab -e`:
   ```cron
   5 * * * * /usr/bin/php8.3 /home/www/tracksplash/cron/sync.php >> /home/www/tracksplash/logs/cron.log 2>&1
   ```

## CI/CD Deployment (GitHub Actions)

Pushes to `main` trigger [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml), which lints all PHP files, stages only deployable directories (`public/`, `src/`, `templates/`, `cron/`, `sql/`, `config/config.example.php`) into `./dist`, and uploads them via SFTP (preserving `config/config.php` and `logs/` on the server).

Configure these secrets under **GitHub Repo → Settings → Secrets and variables → Actions** (or via `gh secret set`):

- `IONOS_SSH_HOST`
- `IONOS_SSH_USER`
- `IONOS_SSH_PORT` (`22`)
- `IONOS_SSH_PRIVATE_KEY` *(or `IONOS_SFTP_PASSWORD` for password-based SFTP)*
- `IONOS_DEPLOY_PATH` (ending with `/`, e.g. `/tracksplash/`)
