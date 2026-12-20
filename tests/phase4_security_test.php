<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/AuthService.php';

use Tracksplash\AuthService;
use Tracksplash\Database;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Missing config/config.php\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configPath;
$pdo = (new Database($config['db']))->getPdo();
$baseUrl = 'http://127.0.0.1';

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

/**
 * Lightweight cURL HTTP client with per-actor cookie jar and parsed headers.
 *
 * @param array<string, string>|null $postFields
 * @return array{status: int, headers: array<string, array<int, string>>, body: string}
 */
$httpRequest = static function (
    string $method,
    string $path,
    ?string $cookieFile = null,
    ?array $postFields = null
) use ($baseUrl): array {
    $ch = curl_init($baseUrl . $path);
    if ($ch === false) {
        throw new RuntimeException('Failed to initialize cURL.');
    }

    $rawHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$rawHeaders): int {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $rawHeaders[$name][] = trim($parts[1]);
            }
            return $len;
        },
    ]);

    if ($cookieFile !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }

    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $status,
        'headers' => $rawHeaders,
        'body' => is_string($body) ? $body : '',
    ];
};

$extractCsrf = static function (string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $html, $m) === 1) {
        return $m[1];
    }
    throw new RuntimeException('Could not extract csrf_token from HTML response.');
};

// 1. Verify AuthService production vs. local cookie flags (Checklist #6)
$prodAuth = new AuthService($pdo, 'production');
$localAuth = new AuthService($pdo, 'local');
$prodOpts = $prodAuth->getSessionOptions();
$localOpts = $localAuth->getSessionOptions();
$assertSame(true, $prodOpts['cookie_secure'], 'Production enforces cookie_secure = true');
$assertSame(false, $localOpts['cookie_secure'], 'Local disables cookie_secure for localhost HTTP');
$assertSame(true, $prodOpts['cookie_httponly'], 'Session cookies enforce HttpOnly');
$assertSame('Lax', $prodOpts['cookie_samesite'], 'Session cookies enforce SameSite=Lax');
$assertSame(true, $prodOpts['use_strict_mode'], 'Session enforces use_strict_mode');
$assertSame(true, $prodOpts['use_only_cookies'], 'Session enforces use_only_cookies');

// 2. Verify security headers & session cookie flags on /login
$anonCookie = tempnam(sys_get_temp_dir(), 'ts_anon_');
$adminCookie = tempnam(sys_get_temp_dir(), 'ts_admin_');
$userCookie = tempnam(sys_get_temp_dir(), 'ts_user_');

$createdUserIds = [];

