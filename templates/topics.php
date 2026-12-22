<?php

declare(strict_types=1);

/**
 * Topics & Tags Rollup template: Unsplash Featured Topics coverage strip
 * and sortable Portfolio Tag / Topic Rollup table.
 *
 * @var array<int, array<string, mixed>> $featuredTopics
 * @var array<int, array<string, mixed>> $rollup
 * @var array{start: string, end: string, days: int, preset: string, type: string, sort: string, dir: string, q: string, min_photos: int} $filters
 * @var array{first_stat_date: ?string, last_stat_date: ?string, data_days: int} $dataSpan
 * @var array<int, string> $enabledPresets
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

$buildUrl = static function (array $overrides = []) use ($filters): string {
    $params = array_merge([
        'preset' => $filters['preset'],
        'type' => $filters['type'],
        'sort' => $filters['sort'],
        'dir' => $filters['dir'],
        'q' => $filters['q'],
        'min_photos' => $filters['min_photos'],
    ], $overrides);

    if (($params['q'] ?? '') === '') {
        unset($params['q']);
    }
    if ((int) ($params['min_photos'] ?? 1) <= 1) {
        unset($params['min_photos']);
    }

    $qs = http_build_query($params);
    return $qs !== '' ? '/topics?' . $qs : '/topics';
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

$isTopicsMode = $filters['type'] === 'topics';
?>
<div class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
    <!-- Header -->
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-white">Topics &amp; Tags</h1>
            <p class="text-sm text-slate-400 mt-0.5">
                Editorial topic coverage and portfolio tag performance ·
                <?= $e($filters['start']) ?> to <?= $e($filters['end']) ?>
                (<?= (int) $filters['days'] ?> <?= (int) $filters['days'] === 1 ? 'day' : 'days' ?>)
            </p>
        </div>
        <div class="text-xs text-slate-400 tabular-nums">
            <?= number_format(count($rollup)) ?> <?= $isTopicsMode ? 'topics' : 'tags' ?> shown
        </div>
    </div>

    <!-- Unsplash Featured Topics Coverage Strip -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/60 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="inline-flex items-center gap-1.5 text-sm font-semibold text-white">
                    Unsplash Featured Topics
                    <?= $infoIcon('Current editorial topics highlighted by Unsplash (refreshed daily). Badges show how many of your active photos are accepted into each topic.') ?>
                </h2>
                <p class="text-xs text-slate-400 mt-0.5">Current editorial topics on Unsplash and your portfolio coverage.</p>
            </div>
            <?php if ($featuredTopics !== []): ?>
                <span class="text-[11px] text-slate-500 tabular-nums">
                    Updated <?= $e(substr((string) $featuredTopics[0]['fetched_at'], 0, 10)) ?>
                </span>
            <?php endif; ?>
        </div>

        <?php if ($featuredTopics === []): ?>
            <p class="text-xs text-slate-500 py-2">
                Featured topics will appear here after the next scheduled sync.
            </p>
        <?php else: ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <?php foreach (array_slice($featuredTopics, 0, 10) as $ft): ?>
                    <?php
                    $covCount = (int) $ft['user_photos_count'];
                    $hasCoverage = $covCount > 0;
                    $cardHref = $hasCoverage
                        ? '/?topic=' . urlencode((string) $ft['topic_slug'])
                        : ($ft['unsplash_url'] ?: '#');
                    $isExternal = !$hasCoverage && !empty($ft['unsplash_url']);
                    ?>
                    <a
                        href="<?= $e((string) $cardHref) ?>"
                        <?= $isExternal ? 'target="_blank" rel="noopener noreferrer"' : '' ?>
                        class="rounded-lg border border-slate-800 bg-slate-950/70 hover:border-slate-700 p-3 flex flex-col justify-between gap-2.5 transition group"
                    >
                        <div>
                            <div class="text-sm font-medium text-white group-hover:text-emerald-300 transition truncate">
                                <?= $e((string) $ft['title']) ?>
                            </div>
                            <div class="text-[11px] text-slate-500 mt-0.5">
                                Editorial Topic
                            </div>
                        </div>
                        <div>
                            <?php if ($hasCoverage): ?>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-emerald-950/80 text-emerald-300 border border-emerald-800/60 tabular-nums">
                                    <?= number_format($covCount) ?> in portfolio
                                </span>
                            <?php else: ?>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-amber-950/50 text-amber-300 border border-amber-800/50">
                                    0 in portfolio
                                </span>
                            <?php endif; ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Filter Bar -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/80 px-4 py-3 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <!-- Topics / Tags Toggle -->
            <div class="inline-flex items-center gap-1 bg-slate-950 border border-slate-800 rounded-lg p-1">
                <a
                    href="<?= $e($buildUrl(['type' => 'topics'])) ?>"
                    class="px-3 py-1 rounded-md text-xs font-medium transition <?= $isTopicsMode ? 'bg-slate-700 text-white' : 'text-slate-400 hover:text-white' ?>"
                >Topics</a>
                <a
                    href="<?= $e($buildUrl(['type' => 'tags'])) ?>"
                    class="px-3 py-1 rounded-md text-xs font-medium transition <?= !$isTopicsMode ? 'bg-slate-700 text-white' : 'text-slate-400 hover:text-white' ?>"
                >Tags</a>
            </div>

            <!-- Date Presets -->
            <div class="flex flex-wrap items-center gap-1.5">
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
            </div>
        </div>

        <!-- Search & Min Photos -->
        <form method="GET" action="/topics" class="flex flex-wrap items-center gap-2">
            <input type="hidden" name="preset" value="<?= $e($filters['preset']) ?>">
            <input type="hidden" name="type" value="<?= $e($filters['type']) ?>">
            <input type="hidden" name="sort" value="<?= $e($filters['sort']) ?>">
            <input type="hidden" name="dir" value="<?= $e($filters['dir']) ?>">
            <select
                name="min_photos"
                onchange="this.form.submit()"
                class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-200 focus:border-emerald-400 focus:outline-none"
                title="Minimum photos per tag/topic"
            >
                <option value="1" <?= $filters['min_photos'] === 1 ? 'selected' : '' ?>>≥ 1 photo</option>
                <option value="2" <?= $filters['min_photos'] === 2 ? 'selected' : '' ?>>≥ 2 photos</option>
                <option value="5" <?= $filters['min_photos'] === 5 ? 'selected' : '' ?>>≥ 5 photos</option>
            </select>
            <input
                type="search"
                name="q"
                value="<?= $e($filters['q']) ?>"
                placeholder="Search <?= $isTopicsMode ? 'topics' : 'tags' ?>…"
                class="w-44 sm:w-52 rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 text-xs text-white placeholder-slate-500 focus:border-emerald-400 focus:outline-none"
            >
            <button
                type="submit"
                class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-medium text-slate-200 transition"
            >Filter</button>
        </form>
    </div>

    <!-- Rollup Table -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/60 overflow-hidden">
        <?php if ($rollup === []): ?>
            <div class="p-12 text-center">
                <p class="text-sm font-medium text-slate-300">No <?= $isTopicsMode ? 'topics' : 'tags' ?> recorded yet.</p>
                <p class="text-xs text-slate-500 mt-1">
                    Tags and topics are populated automatically as the scheduled sync rotates through your photos.
                </p>
            </div>
        <?php else: ?>
            <div class="max-h-[75vh] overflow-auto">
                <table class="w-full text-left border-collapse">
                    <thead class="sticky top-0 z-10 bg-slate-900/95 backdrop-blur shadow-[0_1px_0_0_rgb(30,41,59)]">
                        <tr class="border-b border-slate-800 text-[11px] uppercase tracking-wider">
                            <th class="py-3 pl-4 pr-3 font-semibold"><?= $sortLink('tag_title', $isTopicsMode ? 'Topic' : 'Tag') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('photos_count', 'Photos') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('period_views', 'Period Views') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('period_downloads', 'Downloads') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('download_rate', 'DL Rate') ?></th>
                            <th class="py-3 px-3 text-right font-semibold"><?= $sortLink('avg_views_per_photo', 'Avg Views / Photo') ?></th>
                            <th class="py-3 pl-3 pr-4 text-right font-semibold"><?= $sortLink('period_collections', 'Collections Δ') ?></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800/70 text-sm">
                        <?php foreach ($rollup as $row): ?>
                            <?php
                            $filterParam = $row['tag_type'] === 'topic' ? 'topic' : 'tag';
                            $drillUrl = '/?' . http_build_query([
                                $filterParam => $row['tag_slug'],
                                'preset' => $filters['preset'],
                            ]);
                            $pColl = (int) $row['period_collections'];
                            ?>
                            <tr class="hover:bg-slate-800/40 transition group">
                                <td class="py-2.5 pl-4 pr-3">
                                    <a href="<?= $e($drillUrl) ?>" class="inline-flex items-center gap-2 font-medium text-slate-100 group-hover:text-emerald-300 transition">
                                        <span class="px-2 py-0.5 rounded-md text-xs <?= $row['tag_type'] === 'topic' ? 'bg-emerald-950/70 text-emerald-300 border border-emerald-800/50' : 'bg-slate-800 text-slate-200' ?>">
                                            <?= $e((string) $row['tag_title']) ?>
                                        </span>
                                    </a>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-300 tabular-nums">
                                    <?= number_format((int) $row['photos_count']) ?>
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
                                    <?= number_format((float) $row['avg_views_per_photo'], 1) ?>
                                </td>
                                <td class="py-2.5 pl-3 pr-4 text-right tabular-nums">
                                    <?php if ($pColl !== 0): ?>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?= $pColl > 0 ? 'bg-emerald-950/80 text-emerald-300 border border-emerald-800/60' : 'bg-rose-950/70 text-rose-300 border border-rose-800/60' ?>">
                                            <?= ($pColl > 0 ? '+' : '') . number_format($pColl) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-slate-500">0</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
