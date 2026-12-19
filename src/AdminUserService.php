<?php

declare(strict_types=1);

namespace Tracksplash;

use PDO;

/**
 * Admin-only user provisioning, account updates, activation toggles, and password resets.
 *
 * Security invariant: strictly operates on users and password_reset_tokens only;
 * never reads or exposes any user's photos, photo_stats_daily, or sync_logs.
 */
final class AdminUserService
{
    private const ALLOWED_ROLES = ['admin', 'user'];
    private const RESET_TOKEN_HOURS = 24;

    private PDO $pdo;
    private ?string $appKey;
    private string $appUrl;

    public function __construct(PDO $pdo, ?string $appKey = null, string $appUrl = '')
    {
        $this->pdo = $pdo;
        $this->appKey = $appKey !== null && trim($appKey) !== '' ? trim($appKey) : null;
        $this->appUrl = rtrim(trim($appUrl), '/');
    }

    /**
     * Lists all user accounts (account metadata only; never password hashes or API keys).
     *
     * @return array<int, array{
     *   id: int,
     *   email: string,
     *   role: string,
     *   unsplash_username: ?string,
     *   has_unsplash_key: bool,
     *   is_active: bool,
     *   must_change_password: bool,
     *   last_synced_at: ?string,
     *   last_login_at: ?string,
     *   created_at: string
     * }>
     */
    public function listUsers(): array
    {
        $stmt = $this->pdo->query(
            'SELECT
                id,
                email,
                role,
                unsplash_username,
                (unsplash_access_key_enc IS NOT NULL AND unsplash_access_key_enc <> \'\') AS has_unsplash_key,
                is_active,
                must_change_password,
                last_synced_at,
                last_login_at,
                created_at
             FROM users
             ORDER BY id ASC'
        );

        $users = [];
        foreach ($stmt->fetchAll() as $row) {
            $users[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'role' => (string) $row['role'],
                'unsplash_username' => $row['unsplash_username'] !== null ? (string) $row['unsplash_username'] : null,
                'has_unsplash_key' => (int) $row['has_unsplash_key'] === 1,
                'is_active' => (int) $row['is_active'] === 1,
                'must_change_password' => (int) $row['must_change_password'] === 1,
                'last_synced_at' => $row['last_synced_at'] !== null ? (string) $row['last_synced_at'] : null,
                'last_login_at' => $row['last_login_at'] !== null ? (string) $row['last_login_at'] : null,
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $users;
    }

    /**
     * Creates a new user account with an encrypted optional Unsplash Access Key
     * and temporary password (with must_change_password = 1).
     *
     * @return array{ok: bool, error: ?string, user_id?: int, email?: string, temp_password?: string}
     */
    public function createUser(
        string $email,
        string $role,
        ?string $unsplashUsername,
        ?string $unsplashAccessKey = null,
        ?string $initialPassword = null
    ): array {
        $normalizedEmail = mb_strtolower(trim($email));
        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Please enter a valid email address.'];
        }

        $normalizedRole = strtolower(trim($role));
        if (!in_array($normalizedRole, self::ALLOWED_ROLES, true)) {
            return ['ok' => false, 'error' => 'Invalid role selected.'];
        }

        $username = $this->normalizeUsername($unsplashUsername);
        if ($username !== null && !preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $username)) {
            return ['ok' => false, 'error' => 'Unsplash username contains invalid characters.'];
        }

        if ($this->emailExists($normalizedEmail, null)) {
            return ['ok' => false, 'error' => 'A user with that email already exists.'];
        }

        if ($username !== null && $this->unsplashUsernameExists($username, null)) {
            return ['ok' => false, 'error' => 'That Unsplash username is already assigned to another user.'];
        }

        $encryptedKey = null;
        $trimmedKey = $unsplashAccessKey !== null ? trim($unsplashAccessKey) : '';
        if ($trimmedKey !== '') {
            if ($this->appKey === null) {
                return ['ok' => false, 'error' => 'Server app_key is not configured; cannot encrypt Unsplash Access Key.'];
            }
            $encryptedKey = Crypto::encrypt($trimmedKey, $this->appKey);
        }

        $password = $initialPassword !== null && trim($initialPassword) !== ''
            ? $initialPassword
            : $this->generateTempPassword();

        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Initial password must be at least 8 characters long.'];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO users
                (email, password_hash, role, unsplash_username, unsplash_access_key_enc, is_active, must_change_password)
             VALUES
                (:email, :password_hash, :role, :unsplash_username, :unsplash_access_key_enc, 1, 1)'
        );
        $stmt->execute([
            'email' => $normalizedEmail,
            'password_hash' => AuthService::hashPassword($password),
            'role' => $normalizedRole,
            'unsplash_username' => $username,
            'unsplash_access_key_enc' => $encryptedKey,
        ]);

        return [
            'ok' => true,
            'error' => null,
            'user_id' => (int) $this->pdo->lastInsertId(),
            'email' => $normalizedEmail,
            'temp_password' => $password,
        ];
    }

