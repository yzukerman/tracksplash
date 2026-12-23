<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Crypto.php';
require_once __DIR__ . '/../src/AuthService.php';
require_once __DIR__ . '/../src/AdminUserService.php';
require_once __DIR__ . '/../src/AnalyticsService.php';
require_once __DIR__ . '/../src/Mailer.php';
require_once __DIR__ . '/../src/UnsplashClient.php';
require_once __DIR__ . '/../src/SyncService.php';

use Tracksplash\AdminUserService;
use Tracksplash\AnalyticsService;
use Tracksplash\AuthService;
use Tracksplash\Crypto;
use Tracksplash\Database;
use Tracksplash\Mailer;
use Tracksplash\SyncService;
use Tracksplash\UnsplashClient;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Application configuration missing.');
}

/** @var array<string, mixed> $config */
$config = require $configPath;

$appEnv = (string) ($config['app_env'] ?? 'local');
$isProduction = ($appEnv === 'production');
$appUrl = rtrim((string) ($config['app_url'] ?? ''), '/');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

// Production error hygiene: never disclose stack traces or DB internals to clients.
if ($isProduction) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

set_exception_handler(static function (Throwable $e) use ($isProduction, $path): void {
    $errLine = sprintf('[%s UTC] [Tracksplash] Unhandled %s: %s in %s:%d', gmdate('Y-m-d H:i:s'), $e::class, $e->getMessage(), $e->getFile(), $e->getLine());
    error_log($errLine);
    $logDir = dirname(__DIR__) . '/logs';
    if (is_dir($logDir) && is_writable($logDir)) {
        @file_put_contents($logDir . '/app_error.log', $errLine . "\n", FILE_APPEND);
    }
    if (!headers_sent()) {
        http_response_code(500);
        if (str_starts_with($path, '/api/')) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['error' => $isProduction ? 'Internal server error' : $e->getMessage()]);
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $isProduction
        ? '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Error — Tracksplash</title></head><body style="font-family:sans-serif;background:#020617;color:#e2e8f0;padding:3rem;text-align:center"><h1>Something went wrong</h1><p>Please try again in a moment.</p></body></html>'
        : htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
    exit;
});

// Emit baseline security headers on every dynamic response.
header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header(
    "Content-Security-Policy: default-src 'self'; "
    . "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.tailwindcss.com https://cdn.jsdelivr.net; "
    . "style-src 'self' 'unsafe-inline'; "
    . "img-src 'self' https://images.unsplash.com https://plus.unsplash.com data:; "
    . "connect-src 'self'; "
    . "font-src 'self' data:; "
    . "frame-ancestors 'none'; "
    . "base-uri 'self'; "
    . "form-action 'self'"
);
header('Cache-Control: no-store, private');

if ($isProduction) {
    $httpsHeader = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    $forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    $isHttps = ($httpsHeader !== '' && $httpsHeader !== 'off')
        || $forwardedProto === 'https'
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);

    if (!$isHttps && str_starts_with($appUrl, 'https://')) {
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: ' . $appUrl . $requestUri, true, 301);
        exit;
    }

    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

$db = new Database($config['db']);
$pdo = $db->getPdo();
$auth = new AuthService($pdo, $appEnv);
$analytics = new AnalyticsService($pdo);
$adminUsers = new AdminUserService(
    $pdo,
    isset($config['app_key']) ? (string) $config['app_key'] : null,
    $appUrl
);
$auth->startSession();

$render = static function (
    string $title,
    string $content,
    ?array $currentUser,
    string $csrfToken,
    ?string $activePath = null,
    ?array $syncHealth = null
): void {
    $pageTitle = $title;
    require __DIR__ . '/../templates/layout.php';
};

$sendJson = static function (int $statusCode, array $payload): never {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
};

// -------------------------------------------------------------------------
// Authentication & Password Reset (Public Routes)
// -------------------------------------------------------------------------

