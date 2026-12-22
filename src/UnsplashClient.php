<?php

declare(strict_types=1);

namespace Tracksplash;

/**
 * Lightweight cURL client for the Unsplash API with stats=true batching and rate-limit tracking.
 */
final class UnsplashClient
{
    private const BASE_URL = 'https://api.unsplash.com';
    private const PER_PAGE = 30;

    private string $accessKey;

    public function __construct(string $accessKey)
    {
        $this->accessKey = $accessKey;
    }

    /**
     * Fetches a single page of a user's public photos with cumulative stats included.
     *
     * @return array{
     *   ok: bool,
     *   status_code: int,
     *   photos: array<int, array<string, mixed>>,
     *   has_more: bool,
     *   rate_limit_remaining: ?int,
     *   rate_limited: bool,
     *   error: ?string
     * }
     */
    public function fetchUserPhotosPage(string $username, int $page = 1): array
    {
        $url = sprintf(
            '%s/users/%s/photos?per_page=%d&page=%d&stats=true&resolution=days&quantity=1',
            self::BASE_URL,
            rawurlencode($username),
            self::PER_PAGE,
            $page
        );

        $response = $this->requestJson($url);
        if (!$response['ok']) {
            return [
                'ok' => false,
                'status_code' => $response['status_code'],
                'photos' => [],
                'has_more' => false,
                'rate_limit_remaining' => $response['rate_limit_remaining'],
                'rate_limited' => $response['rate_limited'],
                'error' => $response['error'],
            ];
        }

        $decoded = $response['data'];

        return [
            'ok' => true,
            'status_code' => $response['status_code'],
            'photos' => $decoded,
            'has_more' => count($decoded) === self::PER_PAGE,
            'rate_limit_remaining' => $response['rate_limit_remaining'],
            'rate_limited' => false,
            'error' => null,
        ];
    }

    /**
     * Fetches a single photo's full payload (including related_collections.total).
     *
     * @return array{
     *   ok: bool,
     *   status_code: int,
     *   photo: ?array<string, mixed>,
     *   related_collections_total: ?int,
     *   rate_limit_remaining: ?int,
     *   rate_limited: bool,
     *   error: ?string
     * }
     */
    public function fetchPhotoDetail(string $photoId): array
    {
        $url = sprintf(
            '%s/photos/%s',
            self::BASE_URL,
            rawurlencode($photoId)
        );

        $response = $this->requestJson($url);
        if (!$response['ok']) {
            return [
                'ok' => false,
                'status_code' => $response['status_code'],
                'photo' => null,
                'related_collections_total' => null,
                'rate_limit_remaining' => $response['rate_limit_remaining'],
                'rate_limited' => $response['rate_limited'],
                'error' => $response['error'],
            ];
        }

        $photo = $response['data'];
        $relatedTotal = null;
        if (
            isset($photo['related_collections']['total'])
            && is_numeric($photo['related_collections']['total'])
        ) {
            $relatedTotal = max(0, (int) $photo['related_collections']['total']);
        }

        return [
            'ok' => true,
            'status_code' => $response['status_code'],
            'photo' => $photo,
            'related_collections_total' => $relatedTotal,
            'rate_limit_remaining' => $response['rate_limit_remaining'],
            'rate_limited' => false,
            'error' => null,
        ];
    }

    /**
     * Fetches Unsplash's currently featured editorial topics.
     *
     * @return array{
     *   ok: bool,
     *   status_code: int,
     *   topics: array<int, array<string, mixed>>,
     *   rate_limit_remaining: ?int,
     *   rate_limited: bool,
     *   error: ?string
     * }
     */
    public function fetchFeaturedTopics(int $perPage = 10): array
    {
        $perPage = max(1, min(30, $perPage));
        $url = sprintf(
            '%s/topics?order_by=featured&per_page=%d',
            self::BASE_URL,
            $perPage
        );

        $response = $this->requestJson($url);
        if (!$response['ok']) {
            return [
                'ok' => false,
                'status_code' => $response['status_code'],
                'topics' => [],
                'rate_limit_remaining' => $response['rate_limit_remaining'],
                'rate_limited' => $response['rate_limited'],
                'error' => $response['error'],
            ];
        }

        return [
            'ok' => true,
            'status_code' => $response['status_code'],
            'topics' => $response['data'],
            'rate_limit_remaining' => $response['rate_limit_remaining'],
            'rate_limited' => false,
            'error' => null,
        ];
    }

    /**
     * Executes a GET request against the Unsplash API and decodes its JSON body.
     *
     * @return array{
     *   ok: bool,
     *   status_code: int,
     *   data: array<mixed>,
     *   rate_limit_remaining: ?int,
     *   rate_limited: bool,
     *   error: ?string
     * }
     */
    private function requestJson(string $url): array
    {
        $headers = [];
        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'ok' => false,
                'status_code' => 0,
                'data' => [],
                'rate_limit_remaining' => null,
                'rate_limited' => false,
                'error' => 'Failed to initialize cURL handle.',
            ];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: Client-ID ' . $this->accessKey,
                'Accept-Version: v1',
                'User-Agent: Tracksplash/1.0',
            ],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$headers): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $rateRemaining = isset($headers['x-ratelimit-remaining']) && is_numeric($headers['x-ratelimit-remaining'])
            ? (int) $headers['x-ratelimit-remaining']
            : null;

        if ($body === false) {
            return [
                'ok' => false,
                'status_code' => $statusCode,
                'data' => [],
                'rate_limit_remaining' => $rateRemaining,
                'rate_limited' => false,
                'error' => 'cURL error: ' . $curlError,
            ];
        }

        if ($statusCode === 429 || ($statusCode === 403 && $rateRemaining === 0)) {
            return [
                'ok' => false,
                'status_code' => $statusCode,
                'data' => [],
                'rate_limit_remaining' => $rateRemaining ?? 0,
                'rate_limited' => true,
                'error' => "Unsplash API rate limit reached (HTTP {$statusCode}).",
            ];
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            return [
                'ok' => false,
                'status_code' => $statusCode,
                'data' => [],
                'rate_limit_remaining' => $rateRemaining,
                'rate_limited' => false,
                'error' => "Unsplash API returned HTTP {$statusCode}: " . substr((string) $body, 0, 300),
            ];
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'status_code' => $statusCode,
                'data' => [],
                'rate_limit_remaining' => $rateRemaining,
                'rate_limited' => false,
                'error' => 'Invalid JSON response from Unsplash API.',
            ];
        }

        return [
            'ok' => true,
            'status_code' => $statusCode,
            'data' => $decoded,
            'rate_limit_remaining' => $rateRemaining,
            'rate_limited' => false,
            'error' => null,
        ];
    }
}