    /**
     * Updates a user's role, Unsplash username, optional encrypted Unsplash Access Key, and active status.
     * Prevents an admin from deactivating or demoting their own account.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function updateUser(
        int $actingAdminId,
        int $targetUserId,
        string $role,
        ?string $unsplashUsername,
        ?string $unsplashAccessKey,
        bool $clearUnsplashKey,
        bool $isActive
    ): array {
        $existing = $this->findUserById($targetUserId);
        if ($existing === null) {
            return ['ok' => false, 'error' => 'User account not found.'];
        }

        $normalizedRole = strtolower(trim($role));
        if (!in_array($normalizedRole, self::ALLOWED_ROLES, true)) {
            return ['ok' => false, 'error' => 'Invalid role selected.'];
        }

        if ($actingAdminId === $targetUserId) {
            if (!$isActive) {
                return ['ok' => false, 'error' => 'You cannot deactivate your own account.'];
            }
            if ($normalizedRole !== 'admin') {
                return ['ok' => false, 'error' => 'You cannot demote your own admin role.'];
            }
        }

        $username = $this->normalizeUsername($unsplashUsername);
        if ($username !== null && !preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $username)) {
            return ['ok' => false, 'error' => 'Unsplash username contains invalid characters.'];
        }

        if ($username !== null && $this->unsplashUsernameExists($username, $targetUserId)) {
            return ['ok' => false, 'error' => 'That Unsplash username is already assigned to another user.'];
        }

        $setClauses = [
            'role = :role',
            'unsplash_username = :unsplash_username',
            'is_active = :is_active',
        ];
        $params = [
            'role' => $normalizedRole,
            'unsplash_username' => $username,
            'is_active' => $isActive ? 1 : 0,
            'id' => $targetUserId,
        ];

        $trimmedKey = $unsplashAccessKey !== null ? trim($unsplashAccessKey) : '';
        if ($clearUnsplashKey) {
            $setClauses[] = 'unsplash_access_key_enc = NULL';
        } elseif ($trimmedKey !== '') {
            if ($this->appKey === null) {
                return ['ok' => false, 'error' => 'Server app_key is not configured; cannot encrypt Unsplash Access Key.'];
            }
            $setClauses[] = 'unsplash_access_key_enc = :unsplash_access_key_enc';
            $params['unsplash_access_key_enc'] = Crypto::encrypt($trimmedKey, $this->appKey);
        }

        $stmt = $this->pdo->prepare(
            'UPDATE users SET ' . implode(', ', $setClauses) . ' WHERE id = :id'
        );
        $stmt->execute($params);

        return ['ok' => true, 'error' => null];
    }

    /**
     * Toggles a user's active status. Admin cannot deactivate themselves.
     *
     * @return array{ok: bool, error: ?string, is_active?: bool}
     */
    public function toggleActive(int $actingAdminId, int $targetUserId): array
    {
        if ($actingAdminId === $targetUserId) {
            return ['ok' => false, 'error' => 'You cannot deactivate your own account.'];
        }

        $existing = $this->findUserById($targetUserId);
        if ($existing === null) {
            return ['ok' => false, 'error' => 'User account not found.'];
        }

        $newActive = (int) $existing['is_active'] === 1 ? 0 : 1;
        $stmt = $this->pdo->prepare('UPDATE users SET is_active = :is_active WHERE id = :id');
        $stmt->execute([
            'is_active' => $newActive,
            'id' => $targetUserId,
        ]);

        return [
            'ok' => true,
            'error' => null,
            'is_active' => $newActive === 1,
        ];
    }

