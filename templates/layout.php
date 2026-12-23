<?php

declare(strict_types=1);

/**
 * Base HTML shell for Tracksplash (Tailwind CSS, Alpine.js, Chart.js via CDN).
 *
 * @var string $pageTitle
 * @var string $content
 * @var array<string, mixed>|null $currentUser
 * @var string $csrfToken
 * @var string|null $activePath
 * @var array<string, mixed>|null $syncHealth
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
$currentPath = $activePath ?? '/';

$navClass = static function (string $target) use ($currentPath): string {
    $isActive = ($target === '/')
        ? ($currentPath === '/' || $currentPath === '/photo')
        : str_starts_with($currentPath, $target);

    return $isActive
        ? 'px-3 py-1.5 rounded-lg text-sm font-medium text-white bg-slate-800/90'
        : 'px-3 py-1.5 rounded-lg text-sm font-medium text-slate-400 hover:text-white hover:bg-slate-800/50 transition';
};

$syncBadgeText = null;
$syncBadgeClasses = 'border-slate-700 bg-slate-800/80 text-slate-300';
$syncDotClasses = 'bg-slate-400';

if (is_array($syncHealth ?? null)) {
    $status = (string) ($syncHealth['status'] ?? 'never');
    $hours = $syncHealth['hours_since_last_success'] ?? null;

    if ($status === 'healthy') {
        $hoursLabel = is_numeric($hours)
            ? ((float) $hours < 1.0 ? '<1h ago' : ((int) round((float) $hours) . 'h ago'))
            : 'recent';
        $syncBadgeText = 'Synced ' . $hoursLabel;
        $syncBadgeClasses = 'border-emerald-800/70 bg-emerald-950/50 text-emerald-300 hover:border-emerald-700';
        $syncDotClasses = 'bg-emerald-400';
    } elseif ($status === 'error') {
        $syncBadgeText = 'Sync error';
        $syncBadgeClasses = 'border-red-800/80 bg-red-950/60 text-red-200 hover:border-red-700';
        $syncDotClasses = 'bg-red-400';
    } elseif ($status === 'overdue') {
        $syncBadgeText = 'Sync overdue';
        $syncBadgeClasses = 'border-amber-700/80 bg-amber-950/50 text-amber-200 hover:border-amber-600';
        $syncDotClasses = 'bg-amber-400';
    } elseif ($status === 'partial') {
        $syncBadgeText = 'Partial sync';
        $syncBadgeClasses = 'border-amber-700/80 bg-amber-950/50 text-amber-200 hover:border-amber-600';
        $syncDotClasses = 'bg-amber-400';
    } else {
        $syncBadgeText = 'Not synced yet';
        $syncBadgeClasses = 'border-slate-700 bg-slate-800/70 text-slate-300 hover:border-slate-600';
        $syncDotClasses = 'bg-slate-400';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e($pageTitle ?? 'Tracksplash') ?></title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" sizes="192x192" href="/icon-192x192.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <meta name="theme-color" content="#020617">
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <script defer src="/assets/app.js?v=<?= (int) @filemtime(__DIR__ . '/../public/assets/app.js') ?>"></script>
    <style>
        [x-cloak] { display: none !important; }
    </style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex flex-col antialiased selection:bg-emerald-500/30 selection:text-emerald-200">
<?php if (!empty($currentUser)): ?>
    <header class="sticky top-0 z-30 border-b border-slate-800/90 bg-slate-950/90 backdrop-blur">
        <div class="max-w-7xl mx-auto px-4 sm:px-6">
            <div class="h-14 flex items-center justify-between gap-4">
                <div class="flex items-center gap-6 min-w-0">
                    <a href="/" class="font-semibold tracking-tight text-white flex items-center gap-2 shrink-0">
                        <span class="inline-block w-2.5 h-2.5 rounded-full bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.7)]"></span>
                        Tracksplash
                    </a>

                    <nav class="hidden md:flex items-center gap-1" aria-label="Primary">
                        <a href="/" class="<?= $navClass('/') ?>">Dashboard</a>
                        <a href="/cohorts" class="<?= $navClass('/cohorts') ?>">New Releases</a>
                        <a href="/topics" class="<?= $navClass('/topics') ?>">Topics &amp; Tags</a>
                        <a href="/sync-log" class="<?= $navClass('/sync-log') ?>">Sync Log</a>
                        <?php if (($currentUser['role'] ?? '') === 'admin'): ?>
                            <a href="/admin/users" class="<?= $navClass('/admin/users') ?>">Admin Users</a>
                        <?php endif; ?>
                    </nav>
                </div>

                <div class="flex items-center gap-3 text-sm">
                    <?php if ($syncBadgeText !== null): ?>
                        <a
                            href="/sync-log"
                            title="View sync history"
                            class="inline-flex items-center gap-2 px-2.5 py-1 rounded-full border text-xs font-medium transition <?= $syncBadgeClasses ?>"
                        >
                            <span class="w-2 h-2 rounded-full <?= $syncDotClasses ?>"></span>
                            <span><?= $e($syncBadgeText) ?></span>
                        </a>
                    <?php endif; ?>

                    <a
                        href="/account/password"
                        class="hidden sm:inline-flex items-center gap-1.5 text-slate-300 hover:text-white transition truncate max-w-[180px]"
                        title="Account & password settings"
                    >
                        <span class="truncate"><?= $e((string) $currentUser['email']) ?></span>
                    </a>

                    <form method="POST" action="/logout" class="inline">
                        <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                        <button
                            type="submit"
                            class="px-2.5 py-1 rounded-lg border border-slate-800 text-xs font-medium text-slate-300 hover:text-white hover:border-slate-700 hover:bg-slate-900 transition"
                        >
                            Log out
                        </button>
                    </form>
                </div>
            </div>

            <nav class="flex md:hidden items-center gap-1 pb-2.5 overflow-x-auto" aria-label="Mobile navigation">
                <a href="/" class="<?= $navClass('/') ?> shrink-0">Dashboard</a>
                <a href="/cohorts" class="<?= $navClass('/cohorts') ?> shrink-0">New Releases</a>
                <a href="/topics" class="<?= $navClass('/topics') ?> shrink-0">Topics &amp; Tags</a>
                <a href="/sync-log" class="<?= $navClass('/sync-log') ?> shrink-0">Sync Log</a>
                <?php if (($currentUser['role'] ?? '') === 'admin'): ?>
                    <a href="/admin/users" class="<?= $navClass('/admin/users') ?> shrink-0">Admin Users</a>
                <?php endif; ?>
                <a href="/account/password" class="<?= $navClass('/account/password') ?> shrink-0">Password</a>
            </nav>
        </div>
    </header>

    <?php if (
        is_array($syncHealth ?? null)
        && in_array($syncHealth['status'] ?? '', ['error', 'overdue'], true)
        && $currentPath !== '/sync-log'
        && $currentPath !== '/account/password'
    ): ?>
        <div class="border-b <?= ($syncHealth['status'] === 'error') ? 'border-red-900/80 bg-red-950/40 text-red-200' : 'border-amber-900/70 bg-amber-950/30 text-amber-200' ?>">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 py-2 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div>
                    <?php if ($syncHealth['status'] === 'error'): ?>
                        <strong>Last Unsplash sync failed</strong><?= !empty($syncHealth['error_message']) ? ': ' . $e((string) $syncHealth['error_message']) : '.' ?>
                    <?php else: ?>
                        <strong>Sync overdue:</strong> Last successful sync was
                        <?= $syncHealth['last_success_at'] ? $e((string) $syncHealth['last_success_at']) . ' UTC' : 'more than 26 hours ago' ?>.
                    <?php endif; ?>
                </div>
                <a href="/sync-log" class="underline underline-offset-4 font-medium hover:text-white">Inspect Sync Log &rarr;</a>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<main class="flex-1">
    <?= $content ?>
</main>
</body>
</html>
