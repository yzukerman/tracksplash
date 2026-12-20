<?php

declare(strict_types=1);

/**
 * New Releases Spotlight (Cohort & Launch Curve View).
 *
 * @var array<string, mixed> $cohorts
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

$windowDays = (int) $cohorts['window_days'];
$milestoneDay = (int) $cohorts['milestone_day'];
$trackingDays = (int) $cohorts['tracking_days'];
$isBaselineBuilding = (bool) $cohorts['is_baseline_building'];
$medians = $cohorts['medians'];
$photos = $cohorts['photos'];

$statusBadge = static function (string $status, string $label) use ($e): string {
    $classes = match ($status) {
        'outperforming' => 'border-emerald-700/80 bg-emerald-950/80 text-emerald-300',
        'on_track' => 'border-sky-700/80 bg-sky-950/80 text-sky-300',
        'slow_start' => 'border-amber-700/80 bg-amber-950/80 text-amber-300',
        default => 'border-slate-700 bg-slate-800/90 text-slate-300',
    };

    return '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium ' . $classes . '">'
        . $e($label) . '</span>';
};

$barColor = static function (string $status): string {
    return match ($status) {
        'outperforming' => 'bg-emerald-400',
        'on_track' => 'bg-sky-400',
        'slow_start' => 'bg-amber-400',
        default => 'bg-slate-500',
    };
};

$infoIcon = static function (string $text) use ($e): string {
    return '<span tabindex="0" role="button" aria-label="' . $e($text) . '" data-tooltip="' . $e($text) . '"'
        . ' class="inline-flex items-center justify-center w-3.5 h-3.5 rounded-full border border-slate-600 text-[9px] font-semibold leading-none text-slate-400 hover:border-emerald-400 hover:text-emerald-300 focus:border-emerald-400 focus:text-emerald-300 focus:outline-none cursor-help shrink-0 transition normal-case">i</span>';
};
?>
<div class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
    <!-- Header & Controls -->
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-white">New Releases Spotlight</h1>
            <p class="text-sm text-slate-400 mt-0.5">
                Compare recently uploaded photos against your portfolio's historical Day-N median trajectory.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <!-- Recency Window Selector -->
            <div class="flex items-center gap-1 bg-slate-900 border border-slate-800 rounded-lg p-1">
                <span class="text-[11px] uppercase tracking-wider text-slate-500 px-2">Uploaded</span>
                <?php foreach ([30, 60, 90] as $w): ?>
                    <a
                        href="/cohorts?window=<?= $w ?>&milestone=<?= $milestoneDay ?>"
                        class="px-2.5 py-1 rounded-md text-xs font-medium transition <?= $windowDays === $w ? 'bg-emerald-500 text-slate-950 font-semibold' : 'text-slate-300 hover:text-white' ?>"
                    >≤ <?= $w ?>d</a>
                <?php endforeach; ?>
            </div>

            <!-- Milestone Selector -->
            <div class="flex items-center gap-1 bg-slate-900 border border-slate-800 rounded-lg p-1">
                <span class="text-[11px] uppercase tracking-wider text-slate-500 px-2">Benchmark</span>
                <?php foreach ([7, 14, 30] as $m): ?>
                    <a
                        href="/cohorts?window=<?= $windowDays ?>&milestone=<?= $m ?>"
                        class="px-2.5 py-1 rounded-md text-xs font-medium transition <?= $milestoneDay === $m ? 'bg-slate-200 text-slate-950 font-semibold' : 'text-slate-300 hover:text-white' ?>"
                    >Day <?= $m ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Baseline Building Notice or Portfolio Median Benchmarks -->
    <?php if ($isBaselineBuilding): ?>
        <div class="rounded-xl border border-slate-700 bg-slate-900/70 px-4 py-3 text-sm text-slate-300 flex flex-wrap items-center justify-between gap-2">
            <div>
                <span class="font-semibold text-white">Baseline Building:</span>
                <?= $trackingDays ?> of 14 distinct tracking days collected. Performance status badges will unlock once 14+ days and at least <?= (int) $cohorts['min_benchmark_samples'] ?> historical cohort photos are recorded.
            </div>
            <span class="text-xs text-slate-400 tabular-nums"><?= $trackingDays ?> / 14 days</span>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <?php foreach ([7, 14, 30] as $m): ?>
            <?php
            $mData = $medians[$m] ?? ['views' => null, 'downloads' => null, 'sample_size' => 0];
            $isSelected = ($milestoneDay === $m);
            ?>
            <div class="rounded-xl border p-4 <?= $isSelected ? 'border-emerald-700/70 bg-slate-900' : 'border-slate-800 bg-slate-900/60' ?>">
                <div class="flex items-center justify-between text-xs">
                    <span class="inline-flex items-center gap-1.5 uppercase tracking-wider font-medium <?= $isSelected ? 'text-emerald-300' : 'text-slate-400' ?>">
                        Portfolio Day-<?= $m ?> Median
                        <?= $infoIcon('Historical median cumulative views reached by your tracked photos by Day ' . $m . ' after upload (n = photos with Day-' . $m . ' snapshot history).') ?>
                    </span>
                    <span class="text-slate-500 tabular-nums">n = <?= (int) $mData['sample_size'] ?></span>
                </div>
                <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                    <?= $mData['views'] !== null ? number_format((float) $mData['views']) . ' views' : 'Baseline Building' ?>
                </div>
                <div class="mt-1 text-xs text-slate-500 tabular-nums">
                    <?= $mData['downloads'] !== null ? number_format((float) $mData['downloads']) . ' median downloads' : 'Collecting cohort snapshots' ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Bar & Badge Legend -->
    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-400 px-1">
        <div class="flex flex-wrap items-center gap-4">
            <span class="inline-flex items-center gap-1.5">
                <span class="w-2.5 h-2.5 rounded-full bg-emerald-400"></span>
                Outperforming (&gt; 125%)
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="w-2.5 h-2.5 rounded-full bg-sky-400"></span>
                On Track (75–125%)
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="w-2.5 h-2.5 rounded-full bg-amber-400"></span>
                Slow Start (&lt; 75%)
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="inline-block w-0.5 h-3 bg-slate-300"></span>
                Portfolio Median (100%)
            </span>
        </div>
        <span class="text-slate-500">Bar scales to 150% of median</span>
    </div>

    <!-- Cohort Cards Grid -->
    <?php if ($photos === []): ?>
        <div class="rounded-xl border border-slate-800 bg-slate-900/60 p-12 text-center">
            <p class="text-sm font-medium text-slate-300">No photos uploaded in the last <?= $windowDays ?> days.</p>
            <p class="text-xs text-slate-500 mt-1">
                Try expanding the recency window to 60 or 90 days, or upload new photos to Unsplash to see them spotlighted here.
            </p>
            <?php if ($windowDays < 90): ?>
                <div class="mt-4 flex items-center justify-center gap-2">
                    <a href="/cohorts?window=60&milestone=<?= $milestoneDay ?>" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200 transition">Show ≤ 60 days</a>
                    <a href="/cohorts?window=90&milestone=<?= $milestoneDay ?>" class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200 transition">Show ≤ 90 days</a>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
            <?php foreach ($photos as $photo): ?>
                <?php
                $photoUrl = '/photo?id=' . urlencode((string) $photo['photo_id']) . '&from=cohorts';
                $title = $photo['description'] !== null && trim((string) $photo['description']) !== ''
                    ? (string) $photo['description']
                    : ucwords(str_replace('-', ' ', (string) $photo['slug']));
                $pct = $photo['pct_of_median'];
                $barWidth = $pct !== null ? min(100.0, max(4.0, ((float) $pct / 150.0) * 100.0)) : 0.0;
                $medianMarkerPct = (100.0 / 150.0) * 100.0; // 100% median sits at 66.7% of the bar
                ?>
                <a
                    href="<?= $e($photoUrl) ?>"
                    class="group rounded-xl border border-slate-800 bg-slate-900/70 hover:border-slate-700 overflow-hidden flex flex-col transition shadow-sm hover:shadow-lg hover:shadow-slate-950/60"
                >
                    <div class="relative aspect-[16/10] bg-slate-800 overflow-hidden">
                        <img
                            src="<?= $e((string) $photo['thumb_url']) ?>"
                            alt="<?= $e($title) ?>"
                            loading="lazy"
                            class="w-full h-full object-cover group-hover:scale-[1.02] transition duration-300"
                        >
                        <div class="absolute top-3 left-3">
                            <span class="px-2 py-0.5 rounded-full bg-slate-950/80 backdrop-blur border border-slate-700/80 text-xs font-medium text-slate-200 tabular-nums">
                                <?= (int) $photo['age_days'] ?>d old
                            </span>
                        </div>
                        <div class="absolute top-3 right-3">
                            <?= $statusBadge((string) $photo['status'], (string) $photo['status_label']) ?>
                        </div>
                    </div>

                    <div class="p-4 flex-1 flex flex-col justify-between gap-4">
                        <div>
                            <h2 class="text-sm font-semibold text-white group-hover:text-emerald-300 transition truncate">
                                <?= $e($title) ?>
                            </h2>
                            <p class="text-xs text-slate-500 mt-0.5 tabular-nums">
                                Uploaded <?= $e(substr((string) $photo['uploaded_at'], 0, 10)) ?> ·
                                <?= number_format((int) $photo['current_views']) ?> views ·
                                <?= number_format((int) $photo['current_downloads']) ?> downloads
                            </p>
                        </div>

                        <!-- Progress Bar vs. Portfolio Median -->
                        <div>
                            <div class="flex items-center justify-between text-xs mb-1.5">
                                <span class="inline-flex items-center gap-1.5 text-slate-400">
                                    Day <?= (int) $photo['benchmark_day'] ?> vs. median
                                    <?= $infoIcon('Compares this photo\'s cumulative views at Day ' . (int) $photo['benchmark_day'] . ' against your portfolio\'s historical Day-' . (int) $photo['benchmark_day'] . ' median. Green >125% (Outperforming), Blue 75–125% (On Track), Amber <75% (Slow Start). Vertical tick marks 100% median.') ?>
                                </span>
                                <span class="font-medium text-slate-200 tabular-nums">
                                    <?php if ($pct !== null && $photo['benchmark_median_views'] !== null): ?>
                                        <?= number_format((float) $pct, 0) ?>%
                                        <span class="text-slate-500 font-normal">
                                            (<?= number_format((int) ($photo['photo_benchmark_views'] ?? 0)) ?> / <?= number_format((float) $photo['benchmark_median_views']) ?>)
                                        </span>
                                    <?php else: ?>
                                        <span class="text-slate-500">Baseline building</span>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="relative h-2 rounded-full bg-slate-800 overflow-hidden">
                                <?php if ($pct !== null): ?>
                                    <div
                                        class="h-full rounded-full <?= $barColor((string) $photo['status']) ?>"
                                        style="width: <?= number_format($barWidth, 1) ?>%"
                                    ></div>
                                    <div
                                        class="absolute top-0 bottom-0 w-0.5 bg-slate-300/80"
                                        style="left: <?= number_format($medianMarkerPct, 1) ?>%"
                                        title="100% Portfolio Median"
                                    ></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Milestones Mini-Strip -->
                        <div class="grid grid-cols-3 gap-2 pt-2 border-t border-slate-800/80 text-center">
                            <?php foreach ([7, 14, 30] as $m): ?>
                                <?php $ms = $photo['milestones'][$m]; ?>
                                <div class="rounded-lg bg-slate-950/60 px-2 py-1.5">
                                    <div class="text-[10px] uppercase tracking-wider text-slate-500">
                                        Day <?= $m ?><?= !$ms['reached'] ? ' (d' . (int) $ms['effective_day'] . ')' : '' ?>
                                    </div>
                                    <div class="text-xs font-semibold tabular-nums mt-0.5 <?= $ms['reached'] ? 'text-slate-100' : 'text-slate-400' ?>">
                                        <?= $ms['views'] !== null ? number_format((int) $ms['views']) : '—' ?>
                                    </div>
                                    <div class="text-[10px] text-slate-500 tabular-nums">
                                        <?= $ms['downloads'] !== null ? number_format((int) $ms['downloads']) . ' dl' : '' ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
