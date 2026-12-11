<?php
declare(strict_types=1);

/**
 * Swedish is the source language: t('Servrar') returns the text as is in
 * Swedish and looks it up in lang/en.php for English.
 */
final class Lang
{
    public const AVAILABLE = ['sv' => 'Svenska', 'en' => 'English'];

    private static string $lang = 'sv';
    private static array $map = [];

    public static function init(): void
    {
        $lang = Settings::get('default_lang', 'sv');
        $u = current_user();
        if ($u && !empty($u['lang'])) {
            $lang = $u['lang'];
        } elseif (!$u && !empty($_SESSION['lang'])) {
            $lang = $_SESSION['lang'];
        }
        self::set($lang);
    }

    public static function set(string $lang): void
    {
        self::$lang = isset(self::AVAILABLE[$lang]) ? $lang : 'sv';
        self::$map = [];
        if (self::$lang !== 'sv') {
            $file = APP_ROOT . '/lang/' . self::$lang . '.php';
            if (is_file($file)) {
                self::$map = require $file;
            }
        }
    }

    public static function current(): string
    {
        return self::$lang;
    }

    public static function t(string $text, array $params = []): string
    {
        $out = self::$map[$text] ?? $text;
        foreach ($params as $k => $v) {
            $out = str_replace('{' . $k . '}', (string) $v, $out);
        }
        return $out;
    }

    /** Translations used by JavaScript. */
    public static function jsStrings(): array
    {
        $keys = [
            'Sparat', 'Något gick fel', 'Är du säker?', 'Ta bort', 'Avbryt', 'Spara',
            'Passkey registrerad', 'Passkeys stöds inte av den här webbläsaren.',
            'Namn på passkey', 'Patchad', 'Ej patchad', 'Laddar…', 'Ingen träff',
            'Markera alla', 'Avmarkera alla', 'servrar', 'tjänster',
        ];
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = self::t($k);
        }
        return $out;
    }
}
