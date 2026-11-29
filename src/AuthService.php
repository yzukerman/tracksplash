<?php

declare(strict_types=1);

namespace Tracksplash;

use PDO;

/**
 * Handles session lifecycle, authentication, CSRF protection, and RBAC.
 */
final class AuthService
{
    private PDO $pdo;
    private string $appEnv;

    public function __construct(PDO $pdo, string $appEnv = 'local')
    {
        $this->pdo = $pdo;
        $this->appEnv = $appEnv;
    }

    /**
     * Starts a hardened PHP session with app_env-aware Secure cookie flag.
     */
    public function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isProduction = ($this->appEnv === 'production');

        session_start([
            'cookie_httponly' => true,
            'cookie_secure' => $isProduction,
            'cookie_samesite' => 'Lax',
            'use_strict_mode' => true,
        ]);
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

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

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
     *
     * @return array<string, mixed>
     */
    public function requireAuth(): array
    {
        $user = $this->getCurrentUser();
        if ($user === null) {
            header('Location: /login');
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
