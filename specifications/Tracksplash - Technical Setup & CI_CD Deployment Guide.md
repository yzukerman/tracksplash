# **Tracksplash — Technical Setup & CI/CD Deployment Guide**

# **1\. Overview & Environment Parity Strategy**

This guide provides the exact local development setup and automated production deployment pipeline for **Tracksplash** (Unsplash Photo Performance Tracker). It is designed so a coding agent can scaffold, test, and verify the entire application locally with full parity to **IONOS Linux Shared Hosting**, and deploy safely via **GitHub Actions over SSH/SFTP**.

## **Target Stack Parity**

| Layer | Local Development (Docker Compose) | Production (IONOS Shared Hosting) |
| :---- | :---- | :---- |
| **Web Server** | Apache 2.4 (`php:8.3-apache`) with `mod_rewrite` | Apache 2.4 with `.htaccess` support |
| **PHP Runtime** | PHP 8.3 (Apache module \+ CLI, UTC timezone) | PHP 8.2 / 8.3 / 8.4 (Web \+ explicit CLI binary) |
| **Database** | MariaDB 11 (`db` container, UTC timezone) | IONOS Managed MariaDB (`db50xxxx.hosting-data.io`) |
| **Document Root** | `/var/www/html/public` | Domain Document Root pointed to `.../tracksplash/public` |
| **Scheduled Tasks** | Manual CLI invocation (`docker compose exec web php cron/sync.php`) | Server-side SSH Cron (`crontab -e`, hourly UTC) |
| **Deployment** | Local volume mount (`.:/var/www/html`) | GitHub Actions (`rsync` over SSH or SFTP) |

# **2\. Repository Layout & Git Ignore Rules**

The coding agent MUST organize the repository so that secrets, configuration, cron scripts, and PHP source files live **outside** the public web root (`public/`), while Docker and GitHub Actions files are excluded from production deployments.

```
tracksplash/
├── .github/
│   └── workflows/
│       └── deploy.yml          # GitHub Actions CI/CD (Lint + SSH/SFTP Deploy to IONOS)
├── docker/
│   └── Dockerfile              # PHP 8.3 + Apache + mod_rewrite + pdo_mysql
├── config/
│   ├── config.example.php      # Safe template committed to Git
│   └── config.php              # Local/Production secrets (STRICTLY GITIGNORED)
├── cron/
│   ├── create_admin.php        # CLI-only initial admin bootstrap script
│   └── sync.php                # CLI-only hourly multi-user snapshot script
├── sql/
│   └── schema.sql              # Multi-tenant MariaDB schema (auto-loaded in Docker)
├── src/
│   ├── Database.php
│   ├── AuthService.php
│   ├── AdminUserService.php
│   ├── UnsplashClient.php
│   ├── SyncService.php
│   └── AnalyticsService.php
├── templates/
│   └── ...                     # Server-rendered PHP templates
├── public/                     # Apache & IONOS Document Root points here
│   ├── index.php               # Front controller / router
│   ├── .htaccess               # Clean URL rewriting & security headers
│   └── assets/
│       └── app.js
├── compose.yaml                # Local Docker Compose orchestration
└── .gitignore
```

## **Required `.gitignore` Entries**

```
# Production and local secrets
config/config.php
.env
*.pem
*.key
id_ed25519*

# Logs and local artifacts
logs/
*.log
.DS_Store
```

# **3\. Local Development Environment (Docker Compose)**

Docker Compose replicates IONOS’s Linux \+ Apache \+ `.htaccess` \+ PHP \+ MariaDB stack locally with zero host-machine configuration drift.

## **3.1 `docker/Dockerfile`**

```
FROM php:8.3-apache

# Install PDO MySQL/MariaDB driver (cURL and OpenSSL are built into php:8.3-apache)
RUN docker-php-ext-install pdo pdo_mysql

# Enable Apache mod_rewrite for public/.htaccess routing
RUN a2enmod rewrite

# Point Apache DocumentRoot to /var/www/html/public (matching IONOS layout)
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Enforce UTC timezone so stat_date and cron delta calculations match production
RUN echo "date.timezone = UTC" > /usr/local/etc/php/conf.d/timezone.ini
```

## **3.2 `compose.yaml`**

