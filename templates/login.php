<?php

declare(strict_types=1);

/**
 * Login form template.
 *
 * @var string $csrfToken
 * @var string|null $error
 * @var string $emailValue
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
?>
<div class="min-h-screen flex items-center justify-center px-4">
    <div class="w-full max-w-md bg-slate-900 border border-slate-800 rounded-xl p-8 shadow-xl">
        <div class="mb-6">
            <div class="flex items-center gap-2 text-lg font-semibold text-white">
                <span class="inline-block w-2.5 h-2.5 rounded-full bg-emerald-400"></span>
                Tracksplash
            </div>
            <p class="text-sm text-slate-400 mt-1">Sign in to view your Unsplash photo performance.</p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="mb-4 rounded-lg border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
                <?= $e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="/login" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">

            <div>
                <label for="email" class="block text-sm font-medium text-slate-300 mb-1">Email</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    required
                    autocomplete="email"
                    value="<?= $e($emailValue ?? '') ?>"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label for="password" class="block text-sm font-medium text-slate-300">Password</label>
                    <a href="/forgot-password" class="text-xs text-emerald-400 hover:text-emerald-300 transition">
                        Forgot password?
                    </a>
                </div>
                <input
                    id="password"
                    name="password"
                    type="password"
                    required
                    autocomplete="current-password"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <button
                type="submit"
                class="w-full rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold py-2 text-sm transition"
            >
                Sign in
            </button>
        </form>
    </div>
</div>
