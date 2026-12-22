<?php

declare(strict_types=1);

/**
 * User-scoped Sync Audit Log template.
 *
 * @var array<string, mixed> $syncHealth
 * @var array<int, array<string, mixed>> $logs
 * @var int $limit
 * @var array<string, mixed> $currentUser
 * @var string|null $csrfToken
 * @var array{type: string, message: string}|null $syncFlash
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');

$statusPill = static function (string $status) use ($e): string {
    $classes = match ($status) {
        'success' => 'border-emerald-800/70 bg-emerald-950/70 text-emerald-300',
        'partial' => 'border-amber-800/70 bg-amber-950/70 text-amber-300',
        'error' => 'border-red-800/80 bg-red-950/70 text-red-200',
        default => 'border-slate-700 bg-slate-800 text-slate-300',
    };

    return '<span class="inline-flex items-center px-2 py-0.5 rounded-full border text-xs font-medium ' . $classes . '">'
        . $e($status) . '</span>';
};

$infoIcon = static function (string $text) use ($e): string {
    return '<span tabindex="0" role="button" aria-label="' . $e($text) . '" data-tooltip="' . $e($text) . '"'
        . ' class="inline-flex items-center justify-center w-3.5 h-3.5 rounded-full border border-slate-600 text-[9px] font-semibold leading-none text-slate-400 hover:border-emerald-400 hover:text-emerald-300 focus:border-emerald-400 focus:text-emerald-300 focus:outline-none cursor-help shrink-0 transition normal-case">i</span>';
};
?>
<div class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-white">Sync Audit Log</h1>
            <p class="text-sm text-slate-400 mt-0.5">
                Daily snapshot history and Unsplash API rate-limit usage for
                <span class="text-slate-200"><?= !empty($currentUser['unsplash_username']) ? '@' . $e((string) $currentUser['unsplash_username']) : 'your account' ?></span>.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <?php if (($currentUser['role'] ?? '') === 'admin'): ?>
                <form method="POST" action="/sync-log/run" class="inline">
                    <input type="hidden" name="csrf_token" value="<?= $e((string) ($csrfToken ?? '')) ?>">
                    <button
                        type="submit"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 text-xs font-semibold transition"
                    >
                        Sync Now
                    </button>
                </form>
            <?php endif; ?>

            <div class="flex items-center gap-1 bg-slate-900 border border-slate-800 rounded-lg p-1 text-xs">
                <span class="text-slate-500 px-2">Show</span>
                <?php foreach ([30, 100] as $opt): ?>
                    <a
                        href="/sync-log?limit=<?= $opt ?>"
                        class="px-2.5 py-1 rounded-md font-medium transition <?= $limit === $opt ? 'bg-slate-200 text-slate-950 font-semibold' : 'text-slate-300 hover:text-white' ?>"
                    >Last <?= $opt ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if (is_array($syncFlash ?? null) && !empty($syncFlash['message'])): ?>
        <?php
        $flashClasses = match ($syncFlash['type'] ?? '') {
            'success' => 'border-emerald-800/70 bg-emerald-950/50 text-emerald-200',
            'warning' => 'border-amber-800/70 bg-amber-950/50 text-amber-200',
            default => 'border-red-800/80 bg-red-950/60 text-red-200',
        };
        ?>
        <div class="rounded-xl border px-4 py-3 text-sm <?= $flashClasses ?>">
            <?= $e((string) $syncFlash['message']) ?>
        </div>
    <?php endif; ?>

    <!-- Health Summary Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="inline-flex items-center gap-1.5 text-xs uppercase tracking-wider text-slate-400">
                Sync Status
                <?= $infoIcon('Healthy when the latest sync succeeded within 26 hours. Alerts if a sync failed, stopped partially, or is overdue.') ?>
            </div>
            <div class="mt-2 text-lg font-semibold text-white">
                <?= $e((string) $syncHealth['label']) ?>
            </div>
            <div class="mt-1 text-xs text-slate-500">
                <?= $syncHealth['hours_since_last_success'] !== null
                    ? number_format((float) $syncHealth['hours_since_last_success'], 1) . ' hours since last success'
                    : 'No successful sync recorded yet' ?>
            </div>
        </div>

        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="text-xs uppercase tracking-wider text-slate-400">Last Successful Sync (UTC)</div>
            <div class="mt-2 text-lg font-semibold text-white tabular-nums">
                <?= $syncHealth['last_success_at'] ? $e((string) $syncHealth['last_success_at']) : '—' ?>
            </div>
            <div class="mt-1 text-xs text-slate-500">
                Alert threshold: 26 hours
            </div>
        </div>

        <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
            <div class="inline-flex items-center gap-1.5 text-xs uppercase tracking-wider text-slate-400">
                Last Rate Limit Remaining
                <?= $infoIcon('Remaining Unsplash API requests reported in X-Ratelimit-Remaining. Sync pauses gracefully below 5 requests to avoid HTTP 429 errors.') ?>
            </div>
            <div class="mt-2 text-lg font-semibold text-white tabular-nums">
                <?= $syncHealth['rate_limit_remaining'] !== null ? number_format((int) $syncHealth['rate_limit_remaining']) : '—' ?>
            </div>
            <div class="mt-1 text-xs text-slate-500">
                From Unsplash <code class="text-slate-400">X-Ratelimit-Remaining</code>
            </div>
        </div>
    </div>

    <!-- Sync History Table -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/60 overflow-hidden">
        <?php if ($logs === []): ?>
            <div class="p-12 text-center text-sm text-slate-400">
                No sync runs recorded yet for your account.
            </div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-slate-800 bg-slate-900/90 text-[11px] uppercase tracking-wider text-slate-400">
                            <th class="py-3 pl-4 pr-3 font-semibold">Run Timestamp (UTC)</th>
                            <th class="py-3 px-3 font-semibold">Status</th>
                            <th class="py-3 px-3 text-right font-semibold">Photos Synced</th>
                            <th class="py-3 px-3 text-right font-semibold">API Calls</th>
                            <th class="py-3 px-3 text-right font-semibold">Rate Limit Left</th>
                            <th class="py-3 pl-3 pr-4 font-semibold">Notes / Error</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800/70 text-sm">
                        <?php foreach ($logs as $log): ?>
                            <tr class="hover:bg-slate-800/30 transition">
                                <td class="py-2.5 pl-4 pr-3 text-slate-200 tabular-nums whitespace-nowrap">
                                    <?= $e((string) $log['ran_at']) ?>
                                </td>
                                <td class="py-2.5 px-3">
                                    <?= $statusPill((string) $log['status']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-200 tabular-nums">
                                    <?= number_format((int) $log['photos_synced']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-300 tabular-nums">
                                    <?= number_format((int) $log['api_calls_made']) ?>
                                </td>
                                <td class="py-2.5 px-3 text-right text-slate-300 tabular-nums">
                                    <?= $log['rate_limit_remaining'] !== null ? number_format((int) $log['rate_limit_remaining']) : '—' ?>
                                </td>
                                <td class="py-2.5 pl-3 pr-4 text-xs <?= !empty($log['error_message']) ? 'text-red-300' : 'text-slate-500' ?>">
                                    <?= !empty($log['error_message']) ? $e((string) $log['error_message']) : 'OK' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
