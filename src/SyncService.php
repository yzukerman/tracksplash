<?php

declare(strict_types=1);

namespace Tracksplash;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Synchronizes a user's Unsplash portfolio into photos, photo_stats_daily, and sync_logs.
 */
final class SyncService
{
    private const MIN_RATE_LIMIT_REMAINING = 5;

    private PDO $pdo;
    private UnsplashClient $client;

    public function __construct(PDO $pdo, UnsplashClient $client)
    {
        $this->pdo = $pdo;
        $this->client = $client;
    }

    /**
     * Runs an idempotent daily snapshot sync for a single user.
     *
     * @return array{
     *   status: string,
     *   photos_synced: int,
     *   api_calls_made: int,
     *   rate_limit_remaining: ?int,
     *   error_message: ?string
     * }
     */
    public function syncUser(int $userId, string $username, ?DateTimeImmutable $nowOverride = null): array
    {
        $utc = new DateTimeZone('UTC');
        $now = ($nowOverride ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);
        $statDate = $now->format('Y-m-d');
        $ranAt = $now->format('Y-m-d H:i:s');
        $firstTrackedDate = $this->getUserFirstTrackedDate($userId);

        $photosSynced = 0;
        $apiCallsMade = 0;
        $rateLimitRemaining = null;
        $status = 'success';
        $errorMessage = null;
        $page = 1;

        try {
            while (true) {
                $response = $this->client->fetchUserPhotosPage($username, $page);
                $apiCallsMade++;

                if ($response['rate_limit_remaining'] !== null) {
                    $rateLimitRemaining = $response['rate_limit_remaining'];
                }

                if (!$response['ok']) {
                    $status = $photosSynced > 0 ? 'partial' : 'error';
                    $errorMessage = $response['error'] ?? 'Unknown Unsplash API error.';
                    break;
                }

                $photos = $response['photos'];
                if ($photos === []) {
                    break;
                }

                $this->pdo->beginTransaction();
                try {
                    foreach ($photos as $photo) {
                        $this->upsertPhotoAndDailyStat($userId, $photo, $statDate, $now, $firstTrackedDate);
                        $photosSynced++;
                    }
                    $this->pdo->commit();
                } catch (Throwable $e) {
                    $this->pdo->rollBack();
                    throw $e;
                }

                if ($rateLimitRemaining !== null && $rateLimitRemaining < self::MIN_RATE_LIMIT_REMAINING) {
                    if ($response['has_more']) {
                        $status = 'partial';
                        $errorMessage = "Halted pagination gracefully: X-Ratelimit-Remaining={$rateLimitRemaining}.";
                    }
                    break;
                }

                if (!$response['has_more']) {
                    break;
                }

                $page++;
            }

            if ($status === 'success' && ($rateLimitRemaining === null || $rateLimitRemaining >= self::MIN_RATE_LIMIT_REMAINING)) {
                $this->syncFeaturedTopicsIfDue($now, $rateLimitRemaining, $apiCallsMade);
                $this->syncCollectionCounts($userId, $statDate, $now, $rateLimitRemaining, $apiCallsMade);
            }

            if ($status !== 'error') {
                $updateUser = $this->pdo->prepare('UPDATE users SET last_synced_at = :ran_at WHERE id = :user_id');
                $updateUser->execute([
                    'ran_at' => $ranAt,
                    'user_id' => $userId,
                ]);
            }
        } catch (Throwable $e) {
            $status = $photosSynced > 0 ? 'partial' : 'error';
            $errorMessage = $e->getMessage();
        }

        $this->writeSyncLog($userId, $ranAt, $photosSynced, $apiCallsMade, $rateLimitRemaining, $status, $errorMessage);

        return [
            'status' => $status,
            'photos_synced' => $photosSynced,
            'api_calls_made' => $apiCallsMade,
            'rate_limit_remaining' => $rateLimitRemaining,
            'error_message' => $errorMessage,
        ];
    }

