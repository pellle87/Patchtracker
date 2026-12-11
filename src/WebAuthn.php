<?php
declare(strict_types=1);

/**
 * WebAuthn / passkeys (ES256 and RS256), attestation "none",
 * discoverable credentials with required user verification.
 * A passkey therefore counts as multi-factor on its own.
 */
final class WebAuthn
{
    private const CHALLENGE_TTL = 300;

    public static function rpId(): string
    {
        return (string) parse_url(app_url(), PHP_URL_HOST);
    }

    public static function origin(): string
    {
        $p = parse_url(app_url());
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
        if (!empty($p['port'])) {
            $origin .= ':' . $p['port'];
        }
        return $origin;
    }

    private static function newChallenge(string $purpose): string
    {
        $c = random_bytes(32);
        $_SESSION['webauthn'][$purpose] = ['c' => $c, 't' => time()];
        return b64url_encode($c);
    }

    private static function takeChallenge(string $purpose): string
    {
        $entry = $_SESSION['webauthn'][$purpose] ?? null;
        unset($_SESSION['webauthn'][$purpose]);
        if (!$entry || time() - $entry['t'] > self::CHALLENGE_TTL) {
            throw new RuntimeException('Challenge expired');
        }
        return $entry['c'];
    }

    public static function userHandle(int $userId): string
    {
        return 'pt-user-' . $userId;
    }