    /**
     * Triggers an admin password reset for a target user:
     *   - mode = 'token': creates a one-time 24h SHA-256-hashed reset URL
     *   - mode = 'temp_password': sets a temporary password with must_change_password = 1
     *
     * @return array{
     *   ok: bool,
     *   error: ?string,
     *   mode?: string,
     *   email?: string,
     *   raw_token?: string,
     *   reset_url?: string,
     *   expires_hours?: int,
     *   temp_password?: string
     * }
     */
    public function resetUserPassword(int $actingAdminId, int $targetUserId, string $mode = 'token'): array
    {
        $existing = $this->findUserById($targetUserId);
        if ($existing === null) {
            return ['ok' => false, 'error' => 'User account not found.'];
        }

        $normalizedMode = strtolower(trim($mode));
        if ($normalizedMode === 'temp_password') {
            $tempPassword = $this->generateTempPassword();
            $stmt = $this->pdo->prepare(
                'UPDATE users
                 SET password_hash = :password_hash, must_change_password = 1
                 WHERE id = :id'
            );
            $stmt->execute([
                'password_hash' => AuthService::hashPassword($tempPassword),
                'id' => $targetUserId,
            ]);

            return [
                'ok' => true,
                'error' => null,
                'mode' => 'temp_password',
                'email' => (string) $existing['email'],
                'temp_password' => $tempPassword,
            ];
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $stmt = $this->pdo->prepare(
            'INSERT INTO password_reset_tokens (user_id, token_hash, created_by_admin_id, expires_at)
             VALUES (:user_id, :token_hash, :created_by_admin_id, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :hours HOUR))'
        );
        $stmt->bindValue(':user_id', $targetUserId, PDO::PARAM_INT);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->bindValue(':created_by_admin_id', $actingAdminId, PDO::PARAM_INT);
        $stmt->bindValue(':hours', self::RESET_TOKEN_HOURS, PDO::PARAM_INT);
        $stmt->execute();

        $path = '/reset-password?token=' . urlencode($rawToken);
        $resetUrl = $this->appUrl !== '' ? $this->appUrl . $path : $path;

        return [
            'ok' => true,
            'error' => null,
            'mode' => 'token',
            'email' => (string) $existing['email'],
            'raw_token' => $rawToken,
            'reset_url' => $resetUrl,
            'expires_hours' => self::RESET_TOKEN_HOURS,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, email, role, is_active FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row !== false ? $row : null;
    }

    private function emailExists(string $email, ?int $excludeUserId): bool
    {
        if ($excludeUserId !== null) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email AND id <> :exclude_id LIMIT 1');
            $stmt->execute(['email' => $email, 'exclude_id' => $excludeUserId]);
        } else {
            $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
            $stmt->execute(['email' => $email]);
        }

        return $stmt->fetchColumn() !== false;
    }

    private function unsplashUsernameExists(string $username, ?int $excludeUserId): bool
    {
        if ($excludeUserId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM users WHERE unsplash_username = :username AND id <> :exclude_id LIMIT 1'
            );
            $stmt->execute(['username' => $username, 'exclude_id' => $excludeUserId]);
        } else {
            $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE unsplash_username = :username LIMIT 1');
            $stmt->execute(['username' => $username]);
        }

        return $stmt->fetchColumn() !== false;
    }

    private function normalizeUsername(?string $username): ?string
    {
        if ($username === null) {
            return null;
        }
        $trimmed = ltrim(trim($username), '@');
        return $trimmed !== '' ? $trimmed : null;
    }

    private function generateTempPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%';
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }
}
