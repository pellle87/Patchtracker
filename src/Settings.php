<?php
declare(strict_types=1);

final class Settings
{
    private static ?array $cache = null;

    /** Keys whose values are stored encrypted. */
    public const SECRET_KEYS = ['entra_client_secret', 'github_token'];

    private static function load(): void
    {
        if (self::$cache !== null) {
            return;
        }
        self::$cache = [];
        try {
            foreach (Db::all('SELECT k, v FROM settings') as $r) {
                self::$cache[$r['k']] = $r['v'];
            }
        } catch (Throwable $e) {
            self::$cache = [];
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        $v = self::$cache[$key] ?? $default;
        if ($v !== null && $v !== '' && in_array($key, self::SECRET_KEYS, true)) {
            $v = Crypto::decrypt($v) ?? '';
        }
        return $v;
    }

    public static function set(string $key, ?string $value): void
    {
        self::load();
        $stored = $value;
        if ($value !== null && $value !== '' && in_array($key, self::SECRET_KEYS, true)) {
            $stored = Crypto::encrypt($value);
        }
        Db::exec(
            'INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
            [$key, $stored]
        );
        self::$cache[$key] = $stored;
    }

    public static function isSet(string $key): bool
    {
        self::load();
        return isset(self::$cache[$key]) && self::$cache[$key] !== '';
    }
}
