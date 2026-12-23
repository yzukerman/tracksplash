<?php

declare(strict_types=1);

namespace Tracksplash;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Multi-tenant analytics service for period deltas, portfolio KPIs,
 * age-normalized launch cohorts, single-photo trends, and sync health.
 *
 * Security invariant: every public method accepts int $userId as its first
 * parameter (sourced strictly from $_SESSION['user_id']) and scopes every
 * SQL query by user_id.
 */
final class AnalyticsService
{
    public const STATUS_OUTPERFORMING = 'outperforming';
    public const STATUS_ON_TRACK = 'on_track';
    public const STATUS_SLOW_START = 'slow_start';
    public const STATUS_BASELINE_BUILDING = 'baseline_building';

    private const NEW_PHOTO_AGE_DAYS = 30;
    private const BASELINE_MIN_TRACKING_DAYS = 14;
    private const BASELINE_MIN_SAMPLES = 3;
    private const SYNC_OVERDUE_HOURS = 26.0;
    private const MAX_COHORT_CURVE_DAYS = 30;

    /** @var array<string, string> Allow-listed ORDER BY expressions for getPeriodLeaderboard() */
    private const LEADERBOARD_SORT_MAP = [
        'period_views' => 'period_views',
        'period_downloads' => 'period_downloads',
        'download_rate' => 'download_rate',
        'daily_velocity' => 'daily_velocity',
        'lifetime_views' => 'lifetime_views',
        'lifetime_downloads' => 'lifetime_downloads',
        'likes_total' => 'likes_total',
        'collections_total' => 'collections_total',
        'period_collections' => 'period_collections',
        'uploaded_at' => 'p.uploaded_at',
    ];

    /** @var array<int, int> */
    private const ALLOWED_AGE_FILTERS = [30, 60, 90];

    /** @var array<int, int> */
    private const ALLOWED_COHORT_WINDOWS = [30, 60, 90];

    /** @var array<int, int> */
    private const ALLOWED_MILESTONES = [7, 14, 30];

    /** @var array<string, ?int> */
    private const ALLOWED_TREND_WINDOWS = [
        '7' => 7,
        '30' => 30,
        '90' => 90,
        'all' => null,
    ];

    private PDO $pdo;
    private ?DateTimeImmutable $fixedNowUtc;

    public function __construct(PDO $pdo, ?DateTimeImmutable $fixedNowUtc = null)
    {
        $this->pdo = $pdo;
        $this->fixedNowUtc = $fixedNowUtc !== null
            ? $fixedNowUtc->setTimezone(new DateTimeZone('UTC'))
            : null;
    }

    /**
     * Validates and normalizes an inclusive UTC date range [start, end] and
     * calculates the immediately preceding comparison window of equal length.
     *
     * @return array{
     *   start: string,
     *   end: string,
     *   days: int,
     *   prev_start: string,
     *   prev_end: string
     * }
     */
    public function normalizeDateRange(?string $startDate, ?string $endDate, int $defaultDays = 30): array
    {
        $defaultDays = max(1, min(3650, $defaultDays));
        $today = $this->todayUtcDate();

        $end = $this->parseDateOrNull($endDate) ?? $today;
        $start = $this->parseDateOrNull($startDate) ?? $end->modify(sprintf('-%d days', $defaultDays - 1));

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        $days = (int) $start->diff($end)->days + 1;
        $prevEnd = $start->modify('-1 day');
        $prevStart = $prevEnd->modify(sprintf('-%d days', $days - 1));

        return [
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'days' => $days,
            'prev_start' => $prevStart->format('Y-m-d'),
            'prev_end' => $prevEnd->format('Y-m-d'),
        ];
    }

    /**
     * Returns the user's overall tracked snapshot date span across photo_stats_daily.
     *
     * @return array{first_stat_date: ?string, last_stat_date: ?string, data_days: int}
     */
    public function getPortfolioDataSpan(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT MIN(stat_date) AS first_stat_date, MAX(stat_date) AS last_stat_date
             FROM photo_stats_daily
             WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
        $row = $stmt->fetch();

        $first = ($row !== false && $row['first_stat_date'] !== null) ? (string) $row['first_stat_date'] : null;
        $last = ($row !== false && $row['last_stat_date'] !== null) ? (string) $row['last_stat_date'] : null;

        $dataDays = 0;
        if ($first !== null && $last !== null) {
            $firstDt = $this->parseDateOrNull($first);
            $lastDt = $this->parseDateOrNull($last);
            if ($firstDt !== null && $lastDt !== null && $lastDt >= $firstDt) {
                $dataDays = (int) $firstDt->diff($lastDt)->days + 1;
            }
        }

        return [
            'first_stat_date' => $first,
            'last_stat_date' => $last,
            'data_days' => $dataDays,
        ];
    }

    /**
     * Returns sorted distinct UTC stat_date values (YYYY-MM-DD) available for the user.
     *
     * @return array<int, string>
     */
    public function getAvailableStatDates(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT stat_date
             FROM photo_stats_daily
             WHERE user_id = :user_id
             ORDER BY stat_date ASC'
        );
        $stmt->execute(['user_id' => $userId]);

        $dates = [];
        foreach ($stmt->fetchAll() as $row) {
            if ($row['stat_date'] !== null) {
                $dates[] = (string) $row['stat_date'];
            }
        }