try {
    $loginPage = $httpRequest('GET', '/login', $anonCookie);
    $assertSame(200, $loginPage['status'], 'GET /login returns 200');
    $assertTrue(str_contains($loginPage['body'], 'href="/forgot-password"'), 'Login page links to /forgot-password');
    $assertSame('nosniff', $loginPage['headers']['x-content-type-options'][0] ?? null, 'X-Content-Type-Options: nosniff');
    $assertSame('DENY', $loginPage['headers']['x-frame-options'][0] ?? null, 'X-Frame-Options: DENY');
    $assertSame('strict-origin-when-cross-origin', $loginPage['headers']['referrer-policy'][0] ?? null, 'Referrer-Policy set');
    $assertTrue(!empty($loginPage['headers']['content-security-policy'][0]), 'Content-Security-Policy header present');
    $assertTrue(!empty($loginPage['headers']['permissions-policy'][0]), 'Permissions-Policy header present');
    $assertTrue(!isset($loginPage['headers']['x-powered-by']), 'X-Powered-By header removed');
    $assertTrue(
        str_contains(strtolower($loginPage['headers']['cache-control'][0] ?? ''), 'no-store'),
        'Dynamic pages emit Cache-Control: no-store'
    );

    $setCookie = implode('; ', $loginPage['headers']['set-cookie'] ?? []);
    $assertTrue(stripos($setCookie, 'HttpOnly') !== false, 'Session cookie sets HttpOnly');
    $assertTrue(stripos($setCookie, 'SameSite=Lax') !== false, 'Session cookie sets SameSite=Lax');

    // 3. Web-root isolation (Acceptance Criterion #5)
    foreach (['/config/config.php', '/cron/sync.php', '/cron/create_admin.php', '/.htaccess', '/src/Database.php', '/tests/phase4_security_test.php'] as $blockedPath) {
        $resp = $httpRequest('GET', $blockedPath);
        $assertTrue(in_array($resp['status'], [403, 404], true), "Blocked path {$blockedPath} returns 403/404");
    }

    // 4. Unauthenticated requests blocked
    foreach (['/', '/cohorts', '/photo?id=abc', '/sync-log', '/admin/users', '/account/password'] as $protectedPath) {
        $resp = $httpRequest('GET', $protectedPath);
        $assertSame(302, $resp['status'], "Unauthenticated GET {$protectedPath} redirects");
        $assertSame('/login', $resp['headers']['location'][0] ?? null, "Unauthenticated GET {$protectedPath} redirects to /login");
    }
    $assertSame(401, $httpRequest('GET', '/api/photo-trend?id=abc')['status'], 'Unauthenticated /api/photo-trend returns 401');
    $assertSame(401, $httpRequest('GET', '/api/cohort-curve?id=abc')['status'], 'Unauthenticated /api/cohort-curve returns 401');

    // Seed two ephemeral test users + one User B photo for end-to-end HTTP verification
    $suffix = bin2hex(random_bytes(4));
    $adminEmail = "phase4-admin-{$suffix}@example.com";
    $userEmail = "phase4-user-{$suffix}@example.com";
    $userBPhotoId = "p4_secret_{$suffix}";

    $insUser = $pdo->prepare(
        'INSERT INTO users (email, password_hash, role, unsplash_username, is_active, must_change_password)
         VALUES (:email, :hash, :role, :uname, 1, :must_change)'
    );
    $insUser->execute([
        'email' => $adminEmail,
        'hash' => AuthService::hashPassword('AdminSecretPass123!'),
        'role' => 'admin',
        'uname' => "p4_admin_{$suffix}",
        'must_change' => 0,
    ]);
    $adminId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $insUser->execute([
        'email' => $userEmail,
        'hash' => AuthService::hashPassword('TempUserPass123!'),
        'role' => 'user',
        'uname' => "p4_user_{$suffix}",
        'must_change' => 1,
    ]);
    $userId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $userId;

    $insPhoto = $pdo->prepare(
        'INSERT INTO photos (user_id, photo_id, slug, description, thumb_url, unsplash_url, uploaded_at, first_seen_at, is_active)
         VALUES (:uid, :pid, :slug, :desc, :thumb, :url, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 1)'
    );
    $insPhoto->execute([
        'uid' => $userId,
        'pid' => $userBPhotoId,
        'slug' => 'userb-private-photo',
        'desc' => 'User B private photo',
        'thumb' => 'https://images.unsplash.com/photo-1?w=200',
        'url' => 'https://unsplash.com/photos/' . $userBPhotoId,
    ]);

    // 5. CSRF rejection on login
    $badLogin = $httpRequest('POST', '/login', $anonCookie, [
        'csrf_token' => 'invalid-token',
        'email' => $adminEmail,
        'password' => 'AdminSecretPass123!',
    ]);
    $assertSame(200, $badLogin['status'], 'Login with invalid CSRF does not redirect');
    $assertTrue(str_contains($badLogin['body'], 'Invalid session token'), 'Login reports invalid CSRF token');

    // 6. Real HTTP login as Admin + verify CSRF rejection + strict tenant isolation (Criterion #6)
    $adminLoginForm = $httpRequest('GET', '/login', $adminCookie);
    $adminCsrf = $extractCsrf($adminLoginForm['body']);
    $adminLogin = $httpRequest('POST', '/login', $adminCookie, [
        'csrf_token' => $adminCsrf,
        'email' => $adminEmail,
        'password' => 'AdminSecretPass123!',
    ]);
    $assertSame(302, $adminLogin['status'], 'Admin login succeeds with 302');
    $assertSame('/', $adminLogin['headers']['location'][0] ?? null, 'Admin redirects to /');

    foreach (['/', '/cohorts', '/sync-log', '/admin/users', '/account/password'] as $adminRoute) {
        $resp = $httpRequest('GET', $adminRoute, $adminCookie);
        $assertSame(200, $resp['status'], "Authenticated admin gets 200 on {$adminRoute}");
    }

    // Invalid CSRF on authenticated POST routes returns 403
    $assertSame(403, $httpRequest('POST', '/logout', $adminCookie, ['csrf_token' => 'wrong'])['status'], 'POST /logout rejects bad CSRF with 403');
    $assertSame(403, $httpRequest('POST', '/admin/users', $adminCookie, ['csrf_token' => 'wrong', 'action' => 'toggle_active', 'user_id' => (string) $userId])['status'], 'POST /admin/users rejects bad CSRF with 403');

    // Strict Tenant Isolation: Admin requesting User B's photo gets HTTP 404 everywhere
    $assertSame(404, $httpRequest('GET', '/photo?id=' . urlencode($userBPhotoId), $adminCookie)['status'], 'Tenant isolation: Admin gets 404 on User B /photo');
    $assertSame(404, $httpRequest('GET', '/api/photo-trend?id=' . urlencode($userBPhotoId), $adminCookie)['status'], 'Tenant isolation: Admin gets 404 on User B /api/photo-trend');
    $assertSame(404, $httpRequest('GET', '/api/cohort-curve?id=' . urlencode($userBPhotoId), $adminCookie)['status'], 'Tenant isolation: Admin gets 404 on User B /api/cohort-curve');

    // 7. Standard User login with must_change_password = 1, forced password change, and RBAC 403 (Criterion #7)
    $userLoginForm = $httpRequest('GET', '/login', $userCookie);
    $userCsrf = $extractCsrf($userLoginForm['body']);
    $userLogin = $httpRequest('POST', '/login', $userCookie, [
        'csrf_token' => $userCsrf,
        'email' => $userEmail,
        'password' => 'TempUserPass123!',
    ]);
    $assertSame(302, $userLogin['status'], 'User B login returns 302');
    $assertSame('/account/password', $userLogin['headers']['location'][0] ?? null, 'User B with must_change_password=1 redirected to /account/password');

    // Blocked from dashboard & APIs until password changed
    $blockedDash = $httpRequest('GET', '/', $userCookie);
    $assertSame(302, $blockedDash['status'], 'must_change_password redirects /');
    $assertSame('/account/password', $blockedDash['headers']['location'][0] ?? null, 'must_change_password forces /account/password');
    $assertSame(403, $httpRequest('GET', '/api/photo-trend?id=' . urlencode($userBPhotoId), $userCookie)['status'], 'must_change_password returns 403 on /api/photo-trend');

    // Complete forced password change
    $pwForm = $httpRequest('GET', '/account/password', $userCookie);
    $userAuthedCsrf = $extractCsrf($pwForm['body']);
    $pwPost = $httpRequest('POST', '/account/password', $userCookie, [
        'csrf_token' => $userAuthedCsrf,
        'new_password' => 'UserUpdatedPass123!',
        'confirm_password' => 'UserUpdatedPass123!',
    ]);
    $assertSame(200, $pwPost['status'], 'Forced password change succeeds');
    $assertTrue(str_contains($pwPost['body'], 'Your password has been updated'), 'Password change confirmation shown');

    // Now User B accesses own dashboard, own photo, own API, and gets 403 on /admin/users
    $assertSame(200, $httpRequest('GET', '/', $userCookie)['status'], 'User B accesses / after password change');
    $assertSame(200, $httpRequest('GET', '/photo?id=' . urlencode($userBPhotoId), $userCookie)['status'], 'User B accesses own /photo');
    $assertSame(200, $httpRequest('GET', '/api/photo-trend?id=' . urlencode($userBPhotoId), $userCookie)['status'], 'User B accesses own /api/photo-trend');
    $assertSame(403, $httpRequest('GET', '/admin/users', $userCookie)['status'], 'RBAC: Standard user gets HTTP 403 on /admin/users');

    // 8. Instant Session Invalidation on Deactivation (Criterion #7)
    $adminUsersPage = $httpRequest('GET', '/admin/users', $adminCookie);
    $adminAuthedCsrf = $extractCsrf($adminUsersPage['body']);
    $deactResp = $httpRequest('POST', '/admin/users', $adminCookie, [
        'csrf_token' => $adminAuthedCsrf,
        'action' => 'toggle_active',
        'user_id' => (string) $userId,
    ]);
    $assertSame(302, $deactResp['status'], 'Admin deactivates User B');

    $afterDeact = $httpRequest('GET', '/', $userCookie);
    $assertSame(302, $afterDeact['status'], 'Deactivated user immediately redirected from /');
    $assertSame('/login', $afterDeact['headers']['location'][0] ?? null, 'Deactivated user sent to /login');
    $assertSame(401, $httpRequest('GET', '/api/photo-trend?id=' . urlencode($userBPhotoId), $userCookie)['status'], 'Deactivated user immediately gets 401 on API');

    // 9. End-to-End One-Time 24h Reset Token over HTTP (Criterion #7)
    // Reactivate User B first
    $httpRequest('POST', '/admin/users', $adminCookie, [
        'csrf_token' => $adminAuthedCsrf,
        'action' => 'toggle_active',
        'user_id' => (string) $userId,
    ]);
    $resetTrigger = $httpRequest('POST', "/admin/users/{$userId}/reset-password", $adminCookie, [
        'csrf_token' => $adminAuthedCsrf,
        'mode' => 'token',
    ]);
    $assertSame(302, $resetTrigger['status'], 'Admin reset-password endpoint redirects');

    $adminAfterReset = $httpRequest('GET', '/admin/users', $adminCookie);
    $assertTrue(
        preg_match('#/reset-password\?token=([a-f0-9]{64})#', $adminAfterReset['body'], $tokMatch) === 1,
        'One-time reset link rendered once in admin flash banner'
    );
    $rawResetToken = $tokMatch[1];

    // Redeem token once via HTTP (also verify /forgot-password token/URL extraction)
    $resetCookie = tempnam(sys_get_temp_dir(), 'ts_reset_');
    try {
        $forgotPage = $httpRequest('GET', '/forgot-password', $resetCookie);
        $assertSame(200, $forgotPage['status'], 'GET /forgot-password returns 200');
        $forgotCsrf = $extractCsrf($forgotPage['body']);

        $forgotPost = $httpRequest('POST', '/forgot-password', $resetCookie, [
            'csrf_token' => $forgotCsrf,
            'token_input' => 'https://example.com/reset-password?token=' . $rawResetToken,
        ]);
        $assertSame(302, $forgotPost['status'], 'POST /forgot-password redirects to /reset-password');
        $assertSame(
            '/reset-password?token=' . $rawResetToken,
            $forgotPost['headers']['location'][0] ?? null,
            'POST /forgot-password extracts token from pasted URL'
        );

        $resetForm = $httpRequest('GET', '/reset-password?token=' . $rawResetToken, $resetCookie);
        $assertSame(200, $resetForm['status'], 'Valid reset URL returns 200');
        $assertTrue(str_contains($resetForm['body'], $userEmail), 'Reset form displays target email');
        $resetCsrf = $extractCsrf($resetForm['body']);

        $redeemPost = $httpRequest('POST', '/reset-password', $resetCookie, [
            'csrf_token' => $resetCsrf,
            'token' => $rawResetToken,
            'new_password' => 'ResetViaTokenPass99!',
            'confirm_password' => 'ResetViaTokenPass99!',
        ]);
        $assertSame(200, $redeemPost['status'], 'Token redemption returns 200');
        $assertTrue(str_contains($redeemPost['body'], 'Your password has been reset'), 'Reset confirmation shown');

        // Reusing same token MUST fail
        $reuseGet = $httpRequest('GET', '/reset-password?token=' . $rawResetToken, $resetCookie);
        $assertTrue(str_contains($reuseGet['body'], 'invalid, expired, or has already been used'), 'Reused token is rejected on GET');

        // Login with newly reset password succeeds
        $loginForm2 = $httpRequest('GET', '/login', $resetCookie);
        $loginCsrf2 = $extractCsrf($loginForm2['body']);
        $login2 = $httpRequest('POST', '/login', $resetCookie, [
            'csrf_token' => $loginCsrf2,
            'email' => $userEmail,
            'password' => 'ResetViaTokenPass99!',
        ]);
        $assertSame(302, $login2['status'], 'Login with reset password succeeds');
        $assertSame('/', $login2['headers']['location'][0] ?? null, 'Login with reset password redirects to /');
    } finally {
        @unlink($resetCookie);
    }

    echo sprintf("PASS: All %d Phase 4 HTTP Security & Acceptance assertions passed!\n", $assertions);
} finally {
    if ($createdUserIds !== []) {
        $placeholders = implode(',', array_fill(0, count($createdUserIds), '?'));
        $del = $pdo->prepare("DELETE FROM users WHERE id IN ({$placeholders})");
        $del->execute($createdUserIds);
    }
    @unlink($anonCookie);
    @unlink($adminCookie);
    @unlink($userCookie);
}
