<?php

declare(strict_types=1);

/**
 * Portfolio-Wide Performance Trend template: Lifetime KPIs, Dual-Axis
 * Portfolio Views/Downloads Trend Chart, and Top Driving Photos in Window.
 *
 * @var array<string, mixed> $trend
 * @var array<string, mixed> $currentUser
 * @var array<int, string> $enabledWindows
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

$summary = $trend['summary'];
$dataSpan = $trend['data_span'];
$window = (string) $trend['window'];
$topDrivers = $trend['top_drivers'] ?? [];

$windowLabel = match ($window) {
    '7' => 'Last 7 Days',
    '90' => 'Last 90 Days',
    'all' => 'All Data Available',
    default => 'Last 30 Days',
};

$firstStatDate = $dataSpan['first_stat_date'] ?? null;

$windowButtons = [
    ['key' => '7', 'label' => '7D', 'min_days' => 7],
    ['key' => '30', 'label' => '30D', 'min_days' => 30],
    ['key' => '90', 'label' => '90D', 'min_days' => 90],
    ['key' => 'all', 'label' => 'All Data Available', 'min_days' => 0],
];

$infoIcon = static function (string $text) use ($e): string {
    return '<span tabindex="0" role="button" aria-label="' . $e($text) . '" data-tooltip="' . $e($text) . '"'
        . ' class="inline-flex items-center justify-center w-3.5 h-3.5 rounded-full border border-slate-600 text-[9px] font-semibold leading-none text-slate-400 hover:border-emerald-400 hover:text-emerald-300 focus:border-emerald-400 focus:text-emerald-300 focus:outline-none cursor-help shrink-0 transition normal-case">i</span>';
};
?>
<div
    id="portfolio-trend-app"
    data-initial-days="<?= $e($window) ?>"
    class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6"
>
    <!-- Header -->
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-white">Portfolio-Wide Performance</h1>
            <p class="text-sm text-slate-400 mt-0.5">
                <?php if (!empty($currentUser['unsplash_username'])): ?>
                    Tracking <span class="text-emerald-400 font-medium">@<?= $e((string) $currentUser['unsplash_username']) ?></span> ·
                <?php endif; ?>
                Aggregate daily views, downloads, and cumulative growth across all active photos
                <?php if ($firstStatDate !== null): ?>
                    · <span class="text-slate-500">Data available since <?= $e((string) $firstStatDate) ?></span>
                <?php endif; ?>
            </p>
        </div>
        <div class="text-xs text-slate-400 tabular-nums">
            <?= number_format((int) $summary['total_photos']) ?> active photos tracked
        </div>
    </div>

    <!-- Lifetime Portfolio KPIs -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-400">Lifetime Views</div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((int) $summary['lifetime_views']) ?>
            </div>
        </div>
        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-400">Lifetime Downloads</div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((int) $summary['lifetime_downloads']) ?>
            </div>
        </div>
        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="text-xs font-medium uppercase tracking-wider text-slate-400">Lifetime Likes</div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((int) $summary['lifetime_likes']) ?>
            </div>
        </div>
        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="inline-flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-slate-400">
                Lifetime DL Rate
                <?= $infoIcon('All-time portfolio conversion rate: (Lifetime Downloads ÷ Lifetime Views) × 100.') ?>
            </div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((float) $summary['lifetime_download_rate'], 2) ?>%
            </div>
        </div>
    </div>

    <!-- Portfolio Trend Chart Card -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <div>
                <h2 class="text-sm font-semibold text-white">Portfolio Trend Over Time</h2>
                <p class="text-xs text-slate-400 mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span id="portfolio-window-label"><?= $e($windowLabel) ?></span>
                    <?php if ($firstStatDate !== null): ?>
                        <span class="text-slate-600">&middot;</span>
                        <span class="text-slate-500 tabular-nums">Data available since <?= $e((string) $firstStatDate) ?></span>
                    <?php endif; ?>
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-1">
                    <?php foreach ($windowButtons as $btn): ?>
                        <?php
                        $isEnabled = in_array($btn['key'], $enabledWindows, true);
                        $isActive = $window === $btn['key'];
                        if (!$isEnabled) {
                            $btnClasses = 'bg-slate-900/40 text-slate-600 opacity-45 cursor-not-allowed';
                            $btnTitle = 'Requires at least ' . (int) $btn['min_days'] . ' days of tracked data';
                        } elseif ($isActive) {
                            $btnClasses = 'bg-emerald-500 text-slate-950 font-semibold';
                            $btnTitle = '';
                        } else {
                            $btnClasses = 'bg-slate-800/80 text-slate-300 hover:text-white';
                            $btnTitle = '';
                        }
                        ?>
                        <button
                            type="button"
                            data-portfolio-days="<?= $e($btn['key']) ?>"
                            <?= !$isEnabled ? 'disabled aria-disabled="true"' : '' ?>
                            <?= $btnTitle !== '' ? 'title="' . $e($btnTitle) . '"' : '' ?>
                            class="px-2.5 py-1 rounded-md text-xs transition <?= $btnClasses ?>"
                        ><?= $e($btn['label']) ?></button>
                    <?php endforeach; ?>
                </div>

                <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-1">
                    <button type="button" data-portfolio-mode="daily" class="px-2.5 py-1 rounded-md text-xs font-medium transition bg-slate-700 text-white">Daily</button>
                    <button type="button" data-portfolio-mode="cumulative" class="px-2.5 py-1 rounded-md text-xs font-medium transition text-slate-400 hover:text-white">Cumulative</button>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-5">
            <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Period Views
                    <?= $infoIcon('Sum of daily view deltas across all active photos in the selected window.') ?>
                </div>
                <div id="portfolio-period-views" class="text-xl font-semibold text-white tabular-nums mt-1">
                    <?= number_format((int) $summary['period_views']) ?>
                </div>
            </div>
            <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Period Downloads
                    <?= $infoIcon('Sum of daily download deltas across all active photos in the selected window.') ?>
                </div>
                <div id="portfolio-period-downloads" class="text-xl font-semibold text-white tabular-nums mt-1">
                    <?= number_format((int) $summary['period_downloads']) ?>
                </div>
            </div>
            <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Download Rate
                    <?= $infoIcon('Portfolio conversion efficiency in the selected window: (Period Downloads ÷ Period Views) × 100.') ?>
                </div>
                <div id="portfolio-period-rate" class="text-xl font-semibold text-white tabular-nums mt-1">
                    <?= number_format((float) $summary['period_download_rate'], 2) ?>%
                </div>
            </div>
            <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Daily Velocity
                    <?= $infoIcon('Average portfolio views earned per tracked day in the selected window.') ?>
                </div>
                <div id="portfolio-daily-velocity" class="text-xl font-semibold text-emerald-300 tabular-nums mt-1">
                    <?= number_format((float) $summary['daily_velocity'], 1) ?> / day
                </div>
            </div>
        </div>

        <div class="relative h-80">
            <div id="portfolio-trend-loading" class="hidden absolute inset-0 flex items-center justify-center bg-slate-900/60 z-10 text-xs text-slate-300">
                Loading trend…
            </div>
            <div id="portfolio-trend-empty" class="hidden absolute inset-0 flex items-center justify-center text-sm text-slate-400">
                No daily snapshots recorded in this window yet.
            </div>
            <canvas id="portfolio-trend-canvas"></canvas>
        </div>
    </div>

    <!-- Top Drivers in Selected Window -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/60 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-800 flex items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-white">Top Portfolio Drivers</h2>
                <p class="text-xs text-slate-400 mt-0.5">Photos contributing the largest share of portfolio views in the selected window.</p>
            </div>
            <a href="/" class="text-xs text-emerald-400 hover:text-emerald-300 font-medium transition">
                Full Leaderboard &rarr;
            </a>
        </div>
        <?php if ($topDrivers === []): ?>
            <div class="p-8 text-center text-xs text-slate-500">
                No photo snapshots recorded yet.
            </div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-slate-800 bg-slate-900/90 text-[11px] uppercase tracking-wider text-slate-400">
                            <th class="py-2.5 pl-4 pr-3 font-semibold">Photo</th>
                            <th class="py-2.5 px-3 text-right font-semibold">Period Views</th>
                            <th class="py-2.5 px-3 text-right font-semibold">Downloads</th>
                            <th class="py-2.5 px-3 text-right font-semibold">DL Rate</th>
                            <th class="py-2.5 pl-3 pr-4 text-right font-semibold">Portfolio Share</th>
                        </tr>
                    </thead>
                    <tbody id="portfolio-drivers-tbody" class="divide-y divide-slate-800/70 text-sm">
                        <?php foreach ($topDrivers as $driver): ?>
                            <?php
                            $title = $driver['description'] !== null && trim((string) $driver['description']) !== ''
                                ? (string) $driver['description']
                                : ucwords(str_replace('-', ' ', (string) $driver['slug']));
                            ?>
                            <tr class="hover:bg-slate-800/40 transition group">
                                <td class="py-2.5 pl-4 pr-3">
                                    <a href="/photo?id=<?= urlencode((string) $driver['photo_id']) ?>" class="flex items-center gap-3">
                                        <img
                                            src="<?= $e((string) $driver['thumb_url']) ?>"
                                            alt="<?= $e($title) ?>"
                                            loading="lazy"
                                            class="w-14 h-10 rounded-md object-cover bg-slate-800 shrink-0 ring-1 ring-slate-700/80 group-hover:ring-emerald-400/70 transition"
                                        >
                                        <span class="font-medium text-slate-100 group-hover:text-emerald-300 transition truncate max-w-xs sm:max-w-md">
                                            <?= $e($title) ?>
                                        </span>
                                    </a>
                                </td>
                                <td class="py-2.5 px-3 text-right font-semibold text-white tabular-nums">
                                    <?= number_format((int) $driver['period_views']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-200 tabular-nums">
                                    <?= number_format((int) $driver['period_downloads']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-300 tabular-nums">
                                    <?= number_format((float) $driver['download_rate'], 2) ?>%
                                </td>
                                <td class="py-2.5 pl-3 pr-4 text-right text-emerald-300 tabular-nums">
                                    <?= number_format((float) $driver['share_pct'], 1) ?>%
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
