<?php
declare(strict_types=1);

/** Calculates the patch days of a schedule. */
final class Schedule
{
    public const WEEKDAYS = [1 => 'måndag', 2 => 'tisdag', 3 => 'onsdag', 4 => 'torsdag', 5 => 'fredag', 6 => 'lördag', 7 => 'söndag'];

    /**
     * Returns up to $limit dates (Y-m-d) on or after $from.
     * @param array $s schedule row
     */
    public static function occurrences(array $s, DateTimeImmutable $from, int $limit = 6, ?DateTimeImmutable $until = null): array
    {
        $start = new DateTimeImmutable($s['start_date']);
        $from = $from->setTime(0, 0);
        $interval = max(1, (int) $s['interval_n']);
        $out = [];
        $guard = 0;

        switch ($s['recurrence']) {
            case 'once':
                $d = $start->modify(((int) $s['offset_days']) . ' days');
                if ($d >= $from && (!$until || $d <= $until)) {
                    $out[] = $d->format('Y-m-d');
                }
                return $out;

            case 'weekly':
                $wd = max(1, min(7, (int) $s['weekday']));
                $first = $start;
                while ((int) $first->format('N') !== $wd) {
                    $first = $first->modify('+1 day');
                }
                $d = $first;
                if ($d < $from) {
                    $weeks = intdiv((int) $first->diff($from)->days, 7);
                    $weeks -= $weeks % $interval;
                    $d = $first->modify('+' . $weeks . ' weeks');
                }
                while (count($out) < $limit && $guard++ < 1000) {
                    if ($d >= $from) {
                        if ($until && $d > $until) {
                            break;
                        }
                        $out[] = $d->format('Y-m-d');
                    }
                    $d = $d->modify('+' . $interval . ' weeks');
                }
                return $out;

            case 'monthly_nth':
            case 'monthly_day':
                $month = $start->modify('first day of this month');
                while (count($out) < $limit && $guard++ < 1000) {
                    $base = $s['recurrence'] === 'monthly_nth'
                        ? self::nthWeekday($month, (int) $s['nth'], (int) $s['weekday'])
                        : self::dayOfMonth($month, (int) $s['day_of_month']);
                    $d = $base->modify(((int) $s['offset_days']) . ' days');
                    if ($d >= $start && $d >= $from) {
                        if ($until && $d > $until) {
                            break;
                        }
                        $out[] = $d->format('Y-m-d');
                    }
                    $month = $month->modify('+' . $interval . ' months');
                }
                return $out;
        }
        return [];
    }

    /** nth weekday of month; nth = -1 means last. */
    public static function nthWeekday(DateTimeImmutable $month, int $nth, int $weekday): DateTimeImmutable
    {
        $weekday = max(1, min(7, $weekday));
        if ($nth < 0) {
            $d = $month->modify('last day of this month');
            while ((int) $d->format('N') !== $weekday) {
                $d = $d->modify('-1 day');
            }
            return $d;
        }
        $d = $month->modify('first day of this month');
        while ((int) $d->format('N') !== $weekday) {
            $d = $d->modify('+1 day');
        }
        return $d->modify('+' . (max(1, min(5, $nth)) - 1) . ' weeks');
    }

    public static function dayOfMonth(DateTimeImmutable $month, int $day): DateTimeImmutable
    {
        $last = (int) $month->format('t');
        return $month->modify('first day of this month')->modify('+' . (min(max(1, $day), $last) - 1) . ' days');
    }

    public static function describe(array $s): string
    {
        $wd = t(self::WEEKDAYS[(int) $s['weekday']] ?? 'tisdag');
        $interval = max(1, (int) $s['interval_n']);
        $offset = (int) $s['offset_days'];
        $txt = match ($s['recurrence']) {
            'once' => t('En gång {date}', ['date' => $s['start_date']]),
            'weekly' => $interval === 1
                ? t('Varje {wd}', ['wd' => $wd])
                : t('Var {n}:e vecka på {wd}', ['n' => $interval, 'wd' => $wd]),
            'monthly_nth' => t('{nth} {wd} {every}', [
                'nth' => self::nthLabel((int) $s['nth']),
                'wd' => $wd,
                'every' => $interval === 1 ? t('varje månad') : t('var {n}:e månad', ['n' => $interval]),
            ]),
            'monthly_day' => t('Dag {d} {every}', [
                'd' => (int) $s['day_of_month'],
                'every' => $interval === 1 ? t('varje månad') : t('var {n}:e månad', ['n' => $interval]),
            ]),
            default => '',
        };
        if ($offset !== 0 && $s['recurrence'] !== 'weekly') {
            $txt .= ' ' . ($offset > 0 ? '+' : '') . t('{n} dagar', ['n' => $offset]);
        }
        if (!empty($s['time_of_day'])) {
            $txt .= ', ' . substr($s['time_of_day'], 0, 5);
        }
        return $txt;
    }

    public static function nthLabel(int $nth): string
    {
        return match ($nth) {
            1 => t('Första'),
            2 => t('Andra'),
            3 => t('Tredje'),
            4 => t('Fjärde'),
            5 => t('Femte'),
            default => t('Sista'),
        };
    }
}
