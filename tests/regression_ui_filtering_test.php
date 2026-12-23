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
        throw new RuntimeException("Assertion failed: {$message}");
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

/**
 * Mirrors public/index.php window-gating calculation for /photo.
 *
 * @return array{enabled: array<int, string>, resolved: string}
 */
$computePhotoWindows = static function (array $trend, string $requestedDays = ''): array {
    $ageDays = (int) $trend['photo']['age_days'];
    $dataDays = (int) ($trend['photo']['data_days'] ?? 0);
    $availableDays = min($ageDays, $dataDays);

    $enabled = ['all'];
    if ($availableDays >= 7) {
        $enabled[] = '7';
    }
    if ($availableDays >= 30) {
        $enabled[] = '30';
    }
    if ($availableDays >= 90) {
        $enabled[] = '90';
    }

    $resolved = in_array($requestedDays, $enabled, true)
        ? $requestedDays
        : (in_array('30', $enabled, true) ? '30' : 'all');

    return ['enabled' => $enabled, 'resolved' => $resolved];
};

$pdo->beginTransaction();

try {
    $utc = new DateTimeZone('UTC');
    $now = new DateTimeImmutable('2026-12-22 15:00:00', $utc);

    $insUser = $pdo->prepare(
        'INSERT INTO users (email, password_hash, role, unsplash_username, is_active)
         VALUES (:email, :password_hash, :role, :unsplash_username, 1)'
    );
    $insUser->execute([
        'email' => 'regression-test@example.com',
        'password_hash' => password_hash('test-pass', PASSWORD_BCRYPT),
        'role' => 'user',
        'unsplash_username' => 'regression_user',
    ]);
    $userId = (int) $pdo->lastInsertId();

    $insPhoto = $pdo->prepare(
        'INSERT INTO photos (user_id, photo_id, slug, description, thumb_url, unsplash_url, uploaded_at, first_seen_at, is_active)
         VALUES (:user_id, :photo_id, :slug, :description, :thumb_url, :unsplash_url, :uploaded_at, :first_seen_at, 1)'
    );
    $insStat = $pdo->prepare(
        'INSERT INTO photo_stats_daily
            (user_id, photo_id, stat_date, views_total, downloads_total, likes_total, views_delta, downloads_delta, collections_total, collections_delta)
         VALUES
            (:user_id, :photo_id, :stat_date, :views_total, :downloads_total, :likes_total, :views_delta, :downloads_delta, :collections_total, :collections_delta)'
    );

    // 1. Old photo with 24 days of tracked data (Nov 29 .. Dec 22)
    $insPhoto->execute([
        'user_id' => $userId,
        'photo_id' => 'old_24d',
        'slug' => 'old-24d',
        'description' => 'Old photo 24d tracked',
        'thumb_url' => 'https://example.com/old24.jpg',
        'unsplash_url' => 'https://unsplash.com/photos/old_24d',
        'uploaded_at' => '2025-01-01 00:00:00',
        'first_seen_at' => '2026-11-29 01:00:00',
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'old_24d', 'stat_date' => '2026-11-29',
        'views_total' => 1000, 'downloads_total' => 50, 'likes_total' => 10,
        'views_delta' => 0, 'downloads_delta' => 0, 'collections_total' => 5, 'collections_delta' => 0,
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'old_24d', 'stat_date' => '2026-12-22',
        'views_total' => 1240, 'downloads_total' => 62, 'likes_total' => 12,
        'views_delta' => 240, 'downloads_delta' => 12, 'collections_total' => 7, 'collections_delta' => 2,
    ]);

    // 2. Old photo with 35 days of tracked data
    $insPhoto->execute([
        'user_id' => $userId,
        'photo_id' => 'old_35d',
        'slug' => 'old-35d',
        'description' => 'Old photo 35d tracked',
        'thumb_url' => 'https://example.com/old35.jpg',
        'unsplash_url' => 'https://unsplash.com/photos/old_35d',
        'uploaded_at' => '2025-01-01 00:00:00',
        'first_seen_at' => '2026-11-18 01:00:00',
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'old_35d', 'stat_date' => '2026-11-18',
        'views_total' => 2000, 'downloads_total' => 100, 'likes_total' => 20,
        'views_delta' => 0, 'downloads_delta' => 0, 'collections_total' => 3, 'collections_delta' => 0,
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'old_35d', 'stat_date' => '2026-12-22',
        'views_total' => 2350, 'downloads_total' => 120, 'likes_total' => 24,
        'views_delta' => 350, 'downloads_delta' => 20, 'collections_total' => 4, 'collections_delta' => 1,
    ]);

    // 3. Old photo with 95 days of tracked data
    $insPhoto->execute([
        'user_id' => $userId,
        'photo_id' => 'old_95d',
        'slug' => 'old-95d',
        'description' => 'Old photo 95d tracked',
        'thumb_url' => 'https://example.com/old95.jpg',
        'unsplash_url' => 'https://unsplash.com/photos/old_95d',
        'uploaded_at' => '2025-01-01 00:00:00',
        'first_seen_at' => '2026-09-19 01:00:00',
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'old_95d', 'stat_date' => '2026-09-19',
        'views_total' => 5000, 'downloads_total' => 200, 'likes_total' => 40,
        'views_delta' => 0, 'downloads_delta' => 0, 'collections_total' => 10, 'collections_delta' => 0,
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'old_95d', 'stat_date' => '2026-12-22',
        'views_total' => 5950, 'downloads_total' => 260, 'likes_total' => 45,
        'views_delta' => 950, 'downloads_delta' => 60, 'collections_total' => 12, 'collections_delta' => 2,
    ]);

    // 4. Young photo (10 days old, 10 days tracked)
    $insPhoto->execute([
        'user_id' => $userId,
        'photo_id' => 'young_10d',
        'slug' => 'young-10d',
        'description' => 'Young photo 10d',
        'thumb_url' => 'https://example.com/young10.jpg',
        'unsplash_url' => 'https://unsplash.com/photos/young_10d',
        'uploaded_at' => '2026-12-12 00:00:00',
        'first_seen_at' => '2026-12-13 01:00:00',
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'young_10d', 'stat_date' => '2026-12-13',
        'views_total' => 100, 'downloads_total' => 5, 'likes_total' => 2,
        'views_delta' => 100, 'downloads_delta' => 5, 'collections_total' => 1, 'collections_delta' => 0,
    ]);
    $insStat->execute([
        'user_id' => $userId, 'photo_id' => 'young_10d', 'stat_date' => '2026-12-22',
        'views_total' => 300, 'downloads_total' => 15, 'likes_total' => 5,
        'views_delta' => 200, 'downloads_delta' => 10, 'collections_total' => 2, 'collections_delta' => 1,
    ]);

    $pdo->prepare(
        'INSERT INTO photo_tags (user_id, photo_id, tag_slug, tag_type, tag_title)
         VALUES (:uid, :pid, :slug, :type, :title)'
    )->execute([
        'uid' => $userId, 'pid' => 'old_35d', 'slug' => 'nature', 'type' => 'topic', 'title' => 'Nature',
    ]);
    $pdo->prepare(
        'INSERT INTO photo_tags (user_id, photo_id, tag_slug, tag_type, tag_title)
         VALUES (:uid, :pid, :slug, :type, :title)'
    )->execute([
        'uid' => $userId, 'pid' => 'old_35d', 'slug' => 'alpine', 'type' => 'tag', 'title' => 'alpine',
    ]);

    $analytics = new AnalyticsService($pdo, $now);

    // Regression A: Window gating on /photo across 24d, 35d, 95d, and 10d photos
    $t24 = $analytics->getPhotoDailyTrend($userId, 'old_24d', 'all');
    $w24 = $computePhotoWindows($t24);
    $assertSame(['all', '7'], $w24['enabled'], '24d tracked photo enables All Data Available and 7D');
    $assertSame('all', $w24['resolved'], '24d tracked photo defaults to All Data Available');

    $t35 = $analytics->getPhotoDailyTrend($userId, 'old_35d', '30');
    $w35 = $computePhotoWindows($t35);
    $assertSame(['all', '7', '30'], $w35['enabled'], '35d tracked photo enables All Data Available, 7D, and 30D');
    $assertSame('30', $w35['resolved'], '35d tracked photo defaults to 30D');

    $t95 = $analytics->getPhotoDailyTrend($userId, 'old_95d', '30');
    $w95 = $computePhotoWindows($t95);
    $assertSame(['all', '7', '30', '90'], $w95['enabled'], '95d tracked photo enables all windows (All, 7D, 30D, 90D)');
    $assertSame('30', $w95['resolved'], '95d tracked photo defaults to 30D');

    $t10 = $analytics->getPhotoDailyTrend($userId, 'young_10d', 'all');
    $w10 = $computePhotoWindows($t10);
    $assertSame(['all', '7'], $w10['enabled'], '10d young photo enables All and 7D only');

    // Regression B: Dashboard filtering (age, min_data_days, tag, topic, q)
    $lbAll = $analytics->getPeriodLeaderboard($userId, '2026-09-19', '2026-12-22');
    $assertSame(4, count($lbAll), 'Unfiltered leaderboard returns all 4 photos');

    $lbAge30 = $analytics->getPeriodLeaderboard($userId, '2026-09-19', '2026-12-22', ['age' => '30']);
    $assertSame(1, count($lbAge30), 'age=30 filter returns only young_10d');
    $assertSame('young_10d', $lbAge30[0]['photo_id'], 'age=30 matches young_10d');

    $lbMin30 = $analytics->getPeriodLeaderboard($userId, '2026-11-23', '2026-12-22', ['min_data_days' => 30]);
    $assertSame(2, count($lbMin30), 'min_data_days=30 excludes 24d and 10d photos, keeps 35d and 95d');

    $lbTopic = $analytics->getPeriodLeaderboard($userId, '2026-11-23', '2026-12-22', ['topic' => 'nature']);
    $assertSame(1, count($lbTopic), 'topic=nature filters to old_35d');
    $assertSame('old_35d', $lbTopic[0]['photo_id'], 'topic=nature matches old_35d');

    $lbTag = $analytics->getPeriodLeaderboard($userId, '2026-11-23', '2026-12-22', ['tag' => 'alpine']);
    $assertSame(1, count($lbTag), 'tag=alpine filters to old_35d');

    // Regression C: Photo Detail template layout invariants
    $trend = $t35;
    $from = 'dashboard';
    $enabledWindows = $w35['enabled'];
    ob_start();
    require __DIR__ . '/../templates/photo_detail.php';
    $photoHtml = (string) ob_get_clean();

    $assertTrue(str_contains($photoHtml, 'grid-cols-2 sm:grid-cols-4 gap-3 mb-5'), 'Photo detail uses 4-card Performance Trend grid');
    $assertTrue(!str_contains($photoHtml, 'sm:grid-cols-5'), 'Photo detail does not squeeze into 5-card grid');
    $assertTrue(!str_contains($photoHtml, 'collections-trend-section'), 'Photo detail preserves original chart stack without extra collections chart card');
    $assertTrue(!str_contains($photoHtml, 'col-span-2">'), 'Lifetime DL Rate does not span 2 columns');
    $assertTrue(str_contains($photoHtml, 'Public Collections'), 'Photo detail shows Public Collections in metadata');
    $assertTrue(str_contains($photoHtml, '/?topic=nature'), 'Photo detail renders clickable topic pill');
    $assertTrue(str_contains($photoHtml, '/?tag=alpine'), 'Photo detail renders clickable tag chip');
    $assertTrue(str_contains($photoHtml, 'data-trend-days="30"') && !preg_match('/data-trend-days="30"[^>]*disabled/', $photoHtml), '30D button is enabled for 35d photo');
    $assertTrue((bool) preg_match('/data-trend-days="90"[^>]*disabled/', $photoHtml), '90D button is disabled for 35d photo');

    // Regression D: Dashboard template preserves tag/topic in Custom range form
    $availableDates = $analytics->getAvailableStatDates($userId);
    $assertTrue(in_array('2026-12-22', $availableDates, true) && in_array('2026-09-19', $availableDates, true), 'getAvailableStatDates returns tracked stat_date list');

    $summary = $analytics->getPortfolioSummary($userId, '2026-11-23', '2026-12-22');
    $leaderboard = $lbTopic;
    $dataSpan = $analytics->getPortfolioDataSpan($userId);
    $enabledPresets = ['all', '7', '30', '90'];
    $currentUser = ['unsplash_username' => 'regression_user'];
    $filters = [
        'start' => '2026-11-23',
        'end' => '2026-12-22',
        'days' => 30,
        'preset' => '30',
        'age' => 'all',
        'sort' => 'period_views',
        'dir' => 'desc',
        'q' => '',
        'tag' => 'alpine',
        'topic' => 'nature',
        'min_data_days' => 30,
    ];
    ob_start();
    require __DIR__ . '/../templates/dashboard.php';
    $dashHtml = (string) ob_get_clean();

    $assertTrue(str_contains($dashHtml, 'Topic: nature'), 'Dashboard renders active Topic filter pill');
    $assertTrue(str_contains($dashHtml, 'Tag: alpine'), 'Dashboard renders active Tag filter pill');
    $assertTrue(str_contains($dashHtml, 'portfolio-trend-canvas'), 'Dashboard renders Portfolio Trend chart canvas');
    $assertTrue(substr_count($dashHtml, 'name="topic" value="nature"') >= 2, 'Dashboard preserves topic in both Search and Custom Range forms');
    $assertTrue(substr_count($dashHtml, 'name="tag" value="alpine"') >= 2, 'Dashboard preserves tag in both Search and Custom Range forms');

    // Regression E: Admin-only Sync Now UI + 6-hour cron cadence
    $syncHealth = $analytics->getSyncHealth($userId);
    $logs = $analytics->getSyncLogs($userId, 30);
    $limit = 30;
    $csrfToken = 'test-csrf-token';
    $syncFlash = null;

    $currentUser = ['unsplash_username' => 'regression_user', 'role' => 'user'];
    ob_start();
    require __DIR__ . '/../templates/sync_log.php';
    $userSyncHtml = (string) ob_get_clean();
    $assertTrue(!str_contains($userSyncHtml, '/sync-log/run'), 'Non-admin user does not see Sync Now button');

    $currentUser = ['unsplash_username' => 'regression_user', 'role' => 'admin'];
    ob_start();
    require __DIR__ . '/../templates/sync_log.php';
    $adminSyncHtml = (string) ob_get_clean();
    $assertTrue(str_contains($adminSyncHtml, 'action="/sync-log/run"'), 'Admin user sees Sync Now form');
    $assertTrue(str_contains($adminSyncHtml, 'Sync Now'), 'Admin user sees Sync Now button');

    $cronSrc = (string) file_get_contents(__DIR__ . '/../cron/sync.php');
    $assertTrue(str_contains($cronSrc, 'INTERVAL 350 MINUTE'), 'Cron sync uses 6-hour (350-minute) interval');

    $indexSrc = (string) file_get_contents(__DIR__ . '/../public/index.php');
    $assertTrue(str_contains($indexSrc, "\$path === '/sync-log/run' && \$method === 'POST'"), 'POST /sync-log/run route exists');
    $assertTrue(!str_contains($indexSrc, '$redirect('), 'public/index.php does not call undefined $redirect()');

    // Regression F: Dashboard hides Collections column when all values are null, shows it when populated
    $assertTrue(str_contains($dashHtml, 'sort=collections_total'), 'Dashboard shows Collections column when collections_total is present');
    $leaderboard = array_map(static function (array $row): array {
        $row['collections_total'] = null;
        return $row;
    }, $lbTopic);
    ob_start();
    require __DIR__ . '/../templates/dashboard.php';
    $dashNoCollHtml = (string) ob_get_clean();
    $assertTrue(!str_contains($dashNoCollHtml, 'sort=collections_total'), 'Dashboard hides Collections column when all rows have null collections_total');

    // Regression G: Sticky table headers on Dashboard and Topics & Tags
    $assertTrue(str_contains($dashHtml, '<thead class="sticky top-0 z-10'), 'Dashboard table header is sticky');
    $topicsSrc = (string) file_get_contents(__DIR__ . '/../templates/topics.php');
    $assertTrue(str_contains($topicsSrc, '<thead class="sticky top-0 z-10'), 'Topics & Tags table header is sticky');

    // Regression H: Portfolio-wide performance analytics & template
    $portAll = $analytics->getPortfolioDailyTrend($userId, 'all');
    $assertSame(4, $portAll['summary']['total_photos'], 'Portfolio trend counts 4 active photos');
    $assertSame(9840, $portAll['summary']['lifetime_views'], 'Portfolio lifetime_views sums latest snapshots (1240+2350+5950+300)');
    $assertSame(1840, $portAll['summary']['period_views'], 'Portfolio period_views sums deltas (240+350+950+300)');
    $assertSame('old_95d', $portAll['top_drivers'][0]['photo_id'], 'Top portfolio driver is old_95d');
    $assertTrue(is_array($portAll['range_comparison']), 'Portfolio trend includes range_comparison');
    $assertSame(5000, $portAll['range_comparison']['start_views_total'], 'Range comparison start_views_total matches first day');
    $assertSame(9840, $portAll['range_comparison']['end_views_total'], 'Range comparison end_views_total matches last day');
    $assertSame(4840, $portAll['range_comparison']['views_gained'], 'Range comparison views_gained = 4840');
    $assertSame(40, $portAll['range_comparison']['start_likes_total'], 'Range comparison start_likes_total matches first day');
    $assertSame(86, $portAll['range_comparison']['end_likes_total'], 'Range comparison end_likes_total matches last day');

    $trend = $portAll;
    $enabledWindows = ['all', '7', '30', '90'];
    ob_start();
    require __DIR__ . '/../templates/portfolio.php';
    $portHtml = (string) ob_get_clean();
    $assertTrue(str_contains($portHtml, 'portfolio-trend-canvas'), 'Portfolio template renders chart canvas');
    $assertTrue(str_contains($portHtml, 'Top Portfolio Drivers'), 'Portfolio template renders Top Portfolio Drivers section');

    $pdo->rollBack();
    echo "PASS: All {$assertions} UI & filtering regression assertions passed!\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
