<?php
declare(strict_types=1);

/**
 * Symmetric encryption of secrets (TOTP seeds, Entra client secret)
 * with libsodium secretbox. The key lives outside the database:
 * env PATCHTRACKER_APP_KEY, or data/app.key which is created on first use.
 */
final class Crypto
{
    private static ?string $key = null;

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $env = getenv('PATCHTRACKER_APP_KEY');
        if ($env) {
            $raw = base64_decode($env, true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('PATCHTRACKER_APP_KEY must be 32 bytes, base64 encoded');
            }
            return self::$key = $raw;
        }
        $file = DATA_DIR . '/app.key';
        if (!is_file($file)) {
            if (!is_dir(DATA_DIR)) {
                mkdir(DATA_DIR, 0750, true);
            }
            $new = sodium_crypto_secretbox_keygen();
            $fh = fopen($file, 'x');
            if ($fh === false) {
                throw new RuntimeException('Cannot create ' . $file);
            }
            fwrite($fh, base64_encode($new));
            fclose($fh);
            chmod($file, 0600);
        }
        $raw = base64_decode(trim((string) file_get_contents($file)), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Invalid key in ' . $file);
        }
        return self::$key = $raw;
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $stored): ?string
    {
        if (!str_starts_with($stored, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($box, $nonce, self::key());
        return $plain === false ? null : $plain;
    }
}
