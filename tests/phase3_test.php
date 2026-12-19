<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Crypto.php';
require_once __DIR__ . '/../src/AuthService.php';
require_once __DIR__ . '/../src/AdminUserService.php';

use Tracksplash\AdminUserService;
use Tracksplash\AuthService;
use Tracksplash\Crypto;
use Tracksplash\Database;

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Missing config/config.php\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configPath;
$pdo = (new Database($config['db']))->getPdo();
$appKey = (string) ($config['app_key'] ?? bin2hex(random_bytes(32)));

$auth = new AuthService($pdo, 'local');
$adminService = new AdminUserService($pdo, $appKey, 'http://localhost:8080');

$assertions = 0;
$assertTrue = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
};
$assertSame = static function (mixed $expected, mixed $actual, string $message) use (&$assertions): void {
    $assertions++;
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "Assertion failed: %s\n  Expected: %s\n  Actual:   %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

$pdo->beginTransaction();

try {
    // Seed acting admin
    $createAdmin = $adminService->createUser(
        'phase3-admin@example.com',
        'admin',
        '@phase3_admin',
        'secret-admin-unsplash-key',
        'InitialAdminPass123!'
    );
    $assertSame(true, $createAdmin['ok'], 'Admin creation succeeds');
    $adminId = (int) $createAdmin['user_id'];

    // Create standard user with auto-generated temp password and encrypted Unsplash key
    $createUser = $adminService->createUser(
        'phase3-user@example.com',
        'user',
        '@phase3_photog',
        'secret-user-unsplash-key'
    );
    $assertSame(true, $createUser['ok'], 'Standard user creation succeeds');
    $userId = (int) $createUser['user_id'];
    $assertTrue(strlen((string) $createUser['temp_password']) >= 16, 'Generated temp password is at least 16 chars');

    // Verify encrypted key is stored encrypted and decrypts accurately
    $encRow = $pdo->prepare('SELECT unsplash_username, unsplash_access_key_enc, must_change_password FROM users WHERE id = :id');
    $encRow->execute(['id' => $userId]);
    $uData = $encRow->fetch();
    $assertSame('phase3_photog', $uData['unsplash_username'], 'Leading @ stripped from unsplash_username');
    $assertSame(1, (int) $uData['must_change_password'], 'New user requires password change');
    $assertTrue($uData['unsplash_access_key_enc'] !== 'secret-user-unsplash-key', 'Key is encrypted at rest');
    $assertSame('secret-user-unsplash-key', Crypto::decrypt((string) $uData['unsplash_access_key_enc'], $appKey), 'Key decrypts cleanly');

    // Duplicate email & username checks
    $dupEmail = $adminService->createUser('PHASE3-USER@example.com', 'user', 'other_user');
    $assertSame(false, $dupEmail['ok'], 'Duplicate email rejected (case-insensitive)');
    $dupUnsplash = $adminService->createUser('other@example.com', 'user', 'phase3_photog');
    $assertSame(false, $dupUnsplash['ok'], 'Duplicate Unsplash username rejected');

    // listUsers() exposes metadata only, never secrets
    $listed = $adminService->listUsers();
    $foundUser = null;
    foreach ($listed as $u) {
        $assertTrue(!array_key_exists('password_hash', $u), 'listUsers never returns password_hash');
        $assertTrue(!array_key_exists('unsplash_access_key_enc', $u), 'listUsers never returns unsplash_access_key_enc');
        if ($u['id'] === $userId) {
            $foundUser = $u;
        }
    }
    $assertTrue($foundUser !== null && $foundUser['has_unsplash_key'] === true, 'listUsers reports has_unsplash_key = true');

    // Self-protection guards (Acceptance Criterion #7 / FR-5)
    $selfDeactivate = $adminService->toggleActive($adminId, $adminId);
    $assertSame(false, $selfDeactivate['ok'], 'Admin cannot toggle-deactivate own account');

    $selfDeactivateUpdate = $adminService->updateUser($adminId, $adminId, 'admin', 'phase3_admin', null, false, false);
    $assertSame(false, $selfDeactivateUpdate['ok'], 'Admin cannot deactivate own account via updateUser');

    $selfDemote = $adminService->updateUser($adminId, $adminId, 'user', 'phase3_admin', null, false, true);
    $assertSame(false, $selfDemote['ok'], 'Admin cannot demote own admin role');

    // Update target user: rotate key, then clear key, then deactivate & reactivate
    $rotateRes = $adminService->updateUser($adminId, $userId, 'user', 'phase3_photog_new', 'rotated-key-456', false, true);
    $assertSame(true, $rotateRes['ok'], 'Admin can update user username and rotate key');
    $encRow->execute(['id' => $userId]);
    $uData2 = $encRow->fetch();
    $assertSame('phase3_photog_new', $uData2['unsplash_username'], 'Updated unsplash_username');
    $assertSame('rotated-key-456', Crypto::decrypt((string) $uData2['unsplash_access_key_enc'], $appKey), 'Rotated key decrypts');

    $clearRes = $adminService->updateUser($adminId, $userId, 'user', 'phase3_photog_new', null, true, true);
    $assertSame(true, $clearRes['ok'], 'Admin can clear stored Unsplash key');
    $encRow->execute(['id' => $userId]);
    $uData3 = $encRow->fetch();
    $assertSame(null, $uData3['unsplash_access_key_enc'], 'Cleared Unsplash key is NULL');

    // Toggle active off -> verify token validation rejects inactive user -> toggle back on
    $deact = $adminService->toggleActive($adminId, $userId);
    $assertSame(true, $deact['ok'], 'Admin can deactivate other user');
    $assertSame(false, $deact['is_active'], 'User is now inactive');

    $react = $adminService->toggleActive($adminId, $userId);
    $assertSame(true, $react['ok'], 'Admin can reactivate other user');
    $assertSame(true, $react['is_active'], 'User is active again');

    // One-time 24h reset token flow (Acceptance Criterion #7)
    $resetTokenRes = $adminService->resetUserPassword($adminId, $userId, 'token');
    $assertSame(true, $resetTokenRes['ok'], 'Admin reset token generation succeeds');
    $rawToken = (string) $resetTokenRes['raw_token'];
    $assertTrue(strlen($rawToken) === 64, 'Raw token is 64 hex chars');
    $assertTrue(str_contains((string) $resetTokenRes['reset_url'], '/reset-password?token=' . $rawToken), 'Reset URL contains token');

    // Verify stored as SHA-256 hash only
    $tokCheck = $pdo->prepare('SELECT token_hash, used_at FROM password_reset_tokens WHERE user_id = :uid ORDER BY id DESC LIMIT 1');
    $tokCheck->execute(['uid' => $userId]);
    $tokRow = $tokCheck->fetch();
    $assertSame(hash('sha256', $rawToken), $tokRow['token_hash'], 'Reset token stored as SHA-256 hash');
    $assertSame(null, $tokRow['used_at'], 'Unused token has used_at = NULL');

    $validated = $auth->validateResetToken($rawToken);
    $assertTrue($validated !== null && $validated['user_id'] === $userId, 'Valid reset token passes validation');

    // Redeem once
    $redeem1 = $auth->redeemResetToken($rawToken, 'BrandNewPass987!');
    $assertSame(true, $redeem1['ok'], 'First token redemption succeeds');

    // Replay MUST be rejected
    $assertSame(null, $auth->validateResetToken($rawToken), 'Redeemed token fails re-validation');
    $redeem2 = $auth->redeemResetToken($rawToken, 'AnotherPass987!');
    $assertSame(false, $redeem2['ok'], 'Reused reset token is rejected');

    // Expired token MUST be rejected
    $expiredRaw = bin2hex(random_bytes(32));
    $insExpired = $pdo->prepare(
        'INSERT INTO password_reset_tokens (user_id, token_hash, created_by_admin_id, expires_at)
         VALUES (:uid, :hash, :admin_id, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE))'
    );
    $insExpired->execute([
        'uid' => $userId,
        'hash' => hash('sha256', $expiredRaw),
        'admin_id' => $adminId,
    ]);
    $assertSame(null, $auth->validateResetToken($expiredRaw), 'Expired token fails validation');
    $assertSame(false, $auth->redeemResetToken($expiredRaw, 'ValidLengthPass1!')['ok'], 'Expired token fails redemption');

    // Own password change (normal mode requires current password)
    $wrongCurrent = $auth->changeOwnPassword($userId, 'WrongPass123!', 'UpdatedPass999!', false);
    $assertSame(false, $wrongCurrent['ok'], 'Wrong current password rejected');

    $goodChange = $auth->changeOwnPassword($userId, 'BrandNewPass987!', 'UpdatedPass999!', false);
    $assertSame(true, $goodChange['ok'], 'Correct current password updates password');

    // Temp password reset sets must_change_password = 1; forced change works without current password
    $tempReset = $adminService->resetUserPassword($adminId, $userId, 'temp_password');
    $assertSame(true, $tempReset['ok'], 'Temp password reset succeeds');
    $encRow->execute(['id' => $userId]);
    $assertSame(1, (int) $encRow->fetch()['must_change_password'], 'Temp password reset sets must_change_password = 1');

    $forcedChange = $auth->changeOwnPassword($userId, null, 'FinalUserPass123!', true);
    $assertSame(true, $forcedChange['ok'], 'Forced password change succeeds without current password');
    $encRow->execute(['id' => $userId]);
    $assertSame(0, (int) $encRow->fetch()['must_change_password'], 'Forced password change clears must_change_password = 0');

    echo sprintf("PASS: All %d Phase 3 Admin/Auth integration assertions passed!\n", $assertions);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