if ($path === '/login') {
    $existingUser = $auth->getCurrentUser();
    if ($existingUser !== null) {
        $dest = (int) $existingUser['must_change_password'] === 1 ? '/account/password' : '/';
        header('Location: ' . $dest);
        exit;
    }

    $error = null;
    $emailValue = '';

    if ($method === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? null;
        $emailValue = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
            $error = 'Invalid session token. Please try again.';
        } elseif ($auth->attemptLogin($emailValue, $password)) {
            $dest = !empty($_SESSION['must_change_password']) ? '/account/password' : '/';
            header('Location: ' . $dest);
            exit;
        } else {
            $error = 'Invalid email or password.';
        }
    }

    ob_start();
    $csrfToken = $auth->getCsrfToken();
    require __DIR__ . '/../templates/login.php';
    $content = (string) ob_get_clean();

    $render('Sign In — Tracksplash', $content, null, $csrfToken, '/login', null);
    exit;
}

if ($path === '/logout' && $method === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }

    $auth->logout();
    header('Location: /login');
    exit;
}

if ($path === '/forgot-password' && ($method === 'GET' || $method === 'POST')) {
    $existingUser = $auth->getCurrentUser();
    if ($existingUser !== null) {
        $dest = (int) $existingUser['must_change_password'] === 1 ? '/account/password' : '/';
        header('Location: ' . $dest);
        exit;
    }

    $error = null;
    $success = null;
    $emailValue = '';

    if ($method === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? null;
        $rawTokenInput = trim((string) ($_POST['token_input'] ?? ''));

        if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
            $error = 'Invalid session token. Please refresh and try again.';
        } elseif ($rawTokenInput !== '') {
            $extractedToken = $rawTokenInput;
            if (str_contains($rawTokenInput, 'token=')) {
                $query = parse_url($rawTokenInput, PHP_URL_QUERY);
                if (is_string($query)) {
                    parse_str($query, $parsedQuery);
                    if (is_string($parsedQuery['token'] ?? null)) {
                        $extractedToken = trim($parsedQuery['token']);
                    }
                }
            }

            if ($extractedToken === '') {
                $error = 'Please enter a valid password reset token or link.';
            } else {
                header('Location: /reset-password?token=' . urlencode($extractedToken));
                exit;
            }
        } else {
            $emailValue = strtolower(trim((string) ($_POST['email'] ?? '')));
            if ($emailValue === '' || filter_var($emailValue, FILTER_VALIDATE_EMAIL) === false) {
                $error = 'Please enter a valid email address.';
            } else {
                $issued = $auth->createSelfServiceResetToken($emailValue);
                if ($issued !== null) {
                    $baseUrl = $appUrl !== '' ? $appUrl : 'http://localhost:8080';
                    $resetUrl = $baseUrl . '/reset-password?token=' . urlencode($issued['token']);
                    $mailConfig = is_array($config['mail'] ?? null) ? $config['mail'] : [];
                    $mailer = new Mailer($mailConfig);

                    $body = implode("\n\n", [
                        'Hello,',
                        'We received a request to reset your Tracksplash password.',
                        "Reset your password using this one-time link (valid for {$issued['expires_minutes']} minutes):\n{$resetUrl}",
                        'If you did not request this, you can safely ignore this email.',
                    ]);

                    try {
                        $mailer->send($issued['email'], 'Tracksplash Password Reset', $body);
                    } catch (Throwable $mailErr) {
                        error_log('[Tracksplash] Password reset email failed: ' . $mailErr->getMessage());
                    }
                }

                $success = 'If an active account exists for that email, we\'ve sent a password reset link. Check your inbox (and spam folder).';
                $emailValue = '';
            }
        }
    }

    ob_start();
    $csrfToken = $auth->getCsrfToken();
    require __DIR__ . '/../templates/forgot_password.php';
    $content = (string) ob_get_clean();

    $render('Forgot Password — Tracksplash', $content, null, $csrfToken, '/forgot-password', null);
    exit;
}

if ($path === '/reset-password' && ($method === 'GET' || $method === 'POST')) {
    $error = null;
    $success = null;
    $token = $method === 'POST'
        ? trim((string) ($_POST['token'] ?? ''))
        : trim((string) ($_GET['token'] ?? ''));

    $tokenInfo = $auth->validateResetToken($token);

    if ($method === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? null;
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
            $error = 'Invalid session token. Please refresh and try again.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'New password and confirmation do not match.';
        } else {
            $result = $auth->redeemResetToken($token, $newPassword);
            if ($result['ok']) {
                $success = 'Your password has been reset. You can now sign in with your new password.';
                $tokenInfo = null;
            } else {
                $error = $result['error'];
                $tokenInfo = $auth->validateResetToken($token);
            }
        }
    }

    ob_start();
    $csrfToken = $auth->getCsrfToken();
    require __DIR__ . '/../templates/reset_password.php';
    $content = (string) ob_get_clean();

    $render('Reset Password — Tracksplash', $content, null, $csrfToken, '/reset-password', null);
    exit;
}

