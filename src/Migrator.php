<?php
declare(strict_types=1);

/**
 * Brings the database up to the code version. schema.sql only uses
 * CREATE TABLE IF NOT EXISTS, and every migration file only adds what is
 * missing, so running them again never breaks anything.
 */
final class Migrator
{
    public static function ensure(): void
    {
        $current = null;
        try {
            $current = Db::val("SELECT v FROM settings WHERE k = 'db_version'");
        } catch (PDOException $e) {
            $current = null; // tables missing
        }
        if ($current === APP_VERSION) {
            return;
        }
        self::run();
    }

    public static function run(): void
    {
        if (!is_dir(DATA_DIR)) {
            @mkdir(DATA_DIR, 0750, true);
        }
        $lock = @fopen(DATA_DIR . '/.migrate.lock', 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            self::runFile(APP_ROOT . '/sql/schema.sql');
            $files = glob(APP_ROOT . '/sql/migrations/*.sql') ?: [];
            usort($files, fn($a, $b) => version_compare(basename($a, '.sql'), basename($b, '.sql')));
            foreach ($files as $f) {
                self::runFile($f);
            }
            Db::exec(
                "INSERT INTO settings (k, v) VALUES ('db_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)",
                [APP_VERSION]
            );
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public static function runFile(string $file, ?PDO $pdo = null): void
    {
        $pdo ??= Db::pdo();
        $sql = (string) file_get_contents($file);
        foreach (self::split($sql) as $stmt) {
            $pdo->exec($stmt);
        }
    }

    /** Splits a SQL file on semicolons outside quotes and comments. */
    public static function split(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($quote !== null) {
                $buf .= $c;
                if ($c === '\\') {
                    $buf .= $sql[++$i] ?? '';
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $nl = strpos($sql, "\n", $i);
                $i = $nl === false ? $len : $nl;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            }
            if ($c === ';') {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }
}
