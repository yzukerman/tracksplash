<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/AnalyticsService.php';

use Tracksplash\AnalyticsService;
use Tracksplash\Database;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Missing config/config.php\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configPath;
$pdo = (new Database($config['db']))->getPdo();

$assertions = 0;

$assertTrue = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
};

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

$fixedNow = new DateTimeImmutable('2026-06-30 12:00:00', new DateTimeZone('UTC'));
$analytics = new AnalyticsService($pdo, $fixedNow);

// 1. Date range normalization tests (no DB required)
$defaultRange = $analytics->normalizeDateRange(null, null, 7);
$assertSame('2026-06-24', $defaultRange['start'], '7-day default start');
$assertSame('2026-06-30', $defaultRange['end'], '7-day default end');
$assertSame(7, $defaultRange['days'], '7-day inclusive length');
$assertSame('2026-06-17', $defaultRange['prev_start'], '7-day prev start');
$assertSame('2026-06-23', $defaultRange['prev_end'], '7-day prev end');

$swappedRange = $analytics->normalizeDateRange('2026-06-30', '2026-06-21');
$assertSame('2026-06-21', $swappedRange['start'], 'Swapped range start');
$assertSame('2026-06-30', $swappedRange['end'], 'Swapped range end');
$assertSame(10, $swappedRange['days'], 'Swapped range days');

// 2. Database-backed integration tests inside a rolled-back transaction
$pdo->beginTransaction();

