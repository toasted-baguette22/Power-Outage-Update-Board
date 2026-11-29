<?php
declare(strict_types=1);

/**
 * Sessions, CSRF protection, session-based ownership and the utility-desk role.
 *
 * - Every visitor gets a random owner_token stored in their server-side session.
 *   Reports remember the token of their creator; only that session may edit or
 *   delete them (and only while still "reported").
 * - The "desk" role is granted by a passcode that lives in the environment
 *   (DESK_PASSCODE), never in the source code.
 * - Every state-changing request must send the session's CSRF token in the
 *   X-CSRF-Token header.
 */
final class Security
{
    private const MAX_LOGIN_FAILURES = 5;
    private const LOCK_SECONDS = 60;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('outage_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['owner_token'])) {
            $_SESSION['owner_token'] = bin2hex(random_bytes(16));
        }
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }

    private static function isHttps(): bool
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }

    public static function ownerToken(): string
    {
        return (string) $_SESSION['owner_token'];
    }

    public static function csrfToken(): string
    {
        return (string) $_SESSION['csrf'];
    }

    /** Throws 403 unless the request carries the correct CSRF token. */
    public static function requireCsrf(): void
    {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($sent === '' || !hash_equals(self::csrfToken(), $sent)) {
            throw new HttpException(403, 'csrf_failed', 'Missing or invalid security token. Reload the page and try again.');
        }
    }

    public static function isDesk(): bool
    {
        return ($_SESSION['role'] ?? '') === 'desk';
    }

    public static function requireDesk(): void
    {
        if (!self::isDesk()) {
            throw new HttpException(403, 'forbidden', 'Only the utility desk can do that. Sign in first.');
        }
    }

    public static function login(string $passcode): void
    {
        $expected = Config::get('DESK_PASSCODE');
        if ($expected === '') {
            throw new HttpException(503, 'desk_disabled', 'Desk sign-in is not configured on this server.');
        }
        $lockUntil = (int) ($_SESSION['login_lock_until'] ?? 0);
        if ($lockUntil > time()) {
            throw new HttpException(429, 'too_many_attempts', 'Too many failed attempts. Try again in a minute.');
        }
        if (!hash_equals(hash('sha256', $expected), hash('sha256', $passcode))) {
            $_SESSION['login_failures'] = (int) ($_SESSION['login_failures'] ?? 0) + 1;
            if ($_SESSION['login_failures'] >= self::MAX_LOGIN_FAILURES) {
                $_SESSION['login_lock_until'] = time() + self::LOCK_SECONDS;
                $_SESSION['login_failures'] = 0;
            }
            throw new HttpException(401, 'bad_credentials', 'Incorrect passcode.');
        }
        unset($_SESSION['login_failures'], $_SESSION['login_lock_until']);
        session_regenerate_id(true);          // prevent session fixation
        $_SESSION['role'] = 'desk';
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public static function logout(): void
    {
        session_regenerate_id(true);
        unset($_SESSION['role']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}
