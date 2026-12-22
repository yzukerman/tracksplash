<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/UnsplashClient.php';
require_once __DIR__ . '/../src/SyncService.php';
require_once __DIR__ . '/../src/AnalyticsService.php';

use Tracksplash\AnalyticsService;
use Tracksplash\Database;
use Tracksplash\SyncService;
use Tracksplash\UnsplashClient;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Missing config/config.php\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configPath;
$pdo = (new Database($config['db']))->getPdo();

$assertions = 0;

$assertSame = static function (mixed $expected, mixed $actual, string $message) use (&$assertions): void {
    $assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "Assertion failed: %s\n  Expected: %s\n  Actual:   %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

$pdo->beginTransaction();

try {
    $insertUser = $pdo->prepare(
        'INSERT INTO users (email, password_hash, role, unsplash_username, is_active)
         VALUES (:email, :password_hash, :role, :unsplash_username, 1)'
    );
    $insertUser->execute([
        'email' => 'sync-test@example.com',
        'password_hash' => password_hash('test-pass', PASSWORD_BCRYPT),
        'role' => 'user',
        'unsplash_username' => 'sync_test_user',
    ]);
    $userId = (int) $pdo->lastInsertId();

    $syncService = new SyncService($pdo, new UnsplashClient('dummy-key'));
    $upsertMethod = new ReflectionMethod(SyncService::class, 'upsertPhotoAndDailyStat');
    $upsertMethod->setAccessible(true);
    $firstTrackedMethod = new ReflectionMethod(SyncService::class, 'getUserFirstTrackedDate');
    $firstTrackedMethod->setAccessible(true);

    $fetchStat = $pdo->prepare(
        'SELECT views_total, downloads_total, views_delta, downloads_delta
         FROM photo_stats_daily
         WHERE user_id = :user_id AND photo_id = :photo_id AND stat_date = :stat_date'
    );

    $utc = new DateTimeZone('UTC');

    // 1. Initial portfolio backfill (firstTrackedDate = null):
    //    - Old photo (uploaded >24h ago) => views_delta = 0
    //    - Brand new photo crossing UTC midnight (uploaded 5h ago at 20:00 UTC, synced 01:00 UTC) => views_delta = views_total
    $initialFirstTracked = $firstTrackedMethod->invoke($syncService, $userId);
    $assertSame(null, $initialFirstTracked, 'No prior tracked date before initial sync');

    $initialSyncNow = new DateTimeImmutable('2026-11-29 01:00:00', $utc);
    $initialStatDate = $initialSyncNow->format('Y-m-d');

    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'old-backfill',
        'slug' => 'old-backfill',
        'created_at' => '2025-05-01T12:00:00Z',
        'statistics' => ['views' => ['total' => 5000], 'downloads' => ['total' => 100]],
        'likes' => 25,
    ], $initialStatDate, $initialSyncNow, $initialFirstTracked);

    $fetchStat->execute(['user_id' => $userId, 'photo_id' => 'old-backfill', 'stat_date' => $initialStatDate]);
    $oldRow = $fetchStat->fetch();
    $assertSame(5000, (int) $oldRow['views_total'], 'Old backfill photo keeps lifetime views_total');
    $assertSame(0, (int) $oldRow['views_delta'], 'Old backfill photo gets Day-0 views_delta = 0');
    $assertSame(0, (int) $oldRow['downloads_delta'], 'Old backfill photo gets Day-0 downloads_delta = 0');

    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'midnight-crossing',
        'slug' => 'midnight-crossing',
        'created_at' => '2026-11-28T20:00:00Z',
        'statistics' => ['views' => ['total' => 250], 'downloads' => ['total' => 12]],
        'likes' => 4,
    ], $initialStatDate, $initialSyncNow, $initialFirstTracked);

    $fetchStat->execute(['user_id' => $userId, 'photo_id' => 'midnight-crossing', 'stat_date' => $initialStatDate]);
    $midnightRow = $fetchStat->fetch();
    $assertSame(250, (int) $midnightRow['views_delta'], 'Photo uploaded 5h ago across UTC midnight gets Day-0 views_delta');
    $assertSame(12, (int) $midnightRow['downloads_delta'], 'Photo uploaded 5h ago across UTC midnight gets Day-0 downloads_delta');

    // 2. Subsequent sync for already-tracked user:
    //    - Weekend photo uploaded 45h ago (after firstTrackedDate 2026-11-29) => views_delta = 450
    //    - Pre-tracking photo discovered late (uploaded before 2026-11-29) => views_delta = 0
    $firstTrackedAfterInitial = $firstTrackedMethod->invoke($syncService, $userId);
    $assertSame('2026-11-29', $firstTrackedAfterInitial, 'First tracked date is 2026-11-29');

    $laterSyncNow = new DateTimeImmutable('2026-12-21 12:00:00', $utc);
    $laterStatDate = $laterSyncNow->format('Y-m-d');

    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'weekend-photo',
        'slug' => 'weekend-photo',
        'created_at' => '2026-12-19T15:00:00Z',
        'statistics' => ['views' => ['total' => 450], 'downloads' => ['total' => 18]],
        'likes' => 9,
    ], $laterStatDate, $laterSyncNow, $firstTrackedAfterInitial);

    $fetchStat->execute(['user_id' => $userId, 'photo_id' => 'weekend-photo', 'stat_date' => $laterStatDate]);
    $weekendRow = $fetchStat->fetch();
    $assertSame(450, (int) $weekendRow['views_total'], 'Weekend photo stores lifetime views_total');
    $assertSame(450, (int) $weekendRow['views_delta'], 'Weekend photo gets Day-0 views_delta even if first synced >24h later');
    $assertSame(18, (int) $weekendRow['downloads_delta'], 'Weekend photo gets Day-0 downloads_delta even if first synced >24h later');

    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'late-pretracking',
        'slug' => 'late-pretracking',
        'created_at' => '2025-01-10T10:00:00Z',
        'statistics' => ['views' => ['total' => 9000], 'downloads' => ['total' => 300]],
        'likes' => 50,
    ], $laterStatDate, $laterSyncNow, $firstTrackedAfterInitial);

    $fetchStat->execute(['user_id' => $userId, 'photo_id' => 'late-pretracking', 'stat_date' => $laterStatDate]);
    $pretrackingRow = $fetchStat->fetch();
    $assertSame(0, (int) $pretrackingRow['views_delta'], 'Pre-tracking photo discovered late still gets views_delta = 0');

    // 3. Next day sync + AnalyticsService verification
    $nextDayNow = new DateTimeImmutable('2026-12-22 12:00:00', $utc);
    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'weekend-photo',
        'slug' => 'weekend-photo',
        'created_at' => '2026-12-19T15:00:00Z',
        'statistics' => ['views' => ['total' => 510], 'downloads' => ['total' => 21]],
        'likes' => 11,
    ], '2026-12-22', $nextDayNow, $firstTrackedAfterInitial);

    $analytics = new AnalyticsService($pdo, $nextDayNow);
    $trend = $analytics->getPhotoDailyTrend($userId, 'weekend-photo', 'all');
    $assertSame(510, $trend['summary']['lifetime_views'], 'Trend lifetime_views matches 510');
    $assertSame(510, $trend['summary']['period_views'], 'Trend period_views matches 510 (Day-0 450 + Day-1 60)');
    $assertSame([450, 60], $trend['views_delta'], 'Trend daily views_delta series matches [450, 60]');

    $pdo->rollBack();
    echo "PASS: All {$assertions} SyncService Day-0 assertions passed!\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
