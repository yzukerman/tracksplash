<?php

declare(strict_types=1);

/**
 * Base HTML shell for Tracksplash (Tailwind CSS + Alpine.js via CDN).
 *
 * @var string $pageTitle
 * @var string $content
 * @var array<string, mixed>|null $currentUser
 * @var string $csrfToken
 */
$e = static fn (?string $val): string => htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e($pageTitle ?? 'Tracksplash') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex flex-col antialiased">
<?php if (!empty($currentUser)): ?>
    <header class="border-b border-slate-800 bg-slate-900/80 backdrop-blur">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 h-14 flex items-center justify-between">
            <a href="/" class="font-semibold tracking-tight text-white flex items-center gap-2">
                <span class="inline-block w-2.5 h-2.5 rounded-full bg-emerald-400"></span>
                Tracksplash
            </a>
            <div class="flex items-center gap-4 text-sm text-slate-300">
                <span><?= $e((string) $currentUser['email']) ?></span>
                <span class="px-2 py-0.5 rounded bg-slate-800 text-xs uppercase tracking-wider text-slate-400">
                    <?= $e((string) $currentUser['role']) ?>
                </span>
                <form method="POST" action="/logout" class="inline">
                    <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
                    <button type="submit" class="text-slate-300 hover:text-white underline-offset-4 hover:underline">
                        Log out
                    </button>
                </form>
            </div>
        </div>
    </header>
<?php endif; ?>

<main class="flex-1">
    <?= $content ?>
</main>
</body>
</html>