// -------------------------------------------------------------------------
// Account Password Change (Authenticated, allowed when must_change_password = 1)
// -------------------------------------------------------------------------

if ($path === '/account/password' && ($method === 'GET' || $method === 'POST')) {
    $currentUser = $auth->requireAuth(true);
    $mustChangePassword = (int) $currentUser['must_change_password'] === 1;
    $error = null;
    $success = null;

    if ($method === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? null;
        $currentPassword = isset($_POST['current_password']) ? (string) $_POST['current_password'] : null;
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
            $error = 'Invalid session token. Please try again.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'New password and confirmation do not match.';
        } else {
            $result = $auth->changeOwnPassword(
                (int) $currentUser['id'],
                $currentPassword,
                $newPassword,
                $mustChangePassword
            );
            if ($result['ok']) {
                $mustChangePassword = false;
                $currentUser['must_change_password'] = 0;
                $success = 'Your password has been updated.';
            } else {
                $error = $result['error'];
            }
        }
    }

    $syncHealth = $analytics->getSyncHealth((int) $currentUser['id']);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/account_password.php';
    $content = (string) ob_get_clean();

    $render('Change Password — Tracksplash', $content, $currentUser, $csrfToken, '/account/password', $syncHealth);
    exit;
}

// -------------------------------------------------------------------------
// Admin User Management (Admin-Only, Strict RBAC)
// -------------------------------------------------------------------------

if ($path === '/admin/users' && ($method === 'GET' || $method === 'POST')) {
    $currentUser = $auth->requireAdmin();
    $actingAdminId = (int) $currentUser['id'];

    if ($method === 'POST') {
        $csrfToken = $_POST['csrf_token'] ?? null;
        if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
            http_response_code(403);
            exit('Invalid CSRF token.');
        }

        $action = (string) ($_POST['action'] ?? '');
        $flash = ['error' => null, 'success' => null, 'one_time_secret' => null];

        if ($action === 'create') {
            $res = $adminUsers->createUser(
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['role'] ?? 'user'),
                isset($_POST['unsplash_username']) ? (string) $_POST['unsplash_username'] : null,
                isset($_POST['unsplash_access_key']) ? (string) $_POST['unsplash_access_key'] : null
            );
            if ($res['ok']) {
                $flash['success'] = 'Created account for ' . (string) $res['email'] . '.';
                $flash['one_time_secret'] = [
                    'title' => 'Temporary Password for ' . (string) $res['email'],
                    'subtitle' => 'Share this temporary password securely. The user will be forced to change it on first login.',
                    'value' => (string) $res['temp_password'],
                ];
            } else {
                $flash['error'] = $res['error'];
            }
        } elseif ($action === 'update') {
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $res = $adminUsers->updateUser(
                $actingAdminId,
                $targetId,
                (string) ($_POST['role'] ?? 'user'),
                isset($_POST['unsplash_username']) ? (string) $_POST['unsplash_username'] : null,
                isset($_POST['unsplash_access_key']) ? (string) $_POST['unsplash_access_key'] : null,
                !empty($_POST['clear_unsplash_key']),
                !empty($_POST['is_active'])
            );
            if ($res['ok']) {
                $flash['success'] = 'User account updated.';
            } else {
                $flash['error'] = $res['error'];
            }
        } elseif ($action === 'toggle_active') {
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $res = $adminUsers->toggleActive($actingAdminId, $targetId);
            if ($res['ok']) {
                $flash['success'] = !empty($res['is_active'])
                    ? 'User account activated.'
                    : 'User account deactivated.';
            } else {
                $flash['error'] = $res['error'];
            }
        } else {
            $flash['error'] = 'Unknown admin action.';
        }

        $_SESSION['admin_flash'] = $flash;
        header('Location: /admin/users');
        exit;
    }

    $flash = $_SESSION['admin_flash'] ?? [];
    unset($_SESSION['admin_flash']);

    $error = is_string($flash['error'] ?? null) ? $flash['error'] : null;
    $success = is_string($flash['success'] ?? null) ? $flash['success'] : null;
    $oneTimeSecret = is_array($flash['one_time_secret'] ?? null) ? $flash['one_time_secret'] : null;

    $users = $adminUsers->listUsers();
    $syncHealth = $analytics->getSyncHealth($actingAdminId);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/admin_users.php';
    $content = (string) ob_get_clean();

    $render('Admin Users — Tracksplash', $content, $currentUser, $csrfToken, '/admin/users', $syncHealth);
    exit;
}