    public static function registrationOptions(array $user): array
    {
        $exclude = [];
        foreach (Db::all('SELECT credential_id FROM passkeys WHERE user_id = ?', [$user['id']]) as $r) {
            $exclude[] = ['type' => 'public-key', 'id' => $r['credential_id']];
        }
        return [
            'rp' => ['name' => APP_NAME, 'id' => self::rpId()],
            'user' => [
                'id' => b64url_encode(self::userHandle((int) $user['id'])),
                'name' => $user['username'],
                'displayName' => $user['display_name'] ?: $user['username'],
            ],
            'challenge' => self::newChallenge('register'),
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257],
            ],
            'timeout' => 120000,
            'attestation' => 'none',
            'authenticatorSelection' => [
                'residentKey' => 'required',
                'requireResidentKey' => true,
                'userVerification' => 'required',
            ],
            'excludeCredentials' => $exclude,
        ];
    }

    public static function authOptions(): array
    {
        return [
            'challenge' => self::newChallenge('login'),
            'rpId' => self::rpId(),
            'timeout' => 120000,
            'userVerification' => 'required',
            'allowCredentials' => [],
        ];
    }

    private static function checkClientData(string $clientDataJson, string $type, string $challenge): void
    {
        $cd = json_decode($clientDataJson, true);
        if (!is_array($cd)) {
            throw new RuntimeException('Invalid clientDataJSON');
        }
        if (($cd['type'] ?? '') !== $type) {
            throw new RuntimeException('Wrong ceremony type');
        }
        if (!hash_equals(b64url_encode($challenge), (string) ($cd['challenge'] ?? ''))) {
            throw new RuntimeException('Challenge mismatch');
        }
        if (($cd['origin'] ?? '') !== self::origin()) {
            throw new RuntimeException('Origin mismatch (' . ($cd['origin'] ?? '') . ')');
        }
        if (!empty($cd['crossOrigin'])) {
            throw new RuntimeException('Cross-origin not allowed');
        }
    }

    private static function parseAuthData(string $ad): array
    {
        if (strlen($ad) < 37) {
            throw new RuntimeException('authData too short');
        }
        $out = [
            'rpIdHash' => substr($ad, 0, 32),
            'flags' => ord($ad[32]),
            'signCount' => unpack('N', substr($ad, 33, 4))[1],
        ];
        if ($out['flags'] & 0x40) {
            if (strlen($ad) < 55) {
                throw new RuntimeException('authData missing credential data');
            }
            $credLen = unpack('n', substr($ad, 53, 2))[1];
            $out['credentialId'] = substr($ad, 55, $credLen);
            if (strlen($out['credentialId']) !== $credLen) {
                throw new RuntimeException('authData truncated');
            }
            [$cose] = Cbor::decodePrefix(substr($ad, 55 + $credLen));
            $out['cose'] = $cose;
        }
        if (!hash_equals(hash('sha256', self::rpId(), true), $out['rpIdHash'])) {
            throw new RuntimeException('rpId mismatch');
        }
        if (!($out['flags'] & 0x01)) {
            throw new RuntimeException('User not present');
        }
        if (!($out['flags'] & 0x04)) {
            throw new RuntimeException('User not verified');
        }
        return $out;
    }

    /** Verifies a registration and stores the passkey. */
    public static function register(int $userId, array $resp, string $name): void
    {
        $challenge = self::takeChallenge('register');
        $clientDataJson = b64url_decode((string) ($resp['clientDataJSON'] ?? ''));
        self::checkClientData($clientDataJson, 'webauthn.create', $challenge);

        $att = Cbor::decode(b64url_decode((string) ($resp['attestationObject'] ?? '')));
        if (!is_array($att) || !isset($att['authData']) || !is_string($att['authData'])) {
            throw new RuntimeException('Invalid attestationObject');
        }
        $ad = self::parseAuthData($att['authData']);
        if (empty($ad['credentialId']) || !is_array($ad['cose'] ?? null)) {
            throw new RuntimeException('No credential in attestation');
        }
        $pem = self::coseToPem($ad['cose']);
        $credId = b64url_encode($ad['credentialId']);
        if (Db::val('SELECT COUNT(*) FROM passkeys WHERE credential_id = ?', [$credId]) > 0) {
            throw new RuntimeException('Passkey already registered');
        }
        Db::exec(
            'INSERT INTO passkeys (user_id, credential_id, public_key_pem, sign_count, name) VALUES (?, ?, ?, ?, ?)',
            [$userId, $credId, $pem, $ad['signCount'], mb_substr($name ?: 'Passkey', 0, 100)]
        );
    }

    /** Verifies an assertion and returns the user id. */
    public static function login(array $resp): int
    {
        $challenge = self::takeChallenge('login');
        $credId = (string) ($resp['id'] ?? '');
        $pk = Db::row('SELECT * FROM passkeys WHERE credential_id = ?', [$credId]);
        if (!$pk) {
            throw new RuntimeException('Unknown passkey');
        }
        $clientDataJson = b64url_decode((string) ($resp['clientDataJSON'] ?? ''));
        self::checkClientData($clientDataJson, 'webauthn.get', $challenge);

        $authData = b64url_decode((string) ($resp['authenticatorData'] ?? ''));
        $ad = self::parseAuthData($authData);

        $userHandle = b64url_decode((string) ($resp['userHandle'] ?? ''));
        if ($userHandle !== '' && !hash_equals(self::userHandle((int) $pk['user_id']), $userHandle)) {
            throw new RuntimeException('User handle mismatch');
        }

        $sig = b64url_decode((string) ($resp['signature'] ?? ''));
        $signed = $authData . hash('sha256', $clientDataJson, true);
        if (openssl_verify($signed, $sig, $pk['public_key_pem'], OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Bad signature');
        }

        $stored = (int) $pk['sign_count'];
        $new = (int) $ad['signCount'];
        if (($stored > 0 || $new > 0) && $new <= $stored) {
            throw new RuntimeException('Sign counter did not increase (possible cloned key)');
        }
        Db::exec('UPDATE passkeys SET sign_count = ?, last_used = NOW() WHERE id = ?', [$new, $pk['id']]);
        return (int) $pk['user_id'];
    }

    /* ---------- COSE key -> PEM ---------- */

    public static function coseToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        if ($kty === 2 && $alg === -7) {
            if (($cose[-1] ?? null) !== 1 || strlen((string) ($cose[-2] ?? '')) !== 32 || strlen((string) ($cose[-3] ?? '')) !== 32) {
                throw new RuntimeException('Unsupported EC key');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $cose[-2] . $cose[-3];
        } elseif ($kty === 3 && $alg === -257) {
            $n = (string) ($cose[-1] ?? '');
            $e = (string) ($cose[-2] ?? '');
            if (strlen($n) < 256) {
                throw new RuntimeException('RSA key too small');
            }
            $rsaKey = self::derSeq(self::derInt($n) . self::derInt($e));
            $algId = hex2bin('300d06092a864886f70d0101010500');
            $der = self::derSeq($algId . self::derBitString($rsaKey));
        } else {
            throw new RuntimeException('Unsupported key type');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new RuntimeException('Invalid public key');
        }
        return $pem;
    }

    public static function derLen(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    public static function derSeq(string $content): string
    {
        return "\x30" . self::derLen(strlen($content)) . $content;
    }

    public static function derInt(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . self::derLen(strlen($bytes)) . $bytes;
    }

    public static function derBitString(string $bytes): string
    {
        return "\x03" . self::derLen(strlen($bytes) + 1) . "\x00" . $bytes;
    }
}
