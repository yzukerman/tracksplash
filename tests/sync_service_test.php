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
    $assertSame(null, $trend['summary']['lifetime_collections'], 'Trend lifetime_collections is null before collection sync');

    // 4. Collection membership tracking (rotation candidates, signed deltas, AnalyticsService)
    $candidatesMethod = new ReflectionMethod(SyncService::class, 'getCollectionSyncCandidates');
    $candidatesMethod->setAccessible(true);
    $upsertCollMethod = new ReflectionMethod(SyncService::class, 'upsertPhotoCollectionCount');
    $upsertCollMethod->setAccessible(true);

    $candidates = $candidatesMethod->invoke($syncService, $userId, '2026-12-21');
    // All 4 active photos are unsynced, ordered by uploaded_at DESC
    $assertSame(['weekend-photo', 'midnight-crossing', 'old-backfill', 'late-pretracking'], $candidates, 'All unsynced photos are candidates in newest-upload order');

    // Day 1 collection sync for weekend-photo => 4 collections, delta = 0 (first collection snapshot)
    $upsertCollMethod->invoke($syncService, $userId, 'weekend-photo', '2026-12-21', $laterSyncNow, 4);
    $fetchCollStat = $pdo->prepare(
        'SELECT collections_total, collections_delta
         FROM photo_stats_daily
         WHERE user_id = :user_id AND photo_id = :photo_id AND stat_date = :stat_date'
    );
    $fetchCollStat->execute(['user_id' => $userId, 'photo_id' => 'weekend-photo', 'stat_date' => '2026-12-21']);
    $collRow1 = $fetchCollStat->fetch();
    $assertSame(4, (int) $collRow1['collections_total'], 'First collection sync stores collections_total = 4');
    $assertSame(0, (int) $collRow1['collections_delta'], 'First collection sync sets collections_delta = 0');

    // Same-day candidate check excludes weekend-photo
    $sameDayCandidates = $candidatesMethod->invoke($syncService, $userId, '2026-12-21');
    $assertSame(['midnight-crossing', 'old-backfill', 'late-pretracking'], $sameDayCandidates, 'Already-synced photo excluded for same stat_date');

    // Next-day candidate check puts unsynced photos first and weekend-photo last
    $nextDayCandidates = $candidatesMethod->invoke($syncService, $userId, '2026-12-22');
    $assertSame(['midnight-crossing', 'old-backfill', 'late-pretracking', 'weekend-photo'], $nextDayCandidates, 'Unsynced photos prioritized before previously synced photo');

    // Day 2 collection sync for weekend-photo => 7 collections (+3 delta)
    $upsertCollMethod->invoke($syncService, $userId, 'weekend-photo', '2026-12-22', $nextDayNow, 7);
    $fetchCollStat->execute(['user_id' => $userId, 'photo_id' => 'weekend-photo', 'stat_date' => '2026-12-22']);
    $collRow2 = $fetchCollStat->fetch();
    $assertSame(7, (int) $collRow2['collections_total'], 'Day 2 collection sync stores collections_total = 7');
    $assertSame(3, (int) $collRow2['collections_delta'], 'Day 2 collection sync computes +3 delta');

    // Day 3 sync where weekend-photo is NOT in rotation (collections_total stays NULL),
    // while old-backfill gets synced, and Day 4 removes 1 collection (-1 delta).
    $day3Now = new DateTimeImmutable('2026-12-23 12:00:00', $utc);
    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'weekend-photo',
        'slug' => 'weekend-photo',
        'created_at' => '2026-12-19T15:00:00Z',
        'statistics' => ['views' => ['total' => 550], 'downloads' => ['total' => 22]],
        'likes' => 12,
    ], '2026-12-23', $day3Now, $firstTrackedAfterInitial);

    // Verify leaderboard retains latest non-null collections_total (7) on unrotated Day 3
    $analyticsDay3 = new AnalyticsService($pdo, $day3Now);
    $leaderboardDay3 = $analyticsDay3->getPeriodLeaderboard($userId, '2026-12-19', '2026-12-23', ['sort' => 'collections_total', 'dir' => 'desc']);
    $assertSame('weekend-photo', $leaderboardDay3[0]['photo_id'], 'Leaderboard sorts by collections_total DESC');
    $assertSame(7, $leaderboardDay3[0]['collections_total'], 'Leaderboard retains latest non-null collections_total (7) on unrotated Day 3');
    $assertSame(3, $leaderboardDay3[0]['period_collections'], 'Leaderboard sums period_collections (+3)');
    $assertSame(null, $leaderboardDay3[1]['collections_total'], 'Unsynced photo reports null collections_total');

    // Day 4 removes 1 collection (-1 delta) across skipped rotation Day 3
    $day4Now = new DateTimeImmutable('2026-12-24 12:00:00', $utc);
    $upsertMethod->invoke($syncService, $userId, [
        'id' => 'weekend-photo',
        'slug' => 'weekend-photo',
        'created_at' => '2026-12-19T15:00:00Z',
        'statistics' => ['views' => ['total' => 580], 'downloads' => ['total' => 24]],
        'likes' => 12,
    ], '2026-12-24', $day4Now, $firstTrackedAfterInitial);
    $upsertCollMethod->invoke($syncService, $userId, 'weekend-photo', '2026-12-24', $day4Now, 6);

    $fetchCollStat->execute(['user_id' => $userId, 'photo_id' => 'weekend-photo', 'stat_date' => '2026-12-24']);
    $collRow4 = $fetchCollStat->fetch();
    $assertSame(-1, (int) $collRow4['collections_delta'], 'Collection removal computes negative delta (-1) across skipped rotation day');

    $analyticsDay4 = new AnalyticsService($pdo, $day4Now);
    $trendDay4 = $analyticsDay4->getPhotoDailyTrend($userId, 'weekend-photo', 'all');
    $assertSame(6, $trendDay4['summary']['lifetime_collections'], 'Trend lifetime_collections is 6 on Day 4');
    $assertSame(2, $trendDay4['summary']['period_collections'], 'Trend period_collections nets +3 and -1 to 2');
    $assertSame([4, 7, null, 6], $trendDay4['collections_total'], 'Trend collections_total series preserves null on unrotated day');
    $assertSame([0, 3, 0, -1], $trendDay4['collections_delta'], 'Trend collections_delta series matches [0, 3, 0, -1]');

    // 5. Photo Tags, Topics & Featured Topics coverage
    $upsertTagsMethod = new ReflectionMethod(SyncService::class, 'upsertPhotoTagsAndTopics');
    $upsertTagsMethod->setAccessible(true);
    $saveFeaturedMethod = new ReflectionMethod(SyncService::class, 'saveFeaturedTopics');
    $saveFeaturedMethod->setAccessible(true);

    $upsertTagsMethod->invoke($syncService, $userId, 'weekend-photo', [
        'tags' => [
            ['title' => 'Mountain'],
            ['title' => 'Sunrise'],
            ['title' => 'mountain'], // duplicate case-insensitive
        ],
        'topics' => [
            ['slug' => 'nature', 'title' => 'Nature'],
        ],
        'topic_submissions' => [
            'wallpapers' => ['status' => 'approved'],
            'architecture' => ['status' => 'rejected'],
        ],
    ]);

    $upsertTagsMethod->invoke($syncService, $userId, 'midnight-crossing', [
        'tags' => [
            ['title' => 'Mountain'],
        ],
        'topics' => [
            ['slug' => 'nature', 'title' => 'Nature'],
        ],
    ]);

    $trendWithTags = $analyticsDay4->getPhotoDailyTrend($userId, 'weekend-photo', 'all');
    $assertSame(2, count($trendWithTags['photo']['topics']), 'Photo detail returns 2 approved topics (nature, wallpapers)');
    $assertSame(2, count($trendWithTags['photo']['tags']), 'Photo detail returns 2 deduplicated tags (Mountain, Sunrise)');

    $tagRollup = $analyticsDay4->getTagTopicRollup($userId, '2026-11-28', '2026-12-24', ['type' => 'tag', 'sort' => 'period_views', 'dir' => 'desc']);
    $assertSame('mountain', $tagRollup[0]['tag_slug'], 'Tag rollup ranks mountain first');
    $assertSame(2, $tagRollup[0]['photos_count'], 'Mountain tag spans 2 photos');
    $assertSame(830, $tagRollup[0]['period_views'], 'Mountain tag sums period_views (580 + 250)');
    $assertSame(2, $tagRollup[0]['period_collections'], 'Mountain tag sums period_collections (+2)');

    $topicRollup = $analyticsDay4->getTagTopicRollup($userId, '2026-11-28', '2026-12-24', ['type' => 'topic']);
    $assertSame('nature', $topicRollup[0]['tag_slug'], 'Topic rollup includes nature');
    $assertSame(2, $topicRollup[0]['photos_count'], 'Nature topic spans 2 photos');

    $filteredByTag = $analyticsDay4->getPeriodLeaderboard($userId, '2026-11-28', '2026-12-24', ['tag' => 'sunrise']);
    $assertSame(1, count($filteredByTag), 'Leaderboard tag filter returns only matching photo');
    $assertSame('weekend-photo', $filteredByTag[0]['photo_id'], 'Leaderboard tag filter matches weekend-photo');

    $filteredBySearchTag = $analyticsDay4->getPeriodLeaderboard($userId, '2026-11-28', '2026-12-24', ['q' => 'Sunrise']);
    $assertSame(1, count($filteredBySearchTag), 'Leaderboard search query matches photo tag_title');

    $saveFeaturedMethod->invoke($syncService, [
        ['slug' => 'nature', 'title' => 'Nature', 'total_photos' => 100000, 'links' => ['html' => 'https://unsplash.com/t/nature']],
        ['slug' => '3d-renders', 'title' => '3D Renders', 'total_photos' => 50000, 'links' => ['html' => 'https://unsplash.com/t/3d-renders']],
    ], $day4Now);

    $coverage = $analyticsDay4->getFeaturedTopicsWithCoverage($userId);
    $assertSame(2, count($coverage), 'Featured topics coverage returns 2 topics');
    $assertSame(2, $coverage[0]['user_photos_count'], 'Nature featured topic shows 2 portfolio photos');
    $assertSame(0, $coverage[1]['user_photos_count'], '3D Renders featured topic shows 0 portfolio photos');

    $pdo->rollBack();
    echo "PASS: All {$assertions} SyncService Day-0, collection, and tag/topic assertions passed!\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
