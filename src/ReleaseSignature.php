<?php
declare(strict_types=1);

/**
 * Signed releases.
 *
 * Every release zip is signed in the release workflow (tools/sign-release.mjs)
 * with two keys: Ed25519 (classic) and ML-DSA-65 (post-quantum, FIPS 204).
 * The signature is <zip>.sig (JSON) next to the zip. The signed text is
 * "patchtracker-release:v1:<file name>:<sha256 of the zip in hex>".
 *
 * Ed25519 must always verify. ML-DSA-65 is verified with the openssl command
 * when OpenSSL 3.5 or newer is installed; otherwise it is reported as not checked.
 */
final class ReleaseSignature
{
    private const KEY_DIR = APP_ROOT . '/config/keys';

    /** @return string[] what was verified */
    public static function verify(string $zipPath, string $zipName, string $sigJson): array
    {
        $sig = json_decode($sigJson, true);
        if (!is_array($sig) || ($sig['format'] ?? '') !== 'patchtracker-release-sig/1') {
            throw new RuntimeException(t('Signaturfilen är ogiltig.'));
        }
        if (($sig['file'] ?? '') !== $zipName) {
            throw new RuntimeException(t('Signaturen gäller en annan fil.'));
        }
        $sha256 = (string) hash_file('sha256', $zipPath);
        if (!hash_equals((string) ($sig['sha256'] ?? ''), $sha256)) {
            throw new RuntimeException(t('Zip-filen stämmer inte med signaturen (SHA-256 skiljer sig).'));
        }

        $message = 'patchtracker-release:v1:' . $zipName . ':' . $sha256;
        $edPem = @file_get_contents(self::KEY_DIR . '/release-ed25519.pub.pem');
        $mlPem = @file_get_contents(self::KEY_DIR . '/release-mldsa65.pub.pem');
        if (!$edPem || !$mlPem) {
            throw new RuntimeException(t('De publika signeringsnycklarna saknas i config/keys/.'));
        }

        $ed = (string) base64_decode((string) ($sig['ed25519'] ?? ''), true);
        if (!self::verifyEd25519($edPem, $message, $ed)) {
            throw new RuntimeException(t('Ed25519-signaturen är ogiltig. Uppdateringen avbröts.'));
        }
        $info = ['Ed25519 ✔'];

        if (self::canVerifyMlDsa()) {
            $ml = (string) base64_decode((string) ($sig['mldsa65'] ?? ''), true);
            if (!self::cliVerify($mlPem, $message, $ml)) {
                throw new RuntimeException(t('ML-DSA-65-signaturen är ogiltig. Uppdateringen avbröts.'));
            }
            $info[] = 'ML-DSA-65 ✔';
        } else {
            $info[] = 'ML-DSA-65 ' . t('inte kontrollerad (kräver OpenSSL 3.5)');
        }
        $info[] = 'SHA-256 ' . substr($sha256, 0, 16) . '…';
        return $info;
    }

    public static function keysPresent(): bool
    {
        return is_file(self::KEY_DIR . '/release-ed25519.pub.pem') && is_file(self::KEY_DIR . '/release-mldsa65.pub.pem');
    }

    public static function canVerifyMlDsa(): bool
    {
        $v = self::cliVersion();
        return $v !== '' && version_compare($v, '3.5.0', '>=');
    }

    public static function cliVersion(): string
    {
        static $version = null;
        if ($version !== null) {
            return $version;
        }
        $version = '';
        $out = self::run(['openssl', 'version'], $code);
        if ($out !== null && preg_match('/OpenSSL\s+([0-9]+\.[0-9]+\.[0-9]+)/', $out, $m)) {
            $version = $m[1];
        }
        return $version;
    }

    private static function verifyEd25519(string $pem, string $message, string $signature): bool
    {
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        // SubjectPublicKeyInfo for Ed25519: 12-byte header + 32-byte key
        if ($der === false || strlen($der) !== 44 || substr($der, 0, 12) !== hex2bin('302a300506032b6570032100')
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        return sodium_crypto_sign_verify_detached($signature, $message, substr($der, 12));
    }

    private static function cliVerify(string $pem, string $message, string $signature): bool
    {
        $dir = sys_get_temp_dir();
        $key = tempnam($dir, 'ptk');
        $msg = tempnam($dir, 'ptm');
        $sig = tempnam($dir, 'pts');
        file_put_contents($key, $pem);
        file_put_contents($msg, $message);
        file_put_contents($sig, $signature);
        $out = self::run(['openssl', 'pkeyutl', '-verify', '-pubin', '-inkey', $key, '-rawin', '-in', $msg, '-sigfile', $sig], $code);
        @unlink($key);
        @unlink($msg);
        @unlink($sig);
        return $code === 0 && $out !== null && stripos($out, 'Signature Verified Successfully') !== false;
    }

    private static function run(array $cmd, ?int &$code): ?string
    {
        $code = -1;
        if (!function_exists('proc_open')) {
            return null;
        }
        $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return null;
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        return $out;
    }
}
