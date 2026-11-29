<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/AuthService.php';
require_once __DIR__ . '/../src/Crypto.php';

use Tracksplash\AuthService;
use Tracksplash\Crypto;
use Tracksplash\Database;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Error: config/config.php not found. Copy config/config.example.php first.\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configPath;

$options = getopt('', ['email:', 'password:', 'unsplash::', 'unsplash-key::']);

$prompt = static function (string $label, bool $hidden = false): string {
    fwrite(STDOUT, $label);
    if ($hidden && function_exists('shell_exec')) {
        shell_exec('stty -echo');
        $value = fgets(STDIN);
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    } else {
        $value = fgets(STDIN);
    }
    return $value === false ? '' : trim($value);
};

$email = isset($options['email']) ? trim((string) $options['email']) : $prompt('Admin email: ');
$password = isset($options['password']) ? (string) $options['password'] : $prompt('Admin password (min 10 chars): ', true);
$unsplashUsername = isset($options['unsplash'])
    ? trim((string) $options['unsplash'])
    : $prompt('Unsplash username (optional, press Enter to skip): ');
$unsplashKey = isset($options['unsplash-key'])
    ? trim((string) $options['unsplash-key'])
    : $prompt('Unsplash Access Key (optional, press Enter to skip): ', true);

$email = mb_strtolower($email);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Error: Invalid email address.\n");
    exit(1);
}

if (mb_strlen($password) < 10) {
    fwrite(STDERR, "Error: Password must be at least 10 characters.\n");
    exit(1);
}

$unsplashValue = $unsplashUsername !== '' ? $unsplashUsername : null;
$unsplashKeyEnc = $unsplashKey !== ''
    ? Crypto::encrypt($unsplashKey, (string) ($config['app_key'] ?? ''))
    : null;

try {
    $db = new Database($config['db']);
    $pdo = $db->getPdo();

    $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $checkStmt->execute(['email' => $email]);
    if ($checkStmt->fetch() !== false) {
        fwrite(STDERR, "Error: A user with email '{$email}' already exists.\n");
        exit(1);
    }

    $insertStmt = $pdo->prepare(
        'INSERT INTO users (email, password_hash, role, unsplash_username, unsplash_access_key_enc, is_active, must_change_password)
         VALUES (:email, :password_hash, :role, :unsplash_username, :unsplash_access_key_enc, 1, 0)'
    );
    $insertStmt->execute([
        'email' => $email,
        'password_hash' => AuthService::hashPassword($password),
        'role' => 'admin',
        'unsplash_username' => $unsplashValue,
        'unsplash_access_key_enc' => $unsplashKeyEnc,
    ]);

    $userId = (int) $pdo->lastInsertId();
    fwrite(STDOUT, "Admin user created successfully (ID: {$userId}, Email: {$email}).\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Database error: ' . $e->getMessage() . "\n");
    exit(1);
}
