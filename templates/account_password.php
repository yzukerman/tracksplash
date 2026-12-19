<?php

declare(strict_types=1);

/**
 * Authenticated user password change form (/account/password).
 *
 * @var string $csrfToken
 * @var bool $mustChangePassword
 * @var string|null $error
 * @var string|null $success
 * @var array<string, mixed> $currentUser
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
?>
<div class="max-w-lg mx-auto px-4 sm:px-6 py-10">
    <div class="rounded-xl border border-slate-800 bg-slate-900/80 p-6 sm:p-8 shadow-xl">
        <h1 class="text-xl font-semibold text-white">Change Password</h1>
        <p class="text-sm text-slate-400 mt-1">
            Signed in as <span class="text-slate-200"><?= $e((string) $currentUser['email']) ?></span>
        </p>

        <?php if ($mustChangePassword): ?>
            <div class="mt-4 rounded-lg border border-amber-700/80 bg-amber-950/50 px-4 py-3 text-sm text-amber-200">
                Your account requires a password update before you can access the rest of Tracksplash.
            </div>
        <?php endif; ?>

        <?php if (!empty($error)): ?>
            <div class="mt-4 rounded-lg border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
                <?= $e($error) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($success)): ?>
            <div class="mt-4 rounded-lg border border-emerald-800 bg-emerald-950/60 px-4 py-3 text-sm text-emerald-200 flex items-center justify-between gap-2">
                <span><?= $e($success) ?></span>
                <a href="/" class="underline underline-offset-4 font-medium hover:text-white shrink-0">Dashboard &rarr;</a>
            </div>
        <?php endif; ?>

        <form method="POST" action="/account/password" class="mt-6 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">

            <?php if (!$mustChangePassword): ?>
                <div>
                    <label for="current_password" class="block text-sm font-medium text-slate-300 mb-1">Current password</label>
                    <input
                        id="current_password"
                        name="current_password"
                        type="password"
                        required
                        autocomplete="current-password"
                        class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white focus:border-emerald-400 focus:outline-none"
                    >
                </div>
            <?php endif; ?>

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
                Update Password
            </button>
        </form>
    </div>
</div>