try {
    $insertUser = $pdo->prepare(
        'INSERT INTO users (email, password_hash, role, unsplash_username, is_active)
         VALUES (:email, :password_hash, :role, :unsplash_username, 1)'
    );

    $insertUser->execute([
        'email' => 'phase2-admin-test@example.com',
        'password_hash' => password_hash('test-pass', PASSWORD_BCRYPT),
        'role' => 'admin',
        'unsplash_username' => 'phase2_admin_test',
    ]);
    $userA = (int) $pdo->lastInsertId();

    $insertUser->execute([
        'email' => 'phase2-userb-test@example.com',
        'password_hash' => password_hash('test-pass', PASSWORD_BCRYPT),
        'role' => 'user',
        'unsplash_username' => 'phase2_userb_test',
    ]);
    $userB = (int) $pdo->lastInsertId();

    $insertUser->execute([
        'email' => 'phase2-newuser-test@example.com',
        'password_hash' => password_hash('test-pass', PASSWORD_BCRYPT),
        'role' => 'user',
        'unsplash_username' => 'phase2_newuser_test',
    ]);
    $userNew = (int) $pdo->lastInsertId();

    $insertPhoto = $pdo->prepare(
        'INSERT INTO photos (user_id, photo_id, slug, description, thumb_url, unsplash_url, uploaded_at, first_seen_at, is_active)
         VALUES (:user_id, :photo_id, :slug, :description, :thumb_url, :unsplash_url, :uploaded_at, :first_seen_at, 1)'
    );

    $insertStat = $pdo->prepare(
        'INSERT INTO photo_stats_daily
            (user_id, photo_id, stat_date, views_total, downloads_total, likes_total, views_delta, downloads_delta)
         VALUES
            (:user_id, :photo_id, :stat_date, :views_total, :downloads_total, :likes_total, :views_delta, :downloads_delta)'
    );

    // Helper to seed daily snapshots for a photo across day offsets from upload date
    $seedPhotoHistory = static function (
        int $userId,
        string $photoId,
        string $slug,
        ?string $description,
        string $uploadDate,
        array $dailyPoints
    ) use ($insertPhoto, $insertStat): void {
        $insertPhoto->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
            'slug' => $slug,
            'description' => $description,
            'thumb_url' => 'https://images.unsplash.com/photo-' . $photoId . '?w=200',
            'unsplash_url' => 'https://unsplash.com/photos/' . $photoId,
            'uploaded_at' => $uploadDate . ' 08:00:00',
            'first_seen_at' => $uploadDate . ' 09:00:00',
        ]);

        foreach ($dailyPoints as [$statDate, $vTotal, $dTotal, $likes, $vDelta, $dDelta]) {
            $insertStat->execute([
                'user_id' => $userId,
                'photo_id' => $photoId,
                'stat_date' => $statDate,
                'views_total' => $vTotal,
                'downloads_total' => $dTotal,
                'likes_total' => $likes,
                'views_delta' => $vDelta,
                'downloads_delta' => $dDelta,
            ]);
        }
    };

    // --- User A Fixtures (Fixed today = 2026-06-30) ---
    // Backlist photo (200 days old): 500,000 lifetime views, only 10 views in last 7 days (2026-06-24..2026-06-30)
    // and 100 views in preceding 7 days (2026-06-17..2026-06-23).
    $seedPhotoHistory($userA, 'old_hit', 'golden-bridge-2025', 'Golden Gate 100% fog', '2025-12-12', [
        ['2026-04-01', 499000, 4900, 1200, 0, 0],
        ['2026-06-20', 499990, 4990, 1210, 100, 10],
        ['2026-06-28', 500000, 4992, 1212, 10, 2],
    ]);

    // 3 historical cohort baseline photos uploaded 70, 65, 50 days ago (still <= 90d, > 30d)
    // Their Day-7 / Day-14 / Day-30 cumulative views:
    //   hist_1: Day 0=20, Day 7=100, Day 14=200, Day 30=400
    //   hist_2: Day 0=40, Day 7=200, Day 14=400, Day 30=800
    //   hist_3: Day 0=60, Day 7=300, Day 14=600, Day 30=1200
    //   Medians across hist_1..hist_3 (plus any newer photos that reached Day N):
    //   We'll verify exact medians cleanly below!
    $seedPhotoHistory($userA, 'hist_1', 'alpine-lake', 'Quiet alpine lake', '2026-04-21', [
        ['2026-04-21', 20, 1, 2, 20, 1],
        ['2026-04-28', 100, 5, 5, 80, 4],
        ['2026-05-05', 200, 10, 8, 100, 5],
        ['2026-05-21', 400, 20, 12, 200, 10],
    ]);
    $seedPhotoHistory($userA, 'hist_2', 'desert-dunes', 'Sunset desert_dunes', '2026-04-26', [
        ['2026-04-26', 40, 2, 3, 40, 2],
        ['2026-05-03', 200, 10, 10, 160, 8],
        ['2026-05-10', 400, 20, 15, 200, 10],
        ['2026-05-26', 800, 40, 25, 400, 20],
    ]);
    $seedPhotoHistory($userA, 'hist_3', 'forest-mist', 'Morning forest mist', '2026-05-11', [
        ['2026-05-11', 60, 3, 4, 60, 3],
        ['2026-05-18', 300, 15, 12, 240, 12],
        ['2026-05-25', 600, 30, 20, 300, 15],
        ['2026-06-10', 1200, 60, 35, 600, 30],
    ]);

    // Recent photo 1 (uploaded 10 days ago = 2026-06-20): OUTPERFORMING
    // Reaches Day 7 (2026-06-27) with 500 views (well above median), Day 10 (2026-06-30) with 700 views.
    // Period 2026-06-24..2026-06-30: views_delta = 400, downloads_delta = 40 (10.00% rate)
    // Preceding 2026-06-17..2026-06-23: views_delta = 300, downloads_delta = 20
    $seedPhotoHistory($userA, 'new_fast', 'neon-tokyo-street', 'Neon rain in Tokyo', '2026-06-20', [
        ['2026-06-20', 100, 5, 10, 100, 5],
        ['2026-06-23', 300, 20, 18, 200, 15],
        ['2026-06-27', 500, 40, 25, 200, 20],
        ['2026-06-30', 700, 60, 32, 200, 20],
    ]);

    // Recent photo 2 (uploaded 10 days ago = 2026-06-20): SLOW START
    // Day 7 = 40 views, Day 10 = 50 views.
    // Period 2026-06-24..2026-06-30: views_delta = 20, downloads_delta = 0
    // Preceding 2026-06-17..2026-06-23: views_delta = 30, downloads_delta = 1
    $seedPhotoHistory($userA, 'new_slow', 'quiet-alley', 'Empty brick alley', '2026-06-20', [
        ['2026-06-20', 10, 0, 1, 10, 0],
        ['2026-06-23', 30, 1, 2, 20, 1],
        ['2026-06-27', 40, 1, 2, 10, 0],
        ['2026-06-30', 50, 1, 2, 10, 0],
    ]);

    // Recent photo 3 (uploaded mid-window 3 days ago = 2026-06-27): ON TRACK + mid-window velocity test
    // Active days in [2026-06-24, 2026-06-30] = 4 days (Jun 27, 28, 29, 30)
    // Period views = 80 => daily_velocity = 80 / 4 = 20.0
    // Day 0=40, Day 3=80 (portfolio Day-3 values from hist_1=20, hist_2=40, hist_3=60, new_fast=300, new_slow=30, new_mid=80 -> median=50? Wait: let's check!)
    // Actually Day 3 carried forward: hist_1=20, hist_2=40, hist_3=60, new_fast=300, new_slow=30, new_mid=80 => sorted [20,30,40,60,80,300] => median = 50.
    // Let's make new_mid Day 3 = 50 views (100% of median => On Track!) so we explicitly test On Track too!
    $seedPhotoHistory($userA, 'new_mid', 'coffee-pour', 'Latte art morning', '2026-06-27', [
        ['2026-06-27', 20, 0, 1, 20, 0],
        ['2026-06-30', 50, 0, 2, 30, 0],
    ]);

    // --- User B Fixture (Tenant Isolation Test) ---
    $seedPhotoHistory($userB, 'userb_secret_photo', 'secret-client-shoot', 'Private tenant photo', '2026-06-25', [
        ['2026-06-25', 99999, 5000, 900, 99999, 5000],
        ['2026-06-30', 150000, 7500, 1100, 50001, 2500],
    ]);

    // --- UserNew Fixture (Baseline Building < 14 tracking days) ---
    $seedPhotoHistory($userNew, 'brand_new_1', 'first-upload', 'First day upload', '2026-06-25', [
        ['2026-06-25', 100, 5, 2, 100, 5],
        ['2026-06-30', 250, 12, 4, 150, 7],
    ]);

    // --- Sync Logs Fixtures ---
    $insertLog = $pdo->prepare(
        'INSERT INTO sync_logs (user_id, ran_at, photos_synced, api_calls_made, rate_limit_remaining, status, error_message)
         VALUES (:user_id, :ran_at, :photos_synced, :api_calls_made, :rate_limit_remaining, :status, :error_message)'
    );
    // User A: healthy (3 hours ago)
    $insertLog->execute([
        'user_id' => $userA,
        'ran_at' => '2026-06-30 09:00:00',
        'photos_synced' => 7,
        'api_calls_made' => 1,
        'rate_limit_remaining' => 49,
        'status' => 'success',
        'error_message' => null,
    ]);
    // User B: overdue (30 hours ago)
    $insertLog->execute([
        'user_id' => $userB,
        'ran_at' => '2026-06-29 06:00:00',
        'photos_synced' => 1,
        'api_calls_made' => 1,
        'rate_limit_remaining' => 48,
        'status' => 'success',
        'error_message' => null,
    ]);

    // =========================================================================
    // TEST A: getPortfolioSummary()
    // =========================================================================
    // Last 7 days [2026-06-24..2026-06-30] for User A:
    //   old_hit:  10 views, 2 downloads (backlist)
    //   new_fast: 400 views, 40 downloads (new <= 30d)
    //   new_slow: 20 views, 0 downloads (new <= 30d)
    //   new_mid:  50 views, 0 downloads (new <= 30d)
    //   Total:    480 views, 42 downloads (rate = 8.75%)
    //   New:      470 views (97.9%), Backlist: 10 views (2.1%)
    // Preceding 7 days [2026-06-17..2026-06-23] for User A:
    //   old_hit:  100 views, 10 downloads (backlist)
    //   new_fast: 300 views, 20 downloads (new)
    //   new_slow: 30 views, 1 download (new)
    //   Total:    430 views, 31 downloads
    $summaryA = $analytics->getPortfolioSummary($userA, '2026-06-24', '2026-06-30');
    $assertSame(480, $summaryA['period_views'], 'User A 7d period views (isolated from User B)');
    $assertSame(42, $summaryA['period_downloads'], 'User A 7d period downloads');
    $assertSame(8.75, $summaryA['download_rate'], 'User A 7d download rate');
    $assertSame(430, $summaryA['prev_period_views'], 'User A preceding 7d views');
    $assertSame(31, $summaryA['prev_period_downloads'], 'User A preceding 7d downloads');
    $assertSame(11.6, $summaryA['views_change_pct'], 'User A views % change vs preceding 7d');
    $assertSame(470, $summaryA['new_views'], 'User A new photo views');
    $assertSame(10, $summaryA['backlist_views'], 'User A backlist views');
    $assertSame(97.9, $summaryA['new_views_share_pct'], 'User A new views share %');
    $assertSame(2.1, $summaryA['backlist_views_share_pct'], 'User A backlist views share %');
    $assertSame(7, $summaryA['total_photos'], 'User A total active photos');
    $assertSame(3, $summaryA['new_photos_count'], 'User A new photos count');
    $assertSame('healthy', $summaryA['sync_health']['status'], 'User A sync health status');
    $assertSame(true, $summaryA['sync_health']['is_healthy'], 'User A sync health flag');
    $assertSame(3.0, $summaryA['sync_health']['hours_since_last_success'], 'User A hours since sync');

    // =========================================================================
    // TEST B: getPeriodLeaderboard() — Period Isolation, Velocity, Filters, Sorting
    // =========================================================================
    $lbDefault = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30');
    $assertSame(7, count($lbDefault), 'User A leaderboard row count (no User B leak)');
    // Acceptance Criterion #3: new_fast (400 period views) ranks ABOVE old_hit (500,000 lifetime, 10 period views)
    $assertSame('new_fast', $lbDefault[0]['photo_id'], 'Top ranked by period views is new_fast');
    $assertSame(400, $lbDefault[0]['period_views'], 'new_fast period views');
    $assertSame(10.0, $lbDefault[0]['download_rate'], 'new_fast download rate');
    $assertSame('new_mid', $lbDefault[1]['photo_id'], 'Second ranked by period views is new_mid');
    $assertSame(4, $lbDefault[1]['active_days'], 'new_mid mid-window active days (Jun 27..30 = 4)');
    $assertSame(12.5, $lbDefault[1]['daily_velocity'], 'new_mid daily velocity (50 / 4 = 12.5)');
    $assertSame(0.0, $lbDefault[1]['download_rate'], 'new_mid 0 downloads => 0.00% rate');

    // Verify old_hit ranks below new_fast, new_mid, new_slow
    $photoOrder = array_column($lbDefault, 'photo_id');
    $assertTrue(
        array_search('new_fast', $photoOrder, true) < array_search('old_hit', $photoOrder, true),
        'Acceptance Criterion #3: new_fast ranks above 500k-lifetime old_hit'
    );
    $assertSame('old_hit', $lbDefault[3]['photo_id'], 'old_hit ranks 4th with 10 period views');
    $assertSame(500000, $lbDefault[3]['lifetime_views'], 'old_hit retains 500,000 lifetime views');

    // Verify lifetime_views sort puts old_hit first
    $lbLifetime = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', [
        'sort' => 'lifetime_views',
        'dir' => 'desc',
    ]);
    $assertSame('old_hit', $lbLifetime[0]['photo_id'], 'Sort by lifetime_views puts old_hit first');

    // Verify SQL injection attempt on sort falls back safely to period_views
    $lbSafeSort = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', [
        'sort' => 'period_views; DROP TABLE users; --',
        'dir' => 'invalid_dir',
    ]);
    $assertSame('new_fast', $lbSafeSort[0]['photo_id'], 'Invalid sort/dir safely defaults to period_views DESC');

    // Verify upload age filters
    $lb30 = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['age' => '30']);
    $assertSame(3, count($lb30), 'Age <= 30d returns 3 photos');
    $lb60 = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['age' => '60']);
    $assertSame(4, count($lb60), 'Age <= 60d returns 4 photos (+ hist_3)');
    $lb90 = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['age' => '90']);
    $assertSame(6, count($lb90), 'Age <= 90d returns 6 photos (+ hist_1, hist_2)');

    // Verify keyword search with literal % and _ escaping
    $lbSearchPct = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['q' => '100%']);
    $assertSame(1, count($lbSearchPct), 'Literal % search matches only old_hit');
    $assertSame('old_hit', $lbSearchPct[0]['photo_id'], 'Literal % search matched old_hit');

    $lbSearchUnderscore = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['q' => 'desert_dunes']);
    $assertSame(1, count($lbSearchUnderscore), 'Literal _ search matches only hist_2');
    $assertSame('hist_2', $lbSearchUnderscore[0]['photo_id'], 'Literal _ search matched hist_2');

    $lbSearchSlug = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['q' => 'neon-tokyo']);
    $assertSame(1, count($lbSearchSlug), 'Slug search matches new_fast');

    // Verify limit & offset pagination
    $lbPage = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['limit' => 2, 'offset' => 1]);
    $assertSame(2, count($lbPage), 'Limit 2 returns 2 rows');
    $assertSame('new_mid', $lbPage[0]['photo_id'], 'Offset 1 starts at new_mid');

    // Verify getPortfolioDataSpan() and min_data_days relevance filtering
    $spanA = $analytics->getPortfolioDataSpan($userA);
    $assertSame('2026-04-01', $spanA['first_stat_date'], 'User A first_stat_date is 2026-04-01');
    $assertSame('2026-06-30', $spanA['last_stat_date'], 'User A last_stat_date is 2026-06-30');
    $assertSame(91, $spanA['data_days'], 'User A portfolio data_days = 91');

    // new_mid only has 4 days of data (Jun 27..30) and age_days = 3, so min_data_days = 7 excludes it
    $lbMin7 = $analytics->getPeriodLeaderboard($userA, '2026-06-24', '2026-06-30', ['min_data_days' => 7]);
    $min7Ids = array_column($lbMin7, 'photo_id');
    $assertTrue(!in_array('new_mid', $min7Ids, true), 'min_data_days=7 excludes 3d-old new_mid');
    $assertTrue(in_array('new_fast', $min7Ids, true), 'min_data_days=7 keeps 10d-old new_fast');

    // Clamped daily_velocity in leaderboard: new_fast in [2026-06-24..2026-06-30] has snapshots Jun 27..30 (4 days) => 400 / 4 = 100.0
    $assertSame(100.0, $lbDefault[0]['daily_velocity'], 'Clamped leaderboard daily_velocity for new_fast = 100.0');

    // =========================================================================
    // TEST C: getNewPhotoCohorts() & getCohortLaunchCurve()
    // =========================================================================
    $cohortsA = $analytics->getNewPhotoCohorts($userA, 30, 30);
    $assertSame(false, $cohortsA['is_baseline_building'], 'User A has >= 14 tracking days');
    $assertSame(3, count($cohortsA['photos']), 'User A 30d cohort contains 3 recent photos');
    // Day-7 median across [hist_1=100, hist_2=200, hist_3=300, new_fast=500, new_slow=40] => sorted [40,100,200,300,500] => 200.0
    $assertSame(200.0, $cohortsA['medians'][7]['views'], 'Portfolio Day-7 median views');
    $assertSame(5, $cohortsA['medians'][7]['sample_size'], 'Portfolio Day-7 sample size');
    // Day-30 median across [hist_1=400, hist_2=800, hist_3=1200] => 800.0
    $assertSame(800.0, $cohortsA['medians'][30]['views'], 'Portfolio Day-30 median views');
    $assertSame(3, $cohortsA['medians'][30]['sample_size'], 'Portfolio Day-30 sample size');

    $byId = [];
    foreach ($cohortsA['photos'] as $cPhoto) {
        $byId[$cPhoto['photo_id']] = $cPhoto;
    }

    // new_fast: age 10, Day 10 views=700 vs Day-10 median (hist_1=100, hist_2=200, hist_3=300, new_fast=700, new_slow=50 => 200.0) => 350% => outperforming
    $assertSame(AnalyticsService::STATUS_OUTPERFORMING, $byId['new_fast']['status'], 'new_fast classified outperforming');
    $assertSame(true, $byId['new_fast']['milestones'][7]['reached'], 'new_fast reached Day 7');
    $assertSame(500, $byId['new_fast']['milestones'][7]['views'], 'new_fast Day-7 views');
    $assertSame(false, $byId['new_fast']['milestones'][14]['reached'], 'new_fast has not reached Day 14');
    $assertSame(700, $byId['new_fast']['milestones'][14]['views'], 'new_fast Day-14 falls back to current views');

    // new_slow: age 10, Day 10 views=50 vs median 200.0 => 25% => slow_start
    $assertSame(AnalyticsService::STATUS_SLOW_START, $byId['new_slow']['status'], 'new_slow classified slow_start');

    // new_mid: age 3, Day 3 views=50 vs Day-3 median ([20,30,40,50,60,300] => 45.0) => 111.1% => on_track
    $assertSame(AnalyticsService::STATUS_ON_TRACK, $byId['new_mid']['status'], 'new_mid classified on_track');

    // Baseline Building user (< 14 distinct tracked snapshot days)
    $cohortsNew = $analytics->getNewPhotoCohorts($userNew, 30, 30);
    $assertSame(true, $cohortsNew['is_baseline_building'], 'New user (< 14 tracking days) is baseline_building');
    $assertSame(2, $cohortsNew['tracking_days'], 'New user distinct tracking days = 2 (Jun 25, Jun 30)');
    $assertSame(null, $cohortsNew['medians'][7]['views'], 'Baseline building hides immature Day-7 median');
    $assertSame(
        AnalyticsService::STATUS_BASELINE_BUILDING,
        $cohortsNew['photos'][0]['status'],
        'New user photo gets baseline_building badge'
    );

    // Cohort launch curve for new_fast
    $curveA = $analytics->getCohortLaunchCurve($userA, 'new_fast');
    $assertTrue($curveA !== null, 'Cohort launch curve found for owned photo');
    $assertSame(30, count($curveA['days']), 'Launch curve has 30 days');
    $assertSame(500, $curveA['photo_views'][6], 'Day 7 (index 6) photo views = 500');
    $assertSame(700, $curveA['photo_views'][9], 'Day 10 (index 9) photo views = 700');
    $assertSame(null, $curveA['photo_views'][10], 'Day 11 (index 10) is null (future day for 10d-old photo)');
    $assertSame(200.0, $curveA['median_views'][6], 'Day 7 (index 6) portfolio median = 200.0');

    // =========================================================================
    // TEST D: getPhotoDailyTrend() & Strict Tenant Isolation
    // =========================================================================
    $trendA = $analytics->getPhotoDailyTrend($userA, 'new_fast', '30');
    $assertTrue($trendA !== null, 'Owned photo trend returned');
    $assertSame('30', $trendA['window'], 'Trend window is 30');
    $assertSame(['2026-06-20', '2026-06-23', '2026-06-27', '2026-06-30'], $trendA['dates'], 'Trend dates ascending');
    $assertSame([100, 200, 200, 200], $trendA['views_delta'], 'Trend daily views_delta');
    $assertSame([100, 300, 500, 700], $trendA['views_total'], 'Trend cumulative views_total');
    $assertSame(700, $trendA['summary']['lifetime_views'], 'Trend lifetime views');
    $assertSame(700, $trendA['summary']['period_views'], 'Trend 30d period views');
    $assertSame('2026-06-20', $trendA['photo']['first_stat_date'], 'Trend exposes first_stat_date');
    $assertSame(11, $trendA['photo']['data_days'], 'Trend exposes tracked data_days (Jun 20..30 = 11)');

    // Verify 7D window slices strictly to last 7 days (Jun 24..30) and velocity clamping is consistent across 30/90/all
    $trendA7 = $analytics->getPhotoDailyTrend($userA, 'new_fast', '7');
    $assertTrue($trendA7 !== null, '7D photo trend returned');
    $assertSame('7', $trendA7['window'], '7D trend window is 7');
    $assertSame(['2026-06-27', '2026-06-30'], $trendA7['dates'], '7D trend dates strictly within last 7 days');
    $assertSame(400, $trendA7['summary']['period_views'], '7D trend period views = 400');

    $trendA90 = $analytics->getPhotoDailyTrend($userA, 'new_fast', '90');
    $trendAAll = $analytics->getPhotoDailyTrend($userA, 'new_fast', 'all');
    $assertSame($trendA['summary']['daily_velocity'], $trendA90['summary']['daily_velocity'], 'Clamped velocity consistent between 30D and 90D when same dates');
    $assertSame($trendA['summary']['daily_velocity'], $trendAAll['summary']['daily_velocity'], 'Clamped velocity consistent between 30D and Lifetime when same dates');

    // Acceptance Criterion #6: Admin (User A) requesting User B's photo MUST get null (HTTP 404)
    $assertSame(
        null,
        $analytics->getPhotoDailyTrend($userA, 'userb_secret_photo', '30'),
        'Tenant isolation: Admin User A cannot read User B photo trend'
    );
    $assertSame(
        null,
        $analytics->getCohortLaunchCurve($userA, 'userb_secret_photo'),
        'Tenant isolation: Admin User A cannot read User B cohort curve'
    );

    // =========================================================================
    // TEST E: Sync Health States & Sync Logs Isolation
    // =========================================================================
    $healthB = $analytics->getSyncHealth($userB);
    $assertSame('overdue', $healthB['status'], 'User B sync > 26h is overdue');
    $assertSame(false, $healthB['is_healthy'], 'User B overdue is not healthy');

    $healthNew = $analytics->getSyncHealth($userNew);
    $assertSame('never', $healthNew['status'], 'User with no logs has status never');

    // Insert error log for User A and verify error takes precedence
    $insertLog->execute([
        'user_id' => $userA,
        'ran_at' => '2026-06-30 11:00:00',
        'photos_synced' => 0,
        'api_calls_made' => 1,
        'rate_limit_remaining' => 0,
        'status' => 'error',
        'error_message' => 'HTTP 429 rate limit exceeded',
    ]);
    $healthAError = $analytics->getSyncHealth($userA);
    $assertSame('error', $healthAError['status'], 'Latest error log flags sync error');
    $assertSame(false, $healthAError['is_healthy'], 'Error state is unhealthy');

    $logsA = $analytics->getSyncLogs($userA, 10);
    $assertSame(2, count($logsA), 'User A sees only their 2 sync logs');
    $assertSame('error', $logsA[0]['status'], 'Most recent log is first');

    echo sprintf("PASS: All %d AnalyticsService integration assertions passed!\n", $assertions);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