if (preg_match('#^/admin/users/(\d+)/reset-password$#', $path, $matches) === 1 && $method === 'POST') {
    $currentUser = $auth->requireAdmin();
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!$auth->verifyCsrfToken(is_string($csrfToken) ? $csrfToken : null)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }

    $targetId = (int) $matches[1];
    $mode = (string) ($_POST['mode'] ?? 'token');
    $res = $adminUsers->resetUserPassword((int) $currentUser['id'], $targetId, $mode);

    $flash = ['error' => null, 'success' => null, 'one_time_secret' => null];
    if ($res['ok']) {
        if (($res['mode'] ?? 'token') === 'temp_password') {
            $flash['success'] = 'Temporary password issued for ' . (string) $res['email'] . '.';
            $flash['one_time_secret'] = [
                'title' => 'Temporary Password for ' . (string) $res['email'],
                'subtitle' => 'The user will be required to change this password immediately after signing in.',
                'value' => (string) $res['temp_password'],
            ];
        } else {
            $flash['success'] = 'One-time 24-hour password reset link generated for ' . (string) $res['email'] . '.';
            $flash['one_time_secret'] = [
                'title' => 'One-Time Reset Link for ' . (string) $res['email'] . ' (expires in 24h)',
                'subtitle' => 'Stored as a SHA-256 hash; valid for a single use.',
                'value' => (string) $res['reset_url'],
            ];
        }
    } else {
        $flash['error'] = $res['error'];
    }

    $_SESSION['admin_flash'] = $flash;
    header('Location: /admin/users');
    exit;
}

// -------------------------------------------------------------------------
// Analytics Pages (Strictly Scoped to $_SESSION['user_id'])
// -------------------------------------------------------------------------

if ($path === '/' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $userId = (int) $currentUser['id'];

    $dataSpan = $analytics->getPortfolioDataSpan($userId);
    $portfolioDataDays = (int) $dataSpan['data_days'];
    $enabledPresets = ['all'];
    if ($portfolioDataDays >= 7) {
        $enabledPresets[] = '7';
    }
    if ($portfolioDataDays >= 30) {
        $enabledPresets[] = '30';
    }
    if ($portfolioDataDays >= 90) {
        $enabledPresets[] = '90';
    }

    $presetParam = isset($_GET['preset']) ? strtolower(trim((string) $_GET['preset'])) : '';
    $startParam = isset($_GET['start']) ? trim((string) $_GET['start']) : null;
    $endParam = isset($_GET['end']) ? trim((string) $_GET['end']) : null;

    $minDataDays = null;
    if (in_array($presetParam, ['7', '30', '90'], true) && in_array($presetParam, $enabledPresets, true)) {
        $range = $analytics->normalizeDateRange(null, null, (int) $presetParam);
        $activePreset = $presetParam;
        $minDataDays = (int) $presetParam;
    } elseif ($presetParam === 'all') {
        $range = $analytics->normalizeDateRange($dataSpan['first_stat_date'], $dataSpan['last_stat_date'], 30);
        $activePreset = 'all';
    } elseif ($startParam !== null && $startParam !== '' && $endParam !== null && $endParam !== '') {
        $range = $analytics->normalizeDateRange($startParam, $endParam, 30);
        $todayStr = gmdate('Y-m-d');
        if ($range['end'] === $todayStr && in_array((string) $range['days'], ['7', '30', '90'], true) && in_array((string) $range['days'], $enabledPresets, true)) {
            $activePreset = (string) $range['days'];
            $minDataDays = $range['days'];
        } else {
            $activePreset = 'custom';
        }
    } elseif (in_array('30', $enabledPresets, true)) {
        $range = $analytics->normalizeDateRange(null, null, 30);
        $activePreset = '30';
        $minDataDays = 30;
    } else {
        $range = $analytics->normalizeDateRange($dataSpan['first_stat_date'], $dataSpan['last_stat_date'], 30);
        $activePreset = 'all';
    }

    $ageRaw = isset($_GET['age']) ? strtolower(trim((string) $_GET['age'])) : 'all';
    $age = in_array($ageRaw, ['30', '60', '90'], true) ? $ageRaw : 'all';

    $allowedSorts = ['period_views', 'period_downloads', 'download_rate', 'daily_velocity', 'collections_total', 'lifetime_views', 'uploaded_at'];
    $sortRaw = isset($_GET['sort']) ? strtolower(trim((string) $_GET['sort'])) : 'period_views';
    $sort = in_array($sortRaw, $allowedSorts, true) ? $sortRaw : 'period_views';

    $dirRaw = isset($_GET['dir']) ? strtolower(trim((string) $_GET['dir'])) : 'desc';
    $dir = $dirRaw === 'asc' ? 'asc' : 'desc';

    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $tagFilter = isset($_GET['tag']) ? mb_strtolower(trim((string) $_GET['tag'])) : '';
    $topicFilter = isset($_GET['topic']) ? mb_strtolower(trim((string) $_GET['topic'])) : '';

    $summary = $analytics->getPortfolioSummary($userId, $range['start'], $range['end']);
    $availableDates = $analytics->getAvailableStatDates($userId);
    $leaderboard = $analytics->getPeriodLeaderboard($userId, $range['start'], $range['end'], [
        'age' => $age,
        'sort' => $sort,
        'dir' => $dir,
        'q' => $q,
        'tag' => $tagFilter,
        'topic' => $topicFilter,
        'min_data_days' => $minDataDays,
    ]);

    $filters = [
        'start' => $range['start'],
        'end' => $range['end'],
        'days' => $range['days'],
        'preset' => $activePreset,
        'age' => $age,
        'sort' => $sort,
        'dir' => $dir,
        'q' => $q,
        'tag' => $tagFilter,
        'topic' => $topicFilter,
        'min_data_days' => $minDataDays,
    ];

    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/dashboard.php';
    $content = (string) ob_get_clean();

    $render('Dashboard — Tracksplash', $content, $currentUser, $csrfToken, '/', $summary['sync_health']);
    exit;
}