```
services:
  web:
    build:
      context: .
      dockerfile: docker/Dockerfile
    ports:
      - "8080:80"
    volumes:
      - .:/var/www/html
    depends_on:
      db:
        condition: service_healthy

  db:
    image: mariadb:11
    environment:
      MARIADB_DATABASE: tracksplash
      MARIADB_USER: tracksplash
      MARIADB_PASSWORD: localdevpassword
      MARIADB_ROOT_PASSWORD: rootpassword
      TZ: UTC
    ports:
      - "3306:3306"
    volumes:
      - db_data:/var/lib/mysql
      - ./sql/schema.sql:/docker-entrypoint-initdb.d/01-schema.sql:ro
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 5s
      timeout: 5s
      retries: 10

volumes:
  db_data:
```

## **3.3 `config/config.example.php`**

The coding agent must copy `config/config.example.php` to `config/config.php` for local development. Using an app\_env flag avoids the common local-vs-production HTTPS cookie trap (browsers drop Secure session cookies over plain `http://localhost:8080`).

```
<?php
declare(strict_types=1);

return [
    // 'local' disables Secure cookie flag for http://localhost:8080;
    // MUST be 'production' on IONOS HTTPS.
    'app_env' => 'local',
    'app_url' => 'http://localhost:8080',

    // Database connection (Docker uses host 'db'; IONOS uses remote host e.g. db50xxxx.hosting-data.io)
    'db' => [
        'host'    => 'db',
        'port'    => 3306,
        'name'    => 'tracksplash',
        'user'    => 'tracksplash',
        'pass'    => 'localdevpassword',
        'charset' => 'utf8mb4',
    ],

    // Unsplash API Application Access Key (Client-ID)
    'unsplash' => [
        'access_key' => 'YOUR_UNSPLASH_ACCESS_KEY',
    ],
];
```

## **3.4 `public/.htaccess`**

```
RewriteEngine On

# Block direct access to hidden files (e.g., .htaccess, .git)
RewriteRule "(^|/)\." - [F]

# Route all non-file, non-directory requests to the front controller
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
```

## **3.5 Everyday Commands for the Coding Agent**

| Task | Command |
| :---- | :---- |
| **Start / rebuild stack** | `docker compose up -d --build` (app live at `http://localhost:8080`) |
| **Create initial admin user** | `docker compose exec web php cron/create_admin.php` |
| **Run hourly sync manually** | `docker compose exec web php cron/sync.php` |
| **PHP syntax lint across repo** | `docker compose exec web sh -c 'find src cron public templates -name "*.php" -print0 | xargs -0 -n1 php -l'` |
| **Open MariaDB shell** | `docker compose exec db mariadb -u tracksplash -plocaldevpassword tracksplash` |
| **Wipe DB & re-import schema** | `docker compose down -v && docker compose up -d` |
| **Tail Apache error logs** | `docker compose logs -f web` |

# **4\. IONOS Shared Hosting Production Setup**

Before enabling automated GitHub Actions deployment, perform this one-time setup on the IONOS account.

## **4.1 Directory & Document Root Setup**

* Connect to IONOS via SSH/SFTP and create the target application directory outside the default web root (e.g., `~/tracksplash`).  
* In the IONOS Control Panel (**Domains & SSL → Domain Settings → Target Directory**), point your Tracksplash domain or subdomain (e.g., `stats.yourdomain.com`) strictly to `~/tracksplash/public`.  
* Enable the free IONOS **SSL/TLS Certificate** and force HTTPS redirection.  
* Manually create `~/tracksplash/config/config.php` on the IONOS server with `'app_env' => 'production'`, your IONOS MariaDB hostname (e.g., `db50123456.hosting-data.io`), database credentials, and `UNSPLASH_ACCESS_KEY`. Set permissions to `chmod 600 ~/tracksplash/config/config.php`.

## **4.2 Database Initialization**

Import `sql/schema.sql` into your IONOS MariaDB database either via phpMyAdmin in the IONOS Control Panel or over SSH:

```
mysql -h db50xxxxxxxx.hosting-data.io -u dbu_username -p dbs_tracksplash < ~/tracksplash/sql/schema.sql
```

Then seed the initial `admin` account over SSH:

```
/usr/bin/php8.3 ~/tracksplash/cron/create_admin.php
```

## **4.3 IONOS PHP CLI Paths & Server-Side Cron Job**

**Critical IONOS Requirement:**

