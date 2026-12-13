<?php
namespace Kanboard\Plugin\Sprout\Test;

use Kanboard\Plugin\Sprout\Model\Days;
use PHPUnit\Framework\TestCase;

final class DaysTest extends TestCase
{
    public function testTodayFollowsTheGardenZoneAcrossMidnight(): void
    {
        // 2031-03-01 10:30 UTC is already 2 March in Kiritimati (UTC+14) and still 1 March in Honolulu (UTC-10).
        $now = 1930127400;
        self::assertSame('2031-03-01', Days::today('UTC', $now));
        self::assertSame('2031-03-02', Days::today('Pacific/Kiritimati', $now));
        self::assertSame('2031-03-01', Days::today('Pacific/Honolulu', $now));
        // An unknown zone falls back to UTC instead of failing.
        self::assertSame('2031-03-01', Days::today('Mars/Olympus', $now));
        self::assertSame('UTC', Days::zone('Mars/Olympus')->getName());
        self::assertSame('Europe/Berlin', Days::zone('Europe/Berlin')->getName());
    }

    public function testValidDays(): void
    {
        foreach (['2031-03-01', '2028-02-29', '2031-12-31'] as $day) {
            self::assertTrue(Days::valid($day), $day);
        }
        foreach (['2031-02-29', '2031-13-01', '2031-3-1', '31-03-01', '2031-03-01 ', '', null, 20310301, ['2031-03-01'], '2031-00-10'] as $day) {
            self::assertFalse(Days::valid($day), var_export($day, true));
        }
    }

    public function testCalendarArithmetic(): void
    {
        $cases = [
            ['2031-01-31', 1, '2031-02-01'], ['2028-02-28', 1, '2028-02-29'], ['2028-02-29', 1, '2028-03-01'],
            ['2031-12-31', 1, '2032-01-01'], ['2031-03-01', -1, '2031-02-28'], ['2031-03-29', 7, '2031-04-05'],
            ['2031-01-01', 365, '2032-01-01'],
        ];
        foreach ($cases as [$day, $n, $expected]) {
            self::assertSame($expected, Days::add($day, $n), "$day + $n");
            self::assertSame($n, Days::diff($day, $expected), "$day to $expected");
        }
    }

    public function testDueCountsFromTheLatestCare(): void
    {
        // Water: from the last watering, or the day the plant was added.
        self::assertSame('2031-03-08', Days::due('2031-03-01', '2031-01-10', 7));
        self::assertSame('2031-01-10', Days::due(null, '2031-01-10', 7));
        // Feed: from the last feed, or one interval after the plant was added.
        self::assertSame('2031-02-09', Days::due(null, '2031-01-10', 30, true));
        self::assertSame('2031-03-31', Days::due('2031-03-01', '2031-01-10', 30, true));
        // Feed counts from the day feeding was turned on when nothing logged falls due after it.
        self::assertSame('2031-03-31', Days::due('2030-01-01', '2031-03-01', 30, true));
        self::assertSame('2031-03-27', Days::due('2031-02-25', '2031-03-01', 30, true), 'fed shortly before it was turned on');
        self::assertSame('2031-03-01', Days::due('2031-02-01', '2031-03-01', 28, true), 'due on the day it was turned on');
        self::assertSame(0, Days::overdue('2031-03-08', '2031-03-08'));
        self::assertSame(3, Days::overdue('2031-03-05', '2031-03-08'));
        self::assertSame(-2, Days::overdue('2031-03-10', '2031-03-08'));
    }

    public function testIntervalBounds(): void
    {
        foreach ([1, 7, 365, '14'] as $n) {
            self::assertSame((int)$n, Days::interval($n), (string)$n);
        }
        foreach ([0, 366, -1, '7.5', 'seven', '', null, [7], 7.0, ' 7'] as $n) {
            self::assertNull(Days::interval($n), var_export($n, true));
        }
    }

    public function testTripProjection(): void
    {
        // Due before the trip: listed on the first day away, then every interval up to the last day.
        self::assertSame(['2031-03-10', '2031-03-13', '2031-03-16'], Days::project('2031-03-07', 3, '2031-03-10', '2031-03-16'));
        // Due during the trip.
        self::assertSame(['2031-03-12'], Days::project('2031-03-12', 7, '2031-03-10', '2031-03-16'));
        // Due after the trip: nothing to do.
        self::assertSame([], Days::project('2031-03-17', 7, '2031-03-10', '2031-03-16'));
        // Daily care on a one-day trip.
        self::assertSame(['2031-03-10'], Days::project('2031-03-10', 1, '2031-03-10', '2031-03-10'));
    }

    public function testLabels(): void
    {
        $today = '2031-03-08';
        self::assertSame('today', Days::relative('2031-03-08', $today));
        self::assertSame('tomorrow', Days::relative('2031-03-09', $today));
        self::assertSame('yesterday', Days::relative('2031-03-07', $today));
        self::assertSame('in 5 days', Days::relative('2031-03-13', $today));
        self::assertSame('3 days ago', Days::relative('2031-03-05', $today));
        self::assertSame('Sat 8 Mar', Days::short('2031-03-08'));
        self::assertSame('Sat 8 Mar 2031', Days::short('2031-03-08', true));
    }
}
