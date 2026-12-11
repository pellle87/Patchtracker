<?php
declare(strict_types=1);

/* ---------- Output ---------- */

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function t(string $text, array $params = []): string
{
    return Lang::t($text, $params);
}

function base_path(): string
{
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($dir, '/');
}

function url(string $path = ''): string
{
    return base_path() . '/' . ltrim($path, '/');
}

/** Absolute base URL, e.g. https://patch.example.com/sub/public */
function app_url(): string
{
    $configured = trim((string) Settings::get('app_url', ''));
    if ($configured === '') {
        $configured = trim((string) getenv('PATCHTRACKER_BASE_URL'));
    }
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    $scheme = is_https() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (trust_proxy() && !empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
        $host = explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0];
    }
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host);
    return $scheme . '://' . $host . base_path();
}

function trust_proxy(): bool
{
    if (getenv('PATCHTRACKER_TRUST_PROXY') === '1') {
        return true;
    }
    if (app_config() === null) {
        return false;
    }
    return Settings::get('trust_proxy', '0') === '1';
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (trust_proxy() && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
        return true;
    }
    return false;
}

function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (trust_proxy() && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            $ip = $first;
        }
    }
    return substr($ip, 0, 64);
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function fmt_date(?string $dt, bool $withTime = false): string
{
    if (!$dt) {
        return '–';
    }
    $ts = strtotime($dt);
    if ($ts === false) {
        return '–';
    }
    return date($withTime ? 'Y-m-d H:i' : 'Y-m-d', $ts);
}

function days_since(?string $dt): ?int
{
    if (!$dt) {
        return null;
    }
    $d = (new DateTimeImmutable($dt))->setTime(0, 0);
    $now = (new DateTimeImmutable('today'));
    return (int) $d->diff($now)->format('%r%a');
}

/* ---------- Session & security ---------- */

function session_start_secure(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('PTSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_path() . '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();

    $timeout = max(5, (int) Settings::get('session_timeout_min', '480')) * 60;
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > $timeout) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
}

function send_security_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        . "connect-src 'self'; form-action 'self' https://login.microsoftonline.com; frame-ancestors 'none'; base-uri 'self'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => t('Ogiltig session, ladda om sidan.')], 403);
        }
        http_response_code(403);
        exit(t('Ogiltig session, ladda om sidan.'));
    }
}

function is_ajax(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function post_str(string $key, int $max = 1000): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}

function get_str(string $key, int $max = 200): string
{
    $v = $_GET[$key] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}

function post_int(string $key): int
{
    return (int) ($_POST[$key] ?? 0);
}

function get_int(string $key): int
{
    return (int) ($_GET[$key] ?? 0);
}

function post_ids(string $key): array
{
    $raw = $_POST[$key] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $ids = array_map('intval', $raw);
    return array_values(array_unique(array_filter($ids, fn($i) => $i > 0)));
}

function valid_date(string $d): bool
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

/* ---------- Users ---------- */

function current_user(): ?array
{
    static $user = null;
    static $loaded = false;
    if ($loaded) {
        return $user;
    }
    $loaded = true;
    $id = $_SESSION['uid'] ?? null;
    if (!$id) {
        return null;
    }
    $user = Db::row('SELECT * FROM users WHERE id = ? AND active = 1', [$id]);
    if (!$user) {
        $_SESSION = [];
        $user = null;
    }
    return $user;
}

const ROLE_LEVEL = ['viewer' => 1, 'operator' => 2, 'admin' => 3];

function has_role(string $role): bool
{
    $u = current_user();
    return $u !== null && ROLE_LEVEL[$u['role']] >= ROLE_LEVEL[$role];
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => t('Du är inte inloggad.')], 401);
        }
        $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        redirect('login.php');
    }
    // Enforce MFA enrollment for local accounts when required.
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($u['auth_source'] === 'local' && Settings::get('require_mfa', '0') === '1'
        && !in_array($script, ['profile.php', 'logout.php', 'webauthn.php'], true)
        && !Auth::hasMfa((int) $u['id'])) {
        flash('warning', t('Du måste aktivera TOTP eller en passkey innan du kan fortsätta.'));
        redirect('profile.php');
    }
    return $u;
}

function require_role(string $role): array
{
    $u = require_login();
    if (!has_role($role)) {
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => t('Behörighet saknas.')], 403);
        }
        http_response_code(403);
        Layout::header(t('Behörighet saknas'));
        echo '<div class="card"><p>' . e(t('Du har inte behörighet till den här sidan.')) . '</p></div>';
        Layout::footer();
        exit;
    }
    return $u;
}

function audit(string $action, string $details = ''): void
{
    try {
        Db::exec(
            'INSERT INTO audit_log (user_id, action, details, ip) VALUES (?, ?, ?, ?)',
            [$_SESSION['uid'] ?? null, $action, mb_substr($details, 0, 1000), client_ip()]
        );
    } catch (Throwable $e) {
        error_log('audit failed: ' . $e->getMessage());
    }
}

function role_label(string $role): string
{
    return match ($role) {
        'admin' => t('Administratör'),
        'operator' => t('Operatör'),
        default => t('Läsbehörighet'),
    };
}

function b64url_encode(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    $out = base64_decode($s, true);
    return $out === false ? '' : $out;
}