if ($path === '/cohorts' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $userId = (int) $currentUser['id'];

    $window = (int) ($_GET['window'] ?? 30);
    $milestone = (int) ($_GET['milestone'] ?? 30);

    $cohorts = $analytics->getNewPhotoCohorts($userId, $window, $milestone);
    $syncHealth = $analytics->getSyncHealth($userId);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/cohorts.php';
    $content = (string) ob_get_clean();

    $render('New Releases Spotlight — Tracksplash', $content, $currentUser, $csrfToken, '/cohorts', $syncHealth);
    exit;
}

if ($path === '/portfolio' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $userId = (int) $currentUser['id'];

    $dataSpan = $analytics->getPortfolioDataSpan($userId);
    $portfolioDataDays = (int) $dataSpan['data_days'];
    $enabledWindows = ['all'];
    if ($portfolioDataDays >= 7) {
        $enabledWindows[] = '7';
    }
    if ($portfolioDataDays >= 30) {
        $enabledWindows[] = '30';
    }
    if ($portfolioDataDays >= 90) {
        $enabledWindows[] = '90';
    }

    $requestedDays = isset($_GET['days']) ? strtolower(trim((string) $_GET['days'])) : '';
    $resolvedDays = in_array($requestedDays, $enabledWindows, true)
        ? $requestedDays
        : (in_array('30', $enabledWindows, true) ? '30' : 'all');

    $trend = $analytics->getPortfolioDailyTrend($userId, $resolvedDays);
    $syncHealth = $analytics->getSyncHealth($userId);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/portfolio.php';
    $content = (string) ob_get_clean();

    $render('Portfolio Performance — Tracksplash', $content, $currentUser, $csrfToken, '/portfolio', $syncHealth);
    exit;
}

