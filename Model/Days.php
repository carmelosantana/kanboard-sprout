<?php
namespace Kanboard\Plugin\Sprout\Model;

use DateTimeImmutable;
use DateTimeZone;

/** Calendar days in a garden's time zone, stored as YYYY-MM-DD. Pure functions, no database. */
final class Days
{
    public const MAX_INTERVAL = 365;

    public static function zone(string $name): DateTimeZone
    {
        try {
            return new DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (\Exception) {
            return new DateTimeZone('UTC');
        }
    }

    public static function today(string $zone, ?int $now = null): string
    {
        return (new DateTimeImmutable('@'.($now ?? time())))->setTimezone(self::zone($zone))->format('Y-m-d');
    }

    public static function valid(mixed $day): bool
    {
        return is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private static function date(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day.' 00:00:00', new DateTimeZone('UTC'));
    }

    public static function add(string $day, int $days): string
    {
        return self::date($day)->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    /** Whole days from $from to $to (negative when $to is earlier). */
    public static function diff(string $from, string $to): int
    {
        return intdiv(self::date($to)->getTimestamp() - self::date($from)->getTimestamp(), 86400);
    }

    /**
     * The next day care is due: the latest logged day plus the interval. With nothing logged, water is due on $start
     * (the day the plant was added). Feed starts one interval after $start (the day feeding was turned on), and a
     * logged feed that would fall due before that day is from an earlier schedule, so it is not counted.
     */
    public static function due(?string $last, string $start, int $every, bool $feed = false): string
    {
        $next = $last !== null ? self::add($last, $every) : null;
        if (!$feed) {
            return $next ?? $start;
        }
        return $next !== null && $next >= $start ? $next : self::add($start, $every);
    }

    /** Days past due: positive when late, 0 on the day, negative before. */
    public static function overdue(string $due, string $today): int
    {
        return self::diff($due, $today);
    }

    /** A whole number of days from 1 to 365, from an int or a digit string, else null. */
    public static function interval(mixed $value): ?int
    {
        $n = is_int($value) ? $value : (is_string($value) && preg_match('/^[0-9]{1,3}$/D', $value) ? (int)$value : 0);
        return $n >= 1 && $n <= self::MAX_INTERVAL ? $n : null;
    }

    /**
     * Expected care days between $first and $last inclusive: care already due by the first day is listed on it, then
     * repeats every interval.
     */
    public static function project(string $due, int $every, string $first, string $last): array
    {
        $days = [];
        for ($day = max($due, $first); $day <= $last && $every > 0; $day = self::add($day, $every)) {
            $days[] = $day;
        }
        return $days;
    }

    public static function relative(string $day, string $today): string
    {
        $n = self::diff($today, $day);
        return match (true) {
            $n === 0 => 'today',
            $n === 1 => 'tomorrow',
            $n === -1 => 'yesterday',
            $n > 1 => 'in '.$n.' days',
            default => -$n.' days ago',
        };
    }

    public static function short(string $day, bool $year = false): string
    {
        return self::date($day)->format($year ? 'D j M Y' : 'D j M');
    }
}
