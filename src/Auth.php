<?php

declare(strict_types=1);

namespace App;

use PDO;

final class Auth
{
    private const REMEMBER_COOKIE = 'phptodo_remember';
    private const REMEMBER_DAYS = 30;

    /**
     * Log a user in (after the caller verified credentials).
     *
     * @param array<string, mixed> $user users table row
     */
    public static function login(array $user, bool $remember): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['password_fingerprint'] = self::passwordFingerprint($user['password']);
        unset($_SESSION['csrf_token']);

        if ($remember) {
            self::issueRememberToken((int) $user['id']);
        }
    }

    public static function passwordFingerprint(string $hash): string
    {
        return hash('sha256', $hash);
    }

    public static function logout(): void
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if (is_string($cookie) && $cookie !== '' && str_contains($cookie, ':')) {
            [$selector] = explode(':', $cookie, 2);
            Database::pdo()
                ->prepare('DELETE FROM user_remember_tokens WHERE selector = ?')
                ->execute([$selector]);
        }
        self::clearRememberCookie();

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            unset($params['lifetime']);
            $params['expires'] = time() - 3600;
            $params['samesite'] = $params['samesite'] ?: 'Lax';
            setcookie(session_name(), '', $params);
        }
        session_destroy();
    }

    /**
     * The current user row, or null. Falls back to the remember-me cookie
     * (validated against a hashed, expiring token, then rotated).
     *
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        $pdo = Database::pdo();

        if (isset($_SESSION['user_id'])) {
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) $_SESSION['user_id']]);
            $user = $stmt->fetch();
            $fingerprint = $_SESSION['password_fingerprint'] ?? null;
            if ($user && $user['email_verified'] && is_string($fingerprint)
                && hash_equals(self::passwordFingerprint($user['password']), $fingerprint)
            ) {
                return $user;
            }
            unset($_SESSION['user_id'], $_SESSION['password_fingerprint']);
            self::clearRememberCookie();

            return null;
        }

        return self::loginViaRememberCookie();
    }

    /**
     * Require a logged-in, email-verified user or redirect to /login.
     *
     * @return array<string, mixed>
     */
    public static function requireLogin(): array
    {
        $user = self::user();
        if ($user === null || !$user['email_verified']) {
            redirect('/login');
        }

        return $user;
    }

    /**
     * Same as requireLogin() but for JSON endpoints.
     *
     * @return array<string, mixed>
     */
    public static function requireLoginJson(): array
    {
        $user = self::user();
        if ($user === null || !$user['email_verified']) {
            json_response(['success' => false, 'error' => 'Not logged in.'], 401);
        }

        return $user;
    }

    /**
     * Require an admin or super_admin user.
     *
     * @return array<string, mixed>
     */
    public static function requireAdmin(): array
    {
        $user = self::requireLogin();
        if (!self::isAdmin($user)) {
            redirect('/tasks');
        }

        return $user;
    }

    /** @param array<string, mixed> $user */
    public static function isAdmin(array $user): bool
    {
        return in_array($user['role'], ['admin', 'super_admin'], true);
    }

    /** @return array<string, mixed>|null */
    private static function loginViaRememberCookie(): ?array
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if (!is_string($cookie) || $cookie === '' || !str_contains($cookie, ':')) {
            return null;
        }

        [$selector, $validator] = explode(':', $cookie, 2);

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT t.id AS token_id, t.token_hash,
                (t.expires_at <= NOW()) AS is_expired, u.*
                FROM user_remember_tokens t INNER JOIN users u ON u.id = t.user_id
                WHERE t.selector = ? FOR UPDATE');
            $stmt->execute([$selector]);
            $row = $stmt->fetch();
            $valid = $row && !$row['is_expired'] && $row['email_verified']
                && hash_equals($row['token_hash'], hash('sha256', $validator));
            if ($row && ($valid || $row['is_expired'] || !$row['email_verified'])) {
                $pdo->prepare('DELETE FROM user_remember_tokens WHERE id = ?')->execute([$row['token_id']]);
            }
            if ($valid) {
                self::issueRememberToken((int) $row['id']);
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
        if (!$valid) {
            // A concurrent request may already have sent a replacement cookie.
            return null;
        }

        session_regenerate_id(true);
        unset($_SESSION['csrf_token'], $row['token_id'], $row['token_hash'], $row['is_expired']);
        $_SESSION['user_id'] = (int) $row['id'];
        $_SESSION['password_fingerprint'] = self::passwordFingerprint($row['password']);

        return $row;
    }

    private static function issueRememberToken(int $userId): void
    {
        $selector = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));

        Database::pdo()->prepare(
            'INSERT INTO user_remember_tokens (user_id, selector, token_hash, expires_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))'
        )->execute([$userId, $selector, hash('sha256', $validator), self::REMEMBER_DAYS]);

        setcookie(self::REMEMBER_COOKIE, $selector . ':' . $validator, [
            'expires'  => time() + 86400 * self::REMEMBER_DAYS,
            'path'     => app_cookie_path(),
            'secure'   => request_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function clearRememberCookie(): void
    {
        if (isset($_COOKIE[self::REMEMBER_COOKIE])) {
            setcookie(self::REMEMBER_COOKIE, '', [
                'expires'  => time() - 3600,
                'path'     => app_cookie_path(),
                'secure'   => request_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        }
    }
}