if ($path === '/topics' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $userId = (int) $currentUser['id'];

    $dataSpan = $analytics->getPortfolioDataSpan($userId);
    $portfolioDataDays = (int) $dataSpan['data_days'];
    $enabledPresets = ['all'];
    if ($portfolioDataDays >= 7) {
        $enabledPresets[] = '7';
    }
    if ($portfolioDataDays >= 30) {
        $enabledPresets[] = '30';
    }
    if ($portfolioDataDays >= 90) {
        $enabledPresets[] = '90';
    }

    $presetParam = isset($_GET['preset']) ? strtolower(trim((string) $_GET['preset'])) : '';
    if (in_array($presetParam, ['7', '30', '90'], true) && in_array($presetParam, $enabledPresets, true)) {
        $range = $analytics->normalizeDateRange(null, null, (int) $presetParam);
        $activePreset = $presetParam;
    } elseif ($presetParam === 'all') {
        $range = $analytics->normalizeDateRange($dataSpan['first_stat_date'], $dataSpan['last_stat_date'], 30);
        $activePreset = 'all';
    } elseif (in_array('30', $enabledPresets, true)) {
        $range = $analytics->normalizeDateRange(null, null, 30);
        $activePreset = '30';
    } else {
        $range = $analytics->normalizeDateRange($dataSpan['first_stat_date'], $dataSpan['last_stat_date'], 30);
        $activePreset = 'all';
    }

    $typeRaw = isset($_GET['type']) ? strtolower(trim((string) $_GET['type'])) : 'tags';
    $type = $typeRaw === 'topics' ? 'topics' : 'tags';
    $rollupType = $type === 'topics' ? 'topic' : 'tag';

    $allowedSorts = ['period_views', 'period_downloads', 'download_rate', 'avg_views_per_photo', 'photos_count', 'period_collections', 'tag_title'];
    $sortRaw = isset($_GET['sort']) ? strtolower(trim((string) $_GET['sort'])) : 'period_views';
    $sort = in_array($sortRaw, $allowedSorts, true) ? $sortRaw : 'period_views';

    $dirRaw = isset($_GET['dir']) ? strtolower(trim((string) $_GET['dir'])) : 'desc';
    $dir = $dirRaw === 'asc' ? 'asc' : 'desc';

    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $minPhotos = isset($_GET['min_photos']) && is_numeric($_GET['min_photos'])
        ? max(1, min(50, (int) $_GET['min_photos']))
        : 1;

    $featuredTopics = $analytics->getFeaturedTopicsWithCoverage($userId);
    $rollup = $analytics->getTagTopicRollup($userId, $range['start'], $range['end'], [
        'type' => $rollupType,
        'sort' => $sort,
        'dir' => $dir,
        'q' => $q,
        'min_photos' => $minPhotos,
    ]);

    $filters = [
        'start' => $range['start'],
        'end' => $range['end'],
        'days' => $range['days'],
        'preset' => $activePreset,
        'type' => $type,
        'sort' => $sort,
        'dir' => $dir,
        'q' => $q,
        'min_photos' => $minPhotos,
    ];

    $syncHealth = $analytics->getSyncHealth($userId);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/topics.php';
    $content = (string) ob_get_clean();

    $render('Topics & Tags — Tracksplash', $content, $currentUser, $csrfToken, '/topics', $syncHealth);
    exit;
}

if ($path === '/photo' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $userId = (int) $currentUser['id'];

    $photoId = trim((string) ($_GET['id'] ?? ''));
    $requestedDays = isset($_GET['days']) ? strtolower(trim((string) $_GET['days'])) : '';
    $from = (($_GET['from'] ?? '') === 'cohorts') ? 'cohorts' : 'dashboard';
    $activeNavPath = $from === 'cohorts' ? '/cohorts' : '/';

    $initialLookupDays = in_array($requestedDays, ['7', '30', '90', 'all'], true) ? $requestedDays : '30';
    $trend = $photoId !== '' ? $analytics->getPhotoDailyTrend($userId, $photoId, $initialLookupDays) : null;
    if ($trend === null) {
        http_response_code(404);
        $syncHealth = $analytics->getSyncHealth($userId);
        $csrfToken = $auth->getCsrfToken();
        $content = '<div class="max-w-xl mx-auto px-4 py-16 text-center">'
            . '<h1 class="text-xl font-semibold text-white">Photo Not Found</h1>'
            . '<p class="text-sm text-slate-400 mt-2">This photo does not exist in your tracked portfolio.</p>'
            . '<a href="/" class="inline-block mt-5 px-4 py-2 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-medium text-white">Back to Dashboard</a>'
            . '</div>';
        $render('Not Found — Tracksplash', $content, $currentUser, $csrfToken, $activeNavPath, $syncHealth);
        exit;
    }

    // Data- and age-gated window availability (uses the smaller of photo age and tracked data span):
    //   < 7d:       Lifetime only
    //   7d..29d:    7D / Lifetime
    //   30d..89d:   7D / 30D / Lifetime
    //   >= 90d:     7D / 30D / 90D / Lifetime
    $ageDays = (int) $trend['photo']['age_days'];
    $dataDays = (int) ($trend['photo']['data_days'] ?? 0);
    $availableDays = min($ageDays, $dataDays);

    $enabledWindows = ['all'];
    if ($availableDays >= 7) {
        $enabledWindows[] = '7';
    }
    if ($availableDays >= 30) {
        $enabledWindows[] = '30';
    }
    if ($availableDays >= 90) {
        $enabledWindows[] = '90';
    }

    $resolvedDays = in_array($requestedDays, $enabledWindows, true)
        ? $requestedDays
        : (in_array('30', $enabledWindows, true) ? '30' : 'all');

    if ($resolvedDays !== $trend['window']) {
        $trend = $analytics->getPhotoDailyTrend($userId, $photoId, $resolvedDays) ?? $trend;
    }

    $syncHealth = $analytics->getSyncHealth($userId);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/photo_detail.php';
    $content = (string) ob_get_clean();

    $render('Photo Detail — Tracksplash', $content, $currentUser, $csrfToken, $activeNavPath, $syncHealth);
    exit;
}