        return $dates;
    }

    /**
     * Returns portfolio-level KPIs for [startDate, endDate], period-over-period
     * percentage changes vs. the immediately preceding equal-length window,
     * New (<= 30d) vs. Backlist traffic split, and sync health indicator.
     *
     * @return array{
     *   range: array{start: string, end: string, days: int, prev_start: string, prev_end: string},
     *   period_views: int,
     *   period_downloads: int,
     *   download_rate: float,
     *   prev_period_views: int,
     *   prev_period_downloads: int,
     *   prev_download_rate: float,
     *   views_change_pct: ?float,
     *   downloads_change_pct: ?float,
     *   download_rate_change_pct: ?float,
     *   download_rate_diff_pts: float,
     *   new_views: int,
     *   backlist_views: int,
     *   new_downloads: int,
     *   backlist_downloads: int,
     *   new_views_share_pct: float,
     *   backlist_views_share_pct: float,
     *   prev_new_views_share_pct: float,
     *   new_share_diff_pts: float,
     *   total_photos: int,
     *   new_photos_count: int,
     *   sync_health: array<string, mixed>
     * }
     */
    public function getPortfolioSummary(int $userId, string $startDate, string $endDate): array
    {
        $range = $this->normalizeDateRange($startDate, $endDate);

        $current = $this->fetchPeriodAggregates($userId, $range['start'], $range['end']);
        $previous = $this->fetchPeriodAggregates($userId, $range['prev_start'], $range['prev_end']);

        $periodViews = $current['total_views'];
        $periodDownloads = $current['total_downloads'];
        $downloadRate = $this->computeRatePct($periodDownloads, $periodViews);

        $prevViews = $previous['total_views'];
        $prevDownloads = $previous['total_downloads'];
        $prevDownloadRate = $this->computeRatePct($prevDownloads, $prevViews);

        $newViews = $current['new_views'];
        $backlistViews = max(0, $periodViews - $newViews);
        $newDownloads = $current['new_downloads'];
        $backlistDownloads = max(0, $periodDownloads - $newDownloads);

        $newViewsSharePct = $periodViews > 0 ? round(($newViews / $periodViews) * 100, 1) : 0.0;
        $backlistViewsSharePct = $periodViews > 0 ? round(100.0 - $newViewsSharePct, 1) : 0.0;

        $prevNewViewsSharePct = $prevViews > 0
            ? round(($previous['new_views'] / $prevViews) * 100, 1)
            : 0.0;

        $countsStmt = $this->pdo->prepare(
            'SELECT
                COUNT(*) AS total_photos,
                COALESCE(SUM(CASE WHEN DATEDIFF(:ref_date, DATE(uploaded_at)) <= :new_age THEN 1 ELSE 0 END), 0) AS new_photos_count
             FROM photos
             WHERE user_id = :user_id AND is_active = 1'
        );
        $countsStmt->execute([
            'ref_date' => $range['end'],
            'new_age' => self::NEW_PHOTO_AGE_DAYS,
            'user_id' => $userId,
        ]);
        $counts = $countsStmt->fetch() ?: ['total_photos' => 0, 'new_photos_count' => 0];

        return [
            'range' => $range,
            'period_views' => $periodViews,
            'period_downloads' => $periodDownloads,
            'download_rate' => $downloadRate,
            'prev_period_views' => $prevViews,
            'prev_period_downloads' => $prevDownloads,
            'prev_download_rate' => $prevDownloadRate,
            'views_change_pct' => $this->computePercentChange($periodViews, $prevViews),
            'downloads_change_pct' => $this->computePercentChange($periodDownloads, $prevDownloads),
            'download_rate_change_pct' => $this->computePercentChange($downloadRate, $prevDownloadRate),
            'download_rate_diff_pts' => round($downloadRate - $prevDownloadRate, 2),
            'new_views' => $newViews,
            'backlist_views' => $backlistViews,
            'new_downloads' => $newDownloads,
            'backlist_downloads' => $backlistDownloads,
            'new_views_share_pct' => $newViewsSharePct,
            'backlist_views_share_pct' => $backlistViewsSharePct,
            'prev_new_views_share_pct' => $prevNewViewsSharePct,
            'new_share_diff_pts' => round($newViewsSharePct - $prevNewViewsSharePct, 1),
            'total_photos' => (int) $counts['total_photos'],
            'new_photos_count' => (int) $counts['new_photos_count'],
            'sync_health' => $this->getSyncHealth($userId),
        ];
    }

    /**
     * Returns the sortable, filterable Period Delta Leaderboard for a user.
     *
     * Supported $options keys:
     *   - age: 'all'|'30'|'60'|'90' (int or string)
     *   - q: keyword search matched against description and slug
     *   - sort: period_views|period_downloads|download_rate|daily_velocity|
     *           lifetime_views|lifetime_downloads|likes_total|uploaded_at
     *   - dir: 'asc'|'desc'
     *   - limit: ?int (optional pagination limit)
     *   - offset: int (optional pagination offset)
     *
     * @param array<string, mixed> $options
     * @return array<int, array{
     *   photo_id: string,
     *   slug: string,
     *   description: ?string,
     *   thumb_url: string,
     *   unsplash_url: string,
     *   uploaded_at: string,
     *   age_days: int,
     *   active_days: int,
     *   tracked_days: int,
     *   period_views: int,
     *   period_downloads: int,
     *   download_rate: float,
     *   daily_velocity: float,
     *   lifetime_views: int,
     *   lifetime_downloads: int,
     *   likes_total: int
     * }>
     */
    public function getPeriodLeaderboard(
        int $userId,
        string $startDate,
        string $endDate,
        array $options = []
    ): array {
        $range = $this->normalizeDateRange($startDate, $endDate);
        $todayStr = $this->todayUtcDate()->format('Y-m-d');

        $sortKey = is_string($options['sort'] ?? null) ? strtolower(trim($options['sort'])) : 'period_views';
        $orderExpr = self::LEADERBOARD_SORT_MAP[$sortKey] ?? self::LEADERBOARD_SORT_MAP['period_views'];

        $dirRaw = is_string($options['dir'] ?? null) ? strtolower(trim($options['dir'])) : 'desc';
        $orderDir = $dirRaw === 'asc' ? 'ASC' : 'DESC';

        $ageFilter = $this->parseAgeFilter($options['age'] ?? 'all');
        $minDataDays = isset($options['min_data_days']) && is_numeric($options['min_data_days']) && (int) $options['min_data_days'] > 0
            ? (int) $options['min_data_days']
            : null;
        $query = is_string($options['q'] ?? null) ? trim($options['q']) : '';
        $tagFilter = is_string($options['tag'] ?? null) ? mb_strtolower(trim($options['tag'])) : '';
        $topicFilter = is_string($options['topic'] ?? null) ? mb_strtolower(trim($options['topic'])) : '';

        $limit = isset($options['limit']) && is_numeric($options['limit'])
            ? max(1, min(1000, (int) $options['limit']))
            : null;
        $offset = isset($options['offset']) && is_numeric($options['offset'])
            ? max(0, (int) $options['offset'])
            : 0;

        $whereClauses = ['p.user_id = :uid_photos', 'p.is_active = 1'];
        $params = [
            'today_age' => $todayStr,
            'uid_period' => $userId,
            'start_period' => $range['start'],
            'end_period' => $range['end'],
            'uid_span' => $userId,
            'uid_latest_max' => $userId,
            'uid_latest_row' => $userId,
            'uid_coll_max' => $userId,
            'uid_coll_row' => $userId,
            'uid_photos' => $userId,
        ];

        if ($ageFilter !== null) {
            $whereClauses[] = 'DATEDIFF(:today_age_filter, DATE(p.uploaded_at)) <= :max_age_days';
            $params['today_age_filter'] = $todayStr;
            $params['max_age_days'] = $ageFilter;
        }

        if ($minDataDays !== null) {
            $whereClauses[] = 'GREATEST(0, DATEDIFF(:today_min_age, DATE(p.uploaded_at))) >= :min_age_days';
            $whereClauses[] = 'COALESCE(span.total_data_days, 0) >= :min_span_days';
            $params['today_min_age'] = $todayStr;
            $params['min_age_days'] = $minDataDays;
            $params['min_span_days'] = $minDataDays;
        }

        if ($tagFilter !== '') {
            $whereClauses[] = "EXISTS (
                SELECT 1 FROM photo_tags pt_tag
                WHERE pt_tag.user_id = p.user_id
                  AND pt_tag.photo_id = p.photo_id
                  AND pt_tag.tag_type = 'tag'
                  AND pt_tag.tag_slug = :filter_tag_slug
            )";
            $params['filter_tag_slug'] = $tagFilter;
        }

        if ($topicFilter !== '') {
            $whereClauses[] = "EXISTS (
                SELECT 1 FROM photo_tags pt_topic
                WHERE pt_topic.user_id = p.user_id
                  AND pt_topic.photo_id = p.photo_id
                  AND pt_topic.tag_type = 'topic'
                  AND pt_topic.tag_slug = :filter_topic_slug
            )";
            $params['filter_topic_slug'] = $topicFilter;
        }

        if ($query !== '') {
            $likePattern = '%' . $this->escapeLikePattern($query) . '%';
            $whereClauses[] = "(
                COALESCE(p.description, '') LIKE :search_desc ESCAPE '!'
                OR p.slug LIKE :search_slug ESCAPE '!'
                OR EXISTS (
                    SELECT 1 FROM photo_tags pt_q
                    WHERE pt_q.user_id = p.user_id
                      AND pt_q.photo_id = p.photo_id
                      AND pt_q.tag_title LIKE :search_tag ESCAPE '!'
                )
            )";
            $params['search_desc'] = $likePattern;
            $params['search_slug'] = $likePattern;
            $params['search_tag'] = $likePattern;
        }

        $activeDaysExpr = 'CASE
            WHEN ps.first_in_period IS NULL OR DATE(p.uploaded_at) > ps.last_in_period THEN 0
            ELSE GREATEST(0, DATEDIFF(ps.last_in_period, GREATEST(ps.first_in_period, DATE(p.uploaded_at))) + 1)
        END';

        $sql = 'SELECT
                p.photo_id,
                p.slug,
                p.description,
                p.thumb_url,
                p.unsplash_url,
                p.uploaded_at,
                GREATEST(0, DATEDIFF(:today_age, DATE(p.uploaded_at))) AS age_days,
                ' . $activeDaysExpr . ' AS active_days,
                COALESCE(ps.tracked_days, 0) AS tracked_days,
                COALESCE(ps.period_views, 0) AS period_views,
                COALESCE(ps.period_downloads, 0) AS period_downloads,
                COALESCE(ps.period_collections, 0) AS period_collections,
                CASE
                    WHEN COALESCE(ps.period_views, 0) > 0
                        THEN (COALESCE(ps.period_downloads, 0) * 100.0) / COALESCE(ps.period_views, 0)
                    ELSE 0.0
                END AS download_rate,
                CASE
                    WHEN (' . $activeDaysExpr . ') > 0
                        THEN COALESCE(ps.period_views, 0) / (' . $activeDaysExpr . ')
                    ELSE 0.0
                END AS daily_velocity,
                COALESCE(lt.views_total, 0) AS lifetime_views,
                COALESCE(lt.downloads_total, 0) AS lifetime_downloads,
                COALESCE(lt.likes_total, 0) AS likes_total,
                lc.collections_total AS collections_total
            FROM photos p
            LEFT JOIN (
                SELECT
                    photo_id,
                    SUM(views_delta) AS period_views,
                    SUM(downloads_delta) AS period_downloads,
                    SUM(collections_delta) AS period_collections,
                    COUNT(*) AS tracked_days,
                    MIN(stat_date) AS first_in_period,
                    MAX(stat_date) AS last_in_period
                FROM photo_stats_daily
                WHERE user_id = :uid_period
                  AND stat_date BETWEEN :start_period AND :end_period
                GROUP BY photo_id
            ) ps ON ps.photo_id = p.photo_id
            LEFT JOIN (
                SELECT
                    photo_id,
                    DATEDIFF(MAX(stat_date), MIN(stat_date)) + 1 AS total_data_days
                FROM photo_stats_daily
                WHERE user_id = :uid_span
                GROUP BY photo_id
            ) span ON span.photo_id = p.photo_id
            LEFT JOIN (
                SELECT
                    s1.photo_id,
                    s1.views_total,
                    s1.downloads_total,
                    s1.likes_total
                FROM photo_stats_daily s1
                INNER JOIN (
                    SELECT photo_id, MAX(stat_date) AS max_stat_date
                    FROM photo_stats_daily
                    WHERE user_id = :uid_latest_max
                    GROUP BY photo_id
                ) latest
                    ON latest.photo_id = s1.photo_id
                   AND latest.max_stat_date = s1.stat_date
                WHERE s1.user_id = :uid_latest_row
            ) lt ON lt.photo_id = p.photo_id
            LEFT JOIN (
                SELECT
                    s1.photo_id,
                    s1.collections_total
                FROM photo_stats_daily s1
                INNER JOIN (
                    SELECT photo_id, MAX(stat_date) AS max_coll_date
                    FROM photo_stats_daily
                    WHERE user_id = :uid_coll_max
                      AND collections_total IS NOT NULL
                    GROUP BY photo_id
                ) latest_c
                    ON latest_c.photo_id = s1.photo_id
                   AND latest_c.max_coll_date = s1.stat_date
                WHERE s1.user_id = :uid_coll_row
            ) lc ON lc.photo_id = p.photo_id
            WHERE ' . implode(' AND ', $whereClauses) . '
            ORDER BY ' . $orderExpr . ' ' . $orderDir . ', p.uploaded_at DESC, p.photo_id ASC';

        if ($limit !== null) {
            $sql .= ' LIMIT :limit_rows OFFSET :offset_rows';
        }

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if ($limit !== null) {
            $stmt->bindValue(':limit_rows', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset_rows', $offset, PDO::PARAM_INT);
        }

        $stmt->execute();
        $rows = $stmt->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $periodViews = (int) $row['period_views'];
            $periodDownloads = (int) $row['period_downloads'];
            $activeDays = (int) $row['active_days'];

            $result[] = [
                'photo_id' => (string) $row['photo_id'],
                'slug' => (string) $row['slug'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'thumb_url' => (string) $row['thumb_url'],
                'unsplash_url' => (string) $row['unsplash_url'],
                'uploaded_at' => (string) $row['uploaded_at'],
                'age_days' => (int) $row['age_days'],
                'active_days' => $activeDays,
                'tracked_days' => (int) $row['tracked_days'],
                'period_views' => $periodViews,
                'period_downloads' => $periodDownloads,
                'period_collections' => (int) $row['period_collections'],
                'download_rate' => $this->computeRatePct($periodDownloads, $periodViews),
                'daily_velocity' => $activeDays > 0 ? round($periodViews / $activeDays, 2) : 0.0,
                'lifetime_views' => (int) $row['lifetime_views'],
                'lifetime_downloads' => (int) $row['lifetime_downloads'],
                'likes_total' => (int) $row['likes_total'],
                'collections_total' => $row['collections_total'] !== null ? (int) $row['collections_total'] : null,
            ];
        }

        return $result;
    }

    /**
     * Returns the New Releases Spotlight cohort dataset:
     *   - Recent photos uploaded within $windowDays (30, 60, or 90)
     *   - Day-7, Day-14, and Day-30 cumulative milestones (plus current views/downloads)
     *   - Portfolio historical Day-7, Day-14, and Day-30 median benchmarks
     *   - Automatic performance status classification relative to portfolio median
     *     at each photo's current age (or $milestoneDay when older than the milestone)
     *
     * @return array{
     *   window_days: int,
     *   milestone_day: int,
     *   tracking_days: int,
     *   is_baseline_building: bool,
     *   min_benchmark_samples: int,
     *   medians: array<int, array{views: ?float, downloads: ?float, sample_size: int}>,
     *   photos: array<int, array<string, mixed>>
     * }
     */
    public function getNewPhotoCohorts(
        int $userId,
        int $windowDays = 30,
        int $milestoneDay = 30
    ): array {
        $windowDays = in_array($windowDays, self::ALLOWED_COHORT_WINDOWS, true) ? $windowDays : 30;
        $milestoneDay = in_array($milestoneDay, self::ALLOWED_MILESTONES, true) ? $milestoneDay : 30;

        $todayStr = $this->todayUtcDate()->format('Y-m-d');
        $trackingDays = $this->getTrackingDaysCount($userId);
        $isGlobalBaselineBuilding = $trackingDays < self::BASELINE_MIN_TRACKING_DAYS;

        $cohortContext = $this->buildUserCohortContext($userId, $todayStr);
        $dayMedians = $cohortContext['day_medians'];

        $milestoneMedians = [];
        foreach (self::ALLOWED_MILESTONES as $m) {
            $entry = $dayMedians[$m] ?? ['views' => null, 'downloads' => null, 'sample_size' => 0];
            $hasMatureBaseline = !$isGlobalBaselineBuilding && $entry['sample_size'] >= self::BASELINE_MIN_SAMPLES;
            $milestoneMedians[$m] = [
                'views' => $hasMatureBaseline ? $entry['views'] : null,
                'downloads' => $hasMatureBaseline ? $entry['downloads'] : null,
                'sample_size' => $entry['sample_size'],
            ];
        }

        $recentStmt = $this->pdo->prepare(
            'SELECT
                p.photo_id,
                p.slug,
                p.description,
                p.thumb_url,
                p.unsplash_url,
                p.uploaded_at,
                GREATEST(0, DATEDIFF(:today_age, DATE(p.uploaded_at))) AS age_days,
                COALESCE(lt.views_total, 0) AS current_views,
                COALESCE(lt.downloads_total, 0) AS current_downloads,
                COALESCE(lt.likes_total, 0) AS likes_total
             FROM photos p
             LEFT JOIN (
                SELECT s1.photo_id, s1.views_total, s1.downloads_total, s1.likes_total
                FROM photo_stats_daily s1
                INNER JOIN (
                    SELECT photo_id, MAX(stat_date) AS max_stat_date
                    FROM photo_stats_daily
                    WHERE user_id = :uid_latest_max
                    GROUP BY photo_id
                ) latest
                    ON latest.photo_id = s1.photo_id
                   AND latest.max_stat_date = s1.stat_date
                WHERE s1.user_id = :uid_latest_row
             ) lt ON lt.photo_id = p.photo_id
             WHERE p.user_id = :uid_photos
               AND p.is_active = 1
               AND DATEDIFF(:today_filter, DATE(p.uploaded_at)) <= :window_days
             ORDER BY p.uploaded_at DESC, p.photo_id ASC'
        );
        $recentStmt->bindValue(':today_age', $todayStr, PDO::PARAM_STR);
        $recentStmt->bindValue(':uid_latest_max', $userId, PDO::PARAM_INT);
        $recentStmt->bindValue(':uid_latest_row', $userId, PDO::PARAM_INT);
        $recentStmt->bindValue(':uid_photos', $userId, PDO::PARAM_INT);
        $recentStmt->bindValue(':today_filter', $todayStr, PDO::PARAM_STR);
        $recentStmt->bindValue(':window_days', $windowDays, PDO::PARAM_INT);
        $recentStmt->execute();
        $recentRows = $recentStmt->fetchAll();

        $photos = [];
        foreach ($recentRows as $row) {
            $photoId = (string) $row['photo_id'];
            $ageDays = (int) $row['age_days'];
            $currentViews = (int) $row['current_views'];
            $currentDownloads = (int) $row['current_downloads'];

            $photoCurves = $cohortContext['photo_curves'][$photoId] ?? null;

            $milestones = [];
            foreach (self::ALLOWED_MILESTONES as $m) {
                $reached = $ageDays >= $m;
                if ($reached && $photoCurves !== null && array_key_exists($m, $photoCurves['views'])) {
                    $mViews = $photoCurves['views'][$m];
                    $mDownloads = $photoCurves['downloads'][$m];
                } elseif (!$reached) {
                    // Younger than milestone: expose current cumulative stats with reached = false
                    $mViews = $currentViews;
                    $mDownloads = $currentDownloads;
                } else {
                    $mViews = null;
                    $mDownloads = null;
                }

                $milestones[$m] = [
                    'views' => $mViews,
                    'downloads' => $mDownloads,
                    'reached' => $reached,
                    'effective_day' => $reached ? $m : $ageDays,
                ];
            }

            // Benchmark at current age up to the selected milestone (capped at Day 30).
            $benchmarkDay = min($ageDays, $milestoneDay, self::MAX_COHORT_CURVE_DAYS);
            $photoBenchmarkViews = $benchmarkDay === $ageDays
                ? $currentViews
                : ($photoCurves['views'][$benchmarkDay] ?? null);

            $benchmarkInfo = $dayMedians[$benchmarkDay] ?? ['views' => null, 'downloads' => null, 'sample_size' => 0];
            $classification = $this->classifyCohortPerformance(
                $photoBenchmarkViews,
                $benchmarkInfo['views'],
                $benchmarkInfo['sample_size'],
                $isGlobalBaselineBuilding
            );

            $photos[] = [
                'photo_id' => $photoId,
                'slug' => (string) $row['slug'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'thumb_url' => (string) $row['thumb_url'],
                'unsplash_url' => (string) $row['unsplash_url'],
                'uploaded_at' => (string) $row['uploaded_at'],
                'age_days' => $ageDays,
                'current_views' => $currentViews,
                'current_downloads' => $currentDownloads,
                'likes_total' => (int) $row['likes_total'],
                'milestones' => $milestones,
                'benchmark_day' => $benchmarkDay,
                'benchmark_median_views' => $classification['median_views'],
                'benchmark_sample_size' => $benchmarkInfo['sample_size'],
                'photo_benchmark_views' => $photoBenchmarkViews,
                'pct_of_median' => $classification['pct_of_median'],
                'status' => $classification['status'],
                'status_label' => $classification['status_label'],
            ];
        }

        return [
            'window_days' => $windowDays,
            'milestone_day' => $milestoneDay,
            'tracking_days' => $trackingDays,
            'is_baseline_building' => $isGlobalBaselineBuilding,
            'min_benchmark_samples' => self::BASELINE_MIN_SAMPLES,
            'medians' => $milestoneMedians,
            'photos' => $photos,
        ];
    }

    /**
     * Returns Day-1..Day-30 cumulative views/downloads launch curve for a single
     * photo vs. the user's historical portfolio median.
     *
     * Returns null if $photoId does not belong to $userId (tenant isolation).
     *
     * @return array{
     *   photo: array{photo_id: string, slug: string, description: ?string, uploaded_at: string, age_days: int},
     *   tracking_days: int,
     *   is_baseline_building: bool,
     *   days: array<int, int>,
     *   photo_views: array<int, ?int>,
     *   photo_downloads: array<int, ?int>,
     *   median_views: array<int, ?float>,
     *   median_downloads: array<int, ?float>,
     *   median_sample_sizes: array<int, int>
     * }|null
     */
    public function getCohortLaunchCurve(int $userId, string $photoId): ?array
    {
        $todayStr = $this->todayUtcDate()->format('Y-m-d');

        $photoStmt = $this->pdo->prepare(
            'SELECT
                photo_id,
                slug,
                description,
                uploaded_at,
                GREATEST(0, DATEDIFF(:today_age, DATE(uploaded_at))) AS age_days
             FROM photos
             WHERE user_id = :user_id AND photo_id = :photo_id
             LIMIT 1'
        );
        $photoStmt->execute([
            'today_age' => $todayStr,
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
        $photo = $photoStmt->fetch();

        if ($photo === false) {
            return null;
        }

        $trackingDays = $this->getTrackingDaysCount($userId);
        $isBaselineBuilding = $trackingDays < self::BASELINE_MIN_TRACKING_DAYS;
        $cohortContext = $this->buildUserCohortContext($userId, $todayStr);

        $photoCurve = $cohortContext['photo_curves'][$photoId] ?? null;
        $dayMedians = $cohortContext['day_medians'];

        $days = [];
        $photoViews = [];
        $photoDownloads = [];
        $medianViews = [];
        $medianDownloads = [];
        $sampleSizes = [];

        for ($day = 1; $day <= self::MAX_COHORT_CURVE_DAYS; $day++) {
            $days[] = $day;
            $photoViews[] = $photoCurve['views'][$day] ?? null;
            $photoDownloads[] = $photoCurve['downloads'][$day] ?? null;

            $mEntry = $dayMedians[$day] ?? ['views' => null, 'downloads' => null, 'sample_size' => 0];
            $mature = !$isBaselineBuilding && $mEntry['sample_size'] >= self::BASELINE_MIN_SAMPLES;

            $medianViews[] = $mature ? $mEntry['views'] : null;
            $medianDownloads[] = $mature ? $mEntry['downloads'] : null;
            $sampleSizes[] = $mEntry['sample_size'];
        }

        return [
            'photo' => [
                'photo_id' => (string) $photo['photo_id'],
                'slug' => (string) $photo['slug'],
                'description' => $photo['description'] !== null ? (string) $photo['description'] : null,
                'uploaded_at' => (string) $photo['uploaded_at'],
                'age_days' => (int) $photo['age_days'],
            ],
            'tracking_days' => $trackingDays,
            'is_baseline_building' => $isBaselineBuilding,
            'days' => $days,
            'photo_views' => $photoViews,
            'photo_downloads' => $photoDownloads,
            'median_views' => $medianViews,
            'median_downloads' => $medianDownloads,
            'median_sample_sizes' => $sampleSizes,
        ];
    }

    /**
     * Returns single-photo metadata, period vs. lifetime summary metrics, and
     * Chart.js-ready daily time-series arrays for 30, 90, or all days.
     *
     * Returns null if $photoId does not belong to $userId (strict tenant isolation).
     *
     * @return array{
     *   photo: array{
     *     photo_id: string,
     *     slug: string,
     *     description: ?string,
     *     thumb_url: string,
     *     unsplash_url: string,
     *     uploaded_at: string,
     *     first_seen_at: string,
     *     age_days: int,
     *     is_active: bool
     *   },
     *   window: string,
     *   summary: array{
     *     period_views: int,
     *     period_downloads: int,
     *     period_download_rate: float,
     *     daily_velocity: float,
     *     active_days: int,
     *     lifetime_views: int,
     *     lifetime_downloads: int,
     *     lifetime_likes: int,
     *     lifetime_download_rate: float
     *   },
     *   dates: array<int, string>,
     *   views_delta: array<int, int>,
     *   downloads_delta: array<int, int>,
     *   views_total: array<int, int>,
     *   downloads_total: array<int, int>,
     *   likes_total: array<int, int>
     * }|null
     */
    public function getPhotoDailyTrend(int $userId, string $photoId, string $days = '30'): ?array
    {
        $window = strtolower(trim($days));
        if (!array_key_exists($window, self::ALLOWED_TREND_WINDOWS)) {
            $window = '30';
        }
        $windowDays = self::ALLOWED_TREND_WINDOWS[$window];

        $todayDate = $this->todayUtcDate();
        $todayStr = $todayDate->format('Y-m-d');

        $photoStmt = $this->pdo->prepare(
            'SELECT
                photo_id,
                slug,
                description,
                thumb_url,
                unsplash_url,
                uploaded_at,
                first_seen_at,
                is_active,
                GREATEST(0, DATEDIFF(:today_age, DATE(uploaded_at))) AS age_days
             FROM photos
             WHERE user_id = :user_id AND photo_id = :photo_id
             LIMIT 1'
        );
        $photoStmt->execute([
            'today_age' => $todayStr,
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
        $photo = $photoStmt->fetch();

        if ($photo === false) {
            return null;
        }

        $latestStmt = $this->pdo->prepare(
            'SELECT views_total, downloads_total, likes_total
             FROM photo_stats_daily
             WHERE user_id = :user_id AND photo_id = :photo_id
             ORDER BY stat_date DESC
             LIMIT 1'
        );
        $latestStmt->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
        $latest = $latestStmt->fetch() ?: [
            'views_total' => 0,
            'downloads_total' => 0,
            'likes_total' => 0,
        ];

        $latestCollStmt = $this->pdo->prepare(
            'SELECT collections_total
             FROM photo_stats_daily
             WHERE user_id = :user_id
               AND photo_id = :photo_id
               AND collections_total IS NOT NULL
             ORDER BY stat_date DESC
             LIMIT 1'
        );
        $latestCollStmt->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
        $latestCollRow = $latestCollStmt->fetch();
        $lifetimeCollections = ($latestCollRow !== false && $latestCollRow['collections_total'] !== null)
            ? (int) $latestCollRow['collections_total']
            : null;

        $spanStmt = $this->pdo->prepare(
            'SELECT MIN(stat_date) AS first_stat_date, MAX(stat_date) AS last_stat_date
             FROM photo_stats_daily
             WHERE user_id = :user_id AND photo_id = :photo_id'
        );
        $spanStmt->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
        $spanRow = $spanStmt->fetch();
        $firstStatDate = ($spanRow !== false && $spanRow['first_stat_date'] !== null)
            ? (string) $spanRow['first_stat_date']
            : null;
        $lastStatDate = ($spanRow !== false && $spanRow['last_stat_date'] !== null)
            ? (string) $spanRow['last_stat_date']
            : null;

        $dataDays = 0;
        if ($firstStatDate !== null && $lastStatDate !== null) {
            $firstDt = $this->parseDateOrNull($firstStatDate);
            $lastDt = $this->parseDateOrNull($lastStatDate);
            if ($firstDt !== null && $lastDt !== null && $lastDt >= $firstDt) {
                $dataDays = (int) $firstDt->diff($lastDt)->days + 1;
            }
        }

        $sql = 'SELECT stat_date, views_delta, downloads_delta, collections_delta, views_total, downloads_total, likes_total, collections_total
                FROM photo_stats_daily
                WHERE user_id = :user_id AND photo_id = :photo_id';
        $params = [
            'user_id' => $userId,
            'photo_id' => $photoId,
        ];

        $startDate = null;
        if ($windowDays !== null) {
            $startDate = $todayDate->modify(sprintf('-%d days', $windowDays - 1));
            $sql .= ' AND stat_date >= :start_date';
            $params['start_date'] = $startDate->format('Y-m-d');
        }
        $sql .= ' ORDER BY stat_date ASC';

        $seriesStmt = $this->pdo->prepare($sql);
        $seriesStmt->execute($params);
        $rows = $seriesStmt->fetchAll();

        $dates = [];
        $viewsDelta = [];
        $downloadsDelta = [];
        $collectionsDelta = [];
        $viewsTotal = [];
        $downloadsTotal = [];
        $likesTotal = [];
        $collectionsTotal = [];
        $periodViews = 0;
        $periodDownloads = 0;
        $periodCollections = 0;

        foreach ($rows as $row) {
            $vDelta = (int) $row['views_delta'];
            $dDelta = (int) $row['downloads_delta'];
            $cDelta = (int) $row['collections_delta'];

            $dates[] = (string) $row['stat_date'];
            $viewsDelta[] = $vDelta;
            $downloadsDelta[] = $dDelta;
            $collectionsDelta[] = $cDelta;
            $viewsTotal[] = (int) $row['views_total'];
            $downloadsTotal[] = (int) $row['downloads_total'];
            $likesTotal[] = (int) $row['likes_total'];
            $collectionsTotal[] = $row['collections_total'] !== null ? (int) $row['collections_total'] : null;

            $periodViews += $vDelta;
            $periodDownloads += $dDelta;
            $periodCollections += $cDelta;
        }

        $uploadedDate = $this->parseDateOrNull(substr((string) $photo['uploaded_at'], 0, 10)) ?? $todayDate;
        if ($dates !== []) {
            $firstInSeries = $this->parseDateOrNull($dates[0]) ?? $todayDate;
            $lastInSeries = $this->parseDateOrNull($dates[count($dates) - 1]) ?? $todayDate;
            $effectiveStart = $uploadedDate > $firstInSeries ? $uploadedDate : $firstInSeries;
            if ($startDate !== null && $startDate > $effectiveStart) {
                $effectiveStart = $startDate;
            }
            $activeDays = $effectiveStart > $lastInSeries
                ? 0
                : ((int) $effectiveStart->diff($lastInSeries)->days + 1);
        } else {
            $activeDays = 0;
        }

        $lifetimeViews = (int) $latest['views_total'];
        $lifetimeDownloads = (int) $latest['downloads_total'];
        $lifetimeLikes = (int) $latest['likes_total'];

        $tagStmt = $this->pdo->prepare(
            'SELECT tag_type, tag_slug, tag_title
             FROM photo_tags
             WHERE user_id = :user_id AND photo_id = :photo_id
             ORDER BY tag_type DESC, tag_title ASC'
        );
        $tagStmt->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
        $photoTopics = [];
        $photoTags = [];
        foreach ($tagStmt->fetchAll() as $tRow) {
            $item = [
                'slug' => (string) $tRow['tag_slug'],
                'title' => (string) $tRow['tag_title'],
            ];
            if ($tRow['tag_type'] === 'topic') {
                $photoTopics[] = $item;
            } else {
                $photoTags[] = $item;
            }
        }

        return [
            'photo' => [
                'photo_id' => (string) $photo['photo_id'],
                'slug' => (string) $photo['slug'],
                'description' => $photo['description'] !== null ? (string) $photo['description'] : null,
                'thumb_url' => (string) $photo['thumb_url'],
                'unsplash_url' => (string) $photo['unsplash_url'],
                'uploaded_at' => (string) $photo['uploaded_at'],
                'first_seen_at' => (string) $photo['first_seen_at'],
                'first_stat_date' => $firstStatDate,
                'data_days' => $dataDays,
                'age_days' => (int) $photo['age_days'],
                'is_active' => (int) $photo['is_active'] === 1,
                'topics' => $photoTopics,
                'tags' => $photoTags,
            ],
            'window' => $window,
            'summary' => [
                'period_views' => $periodViews,
                'period_downloads' => $periodDownloads,
                'period_collections' => $periodCollections,
                'period_download_rate' => $this->computeRatePct($periodDownloads, $periodViews),
                'daily_velocity' => $activeDays > 0 ? round($periodViews / $activeDays, 2) : 0.0,
                'active_days' => $activeDays,
                'lifetime_views' => $lifetimeViews,
                'lifetime_downloads' => $lifetimeDownloads,
                'lifetime_likes' => $lifetimeLikes,
                'lifetime_collections' => $lifetimeCollections,
                'lifetime_download_rate' => $this->computeRatePct($lifetimeDownloads, $lifetimeViews),
            ],
            'dates' => $dates,
            'views_delta' => $viewsDelta,
            'downloads_delta' => $downloadsDelta,
            'collections_delta' => $collectionsDelta,
            'views_total' => $viewsTotal,
            'downloads_total' => $downloadsTotal,
            'likes_total' => $likesTotal,
            'collections_total' => $collectionsTotal,
        ];
    }

    /**
     * Returns portfolio-wide daily time-series (views, downloads, cumulative totals),
     * lifetime portfolio KPIs, period summary, and top driving photos for the window.
     *
     * @return array{
     *   window: string,
     *   data_span: array{first_stat_date: ?string, last_stat_date: ?string, data_days: int},
     *   summary: array{
     *     total_photos: int,
     *     period_views: int,
     *     period_downloads: int,
     *     period_download_rate: float,
     *     daily_velocity: float,
     *     active_days: int,
     *     lifetime_views: int,
     *     lifetime_downloads: int,
     *     lifetime_likes: int,
     *     lifetime_download_rate: float
     *   },
     *   dates: array<int, string>,
     *   views_delta: array<int, int>,
     *   downloads_delta: array<int, int>,
     *   views_total: array<int, int>,
     *   downloads_total: array<int, int>,
     *   likes_total: array<int, int>,
     *   top_drivers: array<int, array<string, mixed>>
     * }
     */
    public function getPortfolioDailyTrend(
        int $userId,
        string $days = '30',
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $window = strtolower(trim($days));
        if (!array_key_exists($window, self::ALLOWED_TREND_WINDOWS)) {
            $window = '30';
        }
        $windowDays = self::ALLOWED_TREND_WINDOWS[$window];

        $todayDate = $this->todayUtcDate();
        $dataSpan = $this->getPortfolioDataSpan($userId);

        $customStart = $this->parseDateOrNull($startDate);
        $customEnd = $this->parseDateOrNull($endDate);
        if ($customStart !== null && $customEnd !== null && $customStart > $customEnd) {
            [$customStart, $customEnd] = [$customEnd, $customStart];
        }

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM photos WHERE user_id = :user_id AND is_active = 1'
        );
        $countStmt->execute(['user_id' => $userId]);
        $totalPhotos = (int) $countStmt->fetchColumn();

        $latestStmt = $this->pdo->prepare(
            'SELECT
                COALESCE(SUM(s1.views_total), 0) AS lifetime_views,
                COALESCE(SUM(s1.downloads_total), 0) AS lifetime_downloads,
                COALESCE(SUM(s1.likes_total), 0) AS lifetime_likes
             FROM photo_stats_daily s1
             INNER JOIN (
                SELECT photo_id, MAX(stat_date) AS max_stat_date
                FROM photo_stats_daily
                WHERE user_id = :uid_max
                GROUP BY photo_id
             ) latest
                ON latest.photo_id = s1.photo_id
               AND latest.max_stat_date = s1.stat_date
             INNER JOIN photos p
                ON p.user_id = s1.user_id
               AND p.photo_id = s1.photo_id
             WHERE s1.user_id = :uid_row
               AND p.is_active = 1'
        );
        $latestStmt->execute([
            'uid_max' => $userId,
            'uid_row' => $userId,
        ]);
        $latest = $latestStmt->fetch() ?: [
            'lifetime_views' => 0,
            'lifetime_downloads' => 0,
            'lifetime_likes' => 0,
        ];

        $sql = 'SELECT
                    s.stat_date,
                    COALESCE(SUM(s.views_delta), 0) AS views_delta,
                    COALESCE(SUM(s.downloads_delta), 0) AS downloads_delta,
                    COALESCE(SUM(s.views_total), 0) AS views_total,
                    COALESCE(SUM(s.downloads_total), 0) AS downloads_total,
                    COALESCE(SUM(s.likes_total), 0) AS likes_total
                FROM photo_stats_daily s
                INNER JOIN photos p
                    ON p.user_id = s.user_id
                   AND p.photo_id = s.photo_id
                WHERE s.user_id = :user_id
                  AND p.is_active = 1';
        $params = ['user_id' => $userId];

        $startDateStr = null;
        $endDateStr = null;
        if ($customStart !== null && $customEnd !== null) {
            $startDateStr = $customStart->format('Y-m-d');
            $endDateStr = $customEnd->format('Y-m-d');
            $sql .= ' AND s.stat_date BETWEEN :start_date AND :end_date';
            $params['start_date'] = $startDateStr;
            $params['end_date'] = $endDateStr;
        } elseif ($windowDays !== null) {
            $startDateObj = $todayDate->modify(sprintf('-%d days', $windowDays - 1));
            $startDateStr = $startDateObj->format('Y-m-d');
            $sql .= ' AND s.stat_date >= :start_date';
            $params['start_date'] = $startDateStr;
        }
        $sql .= ' GROUP BY s.stat_date ORDER BY s.stat_date ASC';

        $seriesStmt = $this->pdo->prepare($sql);
        $seriesStmt->execute($params);
        $rows = $seriesStmt->fetchAll();

        $dates = [];
        $viewsDelta = [];
        $downloadsDelta = [];
        $viewsTotal = [];
        $downloadsTotal = [];
        $likesTotal = [];
        $periodViews = 0;
        $periodDownloads = 0;

        foreach ($rows as $row) {
            $vDelta = (int) $row['views_delta'];
            $dDelta = (int) $row['downloads_delta'];

            $dates[] = (string) $row['stat_date'];
            $viewsDelta[] = $vDelta;
            $downloadsDelta[] = $dDelta;
            $viewsTotal[] = (int) $row['views_total'];
            $downloadsTotal[] = (int) $row['downloads_total'];
            $likesTotal[] = (int) $row['likes_total'];

            $periodViews += $vDelta;
            $periodDownloads += $dDelta;
        }

        $activeDays = count($dates);
        $lifetimeViews = (int) $latest['lifetime_views'];
        $lifetimeDownloads = (int) $latest['lifetime_downloads'];
        $lifetimeLikes = (int) $latest['lifetime_likes'];

        $rangeComparison = null;
        if ($activeDays > 0) {
            $lastIdx = $activeDays - 1;
            $startViewsTotal = $viewsTotal[0];
            $endViewsTotal = $viewsTotal[$lastIdx];
            $startDownloadsTotal = $downloadsTotal[0];
            $endDownloadsTotal = $downloadsTotal[$lastIdx];
            $startLikesTotal = $likesTotal[0];
            $endLikesTotal = $likesTotal[$lastIdx];

            $rangeComparison = [
                'start_date' => $dates[0],
                'end_date' => $dates[$lastIdx],
                'start_views_total' => $startViewsTotal,
                'end_views_total' => $endViewsTotal,
                'views_gained' => $endViewsTotal - $startViewsTotal,
                'views_growth_pct' => $this->computePercentChange($endViewsTotal, $startViewsTotal),
                'start_downloads_total' => $startDownloadsTotal,
                'end_downloads_total' => $endDownloadsTotal,
                'downloads_gained' => $endDownloadsTotal - $startDownloadsTotal,
                'downloads_growth_pct' => $this->computePercentChange($endDownloadsTotal, $startDownloadsTotal),
                'start_likes_total' => $startLikesTotal,
                'end_likes_total' => $endLikesTotal,
                'likes_gained' => $endLikesTotal - $startLikesTotal,
                'likes_growth_pct' => $this->computePercentChange($endLikesTotal, $startLikesTotal),
            ];
        }

        $driverSql = 'SELECT
                p.photo_id,
                p.slug,
                p.description,
                p.thumb_url,
                COALESCE(SUM(s.views_delta), 0) AS period_views,
                COALESCE(SUM(s.downloads_delta), 0) AS period_downloads
            FROM photos p
            INNER JOIN photo_stats_daily s
                ON s.user_id = p.user_id
               AND s.photo_id = p.photo_id
            WHERE p.user_id = :user_id
              AND p.is_active = 1';
        $driverParams = ['user_id' => $userId];
        if ($startDateStr !== null && $endDateStr !== null) {
            $driverSql .= ' AND s.stat_date BETWEEN :start_date AND :end_date';
            $driverParams['start_date'] = $startDateStr;
            $driverParams['end_date'] = $endDateStr;
        } elseif ($startDateStr !== null) {
            $driverSql .= ' AND s.stat_date >= :start_date';
            $driverParams['start_date'] = $startDateStr;
        }
        $driverSql .= ' GROUP BY p.photo_id, p.slug, p.description, p.thumb_url, p.uploaded_at
                        ORDER BY period_views DESC, p.uploaded_at DESC
                        LIMIT 5';

        $driverStmt = $this->pdo->prepare($driverSql);
        $driverStmt->execute($driverParams);
        $topDrivers = [];
        foreach ($driverStmt->fetchAll() as $dRow) {
            $dViews = (int) $dRow['period_views'];
            $dDownloads = (int) $dRow['period_downloads'];
            $topDrivers[] = [
                'photo_id' => (string) $dRow['photo_id'],
                'slug' => (string) $dRow['slug'],
                'description' => $dRow['description'] !== null ? (string) $dRow['description'] : null,
                'thumb_url' => (string) $dRow['thumb_url'],
                'period_views' => $dViews,
                'period_downloads' => $dDownloads,
                'download_rate' => $this->computeRatePct($dDownloads, $dViews),
                'share_pct' => $periodViews > 0 ? round(($dViews * 100.0) / $periodViews, 1) : 0.0,
            ];
        }

        return [
            'window' => $window,
            'data_span' => $dataSpan,
            'summary' => [
                'total_photos' => $totalPhotos,
                'period_views' => $periodViews,
                'period_downloads' => $periodDownloads,
                'period_download_rate' => $this->computeRatePct($periodDownloads, $periodViews),
                'daily_velocity' => $activeDays > 0 ? round($periodViews / $activeDays, 2) : 0.0,
                'active_days' => $activeDays,
                'lifetime_views' => $lifetimeViews,
                'lifetime_downloads' => $lifetimeDownloads,
                'lifetime_likes' => $lifetimeLikes,
                'lifetime_download_rate' => $this->computeRatePct($lifetimeDownloads, $lifetimeViews),
            ],
            'dates' => $dates,
            'views_delta' => $viewsDelta,
            'downloads_delta' => $downloadsDelta,
            'views_total' => $viewsTotal,
            'downloads_total' => $downloadsTotal,
            'likes_total' => $likesTotal,
            'range_comparison' => $rangeComparison,
            'top_drivers' => $topDrivers,
        ];
    }

    /**
     * Aggregates portfolio performance across photo tags or editorial topics
     * for [startDate, endDate].
     *
     * @param array{
     *   type?: string,
     *   sort?: string,
     *   dir?: string,
     *   q?: string,
     *   min_photos?: int,
     *   limit?: int
     * } $options
     * @return array<int, array{
     *   tag_slug: string,
     *   tag_title: string,
     *   tag_type: string,
     *   photos_count: int,
     *   period_views: int,
     *   period_downloads: int,
     *   download_rate: float,
     *   avg_views_per_photo: float,
     *   period_collections: int
     * }>
     */
    public function getTagTopicRollup(
        int $userId,
        string $startDate,
        string $endDate,
        array $options = []
    ): array {
        $range = $this->normalizeDateRange($startDate, $endDate);
        $typeRaw = is_string($options['type'] ?? null) ? strtolower(trim($options['type'])) : 'tag';
        $tagType = $typeRaw === 'topic' ? 'topic' : 'tag';

        $sortMap = [
            'period_views' => 'period_views',
            'period_downloads' => 'period_downloads',
            'download_rate' => 'download_rate',
            'avg_views_per_photo' => 'avg_views_per_photo',
            'photos_count' => 'photos_count',
            'period_collections' => 'period_collections',
            'tag_title' => 'tag_title',
        ];
        $sortKey = is_string($options['sort'] ?? null) ? strtolower(trim($options['sort'])) : 'period_views';
        $orderExpr = $sortMap[$sortKey] ?? 'period_views';
        $orderDir = (is_string($options['dir'] ?? null) && strtolower(trim($options['dir'])) === 'asc') ? 'ASC' : 'DESC';

        $query = is_string($options['q'] ?? null) ? trim($options['q']) : '';
        $minPhotos = isset($options['min_photos']) && is_numeric($options['min_photos'])
            ? max(1, (int) $options['min_photos'])
            : 1;
        $limit = isset($options['limit']) && is_numeric($options['limit'])
            ? max(1, min(500, (int) $options['limit']))
            : 200;

        $whereClauses = [
            'pt.user_id = :uid_tags',
            'pt.tag_type = :tag_type',
            'p.is_active = 1',
        ];
        $params = [
            'uid_period' => $userId,
            'start_period' => $range['start'],
            'end_period' => $range['end'],
            'uid_tags' => $userId,
            'tag_type' => $tagType,
        ];

        if ($query !== '') {
            $whereClauses[] = "pt.tag_title LIKE :search_title ESCAPE '!'";
            $params['search_title'] = '%' . $this->escapeLikePattern($query) . '%';
        }

        $sql = 'SELECT
                pt.tag_slug,
                MIN(pt.tag_title) AS tag_title,
                pt.tag_type,
                COUNT(DISTINCT pt.photo_id) AS photos_count,
                COALESCE(SUM(ps.period_views), 0) AS period_views,
                COALESCE(SUM(ps.period_downloads), 0) AS period_downloads,
                COALESCE(SUM(ps.period_collections), 0) AS period_collections,
                CASE
                    WHEN COALESCE(SUM(ps.period_views), 0) > 0
                        THEN (COALESCE(SUM(ps.period_downloads), 0) * 100.0) / COALESCE(SUM(ps.period_views), 0)
                    ELSE 0.0
                END AS download_rate,
                COALESCE(SUM(ps.period_views), 0) / GREATEST(1, COUNT(DISTINCT pt.photo_id)) AS avg_views_per_photo
            FROM photo_tags pt
            INNER JOIN photos p
                ON p.user_id = pt.user_id
               AND p.photo_id = pt.photo_id
            LEFT JOIN (
                SELECT
                    photo_id,
                    SUM(views_delta) AS period_views,
                    SUM(downloads_delta) AS period_downloads,
                    SUM(collections_delta) AS period_collections
                FROM photo_stats_daily
                WHERE user_id = :uid_period
                  AND stat_date BETWEEN :start_period AND :end_period
                GROUP BY photo_id
            ) ps ON ps.photo_id = pt.photo_id
            WHERE ' . implode(' AND ', $whereClauses) . '
            GROUP BY pt.tag_slug, pt.tag_type
            HAVING COUNT(DISTINCT pt.photo_id) >= :min_photos
            ORDER BY ' . $orderExpr . ' ' . $orderDir . ', tag_title ASC
            LIMIT :limit_rows';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':min_photos', $minPhotos, PDO::PARAM_INT);
        $stmt->bindValue(':limit_rows', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $views = (int) $row['period_views'];
            $downloads = (int) $row['period_downloads'];
            $photosCount = (int) $row['photos_count'];
            $result[] = [
                'tag_slug' => (string) $row['tag_slug'],
                'tag_title' => (string) $row['tag_title'],
                'tag_type' => (string) $row['tag_type'],
                'photos_count' => $photosCount,
                'period_views' => $views,
                'period_downloads' => $downloads,
                'download_rate' => $this->computeRatePct($downloads, $views),
                'avg_views_per_photo' => $photosCount > 0 ? round($views / $photosCount, 1) : 0.0,
                'period_collections' => (int) $row['period_collections'],
            ];
        }

        return $result;
    }

    /**
     * Returns Unsplash's featured editorial topics alongside how many active
     * photos the user has in each topic.
     *
     * @return array<int, array{
     *   topic_slug: string,
     *   title: string,
     *   description: ?string,
     *   total_photos: int,
     *   unsplash_url: ?string,
     *   fetched_at: string,
     *   user_photos_count: int
     * }>
     */
    public function getFeaturedTopicsWithCoverage(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                ft.topic_slug,
                ft.title,
                ft.description,
                ft.total_photos,
                ft.unsplash_url,
                ft.fetched_at,
                COALESCE(cov.user_photos_count, 0) AS user_photos_count
             FROM featured_topics ft
             LEFT JOIN (
                SELECT pt.tag_slug, COUNT(DISTINCT pt.photo_id) AS user_photos_count
                FROM photo_tags pt
                INNER JOIN photos p
                    ON p.user_id = pt.user_id
                   AND p.photo_id = pt.photo_id
                WHERE pt.user_id = :user_id
                  AND pt.tag_type = 'topic'
                  AND p.is_active = 1
                GROUP BY pt.tag_slug
             ) cov ON cov.tag_slug = ft.topic_slug
             ORDER BY ft.position ASC, ft.title ASC"
        );
        $stmt->execute(['user_id' => $userId]);

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[] = [
                'topic_slug' => (string) $row['topic_slug'],
                'title' => (string) $row['title'],
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'total_photos' => (int) $row['total_photos'],
                'unsplash_url' => $row['unsplash_url'] !== null ? (string) $row['unsplash_url'] : null,
                'fetched_at' => (string) $row['fetched_at'],
                'user_photos_count' => (int) $row['user_photos_count'],
            ];
        }

        return $result;
    }

    /**
     * Returns the user's recent sync audit log entries.
     *
     * @return array<int, array{
     *   id: int,
     *   ran_at: string,
     *   photos_synced: int,
     *   api_calls_made: int,
     *   rate_limit_remaining: ?int,
     *   status: string,
     *   error_message: ?string
     * }>
     */
    public function getSyncLogs(int $userId, int $limit = 30): array
    {
        $limit = max(1, min(200, $limit));

        $stmt = $this->pdo->prepare(
            'SELECT id, ran_at, photos_synced, api_calls_made, rate_limit_remaining, status, error_message
             FROM sync_logs
             WHERE user_id = :user_id
             ORDER BY ran_at DESC, id DESC
             LIMIT :limit_rows'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit_rows', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $logs = [];
        foreach ($stmt->fetchAll() as $row) {
            $logs[] = [
                'id' => (int) $row['id'],
                'ran_at' => (string) $row['ran_at'],
                'photos_synced' => (int) $row['photos_synced'],
                'api_calls_made' => (int) $row['api_calls_made'],
                'rate_limit_remaining' => $row['rate_limit_remaining'] !== null
                    ? (int) $row['rate_limit_remaining']
                    : null,
                'status' => (string) $row['status'],
                'error_message' => $row['error_message'] !== null ? (string) $row['error_message'] : null,
            ];
        }

        return $logs;
    }

    /**
     * Evaluates sync health for the top navigation indicator and warning banner.
     * Warns if the latest sync failed/partial or if no successful sync occurred
     * within the last 26 hours.
     *
     * @return array{
     *   status: string,
     *   is_healthy: bool,
     *   label: string,
     *   last_run_at: ?string,
     *   last_success_at: ?string,
     *   hours_since_last_success: ?float,
     *   rate_limit_remaining: ?int,
     *   error_message: ?string
     * }
     */
    public function getSyncHealth(int $userId): array
    {
        $latestStmt = $this->pdo->prepare(
            'SELECT ran_at, status, rate_limit_remaining, error_message
             FROM sync_logs
             WHERE user_id = :user_id
             ORDER BY ran_at DESC, id DESC
             LIMIT 1'
        );
        $latestStmt->execute(['user_id' => $userId]);
        $latest = $latestStmt->fetch();

        if ($latest === false) {
            return [
                'status' => 'never',
                'is_healthy' => false,
                'label' => 'Not synced yet',
                'last_run_at' => null,
                'last_success_at' => null,
                'hours_since_last_success' => null,
                'rate_limit_remaining' => null,
                'error_message' => null,
            ];
        }

        $successStmt = $this->pdo->prepare(
            "SELECT ran_at
             FROM sync_logs
             WHERE user_id = :user_id AND status = 'success'
             ORDER BY ran_at DESC, id DESC
             LIMIT 1"
        );
        $successStmt->execute(['user_id' => $userId]);
        $lastSuccessRow = $successStmt->fetch();

        $nowUtc = $this->nowUtc();
        $lastSuccessAt = $lastSuccessRow !== false ? (string) $lastSuccessRow['ran_at'] : null;
        $hoursSinceSuccess = null;

        if ($lastSuccessAt !== null) {
            $successDt = new DateTimeImmutable($lastSuccessAt, new DateTimeZone('UTC'));
            $diffSeconds = max(0, $nowUtc->getTimestamp() - $successDt->getTimestamp());
            $hoursSinceSuccess = round($diffSeconds / 3600, 1);
        }

        $latestStatus = (string) $latest['status'];
        $rateLimit = $latest['rate_limit_remaining'] !== null
            ? (int) $latest['rate_limit_remaining']
            : null;
        $errorMessage = $latest['error_message'] !== null ? (string) $latest['error_message'] : null;

        if ($latestStatus === 'error') {
            $status = 'error';
            $isHealthy = false;
            $label = 'Sync error';
        } elseif ($hoursSinceSuccess === null || $hoursSinceSuccess > self::SYNC_OVERDUE_HOURS) {
            $status = 'overdue';
            $isHealthy = false;
            $label = 'Sync overdue';
        } elseif ($latestStatus === 'partial') {
            $status = 'partial';
            $isHealthy = false;
            $label = 'Partial sync';
        } else {
            $status = 'healthy';
            $isHealthy = true;
            $label = 'Healthy';
        }

        return [
            'status' => $status,
            'is_healthy' => $isHealthy,
            'label' => $label,
            'last_run_at' => (string) $latest['ran_at'],
            'last_success_at' => $lastSuccessAt,
            'hours_since_last_success' => $hoursSinceSuccess,
            'rate_limit_remaining' => $rateLimit,
            'error_message' => $errorMessage,
        ];
    }

    /**
     * Aggregates total and new-release (uploaded <= 30 days relative to $endDate)
     * views and downloads across [startDate, endDate] for a single user.
     *
     * @return array{total_views: int, total_downloads: int, new_views: int, new_downloads: int}
     */
    private function fetchPeriodAggregates(int $userId, string $startDate, string $endDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                COALESCE(SUM(s.views_delta), 0) AS total_views,
                COALESCE(SUM(s.downloads_delta), 0) AS total_downloads,
                COALESCE(SUM(CASE WHEN DATEDIFF(:end_new_v, DATE(p.uploaded_at)) <= :new_age_v THEN s.views_delta ELSE 0 END), 0) AS new_views,
                COALESCE(SUM(CASE WHEN DATEDIFF(:end_new_d, DATE(p.uploaded_at)) <= :new_age_d THEN s.downloads_delta ELSE 0 END), 0) AS new_downloads
             FROM photo_stats_daily s
             INNER JOIN photos p
                ON p.user_id = s.user_id
               AND p.photo_id = s.photo_id
             WHERE s.user_id = :uid_stats
               AND p.user_id = :uid_photos
               AND p.is_active = 1
               AND s.stat_date BETWEEN :start_date AND :end_date'
        );
        $stmt->execute([
            'end_new_v' => $endDate,
            'new_age_v' => self::NEW_PHOTO_AGE_DAYS,
            'end_new_d' => $endDate,
            'new_age_d' => self::NEW_PHOTO_AGE_DAYS,
            'uid_stats' => $userId,
            'uid_photos' => $userId,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);
        $row = $stmt->fetch();

        if ($row === false) {
            return [
                'total_views' => 0,
                'total_downloads' => 0,
                'new_views' => 0,
                'new_downloads' => 0,
            ];
        }

        return [
            'total_views' => (int) $row['total_views'],
            'total_downloads' => (int) $row['total_downloads'],
            'new_views' => (int) $row['new_views'],
            'new_downloads' => (int) $row['new_downloads'],
        ];
    }

    /**
     * Builds per-photo Day-0..Day-30 cumulative curves and portfolio-wide medians
     * for all tracked photos belonging to $userId that have snapshot history in
     * their first 30 days after upload.
     *
     * @return array{
     *   photo_curves: array<string, array{views: array<int, int>, downloads: array<int, int>}>,
     *   day_medians: array<int, array{views: ?float, downloads: ?float, sample_size: int}>
     * }
     */
    private function buildUserCohortContext(int $userId, string $todayStr): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                s.photo_id,
                DATEDIFF(s.stat_date, DATE(p.uploaded_at)) AS day_n,
                GREATEST(0, DATEDIFF(:today_age, DATE(p.uploaded_at))) AS age_days,
                s.views_total,
                s.downloads_total
             FROM photo_stats_daily s
             INNER JOIN photos p
                ON p.user_id = s.user_id
               AND p.photo_id = s.photo_id
             WHERE s.user_id = :uid_stats
               AND p.user_id = :uid_photos
               AND DATEDIFF(s.stat_date, DATE(p.uploaded_at)) BETWEEN 0 AND :max_day
             ORDER BY s.photo_id ASC, day_n ASC'
        );
        $stmt->bindValue(':today_age', $todayStr, PDO::PARAM_STR);
        $stmt->bindValue(':uid_stats', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':uid_photos', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':max_day', self::MAX_COHORT_CURVE_DAYS, PDO::PARAM_INT);
        $stmt->execute();

        /** @var array<string, array{age_days: int, points: array<int, array{views: int, downloads: int}>}> $rawByPhoto */
        $rawByPhoto = [];
        foreach ($stmt->fetchAll() as $row) {
            $pid = (string) $row['photo_id'];
            $dayN = (int) $row['day_n'];
            if (!isset($rawByPhoto[$pid])) {
                $rawByPhoto[$pid] = [
                    'age_days' => (int) $row['age_days'],
                    'points' => [],
                ];
            }
            $rawByPhoto[$pid]['points'][$dayN] = [
                'views' => (int) $row['views_total'],
                'downloads' => (int) $row['downloads_total'],
            ];
        }

        $photoCurves = [];
        /** @var array<int, array<int, int>> $viewsByDay */
        $viewsByDay = [];
        /** @var array<int, array<int, int>> $downloadsByDay */
        $downloadsByDay = [];

        for ($d = 0; $d <= self::MAX_COHORT_CURVE_DAYS; $d++) {
            $viewsByDay[$d] = [];
            $downloadsByDay[$d] = [];
        }

        foreach ($rawByPhoto as $pid => $info) {
            $points = $info['points'];
            ksort($points);

            $maxReachableDay = min($info['age_days'], self::MAX_COHORT_CURVE_DAYS);
            $lastKnown = null;
            $curveViews = [];
            $curveDownloads = [];

            for ($d = 0; $d <= $maxReachableDay; $d++) {
                if (isset($points[$d])) {
                    $lastKnown = $points[$d];
                }
                if ($lastKnown !== null) {
                    $curveViews[$d] = $lastKnown['views'];
                    $curveDownloads[$d] = $lastKnown['downloads'];

                    $viewsByDay[$d][] = $lastKnown['views'];
                    $downloadsByDay[$d][] = $lastKnown['downloads'];
                }
            }

            $photoCurves[$pid] = [
                'views' => $curveViews,
                'downloads' => $curveDownloads,
            ];
        }

        $dayMedians = [];
        for ($d = 0; $d <= self::MAX_COHORT_CURVE_DAYS; $d++) {
            $sampleSize = count($viewsByDay[$d]);
            $dayMedians[$d] = [
                'views' => $this->computeMedian($viewsByDay[$d]),
                'downloads' => $this->computeMedian($downloadsByDay[$d]),
                'sample_size' => $sampleSize,
            ];
        }

        return [
            'photo_curves' => $photoCurves,
            'day_medians' => $dayMedians,
        ];
    }

    /**
     * Classifies a photo's views relative to the historical portfolio median:
     *   - Outperforming: > 125% of median
     *   - On Track: 75% to 125% of median
     *   - Slow Start: < 75% of median
     *   - Baseline Building: first 14 days of operation or insufficient cohort history
     *
     * @return array{
     *   status: string,
     *   status_label: string,
     *   pct_of_median: ?float,
     *   median_views: ?float
     * }
     */
    private function classifyCohortPerformance(
        ?int $photoViews,
        ?float $medianViews,
        int $sampleSize,
        bool $isGlobalBaselineBuilding
    ): array {
        if (
            $isGlobalBaselineBuilding
            || $sampleSize < self::BASELINE_MIN_SAMPLES
            || $photoViews === null
            || $medianViews === null
            || $medianViews <= 0.0
        ) {
            return [
                'status' => self::STATUS_BASELINE_BUILDING,
                'status_label' => 'Baseline Building',
                'pct_of_median' => null,
                'median_views' => (!$isGlobalBaselineBuilding && $sampleSize >= self::BASELINE_MIN_SAMPLES)
                    ? $medianViews
                    : null,
            ];
        }

        $ratio = $photoViews / $medianViews;
        $pct = round($ratio * 100, 1);

        if ($ratio > 1.25) {
            return [
                'status' => self::STATUS_OUTPERFORMING,
                'status_label' => 'Outperforming',
                'pct_of_median' => $pct,
                'median_views' => $medianViews,
            ];
        }

        if ($ratio >= 0.75) {
            return [
                'status' => self::STATUS_ON_TRACK,
                'status_label' => 'On Track',
                'pct_of_median' => $pct,
                'median_views' => $medianViews,
            ];
        }

        return [
            'status' => self::STATUS_SLOW_START,
            'status_label' => 'Slow Start',
            'pct_of_median' => $pct,
            'median_views' => $medianViews,
        ];
    }

    /**
     * Returns the number of distinct UTC dates with recorded snapshots for the user.
     */
    private function getTrackingDaysCount(int $userId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT stat_date) AS tracked_days
             FROM photo_stats_daily
             WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
        $row = $stmt->fetch();

        return $row !== false ? (int) $row['tracked_days'] : 0;
    }

    /**
     * Computes exact statistical median from an integer list.
     *
     * @param array<int, int> $values
     */
    private function computeMedian(array $values): ?float
    {
        $count = count($values);
        if ($count === 0) {
            return null;
        }

        sort($values, SORT_NUMERIC);
        $mid = intdiv($count, 2);

        if ($count % 2 === 1) {
            return round((float) $values[$mid], 1);
        }

        return round(($values[$mid - 1] + $values[$mid]) / 2.0, 1);
    }

    private function computeRatePct(int $numerator, int $denominator): float
    {
        if ($denominator <= 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 2);
    }

    private function computePercentChange(int|float $current, int|float $previous): ?float
    {
        if ((float) $previous === 0.0) {
            return (float) $current === 0.0 ? 0.0 : null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    private function parseAgeFilter(mixed $age): ?int
    {
        if ($age === null || $age === '' || strtolower((string) $age) === 'all') {
            return null;
        }

        $days = (int) $age;
        return in_array($days, self::ALLOWED_AGE_FILTERS, true) ? $days : null;
    }

    private function escapeLikePattern(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    private function parseDateOrNull(?string $date): ?DateTimeImmutable
    {
        if ($date === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            return null;
        }

        return $dt;
    }

    private function nowUtc(): DateTimeImmutable
    {
        return $this->fixedNowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function todayUtcDate(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->nowUtc()->format('Y-m-d'), new DateTimeZone('UTC'));
    }
}
