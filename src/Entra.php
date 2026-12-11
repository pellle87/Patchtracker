<?php
declare(strict_types=1);

/**
 * Sign-in with Microsoft Entra ID (OpenID Connect, authorization code
 * flow with PKCE). All settings are made in the web GUI (Settings).
 */
final class Entra
{
    private const LOGIN_HOST = 'https://login.microsoftonline.com';

    public static function enabled(): bool
    {
        return Settings::get('entra_enabled', '0') === '1'
            && Settings::get('entra_tenant_id', '') !== ''
            && Settings::get('entra_client_id', '') !== ''
            && Settings::isSet('entra_client_secret');
    }

    public static function redirectUri(): string
    {
        return app_url() . '/entra_callback.php';
    }

    private static function tenant(): string
    {
        $t = (string) Settings::get('entra_tenant_id', '');
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $t)) {
            throw new RuntimeException('Tenant ID must be a GUID');
        }
        return strtolower($t);
    }

    public static function authorizeUrl(): string
    {
        $state = b64url_encode(random_bytes(24));
        $nonce = b64url_encode(random_bytes(24));
        $verifier = b64url_encode(random_bytes(48));
        $_SESSION['entra'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 't' => time()];
        $q = http_build_query([
            'client_id' => Settings::get('entra_client_id'),
            'response_type' => 'code',
            'redirect_uri' => self::redirectUri(),
            'response_mode' => 'query',
            'scope' => 'openid profile email User.Read',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => b64url_encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
        return self::LOGIN_HOST . '/' . self::tenant() . '/oauth2/v2.0/authorize?' . $q;
    }

    /** Handles the callback and returns the local user id. */
    public static function handleCallback(array $query): int
    {
        $sess = $_SESSION['entra'] ?? null;
        unset($_SESSION['entra']);
        if (!$sess || time() - $sess['t'] > 600) {
            throw new RuntimeException(t('Inloggningen tog för lång tid, försök igen.'));
        }
        if (!empty($query['error'])) {
            throw new RuntimeException('Entra: ' . mb_substr((string) ($query['error_description'] ?? $query['error']), 0, 300));
        }
        if (!hash_equals($sess['state'], (string) ($query['state'] ?? ''))) {
            throw new RuntimeException('Invalid state');
        }
        $code = (string) ($query['code'] ?? '');
        if ($code === '') {
            throw new RuntimeException('No code');
        }

        $tokens = self::post(self::LOGIN_HOST . '/' . self::tenant() . '/oauth2/v2.0/token', [
            'client_id' => Settings::get('entra_client_id'),
            'client_secret' => Settings::get('entra_client_secret'),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
            'code_verifier' => $sess['verifier'],
            'scope' => 'openid profile email User.Read',
        ]);
        if (empty($tokens['id_token'])) {
            throw new RuntimeException('Entra: ' . ($tokens['error_description'] ?? 'no id_token'));
        }
        $claims = self::verifyIdToken($tokens['id_token'], $sess['nonce']);
        $groups = self::groups($claims, (string) ($tokens['access_token'] ?? ''));
        return self::provisionUser($claims, $groups);
    }

    public static function verifyIdToken(string $jwt, string $nonce): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed token');
        }
        $header = json_decode(b64url_decode($parts[0]), true);
        $claims = json_decode(b64url_decode($parts[1]), true);
        if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256') {
            throw new RuntimeException('Unsupported token');
        }
        $pem = self::signingKey((string) ($header['kid'] ?? ''));
        $ok = openssl_verify($parts[0] . '.' . $parts[1], b64url_decode($parts[2]), $pem, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new RuntimeException('Bad token signature');
        }
        $tenant = self::tenant();
        $now = time();
        if (($claims['iss'] ?? '') !== self::LOGIN_HOST . '/' . $tenant . '/v2.0') {
            throw new RuntimeException('Wrong issuer');
        }
        if (($claims['aud'] ?? '') !== Settings::get('entra_client_id')) {
            throw new RuntimeException('Wrong audience');
        }
        if (strtolower((string) ($claims['tid'] ?? '')) !== $tenant) {
            throw new RuntimeException('Wrong tenant');
        }
        if ((int) ($claims['exp'] ?? 0) < $now - 120 || (int) ($claims['nbf'] ?? 0) > $now + 120) {
            throw new RuntimeException('Token expired');
        }
        if (!hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
            throw new RuntimeException('Nonce mismatch');
        }
        if (empty($claims['oid'])) {
            throw new RuntimeException('Token has no oid');
        }
        return $claims;
    }

    private static function signingKey(string $kid): string
    {
        $cacheFile = DATA_DIR . '/entra_jwks.json';
        $jwks = null;
        if (is_file($cacheFile) && filemtime($cacheFile) > time() - 86400) {
            $jwks = json_decode((string) file_get_contents($cacheFile), true);
        }
        $find = function (?array $set) use ($kid): ?array {
            foreach ($set['keys'] ?? [] as $k) {
                if (($k['kid'] ?? '') === $kid) {
                    return $k;
                }
            }
            return null;
        };
        $key = $find($jwks);
        if ($key === null) {
            $jwks = self::get(self::LOGIN_HOST . '/' . self::tenant() . '/discovery/v2.0/keys');
            @file_put_contents($cacheFile, json_encode($jwks));
            $key = $find($jwks);
        }
        if ($key === null) {
            throw new RuntimeException('Signing key not found');
        }
        if (!empty($key['x5c'][0])) {
            $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($key['x5c'][0], 64, "\n") . "-----END CERTIFICATE-----\n";
            $pub = openssl_pkey_get_public($pem);
            if ($pub !== false) {
                return openssl_pkey_get_details($pub)['key'];
            }
        }
        $rsa = WebAuthn::derSeq(WebAuthn::derInt(b64url_decode($key['n'])) . WebAuthn::derInt(b64url_decode($key['e'])));
        $der = WebAuthn::derSeq(hex2bin('300d06092a864886f70d0101010500') . WebAuthn::derBitString($rsa));
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Group object ids from the token, or via Graph when there are too many for the token. */
    private static function groups(array $claims, string $accessToken): array
    {
        if (isset($claims['groups']) && is_array($claims['groups'])) {
            return array_map('strtolower', $claims['groups']);
        }
        $mapped = array_keys(self::groupMap());
        $overage = isset($claims['_claim_names']['groups']) || isset($claims['hasgroups']);
        if (!$overage || $accessToken === '' || !$mapped) {
            return [];
        }
        try {
            $res = self::post('https://graph.microsoft.com/v1.0/me/checkMemberGroups', null, [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ], json_encode(['groupIds' => array_slice($mapped, 0, 20)]));
            return array_map('strtolower', $res['value'] ?? []);
        } catch (Throwable $e) {
            error_log('Entra group lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array<string,string> group id => role */
    public static function groupMap(): array
    {
        $map = json_decode((string) Settings::get('entra_group_map', '[]'), true);
        $out = [];
        foreach (is_array($map) ? $map : [] as $row) {
            $gid = strtolower(trim((string) ($row['group'] ?? '')));
            $role = (string) ($row['role'] ?? '');
            if ($gid !== '' && isset(ROLE_LEVEL[$role])) {
                $out[$gid] = $role;
            }
        }
        return $out;
    }

    private static function provisionUser(array $claims, array $groups): int
    {
        $oid = strtolower((string) $claims['oid']);
        $upn = mb_substr((string) ($claims['preferred_username'] ?? $claims['email'] ?? $oid), 0, 190);
        $name = mb_substr((string) ($claims['name'] ?? $upn), 0, 190);
        $email = mb_substr((string) ($claims['email'] ?? (str_contains($upn, '@') ? $upn : '')), 0, 190);

        $role = null;
        foreach (self::groupMap() as $gid => $r) {
            if (in_array($gid, $groups, true) && ($role === null || ROLE_LEVEL[$r] > ROLE_LEVEL[$role])) {
                $role = $r;
            }
        }

        $user = Db::row('SELECT * FROM users WHERE entra_oid = ?', [$oid]);
        if (!$user && Settings::get('entra_link_existing', '1') === '1') {
            $user = Db::row(
                'SELECT * FROM users WHERE entra_oid IS NULL AND (username = ? OR (email <> \'\' AND email = ?))',
                [$upn, $email]
            );
            if ($user) {
                Db::exec('UPDATE users SET entra_oid = ? WHERE id = ?', [$oid, $user['id']]);
                audit('entra_link', $upn);
            }
        }

        if ($user) {
            if (!(int) $user['active']) {
                throw new RuntimeException(t('Kontot är inaktiverat.'));
            }
            if ($role === null && self::groupMap() && Settings::get('entra_default_role', 'viewer') === 'none'
                && $user['auth_source'] === 'entra') {
                throw new RuntimeException(t('Ditt konto är inte medlem i någon grupp som har åtkomst.'));
            }
            $newRole = $role ?? $user['role'];
            Db::exec(
                'UPDATE users SET display_name = ?, email = ?, role = ? WHERE id = ?',
                [$name, $email ?: $user['email'], $newRole, $user['id']]
            );
            return (int) $user['id'];
        }

        $default = Settings::get('entra_default_role', 'viewer');
        if ($role === null) {
            if (Settings::get('entra_auto_create', '1') !== '1' || $default === 'none' || !isset(ROLE_LEVEL[$default])) {
                throw new RuntimeException(t('Ditt konto har inte åtkomst till PatchTracker.'));
            }
            $role = $default;
        } elseif (Settings::get('entra_auto_create', '1') !== '1') {
            throw new RuntimeException(t('Ditt konto har inte åtkomst till PatchTracker.'));
        }
        $username = $upn;
        if (Db::val('SELECT COUNT(*) FROM users WHERE username = ?', [$username]) > 0) {
            $username = mb_substr($upn, 0, 170) . '-' . substr($oid, 0, 8);
        }
        Db::exec(
            "INSERT INTO users (username, display_name, email, role, auth_source, entra_oid) VALUES (?, ?, ?, ?, 'entra', ?)",
            [$username, $name, $email, $role, $oid]
        );
        $id = Db::lastId();
        audit('entra_user_created', $username . ' (' . $role . ')');
        return $id;
    }

    /* ---------- HTTP ---------- */

    private static function get(string $url): array
    {
        return self::request($url, null, [], null);
    }

    private static function post(string $url, ?array $form, array $headers = [], ?string $body = null): array
    {
        return self::request($url, $form, $headers, $body ?? http_build_query($form ?? []), true);
    }

    private static function request(string $url, ?array $form, array $headers, ?string $body, bool $isPost = false): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($isPost) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) {
            throw new RuntimeException('HTTP error: ' . $err);
        }
        $data = json_decode((string) $res, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid response from ' . parse_url($url, PHP_URL_HOST));
        }
        return $data;
    }
}