if ($path === '/sync-log' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $userId = (int) $currentUser['id'];

    $limit = (int) ($_GET['limit'] ?? 30);
    $limit = max(1, min(200, $limit));

    $syncHealth = $analytics->getSyncHealth($userId);
    $logs = $analytics->getSyncLogs($userId, $limit);
    $syncFlash = $_SESSION['sync_flash'] ?? null;
    unset($_SESSION['sync_flash']);
    $csrfToken = $auth->getCsrfToken();

    ob_start();
    require __DIR__ . '/../templates/sync_log.php';
    $content = (string) ob_get_clean();

    $render('Sync Log — Tracksplash', $content, $currentUser, $csrfToken, '/sync-log', $syncHealth);
    exit;
}

if ($path === '/sync-log/run' && $method === 'POST') {
    $currentUser = $auth->requireAdmin();
    if (!$auth->verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }

    $userId = (int) $currentUser['id'];
    $username = trim((string) ($currentUser['unsplash_username'] ?? ''));

    if ($username === '') {
        $_SESSION['sync_flash'] = [
            'type' => 'error',
            'message' => 'No Unsplash username is configured on your account.',
        ];
        header('Location: /sync-log');
        exit;
    }

    $keyStmt = $pdo->prepare('SELECT unsplash_access_key_enc FROM users WHERE id = :id LIMIT 1');
    $keyStmt->execute(['id' => $userId]);
    $keyRow = $keyStmt->fetch();
    $encryptedKey = is_array($keyRow) ? ($keyRow['unsplash_access_key_enc'] ?? null) : null;

    $appKey = (string) ($config['app_key'] ?? '');
    $globalAccessKey = (string) ($config['unsplash']['access_key'] ?? '');
    $hasGlobalKey = $globalAccessKey !== '' && $globalAccessKey !== 'YOUR_UNSPLASH_ACCESS_KEY';

    $userAccessKey = null;
    try {
        if (is_string($encryptedKey) && $encryptedKey !== '') {
            $userAccessKey = Crypto::decrypt($encryptedKey, $appKey);
        } elseif ($hasGlobalKey) {
            $userAccessKey = $globalAccessKey;
        }
    } catch (Throwable $e) {
        $_SESSION['sync_flash'] = [
            'type' => 'error',
            'message' => 'Failed to decrypt Unsplash Access Key: ' . $e->getMessage(),
        ];
        header('Location: /sync-log');
        exit;
    }

    if ($userAccessKey === null) {
        $_SESSION['sync_flash'] = [
            'type' => 'error',
            'message' => 'No Unsplash Access Key is configured.',
        ];
        header('Location: /sync-log');
        exit;
    }

    $cronDir = realpath(dirname(__DIR__) . '/cron') ?: (dirname(__DIR__) . '/cron');
    $lockPath = sys_get_temp_dir() . '/tracksplash_sync_' . md5($cronDir) . '.lock';
    $lockHandle = fopen($lockPath, 'c+');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        if (is_resource($lockHandle)) {
            fclose($lockHandle);
        }
        $_SESSION['sync_flash'] = [
            'type' => 'error',
            'message' => 'Another sync process is already running; please try again in a moment.',
        ];
        header('Location: /sync-log');
        exit;
    }

    try {
        @set_time_limit(120);
        $syncService = new SyncService($pdo, new UnsplashClient($userAccessKey));
        $result = $syncService->syncUser($userId, $username);

        $remainingStr = $result['rate_limit_remaining'] !== null
            ? (string) $result['rate_limit_remaining']
            : 'unknown';

        if ($result['status'] === 'error') {
            $_SESSION['sync_flash'] = [
                'type' => 'error',
                'message' => 'Sync failed: ' . ($result['error_message'] ?? 'Unknown error'),
            ];
        } else {
            $_SESSION['sync_flash'] = [
                'type' => $result['status'] === 'partial' ? 'warning' : 'success',
                'message' => sprintf(
                    'Sync %s: %d photos synced using %d API calls (rate limit remaining: %s).',
                    $result['status'],
                    $result['photos_synced'],
                    $result['api_calls_made'],
                    $remainingStr
                ),
            ];
        }
    } catch (Throwable $e) {
        $errLine = sprintf(
            '[%s UTC] Manual sync failed (%s): %s in %s:%d',
            gmdate('Y-m-d H:i:s'),
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );
        error_log('[Tracksplash] ' . $errLine);
        $logDir = dirname(__DIR__) . '/logs';
        if (is_dir($logDir) && is_writable($logDir)) {
            @file_put_contents($logDir . '/sync_error.log', $errLine . "\n", FILE_APPEND);
        }
        $_SESSION['sync_flash'] = [
            'type' => 'error',
            'message' => 'Sync failed: ' . $e->getMessage(),
        ];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }

    header('Location: /sync-log');
    exit;
}

