<?php

declare(strict_types=1);

/**
 * Forgot password email request & token-entry form (/forgot-password).
 *
 * @var string $csrfToken
 * @var string|null $error
 * @var string|null $success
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
            <h1 class="text-base font-semibold text-white mt-3">Forgot your password?</h1>
            <p class="text-sm text-slate-400 mt-1">
                Enter your account email address and we'll send you a one-time link to reset your password.
            </p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="mb-4 rounded-lg border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
                <?= $e($error) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($success)): ?>
            <div class="mb-4 rounded-lg border border-emerald-800 bg-emerald-950/60 px-4 py-3 text-sm text-emerald-200">
                <?= $e($success) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="/forgot-password" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">

            <div>
                <label for="email" class="block text-sm font-medium text-slate-300 mb-1">
                    Email address
                </label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    required
                    autocomplete="email"
                    value="<?= $e($emailValue) ?>"
                    placeholder="you@example.com"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white placeholder-slate-500 focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <button
                type="submit"
                class="w-full rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold py-2 text-sm transition"
            >
                Send Reset Link
            </button>
        </form>

        <details class="mt-6 pt-4 border-t border-slate-800">
            <summary class="text-xs text-slate-400 hover:text-slate-200 cursor-pointer select-none">
                Already have a reset token or link?
            </summary>
            <form method="POST" action="/forgot-password" class="mt-3 space-y-3">
                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                <input
                    id="token_input"
                    name="token_input"
                    type="text"
                    required
                    autocomplete="off"
                    placeholder="Paste reset token or full reset URL"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white placeholder-slate-500 focus:border-emerald-400 focus:outline-none"
                >
                <button
                    type="submit"
                    class="w-full rounded-lg border border-slate-700 hover:border-slate-600 bg-slate-800 hover:bg-slate-700 text-slate-200 font-medium py-2 text-xs transition"
                >
                    Continue to Reset Password
                </button>
            </form>
        </details>

        <div class="mt-6 pt-4 border-t border-slate-800 text-center">
            <a href="/login" class="text-sm text-slate-400 hover:text-white transition">
                &larr; Back to Sign In
            </a>
        </div>
    </div>
</div>
