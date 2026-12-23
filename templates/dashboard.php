<?php

declare(strict_types=1);

/**
 * Main Dashboard template: Portfolio KPI Strip, New vs. Backlist Split Bar,
 * Sticky Filter Bar, and Sortable Period Delta Leaderboard.
 *
 * @var array<string, mixed> $summary
 * @var array<int, array<string, mixed>> $leaderboard
 * @var array{start: string, end: string, days: int, preset: string, age: string, sort: string, dir: string, q: string, min_data_days?: ?int} $filters
 * @var array<string, mixed> $currentUser
 * @var array{first_stat_date: ?string, last_stat_date: ?string, data_days: int}|null $dataSpan
 * @var array<int, string>|null $enabledPresets
 * @var array<int, string>|null $availableDates
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

$dataSpan = is_array($dataSpan ?? null) ? $dataSpan : ['first_stat_date' => null, 'last_stat_date' => null, 'data_days' => 0];
$portfolioDataDays = (int) ($dataSpan['data_days'] ?? 0);
if (!is_array($enabledPresets ?? null)) {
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
}

$buildUrl = static function (array $overrides = []) use ($filters): string {
    $params = array_merge([
        'start' => $filters['start'],
        'end' => $filters['end'],
        'age' => $filters['age'],
        'sort' => $filters['sort'],
        'dir' => $filters['dir'],
        'q' => $filters['q'],
        'tag' => $filters['tag'] ?? '',
        'topic' => $filters['topic'] ?? '',
    ], $overrides);

    if (isset($overrides['preset']) && $overrides['preset'] !== 'custom') {
        unset($params['start'], $params['end']);
    } else {
        unset($params['preset']);
    }

    if (($params['age'] ?? 'all') === 'all') {
        unset($params['age']);
    }
    if (($params['q'] ?? '') === '') {
        unset($params['q']);
    }
    if (($params['tag'] ?? '') === '') {
        unset($params['tag']);
    }
    if (($params['topic'] ?? '') === '') {
        unset($params['topic']);
    }

    $qs = http_build_query($params);
    return $qs !== '' ? '/?' . $qs : '/';
};

$renderDeltaBadge = static function (?float $pct, string $suffix = '%', bool $isPoints = false) use ($e): string {
    if ($pct === null) {
        return '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-800 text-slate-400">New</span>';
    }
    if (abs($pct) < 0.005) {
        return '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-slate-800 text-slate-400">0' . $e($suffix) . '</span>';
    }
    $positive = $pct > 0;
    $sign = $positive ? '+' : '';
    $decimals = $isPoints ? 2 : 1;
    $classes = $positive
        ? 'bg-emerald-950/80 text-emerald-300 border border-emerald-800/60'
        : 'bg-rose-950/70 text-rose-300 border border-rose-800/60';

    return '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium tabular-nums ' . $classes . '">'
        . $sign . number_format($pct, $decimals) . $e($suffix) . '</span>';
};

$infoIcon = static function (string $text) use ($e): string {
    return '<span tabindex="0" role="button" aria-label="' . $e($text) . '" data-tooltip="' . $e($text) . '"'
        . ' class="inline-flex items-center justify-center w-3.5 h-3.5 rounded-full border border-slate-600 text-[9px] font-semibold leading-none text-slate-400 hover:border-emerald-400 hover:text-emerald-300 focus:border-emerald-400 focus:text-emerald-300 focus:outline-none cursor-help shrink-0 transition normal-case">i</span>';
};

$sortLink = static function (string $column, string $label, ?string $tooltip = null) use ($filters, $buildUrl, $e, $infoIcon): string {
    $isCurrent = $filters['sort'] === $column;
    $nextDir = ($isCurrent && $filters['dir'] === 'desc') ? 'asc' : 'desc';
    $arrow = $isCurrent ? ($filters['dir'] === 'asc' ? ' ↑' : ' ↓') : '';
    $textClass = $isCurrent ? 'text-emerald-300' : 'text-slate-400 hover:text-white';

    $html = '<span class="inline-flex items-center gap-1.5">'
        . '<a href="' . $e($buildUrl(['sort' => $column, 'dir' => $nextDir])) . '" class="inline-flex items-center gap-1 transition ' . $textClass . '">'
        . $e($label) . '<span class="text-xs">' . $arrow . '</span></a>';
    if ($tooltip !== null) {
        $html .= $infoIcon($tooltip);
    }
    $html .= '</span>';

    return $html;
};

$newShare = (float) ($summary['new_views_share_pct'] ?? 0.0);
$backlistShare = (float) ($summary['backlist_views_share_pct'] ?? 0.0);
$hasViews = ((int) ($summary['period_views'] ?? 0)) > 0;
$range = $summary['range'];
?>
<div class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
    <!-- Portfolio Header -->
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-white">Portfolio Performance</h1>
            <p class="text-sm text-slate-400 mt-0.5">
                <?php if (!empty($currentUser['unsplash_username'])): ?>
                    Tracking <span class="text-emerald-400 font-medium">@<?= $e((string) $currentUser['unsplash_username']) ?></span> ·
                <?php endif; ?>
                <?= $e((string) $range['start']) ?> to <?= $e((string) $range['end']) ?>
                (<?= (int) $range['days'] ?> <?= (int) $range['days'] === 1 ? 'day' : 'days' ?>, vs. <?= $e((string) $range['prev_start']) ?> – <?= $e((string) $range['prev_end']) ?>)
                <?php if (!empty($dataSpan['first_stat_date'])): ?>
                    · <span class="text-slate-500">Data available since <?= $e((string) $dataSpan['first_stat_date']) ?></span>
                <?php endif; ?>
            </p>
        </div>
        <div class="text-xs text-slate-400 tabular-nums">
            <?= number_format((int) $summary['total_photos']) ?> tracked photos ·
            <span class="text-emerald-300"><?= number_format((int) $summary['new_photos_count']) ?> uploaded ≤ 30d</span>
        </div>
    </div>

    <!-- Concept 1: KPI Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="inline-flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-slate-400">
                    Period Views
                    <?= $infoIcon('Total new views earned across your portfolio in the selected date range (sum of daily deltas). Badge shows % change vs. the preceding period of equal length.') ?>
                </span>
                <?= $renderDeltaBadge($summary['views_change_pct']) ?>
            </div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((int) $summary['period_views']) ?>
            </div>
            <div class="mt-1 text-xs text-slate-500 tabular-nums">
                Prior period: <?= number_format((int) $summary['prev_period_views']) ?>
            </div>
        </div>

        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="inline-flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-slate-400">
                    Period Downloads
                    <?= $infoIcon('Total new downloads earned in the selected date range. Badge shows % change vs. the immediately preceding period of equal length.') ?>
                </span>
                <?= $renderDeltaBadge($summary['downloads_change_pct']) ?>
            </div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((int) $summary['period_downloads']) ?>
            </div>
            <div class="mt-1 text-xs text-slate-500 tabular-nums">
                Prior period: <?= number_format((int) $summary['prev_period_downloads']) ?>
            </div>
        </div>

        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="inline-flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-slate-400">
                    Avg. Download Rate
                    <?= $infoIcon('Conversion efficiency across the selected range: (Period Downloads ÷ Period Views) × 100. Badge shows percentage-point difference vs. the prior period.') ?>
                </span>
                <?= $renderDeltaBadge($summary['download_rate_diff_pts'], ' pts', true) ?>
            </div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format((float) $summary['download_rate'], 2) ?>%
            </div>
            <div class="mt-1 text-xs text-slate-500 tabular-nums">
                Prior period: <?= number_format((float) $summary['prev_download_rate'], 2) ?>%
            </div>
        </div>

        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="flex items-center justify-between gap-2">
                <span class="inline-flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-slate-400">
                    New Photo Share
                    <?= $infoIcon('Percentage of selected-period views generated by photos uploaded in the last 30 days (vs. older backlist photos). Badge shows percentage-point change vs. prior period.') ?>
                </span>
                <?= $renderDeltaBadge($summary['new_share_diff_pts'], ' pts', false) ?>
            </div>
            <div class="mt-2 text-2xl font-semibold text-white tabular-nums">
                <?= number_format($newShare, 1) ?>%
            </div>
            <div class="mt-1 text-xs text-slate-500 tabular-nums">
                <?= number_format((int) $summary['new_views']) ?> views from ≤ 30d uploads
            </div>
        </div>
    </div>

    <!-- Concept 1 Visual Anchor: New vs. Backlist Stacked Share Bar -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/50 px-4 py-3">
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs mb-2">
            <div class="flex items-center gap-4">
                <span class="inline-flex items-center gap-1.5 text-slate-200 font-medium">
                    <span class="w-2.5 h-2.5 rounded-sm bg-emerald-400"></span>
                    New Releases (≤ 30d): <span class="tabular-nums text-emerald-300"><?= number_format($newShare, 1) ?>%</span>
                    <span class="text-slate-500 tabular-nums">(<?= number_format((int) $summary['new_views']) ?> views)</span>
                    <?= $infoIcon('Shows how much of your current traffic comes from recent uploads (≤ 30 days old) versus your evergreen backlist (> 30 days old).') ?>
                </span>
                <span class="inline-flex items-center gap-1.5 text-slate-300">
                    <span class="w-2.5 h-2.5 rounded-sm bg-slate-600"></span>
                    Backlist (&gt; 30d): <span class="tabular-nums text-slate-200"><?= number_format($backlistShare, 1) ?>%</span>
                    <span class="text-slate-500 tabular-nums">(<?= number_format((int) $summary['backlist_views']) ?> views)</span>
                </span>
            </div>
            <a href="/cohorts" class="text-emerald-400 hover:text-emerald-300 font-medium transition">
                Inspect New Releases Spotlight &rarr;
            </a>
        </div>
        <div class="h-2.5 w-full rounded-full bg-slate-800 overflow-hidden flex">
            <?php if ($hasViews): ?>
                <div class="bg-emerald-400 h-full transition-all" style="width: <?= $newShare ?>%"></div>
                <div class="bg-slate-600 h-full transition-all" style="width: <?= $backlistShare ?>%"></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Portfolio-Wide Trend Chart -->
    <div
        id="portfolio-trend-app"
        data-initial-days="<?= $e($filters['preset'] === 'custom' ? 'all' : $filters['preset']) ?>"
        data-start="<?= $e((string) $range['start']) ?>"
        data-end="<?= $e((string) $range['end']) ?>"
        data-dashboard-drilldown="1"
        class="rounded-xl border border-slate-800 bg-slate-900/70 p-4"
    >
        <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
            <div>
                <h2 class="text-sm font-semibold text-white">Portfolio Trend Over Time</h2>
                <p class="text-xs text-slate-400 mt-0.5 tabular-nums">
                    <?= $e((string) $range['start']) ?> to <?= $e((string) $range['end']) ?> across all active photos
                    <span class="text-slate-600">&middot;</span>
                    <span class="text-slate-500">Click any day to isolate</span>
                </p>
            </div>
            <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-1">
                <button type="button" data-portfolio-mode="daily" class="px-2.5 py-1 rounded-md text-xs font-medium transition bg-slate-700 text-white">Daily</button>
                <button type="button" data-portfolio-mode="cumulative" class="px-2.5 py-1 rounded-md text-xs font-medium transition text-slate-400 hover:text-white">Cumulative</button>
            </div>
        </div>
        <div class="relative h-64">
            <div id="portfolio-trend-loading" class="hidden absolute inset-0 flex items-center justify-center bg-slate-900/60 z-10 text-xs text-slate-300">
                Loading trend…
            </div>
            <div id="portfolio-trend-empty" class="hidden absolute inset-0 flex items-center justify-center text-sm text-slate-400">
                No daily snapshots recorded in this range yet.
            </div>
            <canvas id="portfolio-trend-canvas"></canvas>
        </div>
        <div id="portfolio-range-comparison" class="hidden mt-3 pt-3 border-t border-slate-800/80 grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
            <div class="rounded-lg bg-slate-950/60 border border-slate-800/70 px-3 py-2">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Views (Start &rarr; End)
                    <?= $infoIcon('Compares cumulative portfolio views on the first day vs. the last day of the selected range, with total views gained and % growth.') ?>
                </div>
                <div id="cmp-views-range" class="mt-1 font-medium text-slate-100 tabular-nums"></div>
            </div>
            <div class="rounded-lg bg-slate-950/60 border border-slate-800/70 px-3 py-2">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Downloads (Start &rarr; End)
                    <?= $infoIcon('Compares cumulative portfolio downloads on the first day vs. the last day of the selected range, with total downloads gained and % growth.') ?>
                </div>
                <div id="cmp-downloads-range" class="mt-1 font-medium text-slate-100 tabular-nums"></div>
            </div>
            <div class="rounded-lg bg-slate-950/60 border border-slate-800/70 px-3 py-2">
                <div class="inline-flex items-center gap-1.5 text-[11px] uppercase tracking-wider text-slate-500">
                    Likes (Start &rarr; End)
                    <?= $infoIcon('Compares cumulative portfolio likes on the first day vs. the last day of the selected range, with total likes gained and % growth.') ?>
                </div>
                <div id="cmp-likes-range" class="mt-1 font-medium text-slate-100 tabular-nums"></div>
            </div>
        </div>
    </div>

    <!-- Concept 2: Sticky Filter Bar -->
    <div
        x-data="{ showCustom: false }"
        class="sticky top-14 z-20 rounded-xl border border-slate-800 bg-slate-900/95 backdrop-blur px-4 py-3 shadow-lg shadow-slate-950/60"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <!-- Date Presets -->
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs text-slate-500 mr-1 uppercase tracking-wider">Range</span>
                <?php
                $presetButtons = [
                    ['key' => '7', 'label' => '7D', 'min_days' => 7],
                    ['key' => '30', 'label' => '30D', 'min_days' => 30],
                    ['key' => '90', 'label' => '90D', 'min_days' => 90],
                    ['key' => 'all', 'label' => 'All Data Available', 'min_days' => 0],
                ];
                ?>
                <?php foreach ($presetButtons as $btn): ?>
                    <?php
                    $isEnabled = in_array($btn['key'], $enabledPresets, true);
                    $active = $filters['preset'] === $btn['key'];
                    ?>
                    <?php if (!$isEnabled): ?>
                        <span
                            aria-disabled="true"
                            title="Requires at least <?= (int) $btn['min_days'] ?> days of tracked data"
                            class="px-2.5 py-1 rounded-lg text-xs font-medium bg-slate-900/40 text-slate-600 opacity-45 cursor-not-allowed select-none"
                        ><?= $e($btn['label']) ?></span>
                    <?php else: ?>
                        <a
                            href="<?= $e($buildUrl(['preset' => $btn['key']])) ?>"
                            class="px-2.5 py-1 rounded-lg text-xs font-medium transition <?= $active ? 'bg-emerald-500 text-slate-950 font-semibold' : 'bg-slate-800 text-slate-300 hover:bg-slate-700 hover:text-white' ?>"
                        ><?= $e($btn['label']) ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
                <button
                    type="button"
                    @click="showCustom = !showCustom"
                    class="px-2.5 py-1 rounded-lg text-xs font-medium transition <?= $filters['preset'] === 'custom' ? 'bg-emerald-500 text-slate-950 font-semibold' : 'bg-slate-800 text-slate-300 hover:bg-slate-700 hover:text-white' ?>"
                >Custom</button>
            </div>

            <!-- Upload Age Filter Pills -->
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs text-slate-500 mr-1 uppercase tracking-wider">Age</span>
                <?php foreach (['all' => 'All', '30' => '≤ 30d', '60' => '≤ 60d', '90' => '≤ 90d'] as $ageVal => $ageLabel): ?>
                    <?php $active = $filters['age'] === $ageVal; ?>
                    <a
                        href="<?= $e($buildUrl(['age' => $ageVal])) ?>"
                        class="px-2.5 py-1 rounded-lg text-xs font-medium transition <?= $active ? 'bg-slate-200 text-slate-950 font-semibold' : 'bg-slate-800/80 text-slate-300 hover:bg-slate-700 hover:text-white' ?>"
                    ><?= $e($ageLabel) ?></a>
                <?php endforeach; ?>
            </div>

            <!-- Search Input -->
            <form method="GET" action="/" class="flex items-center gap-2 flex-1 sm:flex-initial min-w-[210px]">
                <input type="hidden" name="start" value="<?= $e($filters['start']) ?>">
                <input type="hidden" name="end" value="<?= $e($filters['end']) ?>">
                <?php if ($filters['age'] !== 'all'): ?>
                    <input type="hidden" name="age" value="<?= $e($filters['age']) ?>">
                <?php endif; ?>
                <input type="hidden" name="sort" value="<?= $e($filters['sort']) ?>">
                <input type="hidden" name="dir" value="<?= $e($filters['dir']) ?>">
                <?php if (!empty($filters['tag'])): ?>
                    <input type="hidden" name="tag" value="<?= $e((string) $filters['tag']) ?>">
                <?php endif; ?>
                <?php if (!empty($filters['topic'])): ?>
                    <input type="hidden" name="topic" value="<?= $e((string) $filters['topic']) ?>">
                <?php endif; ?>
                <input
                    type="search"
                    name="q"
                    value="<?= $e($filters['q']) ?>"
                    placeholder="Search description, slug, or tag…"
                    class="w-full sm:w-56 rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-white placeholder-slate-500 focus:border-emerald-400 focus:outline-none"
                >
                <button
                    type="submit"
                    class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-medium text-slate-200 transition"
                >Filter</button>
                <?php if ($filters['q'] !== ''): ?>
                    <a
                        href="<?= $e($buildUrl(['q' => ''])) ?>"
                        class="text-xs text-slate-400 hover:text-white"
                        title="Clear search"
                    >&times;</a>
                <?php endif; ?>
            </form>
        </div>

        <?php if (!empty($filters['tag']) || !empty($filters['topic'])): ?>
            <div class="mt-2.5 pt-2.5 border-t border-slate-800/80 flex flex-wrap items-center gap-2 text-xs">
                <span class="text-slate-500">Filtered by:</span>
                <?php if (!empty($filters['topic'])): ?>
                    <a
                        href="<?= $e($buildUrl(['topic' => ''])) ?>"
                        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-950/80 text-emerald-300 border border-emerald-800/60 hover:bg-emerald-900/60 transition"
                    >
                        <span>Topic: <?= $e((string) $filters['topic']) ?></span>
                        <span aria-hidden="true">&times;</span>
                    </a>
                <?php endif; ?>
                <?php if (!empty($filters['tag'])): ?>
                    <a
                        href="<?= $e($buildUrl(['tag' => ''])) ?>"
                        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-slate-800 text-slate-200 border border-slate-700 hover:bg-slate-700 transition"
                    >
                        <span>Tag: <?= $e((string) $filters['tag']) ?></span>
                        <span aria-hidden="true">&times;</span>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Custom Date Range Drawer -->
        <form
            id="custom-range-form"
            x-show="showCustom"
            x-cloak
            method="GET"
            action="/"
            data-available-dates="<?= $e(json_encode(array_values($availableDates ?? [])) ?: '[]') ?>"
            class="mt-3 pt-3 border-t border-slate-800 space-y-3 text-xs"
        >
            <?php if ($filters['age'] !== 'all'): ?>
                <input type="hidden" name="age" value="<?= $e($filters['age']) ?>">
            <?php endif; ?>
            <input type="hidden" name="sort" value="<?= $e($filters['sort']) ?>">
            <input type="hidden" name="dir" value="<?= $e($filters['dir']) ?>">
            <?php if ($filters['q'] !== ''): ?>
                <input type="hidden" name="q" value="<?= $e($filters['q']) ?>">
            <?php endif; ?>
            <?php if (!empty($filters['tag'])): ?>
                <input type="hidden" name="tag" value="<?= $e((string) $filters['tag']) ?>">
            <?php endif; ?>
            <?php if (!empty($filters['topic'])): ?>
                <input type="hidden" name="topic" value="<?= $e((string) $filters['topic']) ?>">
            <?php endif; ?>
            <div class="flex flex-wrap items-center gap-3">
                <label class="flex items-center gap-2 text-slate-300">
                    <span>Start</span>
                    <input
                        id="custom-range-start"
                        type="date"
                        name="start"
                        value="<?= $e($filters['start']) ?>"
                        <?= !empty($dataSpan['first_stat_date']) ? 'min="' . $e((string) $dataSpan['first_stat_date']) . '"' : '' ?>
                        <?= !empty($dataSpan['last_stat_date']) ? 'max="' . $e((string) $dataSpan['last_stat_date']) . '"' : '' ?>
                        required
                        class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-xs text-white focus:border-emerald-400 focus:outline-none"
                    >
                </label>
                <label class="flex items-center gap-2 text-slate-300">
                    <span>End</span>
                    <input
                        id="custom-range-end"
                        type="date"
                        name="end"
                        value="<?= $e($filters['end']) ?>"
                        <?= !empty($dataSpan['first_stat_date']) ? 'min="' . $e((string) $dataSpan['first_stat_date']) . '"' : '' ?>
                        <?= !empty($dataSpan['last_stat_date']) ? 'max="' . $e((string) $dataSpan['last_stat_date']) . '"' : '' ?>
                        required
                        class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1 text-xs text-white focus:border-emerald-400 focus:outline-none"
                    >
                </label>
                <button
                    type="submit"
                    class="px-3 py-1 rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold transition"
                >Apply Range</button>
                <span class="text-slate-500">Days without tracked snapshots are greyed out below.</span>
            </div>
            <div id="custom-range-calendar" class="max-w-xs rounded-xl border border-slate-800 bg-slate-950/80 p-3"></div>
        </form>
    </div>

    <!-- Period Delta Leaderboard Table -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/60 overflow-hidden">
        <?php if ($leaderboard === []): ?>
            <div class="p-12 text-center">
                <p class="text-sm font-medium text-slate-300">No photos match the selected filters.</p>
                <p class="text-xs text-slate-500 mt-1">
                    <?php if ((int) $summary['total_photos'] === 0): ?>
                        Once your Unsplash portfolio is synced via cron, photos and daily deltas will appear here.
                    <?php else: ?>
                        Try widening the upload age filter or clearing your search query.
                    <?php endif; ?>
                </p>
                <?php if ($filters['age'] !== 'all' || $filters['q'] !== ''): ?>
                    <a href="/" class="inline-block mt-4 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200 transition">
                        Reset filters
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="max-h-[75vh] overflow-auto">
                <?php
                $hasCollectionsData = false;
                foreach ($leaderboard as $lbRow) {
                    if (($lbRow['collections_total'] ?? null) !== null) {
                        $hasCollectionsData = true;
                        break;
                    }
                }
                ?>
                <table class="w-full text-left border-collapse">
                    <thead class="sticky top-0 z-10 bg-slate-900/95 backdrop-blur shadow-[0_1px_0_0_rgb(30,41,59)]">
                        <tr class="border-b border-slate-800 text-[11px] uppercase tracking-wider">
                            <th class="py-3 pl-4 pr-3 font-semibold"><?= $sortLink('uploaded_at', 'Photo / Uploaded') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('period_views', 'Period Views', 'Views earned strictly within the selected date range (sum of daily view deltas).') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('period_downloads', 'Downloads', 'Downloads earned strictly within the selected date range (sum of daily download deltas).') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('download_rate', 'DL Rate', 'Download conversion rate in the selected window: (Period Downloads ÷ Period Views) × 100.') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('daily_velocity', 'Velocity / d', 'Average views per active day in the selected range: Period Views ÷ Active Days. Photos uploaded mid-window only count days since upload.') ?></th>
                            <?php if ($hasCollectionsData): ?>
                                <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('collections_total', 'Collections', 'Number of Unsplash public collections including this photo (updated via rotating daily sync), plus net change in the selected period.') ?></th>
                            <?php endif; ?>
                            <th class="py-3 pl-3 pr-4 text-right font-semibold"><?= $sortLink('lifetime_views', 'Lifetime Views', 'Cumulative all-time Unsplash views from the latest snapshot (for context without dominating period rankings).') ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800/70 text-sm">
                        <?php foreach ($leaderboard as $row): ?>
                            <?php
                            $photoUrl = '/photo?id=' . urlencode((string) $row['photo_id']);
                            $title = $row['description'] !== null && trim((string) $row['description']) !== ''
                                ? (string) $row['description']
                                : ucwords(str_replace('-', ' ', (string) $row['slug']));
                            $uploadedShort = substr((string) $row['uploaded_at'], 0, 10);
                            $ageDays = (int) $row['age_days'];
                            $isNew = $ageDays <= 30;
                            $collectionsTotal = $row['collections_total'] ?? null;
                            $periodCollections = (int) ($row['period_collections'] ?? 0);
                            ?>
                            <tr class="hover:bg-slate-800/40 transition group">
                                <td class="py-2.5 pl-4 pr-3">
                                    <a href="<?= $e($photoUrl) ?>" class="flex items-center gap-3.5 min-w-[260px]">
                                        <img
                                            src="<?= $e((string) $row['thumb_url']) ?>"
                                            alt="<?= $e($title) ?>"
                                            loading="lazy"
                                            class="w-16 h-12 rounded-md object-cover bg-slate-800 shrink-0 ring-1 ring-slate-700/80 group-hover:ring-emerald-400/70 transition"
                                        >
                                        <div class="min-w-0">
                                            <div class="font-medium text-slate-100 group-hover:text-emerald-300 transition truncate max-w-xs sm:max-w-sm">
                                                <?= $e($title) ?>
                                            </div>
                                            <div class="mt-0.5 flex items-center gap-2 text-xs text-slate-500">
                                                <span class="tabular-nums"><?= $e($uploadedShort) ?></span>
                                                <span class="px-1.5 py-0.5 rounded text-[11px] font-medium tabular-nums <?= $isNew ? 'bg-emerald-950/80 text-emerald-300 border border-emerald-800/60' : 'bg-slate-800 text-slate-400' ?>">
                                                    <?= $ageDays ?>d old
                                                </span>
                                            </div>
                                        </div>
                                    </a>
                                </td>
                                <td class="py-2.5 px-3 text-right font-semibold text-white tabular-nums">
                                    <?= number_format((int) $row['period_views']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-200 tabular-nums">
                                    <?= number_format((int) $row['period_downloads']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-300 tabular-nums">
                                    <?= number_format((float) $row['download_rate'], 2) ?>%
                                </td>
                                <td class="py-2.5 px-3 text-right text-emerald-300/90 tabular-nums">
                                    <?= number_format((float) $row['daily_velocity'], 1) ?>
                                </td>
                                <?php if ($hasCollectionsData): ?>
                                    <td class="py-2.5 px-3 text-right tabular-nums">
                                        <?php if ($collectionsTotal !== null): ?>
                                            <span class="text-slate-200"><?= number_format((int) $collectionsTotal) ?></span>
                                            <?php if ($periodCollections !== 0): ?>
                                                <span class="ml-1 text-[11px] font-medium <?= $periodCollections > 0 ? 'text-emerald-300' : 'text-rose-300' ?>">
                                                    <?= ($periodCollections > 0 ? '+' : '') . number_format($periodCollections) ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-slate-600">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                                <td class="py-2.5 pl-3 pr-4 text-right text-slate-400 tabular-nums">
                                    <?= number_format((int) $row['lifetime_views']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-2.5 border-t border-slate-800/80 bg-slate-900/80 text-xs text-slate-500 flex flex-wrap items-center justify-between gap-2">
                <span>
                    Showing <?= number_format(count($leaderboard)) ?> <?= count($leaderboard) === 1 ? 'photo' : 'photos' ?>
                    <?php if (!empty($filters['min_data_days'])): ?>
                        (with ≥ <?= (int) $filters['min_data_days'] ?> days of tracked data)
                    <?php endif; ?>
                </span>
                <span>Click any row to inspect daily trends &amp; cohort curve</span>
            </div>
        <?php endif; ?>
    </div>
</div>