// -------------------------------------------------------------------------
// JSON Analytics APIs (Authenticated, Strictly Scoped to $_SESSION['user_id'])
// -------------------------------------------------------------------------

if ($path === '/api/photo-trend' && $method === 'GET') {
    $currentUser = $auth->getCurrentUser();
    if ($currentUser === null) {
        $sendJson(401, ['error' => 'Unauthorized']);
    }
    if ((int) $currentUser['must_change_password'] === 1) {
        $sendJson(403, ['error' => 'Password change required']);
    }

    $photoId = trim((string) ($_GET['id'] ?? ''));
    if ($photoId === '') {
        $sendJson(400, ['error' => 'Missing required parameter: id']);
    }

    $days = (string) ($_GET['days'] ?? '30');
    $trend = $analytics->getPhotoDailyTrend((int) $currentUser['id'], $photoId, $days);
    if ($trend === null) {
        $sendJson(404, ['error' => 'Photo not found']);
    }

    $sendJson(200, $trend);
}

if ($path === '/api/portfolio-trend' && $method === 'GET') {
    $currentUser = $auth->getCurrentUser();
    if ($currentUser === null) {
        $sendJson(401, ['error' => 'Unauthorized']);
    }
    if ((int) $currentUser['must_change_password'] === 1) {
        $sendJson(403, ['error' => 'Password change required']);
    }

    $days = (string) ($_GET['days'] ?? '30');
    $startParam = isset($_GET['start']) ? trim((string) $_GET['start']) : null;
    $endParam = isset($_GET['end']) ? trim((string) $_GET['end']) : null;
    $trend = $analytics->getPortfolioDailyTrend((int) $currentUser['id'], $days, $startParam, $endParam);
    $sendJson(200, $trend);
}

if ($path === '/api/cohort-curve' && $method === 'GET') {
    $currentUser = $auth->getCurrentUser();
    if ($currentUser === null) {
        $sendJson(401, ['error' => 'Unauthorized']);
    }
    if ((int) $currentUser['must_change_password'] === 1) {
        $sendJson(403, ['error' => 'Password change required']);
    }

    $photoId = trim((string) ($_GET['id'] ?? ''));
    if ($photoId === '') {
        $sendJson(400, ['error' => 'Missing required parameter: id']);
    }

    $curve = $analytics->getCohortLaunchCurve((int) $currentUser['id'], $photoId);
    if ($curve === null) {
        $sendJson(404, ['error' => 'Photo not found']);
    }

    $sendJson(200, $curve);
}

http_response_code(404);
echo '404 Not Found';