* **Do NOT use the IONOS Control Panel Cronjob Manager** for `cron/sync.php`—the web-panel Cronjob Manager only triggers HTTP URLs and enforces a 60-second execution limit, whereas `cron/sync.php` enforces a CLI-only guard (`PHP_SAPI !== 'cli'`).  
* **Use Server-Side Cron via SSH (`crontab -e`)** instead.  
* **Never call `/usr/bin/php` on IONOS**—it symlinks to legacy PHP 4.4. Always specify the versioned PHP CLI binary based on your IONOS contract date (see [IONOS PHP CLI Documentation](https://www.ionos.com/help/hosting/using-php-for-web-projects/executing-php-files-via-the-command-line-php-cli/)):

| PHP Version | Contracts Purchased Before July 21, 2026 | Contracts Purchased From July 21, 2026 Onward |
| :---- | :---- | :---- |
| **PHP 8.4** | `/usr/bin/php8.4-cli` | `/usr/bin/php8.4` |
| **PHP 8.3** | `/usr/bin/php8.3-cli` | `/usr/bin/php8.3` |
| **PHP 8.2** | `/usr/bin/php8.2-cli` | `/usr/bin/php8.2` |

Verify the exact path on your server via SSH with `which php8.3 php8.3-cli` and `pwd`, then configure `crontab -e` to run hourly:

```
# Run Tracksplash multi-user sync every hour at minute 5 (UTC)
5 * * * * /usr/bin/php8.3 /home/www/tracksplash/cron/sync.php >> /home/www/tracksplash/logs/cron.log 2>&1
```

*(Adjust `/usr/bin/php8.3` to `/usr/bin/php8.3-cli` and `/home/www/tracksplash` to your actual `$HOME/tracksplash` path from `pwd`.)*

# **5\. CI/CD Pipeline: GitHub Actions with SSH / SFTP to IONOS**

Deploying via GitHub Actions eliminates manual uploads and keeps production synchronized with the `main` branch while protecting server-only secrets (`config/config.php`) and logs.

## **5.1 One-Time SSH Key Configuration (Recommended Over Passwords)**

1. On your local machine, generate a dedicated ED25519 deploy keypair with **no passphrase**:

```
ssh-keygen -t ed25519 -C "github-actions-tracksplash" -f ./ionos_deploy_key -N ""
```

2. Copy the public key (`ionos_deploy_key.pub`) to your IONOS account’s `~/.ssh/authorized_keys`:

```
ssh-copy-id -i ./ionos_deploy_key.pub u12345678@access123456789.webspace-data.io
```

   *(Ensure `~/.ssh` has `chmod 700` and `~/.ssh/authorized_keys` has `chmod 600` on IONOS.)*

   

3. Copy the entire contents of the private key (`ionos_deploy_key`) into a GitHub Actions Secret, then delete the local private key copy if not needed.

## **5.2 Required GitHub Repository Secrets**

Configure these under **GitHub Repo → Settings → Secrets and variables → Actions**:

| Secret Name | Example Value | Notes |
| :---- | :---- | :---- |
| `IONOS_SSH_HOST` | `access123456789.webspace-data.io` | SFTP/SSH hostname from IONOS Control Panel |
| `IONOS_SSH_USER` | `u12345678` | IONOS SFTP/SSH username |
| `IONOS_SSH_PORT` | `22` | Standard IONOS SSH/SFTP port |
| `IONOS_SSH_PRIVATE_KEY` | `-----BEGIN OPENSSH PRIVATE KEY-----...` | Contents of `ionos_deploy_key` |
| `IONOS_DEPLOY_PATH` | `/home/www/tracksplash/` | Absolute remote path (must end with `/`; verify via `pwd` over SSH) |

## **5.3 Recommended Workflow: `rsync` over SSH (`.github/workflows/deploy.yml`)**

`rsync` over SSH is the fastest and safest deployment method for IONOS Shared Hosting: it transfers only changed files, removes deleted files cleanly (`--delete`), and strictly preserves `config/config.php` and `logs/` on the server via `--exclude`.

```
name: Deploy Tracksplash to IONOS

on:
  push:
    branches:
      - main
  workflow_dispatch:

jobs:
  lint-and-deploy:
    runs-on: ubuntu-latest

    steps:
      - name: Checkout repository
        uses: actions/checkout@v4

      - name: Setup PHP 8.3 for syntax validation
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'
          coverage: none

      - name: Lint all PHP files
        run: |
          find src cron public templates -name "*.php" -print0 | xargs -0 -n1 php -l

      - name: Configure SSH client
        run: |
          mkdir -p ~/.ssh
          chmod 700 ~/.ssh
          echo "${{ secrets.IONOS_SSH_PRIVATE_KEY }}" > ~/.ssh/id_ed25519
          chmod 600 ~/.ssh/id_ed25519
          ssh-keyscan -p "${{ secrets.IONOS_SSH_PORT }}" -H "${{ secrets.IONOS_SSH_HOST }}" >> ~/.ssh/known_hosts

      - name: Deploy application files via rsync over SSH
        run: |
          rsync -avz --delete \
            -e "ssh -i ~/.ssh/id_ed25519 -p ${{ secrets.IONOS_SSH_PORT }}" \
            --exclude='.git/' \
            --exclude='.github/' \
            --exclude='.gitignore' \
            --exclude='docker/' \
            --exclude='compose.yaml' \
            --exclude='config/config.php' \
            --exclude='logs/' \
            --exclude='tests/' \
            --exclude='README.md' \
            ./ "${{ secrets.IONOS_SSH_USER }}@${{ secrets.IONOS_SSH_HOST }}:${{ secrets.IONOS_DEPLOY_PATH }}"

      - name: Verify remote config and cron file permissions
        run: |
          ssh -i ~/.ssh/id_ed25519 -p "${{ secrets.IONOS_SSH_PORT }}" \
            "${{ secrets.IONOS_SSH_USER }}@${{ secrets.IONOS_SSH_HOST }}" \
            "mkdir -p ${{ secrets.IONOS_DEPLOY_PATH }}logs && test -f ${{ secrets.IONOS_DEPLOY_PATH }}config/config.php || echo 'WARNING: config/config.php not found on server!'"
```

## **5.4 Alternative: Pure SFTP Deployment (Fallback if `rsync` is Restricted)**

If your IONOS hosting tier only permits SFTP without remote `rsync` binary execution, replace the `rsync` step above with a dedicated SFTP action (using the same IONOS\_SSH\_PRIVATE\_KEY or an IONOS\_SFTP\_PASSWORD secret):l  
\- name: Deploy via SFTP  
uses: wlixcc/SFTP-Deploy-Action@v1.2.4  
with:  
username: \${{ secrets.IONOS\_SSH\_USER }}  
server: \${{ secrets.IONOS\_SSH\_HOST }}  
port: \${{ secrets.IONOS\_SSH\_PORT }}  
ssh\_private\_key: \${{ secrets.IONOS\_SSH\_PRIVATE\_KEY }}  
local\_path: './\*'  
remote\_path: \${{ secrets.IONOS\_DEPLOY\_PATH }}  
args: '-o ConnectTimeout=10'  
sftpArgs: '-r'

```

**Important SFTP Fallback Caveat:** Standard SFTP actions do not support selective `--exclude` rules as reliably as `rsync`. If using SFTP, stage only deployable folders (`public/`, `src/`, `templates/`, `cron/`, `sql/`, `config/config.example.php`) into a temporary `./dist` directory in a prior workflow step so `config/config.php`, `docker/`, and `.git/` are never uploaded or overwritten.

### 5.5 Database Migration Discipline
* Schema changes in `sql/schema.sql` are **not** auto-executed by `deploy.yml` to prevent accidental production data loss.
* For future schema changes, the coding agent must add numbered, idempotent migration scripts under `sql/migrations/` (e.g., `002_add_photo_tags.sql`) and document them in the PR description so they can be applied over SSH prior to or immediately after deployment.

## 6. Coding Agent Pre-Deployment Verification Checklist

Before declaring a feature complete or pushing to `main`, the coding agent MUST verify the following inside the local Docker environment:

1. **Zero PHP Syntax Errors:** `find src cron public templates -name "*.php" -print0 | xargs -0 -n1 php -l` exits with status `0`.
2. **Apache Rewrite & Web-Root Isolation:**
   * `curl -I http://localhost:8080/login` returns HTTP `200` (proving `mod_rewrite` routes through `public/index.php`).
   * `curl -I http://localhost:8080/config/config.php` and `curl -I http://localhost:8080/cron/sync.php` return HTTP `404` or `403`.
3. **CLI-Only Cron Guards:** Direct HTTP access to any script in `cron/` is blocked, and running `docker compose exec web php cron/sync.php` executes cleanly without PHP warnings or fatal errors.
4. **Idempotent Sync Verification:** Running `cron/sync.php` twice on the same UTC date produces zero duplicate rows in `photo_stats_daily` and preserves accurate `views_delta` values.
5. **No Committed Secrets:** `git status` and `git diff` confirm `config/config.php` and private keys are never staged or tracked.
6. **Production Cookie Compatibility:** `AuthService` reads `app_env` from `config/config.php` and enforces `cookie_secure = true` whenever `app_env === 'production'`.
```

