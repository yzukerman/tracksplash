<?php

declare(strict_types=1);

/**
 * Admin-only User Management panel (/admin/users).
 *
 * @var array<int, array<string, mixed>> $users
 * @var array<string, mixed> $currentUser
 * @var string $csrfToken
 * @var string|null $error
 * @var string|null $success
 * @var array<string, mixed>|null $oneTimeSecret
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
$actingAdminId = (int) $currentUser['id'];
?>
<div class="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6" x-data="{ editingId: null }">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-white">User Management</h1>
            <p class="text-sm text-slate-400 mt-0.5">
                Provision accounts, assign Unsplash portfolios, encrypt per-user API keys, and trigger password resets.
            </p>
        </div>
        <span class="text-xs text-slate-500">
            Strict tenant isolation: admins cannot view other users' photo analytics.
        </span>
    </div>

    <?php if (!empty($error)): ?>
        <div class="rounded-xl border border-red-800 bg-red-950/60 px-4 py-3 text-sm text-red-200">
            <?= $e($error) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($success)): ?>
        <div class="rounded-xl border border-emerald-800 bg-emerald-950/50 px-4 py-3 text-sm text-emerald-200">
            <?= $e($success) ?>
        </div>
    <?php endif; ?>

    <?php if (is_array($oneTimeSecret ?? null)): ?>
        <div class="rounded-xl border border-amber-700/80 bg-amber-950/40 p-4 space-y-2">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-amber-200">
                    <?= $e((string) ($oneTimeSecret['title'] ?? 'One-Time Credential')) ?>
                </h2>
                <span class="text-xs text-amber-300/80">Shown once — copy now</span>
            </div>
            <?php if (!empty($oneTimeSecret['subtitle'])): ?>
                <p class="text-xs text-amber-200/80"><?= $e((string) $oneTimeSecret['subtitle']) ?></p>
            <?php endif; ?>
            <div class="flex items-center gap-2">
                <input
                    id="one-time-secret-value"
                    type="text"
                    readonly
                    value="<?= $e((string) ($oneTimeSecret['value'] ?? '')) ?>"
                    class="flex-1 rounded-lg border border-amber-700/60 bg-slate-950 px-3 py-2 text-xs font-mono text-amber-100 select-all"
                >
                <button
                    type="button"
                    data-copy-target="one-time-secret-value"
                    class="px-3 py-2 rounded-lg bg-amber-500 hover:bg-amber-400 text-slate-950 text-xs font-semibold transition shrink-0"
                >
                    Copy
                </button>
            </div>
        </div>
    <?php endif; ?>

    <!-- Create User Form -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-5">
        <h2 class="text-sm font-semibold text-white mb-4">Create New User</h2>
        <form method="POST" action="/admin/users" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
            <input type="hidden" name="action" value="create">

            <div class="md:col-span-3">
                <label class="block text-xs font-medium text-slate-400 mb-1" for="new_email">Email *</label>
                <input
                    id="new_email"
                    name="email"
                    type="email"
                    required
                    placeholder="photographer@example.com"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <div class="md:col-span-2">
                <label class="block text-xs font-medium text-slate-400 mb-1" for="new_role">Role</label>
                <select
                    id="new_role"
                    name="role"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white focus:border-emerald-400 focus:outline-none"
                >
                    <option value="user">user</option>
                    <option value="admin">admin</option>
                </select>
            </div>

            <div class="md:col-span-2">
                <label class="block text-xs font-medium text-slate-400 mb-1" for="new_unsplash">Unsplash Username</label>
                <input
                    id="new_unsplash"
                    name="unsplash_username"
                    type="text"
                    placeholder="username"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <div class="md:col-span-3">
                <label class="block text-xs font-medium text-slate-400 mb-1" for="new_key">Unsplash Access Key (optional)</label>
                <input
                    id="new_key"
                    name="unsplash_access_key"
                    type="password"
                    autocomplete="off"
                    placeholder="Encrypted with AES-256-GCM"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-white focus:border-emerald-400 focus:outline-none"
                >
            </div>

            <div class="md:col-span-2">
                <button
                    type="submit"
                    class="w-full rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold py-2 px-3 text-xs transition"
                >
                    + Create User
                </button>
            </div>
        </form>
        <p class="text-[11px] text-slate-500 mt-2">
            A strong temporary password will be generated automatically and shown once above (<code class="text-slate-400">must_change_password = 1</code>).
        </p>
    </div>

    <!-- Accounts Table -->
    <div class="rounded-xl border border-slate-800 bg-slate-900/60 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-slate-800 bg-slate-900/90 text-[11px] uppercase tracking-wider text-slate-400">
                        <th class="py-3 pl-4 pr-3 font-semibold">Account</th>
                        <th class="py-3 px-3 font-semibold">Role</th>
                        <th class="py-3 px-3 font-semibold">Unsplash Portfolio</th>
                        <th class="py-3 px-3 font-semibold">Status</th>
                        <th class="py-3 px-3 font-semibold">Last Sync / Login (UTC)</th>
                        <th class="py-3 pl-3 pr-4 text-right font-semibold">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/70 text-sm">
                    <?php foreach ($users as $user): ?>
                        <?php
                        $uid = (int) $user['id'];
                        $isSelf = ($uid === $actingAdminId);
                        ?>
                        <tr class="hover:bg-slate-800/30 transition">
                            <td class="py-3 pl-4 pr-3">
                                <div class="font-medium text-white flex items-center gap-2">
                                    <span><?= $e((string) $user['email']) ?></span>
                                    <?php if ($isSelf): ?>
                                        <span class="px-1.5 py-0.5 rounded bg-slate-800 text-[10px] uppercase tracking-wider text-emerald-300">You</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($user['must_change_password']): ?>
                                    <div class="text-[11px] text-amber-300 mt-0.5">Password change required on next login</div>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 px-3">
                                <span class="px-2 py-0.5 rounded text-xs font-medium <?= $user['role'] === 'admin' ? 'bg-purple-950/70 text-purple-300 border border-purple-800/60' : 'bg-slate-800 text-slate-300' ?>">
                                    <?= $e((string) $user['role']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-3 text-xs">
                                <div class="text-slate-200">
                                    <?= $user['unsplash_username'] ? '@' . $e((string) $user['unsplash_username']) : '<span class="text-slate-500">Not set</span>' ?>
                                </div>
                                <div class="mt-0.5 <?= $user['has_unsplash_key'] ? 'text-emerald-400/90' : 'text-slate-500' ?>">
                                    <?= $user['has_unsplash_key'] ? 'Encrypted API key set' : 'No per-user key' ?>
                                </div>
                            </td>
                            <td class="py-3 px-3">
                                <?php if ($user['is_active']): ?>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium border border-emerald-800/70 bg-emerald-950/60 text-emerald-300">Active</span>
                                <?php else: ?>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium border border-red-800/80 bg-red-950/60 text-red-300">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 px-3 text-xs text-slate-400 tabular-nums">
                                <div>Sync: <?= $user['last_synced_at'] ? $e((string) $user['last_synced_at']) : 'Never' ?></div>
                                <div class="text-slate-500">Login: <?= $user['last_login_at'] ? $e((string) $user['last_login_at']) : 'Never' ?></div>
                            </td>
                            <td class="py-3 pl-3 pr-4 text-right">
                                <div class="inline-flex flex-wrap items-center justify-end gap-1.5">
                                    <button
                                        type="button"
                                        @click="editingId = (editingId === <?= $uid ?> ? null : <?= $uid ?>)"
                                        class="px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-200 transition"
                                    >Edit</button>

                                    <form method="POST" action="/admin/users/<?= $uid ?>/reset-password" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                                        <input type="hidden" name="mode" value="token">
                                        <button
                                            type="submit"
                                            class="px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-sky-300 transition"
                                            title="Generate a one-time 24-hour password reset link"
                                        >Reset Link</button>
                                    </form>

                                    <form method="POST" action="/admin/users/<?= $uid ?>/reset-password" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                                        <input type="hidden" name="mode" value="temp_password">
                                        <button
                                            type="submit"
                                            class="px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-amber-300 transition"
                                            title="Set a temporary password and require change on next login"
                                        >Temp Pass</button>
                                    </form>

                                    <?php if (!$isSelf): ?>
                                        <form method="POST" action="/admin/users" class="inline">
                                            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="user_id" value="<?= $uid ?>">
                                            <button
                                                type="submit"
                                                class="px-2.5 py-1 rounded-lg border text-xs transition <?= $user['is_active'] ? 'border-red-900/80 text-red-300 hover:bg-red-950/60' : 'border-emerald-800/80 text-emerald-300 hover:bg-emerald-950/60' ?>"
                                            ><?= $user['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>

                        <!-- Inline Edit Drawer Row -->
                        <tr x-show="editingId === <?= $uid ?>" x-cloak class="bg-slate-950/70">
                            <td colspan="6" class="px-4 py-4">
                                <form method="POST" action="/admin/users" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="user_id" value="<?= $uid ?>">

                                    <div class="md:col-span-2">
                                        <label class="block text-xs text-slate-400 mb-1">Role</label>
                                        <select
                                            name="role"
                                            <?= $isSelf ? 'disabled' : '' ?>
                                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs text-white disabled:opacity-60"
                                        >
                                            <option value="user" <?= $user['role'] === 'user' ? 'selected' : '' ?>>user</option>
                                            <option value="admin" <?= $user['role'] === 'admin' ? 'selected' : '' ?>>admin</option>
                                        </select>
                                        <?php if ($isSelf): ?>
                                            <input type="hidden" name="role" value="admin">
                                        <?php endif; ?>
                                    </div>

                                    <div class="md:col-span-3">
                                        <label class="block text-xs text-slate-400 mb-1">Unsplash Username</label>
                                        <input
                                            name="unsplash_username"
                                            type="text"
                                            value="<?= $e((string) ($user['unsplash_username'] ?? '')) ?>"
                                            placeholder="username"
                                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-emerald-400 focus:outline-none"
                                        >
                                    </div>

                                    <div class="md:col-span-3">
                                        <label class="block text-xs text-slate-400 mb-1">Replace Unsplash Access Key</label>
                                        <input
                                            name="unsplash_access_key"
                                            type="password"
                                            autocomplete="off"
                                            placeholder="Leave blank to keep current"
                                            class="w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs text-white focus:border-emerald-400 focus:outline-none"
                                        >
                                    </div>

                                    <div class="md:col-span-2 flex flex-col gap-1.5 text-xs text-slate-300">
                                        <label class="inline-flex items-center gap-2">
                                            <input type="checkbox" name="clear_unsplash_key" value="1" class="rounded border-slate-700 bg-slate-900">
                                            <span>Clear stored key</span>
                                        </label>
                                        <label class="inline-flex items-center gap-2 <?= $isSelf ? 'opacity-50' : '' ?>">
                                            <input
                                                type="checkbox"
                                                name="is_active"
                                                value="1"
                                                <?= $user['is_active'] ? 'checked' : '' ?>
                                                <?= $isSelf ? 'disabled' : '' ?>
                                                class="rounded border-slate-700 bg-slate-900"
                                            >
                                            <span>Active</span>
                                        </label>
                                        <?php if ($isSelf): ?>
                                            <input type="hidden" name="is_active" value="1">
                                        <?php endif; ?>
                                    </div>

                                    <div class="md:col-span-2 flex items-center justify-end gap-2">
                                        <button
                                            type="button"
                                            @click="editingId = null"
                                            class="px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs text-slate-300"
                                        >Cancel</button>
                                        <button
                                            type="submit"
                                            class="px-3 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold text-xs"
                                        >Save</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
