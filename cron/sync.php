<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Crypto.php';
require_once __DIR__ . '/../src/UnsplashClient.php';
require_once __DIR__ . '/../src/SyncService.php';

use Tracksplash\Crypto;
use Tracksplash\Database;
use Tracksplash\SyncService;
use Tracksplash\UnsplashClient;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Error: config/config.php not found.\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configPath;

$appKey = (string) ($config['app_key'] ?? '');
$globalAccessKey = (string) ($config['unsplash']['access_key'] ?? '');
$hasGlobalKey = $globalAccessKey !== '' && $globalAccessKey !== 'YOUR_UNSPLASH_ACCESS_KEY';

$options = getopt('', ['user-id:', 'force']);
$force = isset($options['force']);
$targetUserId = isset($options['user-id']) ? (int) $options['user-id'] : null;

// Prevent overlapping cron invocations from racing on the same snapshots.
$lockPath = sys_get_temp_dir() . '/tracksplash_sync_' . md5(__DIR__) . '.lock';
$lockHandle = fopen($lockPath, 'c+');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . " UTC] Another sync process is already running; skipping.\n");
    exit(0);
}

try {
    $db = new Database($config['db']);
    $pdo = $db->getPdo();

    $sql = "SELECT id, email, unsplash_username, unsplash_access_key_enc, last_synced_at
            FROM users
            WHERE is_active = 1
              AND unsplash_username IS NOT NULL
              AND unsplash_username != ''";
    $params = [];

    if ($targetUserId !== null) {
        $sql .= ' AND id = :user_id';
        $params['user_id'] = $targetUserId;
    } elseif (!$force) {
        $sql .= ' AND (last_synced_at IS NULL OR last_synced_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 350 MINUTE))';
    }

    $sql .= ' ORDER BY last_synced_at ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll();

    if ($users === []) {
        fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . " UTC] No eligible users due for sync.\n");
        exit(0);
    }

    foreach ($users as $user) {
        $userId = (int) $user['id'];
        $username = (string) $user['unsplash_username'];
        $encryptedKey = $user['unsplash_access_key_enc'] ?? null;

        try {
            $usedGlobalFallback = false;
            if (is_string($encryptedKey) && $encryptedKey !== '') {
                $userAccessKey = Crypto::decrypt($encryptedKey, $appKey);
            } elseif ($hasGlobalKey) {
                $userAccessKey = $globalAccessKey;
                $usedGlobalFallback = true;
            } else {
                fwrite(
                    STDOUT,
                    sprintf(
                        "[%s UTC] user_id=%d (@%s) skipped: no Unsplash Access Key configured.\n",
                        gmdate('Y-m-d H:i:s'),
                        $userId,
                        $username
                    )
                );
                continue;
            }

            $client = new UnsplashClient($userAccessKey);
            $syncService = new SyncService($pdo, $client);
            $result = $syncService->syncUser($userId, $username);

            fwrite(
                STDOUT,
                sprintf(
                    "[%s UTC] user_id=%d (@%s) status=%s photos=%d calls=%d remaining=%s%s\n",
                    gmdate('Y-m-d H:i:s'),
                    $userId,
                    $username,
                    $result['status'],
                    $result['photos_synced'],
                    $result['api_calls_made'],
                    $result['rate_limit_remaining'] !== null ? (string) $result['rate_limit_remaining'] : 'unknown',
                    $result['error_message'] !== null ? ' error="' . $result['error_message'] . '"' : ''
                )
            );

            if ($usedGlobalFallback && $result['rate_limit_remaining'] !== null && $result['rate_limit_remaining'] < 5) {
                fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . " UTC] Shared rate limit low (<5). Stopping batch early.\n");
                break;
            }
        } catch (Throwable $userError) {
            fwrite(
                STDERR,
                sprintf(
                    "[%s UTC] user_id=%d (@%s) failed: %s\n",
                    gmdate('Y-m-d H:i:s'),
                    $userId,
                    $username,
                    $userError->getMessage()
                )
            );
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[' . gmdate('Y-m-d H:i:s') . ' UTC] Fatal sync error: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
