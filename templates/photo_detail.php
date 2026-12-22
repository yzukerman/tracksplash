<?php

declare(strict_types=1);

/**
 * Photo Detail Drill-Down with Dual-Axis Trend Chart and Day 1..30 Launch Curve.
 *
 * @var array<string, mixed> $trend
 * @var string|null $from
 * @var array<int, string>|null $enabledWindows
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

$photo = $trend['photo'];
$summary = $trend['summary'];
$window = (string) $trend['window'];
$fromCohorts = ($from ?? 'dashboard') === 'cohorts';
$ageDays = (int) $photo['age_days'];
$dataDays = (int) ($photo['data_days'] ?? 0);
$availableDays = min($ageDays, $dataDays);

if (!is_array($enabledWindows ?? null)) {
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
}

$title = $photo['description'] !== null && trim((string) $photo['description']) !== ''
    ? (string) $photo['description']
    : ucwords(str_replace('-', ' ', (string) $photo['slug']));

$windowLabel = match ($window) {
    '7' => 'Last 7 Days',
    '90' => 'Last 90 Days',
    'all' => 'All Data Available',
    default => 'Last 30 Days',
};

$firstStatDate = $photo['first_stat_date'] ?? null;

$windowButtons = [
    ['key' => '7', 'label' => '7D', 'min_age' => 7],
    ['key' => '30', 'label' => '30D', 'min_age' => 30],
    ['key' => '90', 'label' => '90D', 'min_age' => 90],
    ['key' => 'all', 'label' => 'All Data Available', 'min_age' => 0],
];

$infoIcon = static function (string $text) use ($e): string {
    return '<span tabindex="0" role="button" aria-label="' . $e($text) . '" data-tooltip="' . $e($text) . '"'
        . ' class="inline-flex items-center justify-center w-3.5 h-3.5 rounded-full border border-slate-600 text-[9px] font-semibold leading-none text-slate-400 hover:border-emerald-400 hover:text-emerald-300 focus:border-emerald-400 focus:text-emerald-300 focus:outline-none cursor-help shrink-0 transition normal-case">i</span>';
};
?>
<div
    id="photo-trend-app"
    data-photo-id="<?= $e((string) $photo['photo_id']) ?>"
    data-initial-days="<?= $e($window) ?>"
    class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6"
>
    <!-- Breadcrumb -->
    <div class="flex items-center justify-between gap-4 text-xs text-slate-400">
        <div class="flex items-center gap-2">
            <?php if ($fromCohorts): ?>
                <a href="/cohorts" class="hover:text-white transition">&larr; New Releases</a>
            <?php else: ?>
                <a href="/" class="hover:text-white transition">&larr; Dashboard</a>
            <?php endif; ?>
            <span>/</span>
            <span class="text-slate-200 truncate max-w-xs"><?= $e((string) $photo['photo_id']) ?></span>
        </div>
        <span class="tabular-nums"><?= (int) $photo['age_days'] ?> days live</span>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        <!-- Left Column: Photo Preview & Metadata -->
        <div class="lg:col-span-4 space-y-4">
            <div class="rounded-xl border border-slate-800 bg-slate-900/70 overflow-hidden">
                <div class="bg-slate-950 flex items-center justify-center">
                    <img
                        src="<?= $e((string) $photo['thumb_url']) ?>"
                        alt="<?= $e($title) ?>"
                        class="w-full max-h-[380px] object-cover"
                    >
                </div>
                <div class="p-4 space-y-3">
                    <div>
                        <h1 class="text-lg font-semibold text-white leading-snug"><?= $e($title) ?></h1>
                        <p class="text-xs text-slate-500 mt-1 break-all">
                            Slug: <?= $e((string) $photo['slug']) ?>
                        </p>
                    </div>

                    <dl class="grid grid-cols-2 gap-2 pt-2 border-t border-slate-800 text-xs">
                        <div>
                            <dt class="text-slate-500">Uploaded (UTC)</dt>
                            <dd class="text-slate-200 tabular-nums mt-0.5"><?= $e((string) $photo['uploaded_at']) ?></dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">First Tracked</dt>
                            <dd class="text-slate-200 tabular-nums mt-0.5"><?= $e(substr((string) $photo['first_seen_at'], 0, 10)) ?></dd>
                        </div>
                    </dl>

                    <?php if (!empty($photo['topics'])): ?>
                        <div class="pt-2 border-t border-slate-800 space-y-1.5">
                            <div class="text-[11px] uppercase tracking-wider text-slate-500">Topics</div>
                            <div class="flex flex-wrap gap-1.5">
                                <?php foreach ($photo['topics'] as $topic): ?>
                                    <a
                                        href="/?topic=<?= urlencode((string) $topic['slug']) ?>"
                                        class="px-2 py-0.5 rounded-md text-xs font-medium bg-emerald-950/70 text-emerald-300 border border-emerald-800/50 hover:bg-emerald-900/60 transition"
                                    ><?= $e((string) $topic['title']) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($photo['tags'])): ?>
                        <div class="pt-2 border-t border-slate-800 space-y-1.5">
                            <div class="text-[11px] uppercase tracking-wider text-slate-500">Tags</div>
                            <div class="flex flex-wrap gap-1.5">
                                <?php foreach ($photo['tags'] as $tag): ?>
                                    <a
                                        href="/?tag=<?= urlencode((string) $tag['slug']) ?>"
                                        class="px-2 py-0.5 rounded-md text-xs bg-slate-800 text-slate-300 hover:text-white hover:bg-slate-700 transition"
                                    ><?= $e((string) $tag['title']) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($photo['unsplash_url'])): ?>
                        <a
                            href="<?= $e((string) $photo['unsplash_url']) ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="w-full inline-flex items-center justify-center gap-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 border border-slate-700 px-3 py-2 text-xs font-medium text-white transition"
                        >
                            Open on Unsplash &#8599;
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Lifetime Reference Card -->
            <div class="rounded-xl border border-slate-800 bg-slate-900/60 p-4">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-3">Lifetime Totals</h2>
                <div class="grid grid-cols-2 gap-3 text-sm">
                    <div class="rounded-lg bg-slate-950/70 p-3">
                        <div class="text-xs text-slate-500">Views</div>
                        <div class="text-lg font-semibold text-white tabular-nums mt-0.5">
                            <?= number_format((int) $summary['lifetime_views']) ?>
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 p-3">
                        <div class="text-xs text-slate-500">Downloads</div>
                        <div class="text-lg font-semibold text-white tabular-nums mt-0.5">
                            <?= number_format((int) $summary['lifetime_downloads']) ?>
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 p-3">
                        <div class="text-xs text-slate-500">Likes</div>
                        <div class="text-lg font-semibold text-white tabular-nums mt-0.5">
                            <?= number_format((int) $summary['lifetime_likes']) ?>
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 p-3">
                        <div class="inline-flex items-center gap-1.5 text-xs text-slate-500">
                            Collections
                            <?= $infoIcon('Total Unsplash public collections including this photo (related_collections.total).') ?>
                        </div>
                        <div class="text-lg font-semibold text-white tabular-nums mt-0.5">
                            <?= ($summary['lifetime_collections'] ?? null) !== null ? number_format((int) $summary['lifetime_collections']) : '&mdash;' ?>
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 p-3 col-span-2">
                        <div class="inline-flex items-center gap-1.5 text-xs text-slate-500">
                            Lifetime DL Rate
                            <?= $infoIcon('All-time download conversion rate: (Lifetime Downloads ÷ Lifetime Views) × 100.') ?>
                        </div>
                        <div class="text-lg font-semibold text-white tabular-nums mt-0.5">
                            <?= number_format((float) $summary['lifetime_download_rate'], 2) ?>%
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Column: Period Summary + Dual-Axis Chart + Launch Curve -->
        <div class="lg:col-span-8 space-y-6">
            <!-- Period Summary Cards -->
            <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <div>
                        <h2 class="text-sm font-semibold text-white">Performance Trend</h2>
                        <p class="text-xs text-slate-400 mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5">
                            <span id="metric-window-label"><?= $e($windowLabel) ?></span>
                            <?php if ($firstStatDate !== null): ?>
                                <span class="text-slate-600">&middot;</span>
                                <span class="text-slate-500 tabular-nums">Data available since <?= $e((string) $firstStatDate) ?></span>
                            <?php endif; ?>
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <!-- Age-Gated Window Toggles -->
                        <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-1">
                            <?php foreach ($windowButtons as $btn): ?>
                                <?php
                                $isEnabled = in_array($btn['key'], $enabledWindows, true);
                                $isActive = $window === $btn['key'];
                                if (!$isEnabled) {
                                    $btnClasses = 'bg-slate-900/40 text-slate-600 opacity-45 cursor-not-allowed';
                                    $btnTitle = 'Requires at least ' . (int) $btn['min_age'] . ' days of tracked data';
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
                                    data-trend-days="<?= $e($btn['key']) ?>"
                                    <?= !$isEnabled ? 'disabled aria-disabled="true"' : '' ?>
                                    <?= $btnTitle !== '' ? 'title="' . $e($btnTitle) . '"' : '' ?>
                                    class="px-2.5 py-1 rounded-md text-xs transition <?= $btnClasses ?>"
                                ><?= $e($btn['label']) ?></button>
                            <?php endforeach; ?>
                        </div>

                        <!-- Daily vs Cumulative Toggle -->
                        <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-1">
                            <button type="button" data-trend-mode="daily" class="px-2.5 py-1 rounded-md text-xs font-medium transition bg-slate-700 text-white">Daily</button>
                            <button type="button" data-trend-mode="cumulative" class="px-2.5 py-1 rounded-md text-xs font-medium transition text-slate-400 hover:text-white">Cumulative</button>
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-5">
                    <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                        <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                            Period Views
                            <?= $infoIcon('Sum of daily view deltas earned by this photo during the selected window (7D, 30D, 90D, or All Data Available).') ?>
                        </div>
                        <div id="metric-period-views" class="text-xl font-semibold text-white tabular-nums mt-1">
                            <?= number_format((int) $summary['period_views']) ?>
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                        <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                            Period Downloads
                            <?= $infoIcon('Sum of daily download deltas earned by this photo during the selected window.') ?>
                        </div>
                        <div id="metric-period-downloads" class="text-xl font-semibold text-white tabular-nums mt-1">
                            <?= number_format((int) $summary['period_downloads']) ?>
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                        <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                            Download Rate
                            <?= $infoIcon('Conversion efficiency in the selected window: (Period Downloads ÷ Period Views) × 100.') ?>
                        </div>
                        <div id="metric-period-rate" class="text-xl font-semibold text-white tabular-nums mt-1">
                            <?= number_format((float) $summary['period_download_rate'], 2) ?>%
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3">
                        <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                            Daily Velocity
                            <?= $infoIcon('Period Views divided by active days in the selected window (counting only days since upload for newer photos).') ?>
                        </div>
                        <div id="metric-daily-velocity" class="text-xl font-semibold text-emerald-300 tabular-nums mt-1">
                            <?= number_format((float) $summary['daily_velocity'], 1) ?> / day
                        </div>
                    </div>
                    <div class="rounded-lg bg-slate-950/70 border border-slate-800/70 p-3 col-span-2 sm:col-span-1">
                        <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                            Collections &Delta;
                            <?= $infoIcon('Net change in public Unsplash collections including this photo during the selected window.') ?>
                        </div>
                        <?php $pColl = (int) ($summary['period_collections'] ?? 0); ?>
                        <div id="metric-period-collections" class="text-xl font-semibold tabular-nums mt-1 <?= $pColl > 0 ? 'text-emerald-300' : ($pColl < 0 ? 'text-rose-300' : 'text-white') ?>">
                            <?= ($pColl > 0 ? '+' : '') . number_format($pColl) ?>
                        </div>
                    </div>
                </div>

                <!-- Dual-Axis Chart Container -->
                <div class="relative h-80">
                    <div id="photo-trend-loading" class="hidden absolute inset-0 flex items-center justify-center bg-slate-900/60 z-10 text-xs text-slate-300">
                        Loading trend…
                    </div>
                    <div id="photo-trend-empty" class="hidden absolute inset-0 flex items-center justify-center text-sm text-slate-400">
                        No daily snapshots recorded in this window yet.
                    </div>
                    <canvas id="photo-trend-canvas"></canvas>
                </div>
            </div>

            <!-- Collection Membership Trend -->
            <div id="collections-trend-section" class="hidden rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <div>
                        <h2 class="inline-flex items-center gap-1.5 text-sm font-semibold text-white">
                            Collection Membership Trend
                            <?= $infoIcon('Tracks how many Unsplash public collections include this photo over time (Daily shows net additions/removals; Cumulative shows total collections).') ?>
                        </h2>
                        <p class="text-xs text-slate-400 mt-0.5">Public collection inclusions over the selected window.</p>
                    </div>
                </div>
                <div class="relative h-56">
                    <canvas id="collections-trend-canvas"></canvas>
                </div>
            </div>

            <!-- Day 1..30 Launch Curve vs. Portfolio Median -->
            <div id="cohort-curve-section" class="hidden rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <div>
                        <h2 class="inline-flex items-center gap-1.5 text-sm font-semibold text-white">
                            First-30-Day Launch Curve
                            <?= $infoIcon('Plots this photo\'s cumulative views from Day 1 to Day 30 after upload against your portfolio\'s historical day-by-day median.') ?>
                        </h2>
                        <p class="text-xs text-slate-400 mt-0.5">Cumulative views from Day 1 to Day 30 vs. your portfolio's historical median.</p>
                    </div>
                </div>
                <p id="cohort-curve-note" class="hidden mb-3 text-xs text-amber-300/90 bg-amber-950/40 border border-amber-900/60 rounded-lg px-3 py-2"></p>
                <div class="relative h-64">
                    <canvas id="cohort-curve-canvas"></canvas>
                </div>
            </div>
        </div>
    </div>
</div>
