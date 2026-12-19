<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/AuthService.php';
require_once __DIR__ . '/../src/AnalyticsService.php';

use Tracksplash\AnalyticsService;
use Tracksplash\AuthService;
use Tracksplash\Database;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Application configuration missing.');
}

/** @var array<string, mixed> $config */
$config = require $configPath;

$db = new Database($config['db']);
$pdo = $db->getPdo();
$auth = new AuthService($pdo, (string) ($config['app_env'] ?? 'local'));
$analytics = new AnalyticsService($pdo);
$auth->startSession();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

$render = static function (string $title, string $content, ?array $currentUser, string $csrfToken): void {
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

if ($path === '/login') {
    if ($auth->getCurrentUser() !== null) {
        header('Location: /');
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
            header('Location: /');
            exit;
        } else {
            $error = 'Invalid email or password.';
        }
    }

    ob_start();
    $csrfToken = $auth->getCsrfToken();
    require __DIR__ . '/../templates/login.php';
    $content = (string) ob_get_clean();

    $render('Sign In — Tracksplash', $content, null, $csrfToken);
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

if ($path === '/' && $method === 'GET') {
    $currentUser = $auth->requireAuth();
    $csrfToken = $auth->getCsrfToken();
    $e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

    $unsplash = $currentUser['unsplash_username'] ? '@' . $e((string) $currentUser['unsplash_username']) : 'Not configured';

    $content = '<div class="max-w-4xl mx-auto px-4 sm:px-6 py-12">'
        . '<div class="rounded-xl border border-slate-800 bg-slate-900 p-6">'
        . '<h1 class="text-xl font-semibold text-white">Tracksplash Phase 1 Verified</h1>'
        . '<p class="text-sm text-slate-400 mt-2">Signed in as <strong class="text-slate-200">'
        . $e((string) $currentUser['email']) . '</strong> (' . $e((string) $currentUser['role']) . ').</p>'
        . '<p class="text-sm text-slate-400 mt-1">Unsplash Portfolio: <span class="text-emerald-400">'
        . $unsplash . '</span></p>'
        . '<p class="text-xs text-slate-500 mt-4">Dashboard & Analytics UI will be built in Phase 2 &amp; Phase 3.</p>'
        . '</div></div>';

    $render('Tracksplash', $content, $currentUser, $csrfToken);
    exit;
}

if ($path === '/api/photo-trend' && $method === 'GET') {
    $currentUser = $auth->getCurrentUser();
    if ($currentUser === null) {
        $sendJson(401, ['error' => 'Unauthorized']);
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

if ($path === '/api/cohort-curve' && $method === 'GET') {
    $currentUser = $auth->getCurrentUser();
    if ($currentUser === null) {
        $sendJson(401, ['error' => 'Unauthorized']);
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
