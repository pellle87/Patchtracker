<?php
declare(strict_types=1);

final class Auth
{
    private const MAX_FAIL_IP = 20;
    private const MAX_FAIL_USER = 8;
    private const WINDOW_MIN = 15;

    public static function isRateLimited(string $username): bool
    {
        $since = date('Y-m-d H:i:s', time() - self::WINDOW_MIN * 60);
        $byIp = (int) Db::val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > ?', [client_ip(), $since]);
        $byUser = $username === '' ? 0
            : (int) Db::val('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at > ?', [$username, $since]);
        return $byIp >= self::MAX_FAIL_IP || $byUser >= self::MAX_FAIL_USER;
    }

    public static function recordFailure(string $username): void
    {
        Db::exec('INSERT INTO login_attempts (ip, username) VALUES (?, ?)', [client_ip(), mb_substr($username, 0, 190)]);
        Db::exec('DELETE FROM login_attempts WHERE created_at < ?', [date('Y-m-d H:i:s', time() - 86400)]);
    }

    /** Checks username + password. Returns the user row or null. */
    public static function checkPassword(string $username, string $password): ?array
    {
        $user = Db::row("SELECT * FROM users WHERE username = ? AND active = 1 AND auth_source = 'local'", [$username]);
        $hash = $user['password_hash'] ?? null;
        if (!$hash) {
            // Same cost as a real check so user enumeration by timing is harder.
            password_verify($password, '$2y$10$D2ahsXyfjeu9wVYjBUvD/OAa6okFVeYq2T8FKHbdLBXfiDh97oJg2');
            return null;
        }
        if (!password_verify($password, $hash)) {
            return null;
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        return $user;
    }

    public static function startMfa(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['pending_mfa'] = ['uid' => $userId, 't' => time(), 'tries' => 0];
    }

    public static function pendingMfaUser(): ?array
    {
        $p = $_SESSION['pending_mfa'] ?? null;
        if (!$p || time() - $p['t'] > 300 || $p['tries'] >= 5) {
            unset($_SESSION['pending_mfa']);
            return null;
        }
        return Db::row('SELECT * FROM users WHERE id = ? AND active = 1', [$p['uid']]);
    }

    public static function verifyPendingTotp(string $code): bool
    {
        $user = self::pendingMfaUser();
        if (!$user || !$user['totp_enabled']) {
            return false;
        }
        $_SESSION['pending_mfa']['tries']++;
        $secret = Crypto::decrypt((string) $user['totp_secret_enc']);
        if ($secret === null) {
            return false;
        }
        $step = Totp::verify($secret, $code, (int) $user['totp_last_step']);
        if ($step === null) {
            return false;
        }
        Db::exec('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $user['id']]);
        unset($_SESSION['pending_mfa']);
        self::completeLogin((int) $user['id'], 'password+totp');
        return true;
    }

    public static function completeLogin(int $userId, string $method): void
    {
        session_regenerate_id(true);
        unset($_SESSION['pending_mfa'], $_SESSION['csrf']);
        $_SESSION['uid'] = $userId;
        $_SESSION['login_method'] = $method;
        $_SESSION['last_seen'] = time();
        Db::exec('UPDATE users SET last_login = NOW() WHERE id = ?', [$userId]);
        audit('login', $method);
    }

    public static function hasMfa(int $userId): bool
    {
        $u = Db::row('SELECT totp_enabled FROM users WHERE id = ?', [$userId]);
        if ($u && (int) $u['totp_enabled'] === 1) {
            return true;
        }
        return (int) Db::val('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$userId]) > 0;
    }

    public static function logout(): void
    {
        audit('logout');
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    public static function passwordPolicyError(string $pw): ?string
    {
        if (mb_strlen($pw) < 12) {
            return t('Lösenordet måste vara minst 12 tecken.');
        }
        if (mb_strlen($pw) > 200) {
            return t('Lösenordet är för långt.');
        }
        return null;
    }
}
