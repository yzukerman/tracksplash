<?php

declare(strict_types=1);

/**
 * Forgot password guidance & token-entry form (/forgot-password).
 *
 * @var string $csrfToken
 * @var string|null $error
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
                Tracksplash accounts are managed by your administrator. Ask your admin to generate a
                <strong class="text-slate-200">one-time 24-hour reset link</strong> or a
                <strong class="text-slate-200">temporary password</strong> from Admin Users.
            </p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="mb-4 rounded-lg border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
                <?= $e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="/forgot-password" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">

            <div>
                <label for="token_input" class="block text-sm font-medium text-slate-300 mb-1">
                    Already have a reset token?
                </label>
                <input
                    id="token_input"
                    name="token_input"
                    type="text"
                    required
                    autocomplete="off"
                    placeholder="Paste reset token or full reset URL"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white placeholder-slate-500 focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <button
                type="submit"
                class="w-full rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold py-2 text-sm transition"
            >
                Continue to Reset Password
            </button>
        </form>

        <div class="mt-6 pt-4 border-t border-slate-800 text-center">
            <a href="/login" class="text-sm text-slate-400 hover:text-white transition">
                &larr; Back to Sign In
            </a>
        </div>
    </div>
</div>
