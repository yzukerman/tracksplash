<?php

declare(strict_types=1);

return [
    // 'local' disables Secure cookie flag for http://localhost:8080;
    // MUST be 'production' on IONOS HTTPS.
    'app_env' => 'local',
    'app_url' => 'http://localhost:8080',
    // 64-char hex (32-byte) key for AES-256-GCM encryption of per-user API keys.
    // Generate with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'app_key' => 'REPLACE_WITH_64_HEX_CHARS',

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

    // Transactional email (password resets)
    // - 'log': writes emails to logs/mail.log (recommended for local Docker dev)
    // - 'smtp': authenticated SMTP (recommended for IONOS: smtp.ionos.com, port 465, ssl)
    // - 'mail': PHP mail() using from_address (must be a domain in your IONOS contract)
    'mail' => [
        'driver' => 'log',
        'from_address' => 'noreply@tracksplash.platformr.com',
        'from_name' => 'Tracksplash',
        'smtp' => [
            'host' => 'smtp.ionos.com',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => '',
            'password' => '',
        ],
    ],
];
