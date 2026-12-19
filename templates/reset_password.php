<?php

declare(strict_types=1);

/**
 * Password reset token redemption form (/reset-password).
 *
 * @var string $csrfToken
 * @var string $token
 * @var array{token_id: int, user_id: int, email: string, expires_at: string}|null $tokenInfo
 * @var string|null $error
 * @var string|null $success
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
            <p class="text-sm text-slate-400 mt-1">Set a new password using your one-time reset link.</p>
        </div>

        <?php if (!empty($success)): ?>
            <div class="rounded-lg border border-emerald-800 bg-emerald-950/60 px-4 py-3 text-sm text-emerald-200">
                <?= $e($success) ?>
            </div>
            <a
                href="/login"
                class="mt-5 block w-full text-center rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold py-2 text-sm transition"
            >
                Continue to Sign In
            </a>
        <?php elseif ($tokenInfo === null): ?>
            <div class="rounded-lg border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
                <?= $e($error ?? 'This password reset link is invalid, expired, or has already been used.') ?>
            </div>
            <p class="text-xs text-slate-400 mt-4">
                Ask your Tracksplash administrator to issue a fresh reset link.
            </p>
            <a
                href="/login"
                class="mt-5 block w-full text-center rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-200 font-medium py-2 text-sm transition"
            >
                Back to Sign In
            </a>
        <?php else: ?>
            <?php if (!empty($error)): ?>
                <div class="mb-4 rounded-lg border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
                    <?= $e($error) ?>
                </div>
            <?php endif; ?>

            <p class="text-xs text-slate-400 mb-4">
                Resetting password for <strong class="text-slate-200"><?= $e((string) $tokenInfo['email']) ?></strong>
            </p>

            <form method="POST" action="/reset-password" class="space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                <input type="hidden" name="token" value="<?= $e($token) ?>">

                <div>
                    <label for="new_password" class="block text-sm font-medium text-slate-300 mb-1">New password</label>
                    <input
                        id="new_password"
                        name="new_password"
                        type="password"
                        required
                        minlength="8"
                        autocomplete="new-password"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white focus:border-emerald-400 focus:outline-none"
                    >
                    <p class="text-xs text-slate-500 mt-1">Minimum 8 characters.</p>
                </div>

                <div>
                    <label for="confirm_password" class="block text-sm font-medium text-slate-300 mb-1">Confirm new password</label>
                    <input
                        id="confirm_password"
                        name="confirm_password"
                        type="password"
                        required
                        minlength="8"
                        autocomplete="new-password"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white focus:border-emerald-400 focus:outline-none"
                    >
                </div>

                <button
                    type="submit"
                    class="w-full rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold py-2 text-sm transition"
                >
                    Reset Password
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>
