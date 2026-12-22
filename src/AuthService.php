<?php

declare(strict_types=1);

namespace Tracksplash;

use PDO;

/**
 * Handles session lifecycle, authentication, CSRF protection, and RBAC.
 */
final class AuthService
{
    // Dummy bcrypt hash used to equalize login verification timing for unknown emails.
    private const DUMMY_PASSWORD_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    private PDO $pdo;
    private string $appEnv;

    public function __construct(PDO $pdo, string $appEnv = 'local')
    {
        $this->pdo = $pdo;
        $this->appEnv = $appEnv;
    }

    /**
     * Returns session cookie configuration derived from app_env.
     *
     * @return array<string, mixed>
     */
    public function getSessionOptions(): array
    {
        $isProduction = ($this->appEnv === 'production');

        return [
            'cookie_httponly' => true,
            'cookie_secure' => $isProduction,
            'cookie_samesite' => 'Lax',
            'cookie_path' => '/',
            'cookie_lifetime' => 0,
            'use_strict_mode' => true,
            'use_only_cookies' => true,
        ];
    }

    /**
     * Starts a hardened PHP session with app_env-aware Secure cookie flag.
     */
    public function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_start($this->getSessionOptions());
    }

    /**
     * Hashes a plaintext password using Argon2id when available, falling back to bcrypt.
     */
    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }

    /**
     * Authenticates a user by email and password, regenerating the session ID on success.
     */
    public function attemptLogin(string $email, string $password): bool
    {
        $this->startSession();

        $stmt = $this->pdo->prepare(
            'SELECT id, email, password_hash, role, unsplash_username, is_active, must_change_password
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute(['email' => mb_strtolower(trim($email))]);
        $user = $stmt->fetch();

        if ($user === false || (int) $user['is_active'] !== 1) {
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            return false;
        }

        if (!password_verify($password, (string) $user['password_hash'])) {
            return false;
        }

        session_regenerate_id(true);

        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_role'] = (string) $user['role'];
        $_SESSION['user_email'] = (string) $user['email'];
        $_SESSION['must_change_password'] = (int) $user['must_change_password'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $updateStmt = $this->pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id');
        $updateStmt->execute(['id' => (int) $user['id']]);

        return true;
    }

    /**
     * Destroys the current session and expires the session cookie.
     */
    public function logout(): void
    {
        $this->startSession();

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params['path'],
                    'domain' => $params['domain'],
                    'secure' => (bool) $params['secure'],
                    'httponly' => (bool) $params['httponly'],
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]
            );
        }

        session_destroy();
    }

    /**
     * Returns the currently authenticated active user, re-verifying is_active on every request.
     *
     * @return array<string, mixed>|null
     */
    public function getCurrentUser(): ?array
    {
        $this->startSession();

        if (empty($_SESSION['user_id'])) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id, email, role, unsplash_username, is_active, must_change_password
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => (int) $_SESSION['user_id']]);
        $user = $stmt->fetch();

        if ($user === false || (int) $user['is_active'] !== 1) {
            $this->logout();
            return null;
        }

        $_SESSION['user_role'] = (string) $user['role'];
        $_SESSION['must_change_password'] = (int) $user['must_change_password'];

        return $user;
    }

    /**
     * Ensures a user is authenticated; redirects to /login otherwise.
     * Enforces must_change_password redirect to /account/password unless on that route.
     *
     * @return array<string, mixed>
     */
    public function requireAuth(bool $allowPasswordChangePage = false): array
    {
        $user = $this->getCurrentUser();
        if ($user === null) {
            header('Location: /login');
            exit;
        }

        if (!$allowPasswordChangePage && (int) $user['must_change_password'] === 1) {
            header('Location: /account/password');
            exit;
        }

        return $user;
    }

    /**
     * Ensures the authenticated user has the admin role; returns HTTP 403 otherwise.
     *
     * @return array<string, mixed>
     */
    public function requireAdmin(): array
    {
        $user = $this->requireAuth();
        if ($user['role'] !== 'admin') {
            http_response_code(403);
            exit('Forbidden');
        }

        return $user;
    }

    /**
     * Updates the authenticated user's password and clears must_change_password.
     * Requires the current password unless $mustChangePassword is true.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function changeOwnPassword(
        int $userId,
        ?string $currentPassword,
        string $newPassword,
        bool $mustChangePassword
    ): array {
        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'New password must be at least 8 characters long.'];
        }

        $stmt = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id AND is_active = 1 LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return ['ok' => false, 'error' => 'Account not found or inactive.'];
        }

        if (!$mustChangePassword) {
            if ($currentPassword === null || $currentPassword === '' || !password_verify($currentPassword, (string) $row['password_hash'])) {
                return ['ok' => false, 'error' => 'Current password is incorrect.'];
            }
        }

        $newHash = self::hashPassword($newPassword);
        $update = $this->pdo->prepare(
            'UPDATE users
             SET password_hash = :password_hash, must_change_password = 0
             WHERE id = :id'
        );
        $update->execute([
            'password_hash' => $newHash,
            'id' => $userId,
        ]);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $_SESSION['must_change_password'] = 0;
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * Issues a one-time self-service password reset token for an active user,
     * subject to a per-user cooldown to prevent email flooding.
     *
     * @return array{token: string, email: string, expires_minutes: int}|null
     */
    public function createSelfServiceResetToken(
        string $email,
        int $ttlMinutes = 60,
        int $cooldownMinutes = 5
    ): ?array {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $userStmt = $this->pdo->prepare(
            'SELECT id, email
             FROM users
             WHERE email = :email AND is_active = 1
             LIMIT 1'
        );
        $userStmt->execute(['email' => $normalizedEmail]);
        $user = $userStmt->fetch();
        if ($user === false) {
            return null;
        }

        $userId = (int) $user['id'];
        $ttl = max(5, min(1440, $ttlMinutes));
        $cooldown = max(0, min(60, $cooldownMinutes));

        if ($cooldown > 0) {
            $recentStmt = $this->pdo->prepare(
                'SELECT id
                 FROM password_reset_tokens
                 WHERE user_id = :user_id
                   AND used_at IS NULL
                   AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL :cooldown MINUTE)
                 LIMIT 1'
            );
            $recentStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $recentStmt->bindValue(':cooldown', $cooldown, PDO::PARAM_INT);
            $recentStmt->execute();
            if ($recentStmt->fetch() !== false) {
                return null;
            }
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $insert = $this->pdo->prepare(
            'INSERT INTO password_reset_tokens (user_id, token_hash, created_by_admin_id, expires_at)
             VALUES (:user_id, :token_hash, NULL, DATE_ADD(UTC_TIMESTAMP(), INTERVAL :ttl MINUTE))'
        );
        $insert->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $insert->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $insert->bindValue(':ttl', $ttl, PDO::PARAM_INT);
        $insert->execute();

        return [
            'token' => $rawToken,
            'email' => (string) $user['email'],
            'expires_minutes' => $ttl,
        ];
    }

    /**
     * Validates a raw password reset token without consuming it.
     *
     * @return array{token_id: int, user_id: int, email: string, expires_at: string}|null
     */
    public function validateResetToken(string $rawToken): ?array
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '') {
            return null;
        }

        $tokenHash = hash('sha256', $trimmed);
        $stmt = $this->pdo->prepare(
            'SELECT t.id AS token_id, t.user_id, t.expires_at, u.email
             FROM password_reset_tokens t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :token_hash
               AND t.used_at IS NULL
               AND t.expires_at > UTC_TIMESTAMP()
               AND u.is_active = 1
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'token_id' => (int) $row['token_id'],
            'user_id' => (int) $row['user_id'],
            'email' => (string) $row['email'],
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    /**
     * Atomically redeems a one-time password reset token and sets a new password.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function redeemResetToken(string $rawToken, string $newPassword): array
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '') {
            return ['ok' => false, 'error' => 'Invalid or missing password reset token.'];
        }

        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'New password must be at least 8 characters long.'];
        }

        $tokenHash = hash('sha256', $trimmed);
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT t.id AS token_id, t.user_id
                 FROM password_reset_tokens t
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE t.token_hash = :token_hash
                   AND t.used_at IS NULL
                   AND t.expires_at > UTC_TIMESTAMP()
                   AND u.is_active = 1
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute(['token_hash' => $tokenHash]);
            $row = $stmt->fetch();

            if ($row === false) {
                if ($startedTx) {
                    $this->pdo->rollBack();
                }
                return ['ok' => false, 'error' => 'This password reset link is invalid, expired, or has already been used.'];
            }

            $userId = (int) $row['user_id'];
            $newHash = self::hashPassword($newPassword);

            $updateUser = $this->pdo->prepare(
                'UPDATE users
                 SET password_hash = :password_hash, must_change_password = 0
                 WHERE id = :user_id'
            );
            $updateUser->execute([
                'password_hash' => $newHash,
                'user_id' => $userId,
            ]);

            $markUsed = $this->pdo->prepare(
                'UPDATE password_reset_tokens
                 SET used_at = UTC_TIMESTAMP()
                 WHERE user_id = :user_id AND used_at IS NULL'
            );
            $markUsed->execute(['user_id' => $userId]);

            if ($startedTx) {
                $this->pdo->commit();
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns the session CSRF token, generating one if needed.
     */
    public function getCsrfToken(): string
    {
        $this->startSession();

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['csrf_token'];
    }

    /**
     * Validates a submitted CSRF token against the session token.
     */
    public function verifyCsrfToken(?string $token): bool
    {
        $this->startSession();

        if (empty($_SESSION['csrf_token']) || !is_string($token) || $token === '') {
            return false;
        }

        return hash_equals((string) $_SESSION['csrf_token'], $token);
    }
}
