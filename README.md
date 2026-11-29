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

1. **Domain & Document Root:** Point your IONOS domain or subdomain (e.g. `stats.yourdomain.com`) to `~/tracksplash/public` and enable **SSL/TLS + Force HTTPS**.
2. **Production Config & Database Credentials (server-only, never committed):**
   Create `config/config.php` directly on IONOS (via SSH or one-time SFTP upload, with permissions `chmod 600`) based on `config/config.example.php`:
   - `'app_env' => 'production'` (enables `Secure` session cookies over HTTPS)
   - `'app_url' => 'https://your-subdomain.yourdomain.com'`
   - `'app_key'` — generate a unique 64-character hex key (`php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`)
   - `'db'` — your IONOS Managed MariaDB host (e.g. `db50xxxxxxxx.hosting-data.io`), database name, username, and password
   > **Note:** Database credentials live **only** in `config/config.php` on the server—do not put them in Git or GitHub Actions Secrets. GitHub Actions never overwrites `config/config.php`.
3. **Initialize Database & Admin Account:**
   - Import `sql/schema.sql` into your IONOS MariaDB database via **phpMyAdmin** in the IONOS Control Panel (or `mysql` over SSH).
   - Seed your initial admin user over SSH using the versioned PHP CLI binary (never `/usr/bin/php` on IONOS):
     ```bash
     /usr/bin/php8.3 ~/tracksplash/cron/create_admin.php
     ```
4. **Hourly Sync Cron (requires SSH `crontab -e`):**
   ```cron
   5 * * * * /usr/bin/php8.3 /home/www/tracksplash/cron/sync.php >> /home/www/tracksplash/logs/cron.log 2>&1
   ```
   *(Adjust `/usr/bin/php8.3` to `/usr/bin/php8.3-cli` if your IONOS contract uses `-cli`, and use your actual `$HOME/tracksplash` path from `pwd`. Do not use the IONOS Control Panel Cronjob Manager, which only hits HTTP URLs.)*

## CI/CD Deployment (GitHub Actions via SFTP)

Pushes to `main` (and manual `workflow_dispatch` runs) trigger [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml), which lints all PHP files, stages only deployable directories (`public/`, `src/`, `templates/`, `cron/`, `sql/`, `config/config.example.php`) into `./dist`, and uploads them via SFTP—preserving `config/config.php` and `logs/` on the server.

### Required GitHub Secrets

For **password-only SFTP** (standard for IONOS SFTP sub-users), set these secrets via `gh secret set` (your password goes directly to GitHub's encrypted store):

```bash
gh secret set IONOS_SSH_HOST -R yzukerman/tracksplash
gh secret set IONOS_SSH_USER -R yzukerman/tracksplash
gh secret set IONOS_SSH_PORT -R yzukerman/tracksplash --body "22"
gh secret set IONOS_SFTP_PASSWORD -R yzukerman/tracksplash
gh secret set IONOS_DEPLOY_PATH -R yzukerman/tracksplash
```

- `IONOS_DEPLOY_PATH` is relative to the SFTP user's root directory (e.g., `/tracksplash/` or `/` if the SFTP user is already chrooted to the `tracksplash` folder).
- If using an SSH key instead of a password, set `IONOS_SSH_PRIVATE_KEY` instead of `IONOS_SFTP_PASSWORD`.

Trigger a manual test deploy anytime with:
```bash
gh workflow run deploy.yml -R yzukerman/tracksplash
```