    /**
     * Upserts a single photo and its idempotent daily stats row with Day-0 backfill protection.
     *
     * @param array<string, mixed> $photo
     */
    private function upsertPhotoAndDailyStat(
        int $userId,
        array $photo,
        string $statDate,
        DateTimeImmutable $nowUtc,
        ?string $firstTrackedDate
    ): void {
        $nowUtcStr = $nowUtc->format('Y-m-d H:i:s');
        $photoId = (string) ($photo['id'] ?? '');
        if ($photoId === '') {
            return;
        }

        $slug = (string) ($photo['slug'] ?? $photoId);
        $description = $photo['description'] ?? ($photo['alt_description'] ?? null);
        $description = is_string($description) && $description !== '' ? $description : null;

        $urls = is_array($photo['urls'] ?? null) ? $photo['urls'] : [];
        $thumbUrl = (string) ($urls['thumb'] ?? $urls['small'] ?? '');

        $links = is_array($photo['links'] ?? null) ? $photo['links'] : [];
        $unsplashUrl = (string) ($links['html'] ?? '');

        $uploadedAtUtc = $this->parseUtcDatetime((string) ($photo['created_at'] ?? $nowUtcStr));

        $upsertPhoto = $this->pdo->prepare(
            'INSERT INTO photos (user_id, photo_id, slug, description, thumb_url, unsplash_url, uploaded_at, first_seen_at, is_active)
             VALUES (:user_id, :photo_id, :slug, :description, :thumb_url, :unsplash_url, :uploaded_at, :first_seen_at, 1)
             ON DUPLICATE KEY UPDATE
                slug = VALUES(slug),
                description = VALUES(description),
                thumb_url = VALUES(thumb_url),
                unsplash_url = VALUES(unsplash_url),
                is_active = 1'
        );
        $upsertPhoto->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
            'slug' => mb_substr($slug, 0, 255),
            'description' => $description,
            'thumb_url' => mb_substr($thumbUrl, 0, 512),
            'unsplash_url' => mb_substr($unsplashUrl, 0, 512),
            'uploaded_at' => $uploadedAtUtc,
            'first_seen_at' => $nowUtcStr,
        ]);

        $stats = is_array($photo['statistics'] ?? null) ? $photo['statistics'] : [];
        $viewsTotal = (int) ($stats['views']['total'] ?? $photo['views'] ?? 0);
        $downloadsTotal = (int) ($stats['downloads']['total'] ?? $photo['downloads'] ?? 0);
        $likesTotal = (int) ($photo['likes'] ?? 0);

        $prevStmt = $this->pdo->prepare(
            'SELECT views_total, downloads_total
             FROM photo_stats_daily
             WHERE user_id = :user_id AND photo_id = :photo_id AND stat_date < :stat_date
             ORDER BY stat_date DESC
             LIMIT 1'
        );
        $prevStmt->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
            'stat_date' => $statDate,
        ]);
        $prev = $prevStmt->fetch();

        if ($prev !== false) {
            $viewsDelta = max(0, $viewsTotal - (int) $prev['views_total']);
            $downloadsDelta = max(0, $downloadsTotal - (int) $prev['downloads_total']);
        } else {
            // Day-0 backfill rule: count lifetime totals as Day-0 delta for new uploads,
            // while zeroing out pre-existing historical photos on initial portfolio backfill.
            $isNewUpload = $this->isNewUploadForDayZero($uploadedAtUtc, $nowUtc, $firstTrackedDate);
            $viewsDelta = $isNewUpload ? $viewsTotal : 0;
            $downloadsDelta = $isNewUpload ? $downloadsTotal : 0;
        }

        $upsertStat = $this->pdo->prepare(
            'INSERT INTO photo_stats_daily
                (user_id, photo_id, stat_date, views_total, downloads_total, likes_total, views_delta, downloads_delta)
             VALUES
                (:user_id, :photo_id, :stat_date, :views_total, :downloads_total, :likes_total, :views_delta, :downloads_delta)
             ON DUPLICATE KEY UPDATE
                views_total = VALUES(views_total),
                downloads_total = VALUES(downloads_total),
                likes_total = VALUES(likes_total),
                views_delta = VALUES(views_delta),
                downloads_delta = VALUES(downloads_delta)'
        );
        $upsertStat->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
            'stat_date' => $statDate,
            'views_total' => $viewsTotal,
            'downloads_total' => $downloadsTotal,
            'likes_total' => $likesTotal,
            'views_delta' => $viewsDelta,
            'downloads_delta' => $downloadsDelta,
        ]);
    }

    private function parseUtcDatetime(string $isoDatetime): string
    {
        try {
            $dt = new DateTimeImmutable($isoDatetime);
            return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return gmdate('Y-m-d H:i:s');
        }
    }

    private function getUserFirstTrackedDate(int $userId): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT MIN(stat_date) AS first_stat_date
             FROM photo_stats_daily
             WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
        $row = $stmt->fetch();

        if ($row === false || $row['first_stat_date'] === null) {
            return null;
        }

        return (string) $row['first_stat_date'];
    }

    private function isNewUploadForDayZero(string $uploadedAtUtc, DateTimeImmutable $nowUtc, ?string $firstTrackedDate): bool
    {
        $utc = new DateTimeZone('UTC');
        $uploaded = new DateTimeImmutable($uploadedAtUtc, $utc);
        $diffSeconds = $nowUtc->getTimestamp() - $uploaded->getTimestamp();

        // Uploaded within the last 24 hours of the sync timestamp (handles UTC midnight crossings).
        if ($diffSeconds >= -3600 && $diffSeconds <= 86400) {
            return true;
        }

        // For already-tracked portfolios, any photo uploaded on or after the first tracked date
        // is a post-onboarding upload rather than pre-existing historical backfill.
        if ($firstTrackedDate !== null && $uploaded->format('Y-m-d') >= $firstTrackedDate) {
            return true;
        }

        return false;
    }

    private function writeSyncLog(
        int $userId,
        string $ranAt,
        int $photosSynced,
        int $apiCallsMade,
        ?int $rateLimitRemaining,
        string $status,
        ?string $errorMessage
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sync_logs
                (user_id, ran_at, photos_synced, api_calls_made, rate_limit_remaining, status, error_message)
             VALUES
                (:user_id, :ran_at, :photos_synced, :api_calls_made, :rate_limit_remaining, :status, :error_message)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'ran_at' => $ranAt,
            'photos_synced' => $photosSynced,
            'api_calls_made' => $apiCallsMade,
            'rate_limit_remaining' => $rateLimitRemaining,
            'status' => $status,
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * Rotates through active photos to refresh related_collections.total while
     * respecting the Unsplash API rate-limit buffer.
     */
    private function syncCollectionCounts(
        int $userId,
        string $statDate,
        DateTimeImmutable $nowUtc,
        ?int &$rateLimitRemaining,
        int &$apiCallsMade
    ): int {
        $candidates = $this->getCollectionSyncCandidates($userId, $statDate);
        $synced = 0;

        foreach ($candidates as $photoId) {
            if ($rateLimitRemaining !== null && $rateLimitRemaining < self::MIN_RATE_LIMIT_REMAINING) {
                break;
            }

            $detail = $this->client->fetchPhotoDetail($photoId);
            $apiCallsMade++;

            if ($detail['rate_limit_remaining'] !== null) {
                $rateLimitRemaining = $detail['rate_limit_remaining'];
            }

            if (!$detail['ok']) {
                if ($detail['rate_limited']) {
                    break;
                }
                continue;
            }

            if ($detail['related_collections_total'] !== null) {
                $this->upsertPhotoCollectionCount(
                    $userId,
                    $photoId,
                    $statDate,
                    $nowUtc,
                    $detail['related_collections_total']
                );
                $synced++;
            }

            if (is_array($detail['photo'])) {
                $this->upsertPhotoTagsAndTopics($userId, $photoId, $detail['photo']);
            }

            // Stamp collections_synced_at whenever GET /photos/{id} succeeds so
            // photos without related_collections.total aren't re-fetched every run.
            $this->markPhotoDetailSynced($userId, $photoId, $nowUtc);
        }

        return $synced;
    }

    /**
     * Returns active photo IDs needing a collection membership check for $statDate,
     * prioritizing never-synced photos first and oldest-synced photos next.
     *
     * @return array<int, string>
     */
    private function getCollectionSyncCandidates(int $userId, string $statDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT photo_id
             FROM photos
             WHERE user_id = :user_id
               AND is_active = 1
               AND (collections_synced_at IS NULL OR DATE(collections_synced_at) < :stat_date)
             ORDER BY collections_synced_at IS NULL DESC, collections_synced_at ASC, uploaded_at DESC'
        );
        $stmt->execute([
            'user_id' => $userId,
            'stat_date' => $statDate,
        ]);

        $rows = $stmt->fetchAll();
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (string) $row['photo_id'];
        }

        return $ids;
    }

    /**
     * Persists a photo's collection count and signed daily delta for $statDate.
     */
    private function upsertPhotoCollectionCount(
        int $userId,
        string $photoId,
        string $statDate,
        DateTimeImmutable $nowUtc,
        int $collectionsTotal
    ): void {
        $prevStmt = $this->pdo->prepare(
            'SELECT collections_total
             FROM photo_stats_daily
             WHERE user_id = :user_id
               AND photo_id = :photo_id
               AND stat_date < :stat_date
               AND collections_total IS NOT NULL
             ORDER BY stat_date DESC
             LIMIT 1'
        );
        $prevStmt->execute([
            'user_id' => $userId,
            'photo_id' => $photoId,
            'stat_date' => $statDate,
        ]);
        $prev = $prevStmt->fetch();

        $collectionsDelta = $prev !== false
            ? ($collectionsTotal - (int) $prev['collections_total'])
            : 0;

        $updateStat = $this->pdo->prepare(
            'UPDATE photo_stats_daily
             SET collections_total = :collections_total,
                 collections_delta = :collections_delta
             WHERE user_id = :user_id
               AND photo_id = :photo_id
               AND stat_date = :stat_date'
        );
        $updateStat->execute([
            'collections_total' => $collectionsTotal,
            'collections_delta' => $collectionsDelta,
            'user_id' => $userId,
            'photo_id' => $photoId,
            'stat_date' => $statDate,
        ]);

        $this->markPhotoDetailSynced($userId, $photoId, $nowUtc);
    }

    /**
     * Stamps photos.collections_synced_at so rotated detail sync advances even when
     * Unsplash omits related_collections.total.
     */
    private function markPhotoDetailSynced(int $userId, string $photoId, DateTimeImmutable $nowUtc): void
    {
        $updatePhoto = $this->pdo->prepare(
            'UPDATE photos
             SET collections_synced_at = :synced_at
             WHERE user_id = :user_id
               AND photo_id = :photo_id'
        );
        $updatePhoto->execute([
            'synced_at' => $nowUtc->format('Y-m-d H:i:s'),
            'user_id' => $userId,
            'photo_id' => $photoId,
        ]);
    }

    /**
     * Replaces a photo's tags and approved editorial topics from GET /photos/{id}.
     *
     * @param array<string, mixed> $photo
     */
    private function upsertPhotoTagsAndTopics(int $userId, string $photoId, array $photo): void
    {
        /** @var array<string, array{type: string, slug: string, title: string}> $entries */
        $entries = [];

        if (is_array($photo['tags'] ?? null)) {
            foreach ($photo['tags'] as $tag) {
                if (!is_array($tag)) {
                    continue;
                }
                $title = trim((string) ($tag['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $slug = mb_substr($this->normalizeTagSlug($title), 0, 100);
                if ($slug === '') {
                    continue;
                }
                $entries['tag:' . $slug] = [
                    'type' => 'tag',
                    'slug' => $slug,
                    'title' => mb_substr($title, 0, 150),
                ];
            }
        }

        if (is_array($photo['topics'] ?? null)) {
            foreach ($photo['topics'] as $topic) {
                if (!is_array($topic)) {
                    continue;
                }
                $title = trim((string) ($topic['title'] ?? ''));
                $rawSlug = trim((string) ($topic['slug'] ?? $title));
                $slug = mb_substr($this->normalizeTagSlug($rawSlug), 0, 100);
                if ($slug === '') {
                    continue;
                }
                $entries['topic:' . $slug] = [
                    'type' => 'topic',
                    'slug' => $slug,
                    'title' => mb_substr($title !== '' ? $title : $slug, 0, 150),
                ];
            }
        }

        if (is_array($photo['topic_submissions'] ?? null)) {
            foreach ($photo['topic_submissions'] as $rawSlug => $submission) {
                if (!is_array($submission) || ($submission['status'] ?? '') !== 'approved') {
                    continue;
                }
                $slug = mb_substr($this->normalizeTagSlug((string) $rawSlug), 0, 100);
                if ($slug === '' || isset($entries['topic:' . $slug])) {
                    continue;
                }
                $title = ucwords(str_replace(['-', '_'], ' ', $slug));
                $entries['topic:' . $slug] = [
                    'type' => 'topic',
                    'slug' => $slug,
                    'title' => mb_substr($title, 0, 150),
                ];
            }
        }

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $del = $this->pdo->prepare('DELETE FROM photo_tags WHERE user_id = :user_id AND photo_id = :photo_id');
            $del->execute([
                'user_id' => $userId,
                'photo_id' => $photoId,
            ]);

            if ($entries !== []) {
                $ins = $this->pdo->prepare(
                    'INSERT INTO photo_tags (user_id, photo_id, tag_slug, tag_type, tag_title)
                     VALUES (:user_id, :photo_id, :tag_slug, :tag_type, :tag_title)'
                );
                foreach ($entries as $entry) {
                    $ins->execute([
                        'user_id' => $userId,
                        'photo_id' => $photoId,
                        'tag_slug' => $entry['slug'],
                        'tag_type' => $entry['type'],
                        'tag_title' => $entry['title'],
                    ]);
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Refreshes global featured_topics cache at most once per 23 hours.
     */
    private function syncFeaturedTopicsIfDue(
        DateTimeImmutable $nowUtc,
        ?int &$rateLimitRemaining,
        int &$apiCallsMade
    ): void {
        if ($rateLimitRemaining !== null && $rateLimitRemaining < self::MIN_RATE_LIMIT_REMAINING) {
            return;
        }

        $lastStmt = $this->pdo->query('SELECT MAX(fetched_at) AS last_fetched FROM featured_topics');
        $lastRow = $lastStmt !== false ? $lastStmt->fetch() : false;
        if ($lastRow !== false && $lastRow['last_fetched'] !== null) {
            $lastDt = new DateTimeImmutable((string) $lastRow['last_fetched'], new DateTimeZone('UTC'));
            if (($nowUtc->getTimestamp() - $lastDt->getTimestamp()) < 23 * 3600) {
                return;
            }
        }

        $resp = $this->client->fetchFeaturedTopics(10);
        $apiCallsMade++;
        if ($resp['rate_limit_remaining'] !== null) {
            $rateLimitRemaining = $resp['rate_limit_remaining'];
        }
        if (!$resp['ok'] || $resp['topics'] === []) {
            return;
        }

        $this->saveFeaturedTopics($resp['topics'], $nowUtc);
    }

    /**
     * Replaces the global featured_topics table with the latest editorial list.
     *
     * @param array<int, array<string, mixed>> $topics
     */
    private function saveFeaturedTopics(array $topics, DateTimeImmutable $nowUtc): void
    {
        $nowStr = $nowUtc->format('Y-m-d H:i:s');
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('DELETE FROM featured_topics');
            $ins = $this->pdo->prepare(
                'INSERT INTO featured_topics (topic_slug, title, description, total_photos, unsplash_url, position, fetched_at)
                 VALUES (:topic_slug, :title, :description, :total_photos, :unsplash_url, :position, :fetched_at)'
            );

            $pos = 0;
            foreach ($topics as $topic) {
                if (!is_array($topic)) {
                    continue;
                }
                $title = trim((string) ($topic['title'] ?? ''));
                $slug = mb_substr($this->normalizeTagSlug((string) ($topic['slug'] ?? $title)), 0, 100);
                if ($slug === '' || $title === '') {
                    continue;
                }
                $desc = isset($topic['description']) && is_string($topic['description']) && trim($topic['description']) !== ''
                    ? trim($topic['description'])
                    : null;
                $links = is_array($topic['links'] ?? null) ? $topic['links'] : [];
                $url = isset($links['html']) && is_string($links['html']) ? mb_substr($links['html'], 0, 512) : null;

                $ins->execute([
                    'topic_slug' => $slug,
                    'title' => mb_substr($title, 0, 150),
                    'description' => $desc,
                    'total_photos' => max(0, (int) ($topic['total_photos'] ?? 0)),
                    'unsplash_url' => $url,
                    'position' => $pos++,
                    'fetched_at' => $nowStr,
                ]);
            }
            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function normalizeTagSlug(string $value): string
    {
        $slug = mb_strtolower(trim($value));
        $slug = (string) preg_replace('/\s+/', '-', $slug);
        return trim($slug, '-');
    }
}
