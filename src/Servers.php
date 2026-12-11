<?php
declare(strict_types=1);

final class Servers
{
    public const LAST_PATCHED_SQL = '(SELECT MAX(ph.patched_at) FROM patch_history ph WHERE ph.server_id = s.id)';

    public static function all(bool $activeOnly = false): array
    {
        $where = $activeOnly ? 'WHERE s.active = 1' : '';
        return Db::all(
            'SELECT s.*, ' . self::LAST_PATCHED_SQL . " AS last_patched FROM servers s $where ORDER BY s.hostname"
        );
    }

    public static function warnDays(): int
    {
        return max(1, (int) Settings::get('patch_warn_days', '35'));
    }

    /** Returns [css class, label] for the age of the last patch. */
    public static function ageStatus(?string $lastPatched): array
    {
        $days = days_since($lastPatched);
        if ($days === null) {
            return ['age-never', t('Aldrig')];
        }
        $warn = self::warnDays();
        $label = $days === 0 ? t('idag') : t('{n} d sedan', ['n' => $days]);
        if ($days > $warn) {
            return ['age-bad', $label];
        }
        if ($days > (int) round($warn * 0.75)) {
            return ['age-warn', $label];
        }
        return ['age-ok', $label];
    }

    public static function validate(array $d): ?string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,189}$/', $d['hostname'])) {
            return t('Ogiltigt värdnamn.');
        }
        if ($d['ip'] !== '' && !filter_var($d['ip'], FILTER_VALIDATE_IP)) {
            return t('Ogiltig IP-adress.');
        }
        return null;
    }
}
