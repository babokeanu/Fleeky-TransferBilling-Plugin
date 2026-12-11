<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Models\GlobalSettings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PeriodHelperTest extends TestCase
{
    private function berlin(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Berlin'));
    }

    public function testPreviousPeriod()
    {
        $this->assertSame('2026-09', PeriodHelper::previousPeriod($this->berlin('2026-10-03 06:00')));
        $this->assertSame('2026-12', PeriodHelper::previousPeriod($this->berlin('2027-01-01 00:00')));
        // 31 March: naive "-1 month" would yield 3 March; we must get February.
        $this->assertSame('2027-02', PeriodHelper::previousPeriod($this->berlin('2027-03-31 12:00')));
    }

    public function testPreviousPeriodUsesBerlinTime()
    {
        // 2026-09-30 23:30 UTC is already 1 October in Berlin.
        $utc = new DateTimeImmutable('2026-09-30 23:30', new DateTimeZone('UTC'));
        $this->assertSame('2026-09', PeriodHelper::previousPeriod($utc));
    }

    /** D1 (v0.1.8): the execution day plus two control days, e.g. 1st, 2nd and 3rd. */
    public function testThereAreTwoControlDays()
    {
        $this->assertSame(2, PeriodHelper::CONTROL_DAYS);
    }

    /**
     * E3 (v0.1.9): on the execution day runs start at 06:00 Berlin; the Mirakl cycle closes about 00:35 and its
     * document requests appear about 01:24.
     */
    public function testRunsStartAtSixOnTheExecutionDay()
    {
        $this->assertSame(6, PeriodHelper::RUN_START_HOUR);
    }

    /**
     * D1 (v0.1.8), E3 (v0.1.9): the previous month is processed only on the execution day (from 06:00) and the
     * CONTROL_DAYS days after it (all day); before and after that the scheduled run is not due (null).
     */
    public function testResolvePeriodHonoursExecutionDayAndControlDays()
    {
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-01 08:00'), 3));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-02 23:59'), 3));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-03 00:00'), 3), 'before 06:00 on the execution day');
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-03 05:59:59'), 3), 'before 06:00 on the execution day');
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-03 06:00'), 3));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-04 00:00'), 3), 'control days run all day');
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-04 12:00'), 3));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-05 23:59:59'), 3));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-06 00:00'), 3));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-20 10:00'), 3));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-31 23:59'), 3));
        // Year change: the run days of January process December of the previous year.
        $this->assertSame('2026-12', PeriodHelper::resolvePeriod($this->berlin('2027-01-03 06:00'), 3));
        $this->assertSame('2026-12', PeriodHelper::resolvePeriod($this->berlin('2027-01-05 06:00'), 3));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2027-01-06 06:00'), 3));
    }

    /** Every day of October 2026 (DST change on 25.10.): only the 3rd (from 06:00), 4th and 5th process September. */
    public function testResolvePeriodIsDueOnExactlyThreeDaysOfAMonth()
    {
        $due = [];
        for ($day = 1; $day <= 31; $day++) {
            foreach (['00:00:00', '12:00:00', '23:59:59'] as $time) {
                $period = PeriodHelper::resolvePeriod($this->berlin(sprintf('2026-10-%02d %s', $day, $time)), 3);
                if ($period !== null) {
                    $this->assertSame('2026-09', $period, $day . ' ' . $time);
                    $due[$day] = true;
                }
                $this->assertSame($period !== null, PeriodHelper::isRunDay($this->berlin(sprintf('2026-10-%02d %s', $day, $time)), 3));
            }
        }

        $this->assertSame([3, 4, 5], array_keys($due));
    }

    /**
     * E3 (v0.1.9): with the default execution day 1 the previous month runs on the 1st (from 06:00), 2nd and 3rd.
     */
    public function testDefaultExecutionDayRunsOnTheFirstSecondAndThird()
    {
        $default = GlobalSettings::DEFAULT_EXECUTION_DAY;
        $this->assertSame(1, $default);

        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-09-30 23:59:59'), $default));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-01 00:00'), $default), 'before 06:00 on the execution day');
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-01 01:24'), $default));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-01 05:59:59'), $default));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-01 06:00'), $default));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-01 23:59:59'), $default));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-02 00:00'), $default));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-02 05:59'), $default), 'not limited on control days');
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-03 00:00'), $default));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-03 23:59:59'), $default));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-04 00:00'), $default));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-15 12:00'), $default));
        // New Year: no run in the night of 1 January, December from 06:00.
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2027-01-01 00:30'), $default));
        $this->assertSame('2026-12', PeriodHelper::resolvePeriod($this->berlin('2027-01-01 06:00'), $default));
        $this->assertSame('2026-12', PeriodHelper::resolvePeriod($this->berlin('2027-01-03 23:00'), $default));
        // March 2027 (February has 28 days): still the 1st to 3rd.
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2027-03-01 05:00'), $default));
        $this->assertSame('2027-02', PeriodHelper::resolvePeriod($this->berlin('2027-03-01 07:00'), $default));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2027-03-04 07:00'), $default));
    }

    /**
     * Every hour of October and December 2026 with the default execution day: due exactly on the 1st from 06:00
     * and on the whole 2nd and 3rd (DST change on 25.10. included).
     */
    public function testDefaultExecutionDayIsDueOnTheExpectedHoursOfAMonth()
    {
        foreach (['2026-10' => 31, '2026-12' => 31] as $month => $days) {
            $dueHours = 0;
            for ($day = 1; $day <= $days; $day++) {
                for ($hour = 0; $hour < 24; $hour++) {
                    $today = $this->berlin(sprintf('%s-%02d %02d:30:00', $month, $day, $hour));
                    $expected = ($day === 1 && $hour >= 6) || $day === 2 || $day === 3;
                    $label = $today->format('c');

                    $this->assertSame($expected, PeriodHelper::isRunDay($today, GlobalSettings::DEFAULT_EXECUTION_DAY), $label);
                    $this->assertSame($expected, PeriodHelper::resolvePeriod($today, GlobalSettings::DEFAULT_EXECUTION_DAY) !== null, $label);
                    $dueHours += $expected ? 1 : 0;
                }
            }
            $this->assertSame(18 + 24 + 24, $dueHours, $month);
        }
    }

    public function testExecutionDayIsClamped()
    {
        $this->assertSame(1, PeriodHelper::normalizeExecutionDay(0));
        $this->assertSame(1, PeriodHelper::normalizeExecutionDay(-5));
        $this->assertSame(1, PeriodHelper::normalizeExecutionDay('abc'));
        $this->assertSame(3, PeriodHelper::normalizeExecutionDay('3'));
        $this->assertSame(26, PeriodHelper::MAX_EXECUTION_DAY, '26 + 2 control days = 28, the last day of February');
        $this->assertSame(26, PeriodHelper::normalizeExecutionDay(27));
        $this->assertSame(26, PeriodHelper::normalizeExecutionDay(31));
        // Day 31 configured: still three run days in February (clamped to 26).
        $this->assertSame('2027-01', PeriodHelper::resolvePeriod($this->berlin('2027-02-26 08:00'), 31));
        $this->assertSame('2027-01', PeriodHelper::resolvePeriod($this->berlin('2027-02-28 08:00'), 31));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2027-02-25 08:00'), 31));
    }

    /**
     * @dataProvider runDayProvider
     */
    public function testIsRunDay(string $berlin, $executionDay, bool $expected)
    {
        $this->assertSame($expected, PeriodHelper::isRunDay($this->berlin($berlin), $executionDay));
    }

    public function runDayProvider(): array
    {
        return [
            // Execution day 3 (the default until v0.1.8): 3rd, 4th and 5th.
            'day 2, execution day 3' => ['2026-10-02 12:00', 3, false],
            'day 3, execution day 3' => ['2026-10-03 12:00', 3, true],
            'day 4, execution day 3' => ['2026-10-04 12:00', 3, true],
            'day 5, execution day 3' => ['2026-10-05 12:00', 3, true],
            'day 6, execution day 3' => ['2026-10-06 12:00', 3, false],
            'day 15, execution day 3' => ['2026-10-15 12:00', 3, false],
            'day 28, execution day 3' => ['2026-10-28 12:00', 3, false],
            'day 1, execution day 3' => ['2026-10-01 12:00', 3, false],
            'day 31, execution day 3' => ['2026-10-31 12:00', 3, false],
            'execution day as string "3"' => ['2026-10-04 12:00', '3', true],
            // E3 (v0.1.9): on the execution day only from 06:00 (RUN_START_HOUR); the control days run all day.
            'day 3 00:00, execution day 3' => ['2026-10-03 00:00', 3, false],
            'day 3 05:59:59, execution day 3' => ['2026-10-03 05:59:59', 3, false],
            'day 3 06:00, execution day 3' => ['2026-10-03 06:00', 3, true],
            'day 3 23:59:59, execution day 3' => ['2026-10-03 23:59:59', 3, true],
            'day 4 00:00, execution day 3' => ['2026-10-04 00:00', 3, true],
            'day 4 05:59:59, execution day 3' => ['2026-10-04 05:59:59', 3, true],
            'day 5 00:00, execution day 3' => ['2026-10-05 00:00', 3, true],
            'day 5 05:59:59, execution day 3' => ['2026-10-05 05:59:59', 3, true],
            'day 6 06:00, execution day 3' => ['2026-10-06 06:00', 3, false],
            'execution day "3" as string, day 3 05:00' => ['2026-10-03 05:00', '3', false],
            // Execution day 1 (default since v0.1.9): 1st (from 06:00), 2nd and 3rd.
            'day 1 05:59:59, execution day 1' => ['2026-10-01 05:59:59', 1, false],
            'day 1 06:00, execution day 1' => ['2026-10-01 06:00', 1, true],
            'day 2 00:00, execution day 1' => ['2026-10-02 00:00', 1, true],
            'day 3 23:59:59, execution day 1' => ['2026-10-03 23:59:59', 1, true],
            'day 4 00:00, execution day 1' => ['2026-10-04 00:00', 1, false],
            'last day of the month before, execution day 1' => ['2026-09-30 23:59:59', 1, false],
            // The start hour applies to the normalised execution day.
            'execution day 0: day 1 05:59' => ['2026-10-01 05:59', 0, false],
            'execution day 0: day 1 06:00' => ['2026-10-01 06:00', 0, true],
            'execution day 31: day 26 05:59' => ['2026-10-26 05:59', 31, false],
            'execution day 31: day 26 06:00' => ['2026-10-26 06:00', 31, true],
            'execution day 31: day 27 00:00' => ['2026-10-27 00:00', 31, true],
            // Execution day 26 (the maximum): 26th, 27th and 28th, so all three run days exist in every month.
            '30-day month: day 25, execution day 26' => ['2026-09-25 12:00', 26, false],
            '30-day month: day 26, execution day 26' => ['2026-09-26 12:00', 26, true],
            '30-day month: day 27, execution day 26' => ['2026-09-27 12:00', 26, true],
            '30-day month: day 28, execution day 26' => ['2026-09-28 12:00', 26, true],
            '30-day month: day 29, execution day 26' => ['2026-09-29 12:00', 26, false],
            '31-day month: day 31, execution day 26' => ['2026-10-31 12:00', 26, false],
            'February 2027: day 26, execution day 26' => ['2027-02-26 12:00', 26, true],
            'February 2027: day 28, execution day 26' => ['2027-02-28 12:00', 26, true],
            'February 2027: 1 March, execution day 26' => ['2027-03-01 12:00', 26, false],
            'February 2028 (leap year): day 28, execution day 26' => ['2028-02-28 12:00', 26, true],
            'February 2028 (leap year): day 29, execution day 26' => ['2028-02-29 12:00', 26, false],
            'execution day 28 is capped to 26: day 26' => ['2026-10-26 12:00', 28, true],
            'execution day 28 is capped to 26: day 28' => ['2026-10-28 12:00', 28, true],
            'execution day 28 is capped to 26: day 29' => ['2026-10-29 12:00', 28, false],
            // Normalisation: below 1 → 1 (1st to 3rd), above 26 → 26 (26th to 28th).
            'execution day 0: day 1' => ['2026-10-01 12:00', 0, true],
            'execution day 0: day 3' => ['2026-10-03 12:00', 0, true],
            'execution day 0: day 4' => ['2026-10-04 12:00', 0, false],
            'execution day -5: day 2' => ['2026-10-02 12:00', -5, true],
            'execution day "abc": day 1' => ['2026-10-01 12:00', 'abc', true],
            'execution day "abc": day 4' => ['2026-10-04 12:00', 'abc', false],
            'execution day 31: day 25' => ['2026-10-25 12:00', 31, false],
            'execution day 31: day 26' => ['2026-10-26 12:00', 31, true],
            'execution day 31: day 28' => ['2026-10-28 12:00', 31, true],
            'execution day 31: day 29' => ['2026-10-29 12:00', 31, false],
            'execution day 99: February 2027, day 28' => ['2027-02-28 12:00', 99, true],
        ];
    }

    /**
     * The run day and the start hour are Berlin time: a UTC time shortly before midnight can already be the next
     * day in Berlin, and 06:00 Berlin is 04:00 UTC in summer (+02:00) and 05:00 UTC in winter (+01:00).
     *
     * @dataProvider utcRunDayProvider
     */
    public function testIsRunDayUsesBerlinTime(string $utc, bool $expected, $expectedPeriod)
    {
        $today = new DateTimeImmutable($utc, new DateTimeZone('UTC'));

        $this->assertSame($expected, PeriodHelper::isRunDay($today, 3));
        $this->assertSame($expectedPeriod, PeriodHelper::resolvePeriod($today, 3));
    }

    public function utcRunDayProvider(): array
    {
        return [
            'summer: 02.10. 21:59:59 UTC is 02.10. 23:59:59 in Berlin' => ['2026-10-02 21:59:59', false, null],
            'summer: 02.10. 22:00 UTC is 03.10. 00:00 in Berlin (before 06:00)' => ['2026-10-02 22:00:00', false, null],
            'summer: 02.10. 23:30 UTC is 03.10. 01:30 in Berlin (before 06:00)' => ['2026-10-02 23:30:00', false, null],
            'summer: 03.10. 03:59:59 UTC is 03.10. 05:59:59 in Berlin' => ['2026-10-03 03:59:59', false, null],
            'summer: 03.10. 04:00 UTC is 03.10. 06:00 in Berlin' => ['2026-10-03 04:00:00', true, '2026-09'],
            'summer: 03.10. 05:00 UTC is 03.10. 07:00 in Berlin' => ['2026-10-03 05:00:00', true, '2026-09'],
            'summer: 03.10. 22:00 UTC is 04.10. 00:00 in Berlin (control day)' => ['2026-10-03 22:00:00', true, '2026-09'],
            'summer: 05.10. 21:59:59 UTC is 05.10. 23:59:59 in Berlin' => ['2026-10-05 21:59:59', true, '2026-09'],
            'summer: 05.10. 22:00 UTC is 06.10. 00:00 in Berlin' => ['2026-10-05 22:00:00', false, null],
            'winter: 02.12. 22:59:59 UTC is 02.12. 23:59:59 in Berlin' => ['2026-12-02 22:59:59', false, null],
            'winter: 02.12. 23:00 UTC is 03.12. 00:00 in Berlin (before 06:00)' => ['2026-12-02 23:00:00', false, null],
            'winter: 03.12. 04:00 UTC is only 05:00 in Berlin (06:00 in summer)' => ['2026-12-03 04:00:00', false, null],
            'winter: 03.12. 04:59:59 UTC is 03.12. 05:59:59 in Berlin' => ['2026-12-03 04:59:59', false, null],
            'winter: 03.12. 05:00 UTC is 03.12. 06:00 in Berlin' => ['2026-12-03 05:00:00', true, '2026-11'],
            'winter: 03.12. 23:00 UTC is 04.12. 00:00 in Berlin (control day)' => ['2026-12-03 23:00:00', true, '2026-11'],
            'winter: 05.12. 22:59:59 UTC is 05.12. 23:59:59 in Berlin' => ['2026-12-05 22:59:59', true, '2026-11'],
            'winter: 05.12. 23:00 UTC is 06.12. 00:00 in Berlin' => ['2026-12-05 23:00:00', false, null],
            'year change: 02.01.2027 23:30 UTC is 03.01. 00:30 in Berlin (before 06:00)' => ['2027-01-02 23:30:00', false, null],
            'year change: 03.01.2027 05:00 UTC is 03.01. 06:00 in Berlin' => ['2027-01-03 05:00:00', true, '2026-12'],
        ];
    }

    /**
     * Default execution day 1 with UTC input: 06:00 Berlin on the 1st is 04:00 UTC in summer and 05:00 UTC in
     * winter (the cron's time may come as UTC).
     *
     * @dataProvider utcDefaultExecutionDayProvider
     */
    public function testDefaultExecutionDayStartsAtSixBerlinTimeForUtcInput(string $utc, $expectedPeriod)
    {
        $today = new DateTimeImmutable($utc, new DateTimeZone('UTC'));

        $this->assertSame($expectedPeriod !== null, PeriodHelper::isRunDay($today, GlobalSettings::DEFAULT_EXECUTION_DAY));
        $this->assertSame($expectedPeriod, PeriodHelper::resolvePeriod($today, GlobalSettings::DEFAULT_EXECUTION_DAY));
    }

    public function utcDefaultExecutionDayProvider(): array
    {
        return [
            'summer: 30.09. 22:00 UTC is 01.10. 00:00 in Berlin' => ['2026-09-30 22:00:00', null],
            'summer: 01.10. 03:59:59 UTC is 01.10. 05:59:59 in Berlin' => ['2026-10-01 03:59:59', null],
            'summer: 01.10. 04:00 UTC is 01.10. 06:00 in Berlin' => ['2026-10-01 04:00:00', '2026-09'],
            'summer: 03.10. 21:59:59 UTC is 03.10. 23:59:59 in Berlin' => ['2026-10-03 21:59:59', '2026-09'],
            'summer: 03.10. 22:00 UTC is 04.10. 00:00 in Berlin' => ['2026-10-03 22:00:00', null],
            'winter: 30.11. 23:00 UTC is 01.12. 00:00 in Berlin' => ['2026-11-30 23:00:00', null],
            'winter: 01.12. 04:00 UTC is 01.12. 05:00 in Berlin' => ['2026-12-01 04:00:00', null],
            'winter: 01.12. 04:59:59 UTC is 01.12. 05:59:59 in Berlin' => ['2026-12-01 04:59:59', null],
            'winter: 01.12. 05:00 UTC is 01.12. 06:00 in Berlin' => ['2026-12-01 05:00:00', '2026-11'],
            'winter: 31.12. 23:30 UTC is 01.01.2027 00:30 in Berlin' => ['2026-12-31 23:30:00', null],
            'winter: 01.01.2027 05:00 UTC is 01.01. 06:00 in Berlin' => ['2027-01-01 05:00:00', '2026-12'],
            'winter: 03.01.2027 22:59:59 UTC is 03.01. 23:59:59 in Berlin' => ['2027-01-03 22:59:59', '2026-12'],
            'winter: 03.01.2027 23:00 UTC is 04.01. 00:00 in Berlin' => ['2027-01-03 23:00:00', null],
        ];
    }

    /**
     * The start hour on an execution day with a DST change: 25.10.2026 (end, 06:00 is +01:00 = 05:00 UTC) and
     * 26.03.2028 (start, 06:00 is +02:00 = 04:00 UTC).
     *
     * @dataProvider dstExecutionDayProvider
     */
    public function testStartHourOnAnExecutionDayWithDstChange(string $utc, int $executionDay, bool $expected)
    {
        $this->assertSame($expected, PeriodHelper::isRunDay(new DateTimeImmutable($utc, new DateTimeZone('UTC')), $executionDay));
    }

    public function dstExecutionDayProvider(): array
    {
        return [
            'DST end: 25.10. 00:30 UTC is 02:30 summer time' => ['2026-10-25 00:30:00', 25, false],
            'DST end: 25.10. 01:30 UTC is 02:30 winter time' => ['2026-10-25 01:30:00', 25, false],
            'DST end: 25.10. 04:00 UTC is 05:00 in Berlin' => ['2026-10-25 04:00:00', 25, false],
            'DST end: 25.10. 04:59:59 UTC is 05:59:59 in Berlin' => ['2026-10-25 04:59:59', 25, false],
            'DST end: 25.10. 05:00 UTC is 06:00 in Berlin' => ['2026-10-25 05:00:00', 25, true],
            'DST start: 26.03.2028 01:00 UTC is 03:00 in Berlin' => ['2028-03-26 01:00:00', 26, false],
            'DST start: 26.03.2028 03:59:59 UTC is 05:59:59 in Berlin' => ['2028-03-26 03:59:59', 26, false],
            'DST start: 26.03.2028 04:00 UTC is 06:00 in Berlin' => ['2028-03-26 04:00:00', 26, true],
            'DST start: 27.03.2028 00:00 UTC is 02:00 in Berlin (control day)' => ['2028-03-27 00:00:00', 26, true],
        ];
    }

    public function testIsRunDayDoesNotDependOnTheDefaultTimezone()
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            // 03.10. 04:30 UTC: 06:30 in Berlin, still 00:30 (before 06:00) in New York.
            $start = PeriodHelper::isRunDay(new DateTimeImmutable('2026-10-03T04:30:00Z'), 3);
            // 05.10. 22:30 UTC: 06.10. in Berlin, still 05.10. in New York.
            $end = PeriodHelper::isRunDay(new DateTimeImmutable('2026-10-05T22:30:00Z'), 3);
        } finally {
            date_default_timezone_set($default);
        }

        $this->assertTrue($start);
        $this->assertFalse($end);
    }

    public function testStartHourDoesNotDependOnTheDefaultTimezone()
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati'); // +14:00
        try {
            // 01.10. 03:30 UTC: 05:30 in Berlin (before 06:00), already 17:30 in Kiritimati.
            $beforeStart = PeriodHelper::isRunDay(new DateTimeImmutable('2026-10-01T03:30:00Z'), 1);
            $period = PeriodHelper::resolvePeriod(new DateTimeImmutable('2026-10-01T03:30:00Z'), 1);
            // 01.10. 04:00 UTC: 06:00 in Berlin.
            $atStart = PeriodHelper::isRunDay(new DateTimeImmutable('2026-10-01T04:00:00Z'), 1);
        } finally {
            date_default_timezone_set($default);
        }

        $this->assertFalse($beforeStart);
        $this->assertNull($period);
        $this->assertTrue($atStart);
    }

    public function testForcedPeriodWins()
    {
        $this->assertSame('2026-08', PeriodHelper::resolvePeriod($this->berlin('2026-10-01 08:00'), 3, '2026-08'));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-01 08:00'), 3, ' 2026-09 '));
    }

    /** A forced period (manual run) works on every day, also after the control days. */
    public function testForcedPeriodWinsOutsideTheRunDays()
    {
        $this->assertFalse(PeriodHelper::isRunDay($this->berlin('2026-10-20 10:00'), 3));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-20 10:00'), 3, '2026-09'));
        $this->assertSame('2026-05', PeriodHelper::resolvePeriod($this->berlin('2026-10-31 23:59'), 3, '2026-05'));
    }

    /** The start hour limits scheduled runs only: a forced period works on the execution day before 06:00, too. */
    public function testForcedPeriodWinsBeforeTheStartHour()
    {
        $this->assertFalse(PeriodHelper::isRunDay($this->berlin('2026-10-01 03:00'), 1));
        $this->assertNull(PeriodHelper::resolvePeriod($this->berlin('2026-10-01 03:00'), 1));
        $this->assertSame('2026-09', PeriodHelper::resolvePeriod($this->berlin('2026-10-01 03:00'), 1, '2026-09'));
        $this->assertSame('2026-08', PeriodHelper::resolvePeriod($this->berlin('2026-10-01 00:00'), 1, '2026-08'));
    }

    public function testForcedPeriodMustBeFinished()
    {
        $this->expectException(InvalidArgumentException::class);
        PeriodHelper::resolvePeriod($this->berlin('2026-10-13 08:00'), 3, '2026-10');
    }

    public function testForcedPeriodMustBeWellFormed()
    {
        $this->expectException(InvalidArgumentException::class);
        PeriodHelper::resolvePeriod($this->berlin('2026-10-13 08:00'), 3, '09.2026');
    }

    public function testParse()
    {
        $this->assertSame([2026, 9], PeriodHelper::parse('2026-09'));
        $this->assertNull(PeriodHelper::parse('2026-13'));
        $this->assertNull(PeriodHelper::parse('2026-00'));
        $this->assertNull(PeriodHelper::parse('2026-9'));
        $this->assertNull(PeriodHelper::parse(''));
    }

    /** Years outside 2000-2100 are no period (OrderMatcher::itemNamePeriod() relies on this for typos such as 2206). */
    public function testParseAcceptsOnlyTheYears2000To2100()
    {
        $this->assertSame([2000, 1], PeriodHelper::parse('2000-01'));
        $this->assertSame([2100, 12], PeriodHelper::parse('2100-12'));
        $this->assertNull(PeriodHelper::parse('1999-12'));
        $this->assertNull(PeriodHelper::parse('2101-01'));
        $this->assertNull(PeriodHelper::parse('2206-09'));
        $this->assertFalse(PeriodHelper::isValid('1999-12'));
        $this->assertFalse(PeriodHelper::isValid('2206-09'));
        $this->assertTrue(PeriodHelper::isValid('2026-09'));
    }

    /**
     * now() is the current time in Europe/Berlin, and its formatted value carries the offset that is valid now
     * (C8: built in UTC and converted, because on PHP 8.0 date_create('now', Europe/Berlin) is an hour ahead in the
     * repeated hour of the DST end). The clock cannot be faked here, so this checks the formatted value against
     * time().
     */
    public function testNowIsTheCurrentTimeInBerlin()
    {
        $now = PeriodHelper::now();
        $time = time();

        $this->assertSame('Europe/Berlin', $now->getTimezone()->getName());
        $this->assertEqualsWithDelta($time, strtotime($now->format('c')), 5);
        $this->assertSame($this->berlinOffset($time), (int)$now->format('Z'));
        $this->assertContains($now->format('P'), ['+01:00', '+02:00']);
    }

    public function testNowDoesNotDependOnTheDefaultTimezone()
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $now = PeriodHelper::now();
            $time = time();
        } finally {
            date_default_timezone_set($default);
        }

        $this->assertSame('Europe/Berlin', $now->getTimezone()->getName());
        $this->assertEqualsWithDelta($time, strtotime($now->format('c')), 5);
        $this->assertSame($this->berlinOffset($time), (int)$now->format('Z'));
    }

    /** UTC offset of Europe/Berlin at $timestamp in seconds, from the transition table (independent of now()). */
    private function berlinOffset(int $timestamp): int
    {
        $transitions = (new DateTimeZone('Europe/Berlin'))->getTransitions($timestamp, $timestamp);
        return (int)$transitions[0]['offset'];
    }

    public function testCycleBoundaries()
    {
        $this->assertSame('2026-09-01T00:00:00+02:00', PeriodHelper::cycleStart('2026-09')->format('c'));
        $this->assertSame('2026-10-01T00:00:00+02:00', PeriodHelper::cycleEnd('2026-09')->format('c'));
        $this->assertSame('2026-11-01T00:00:00+01:00', PeriodHelper::cycleEnd('2026-10')->format('c'));
        $this->assertSame('2027-01-01T00:00:00+01:00', PeriodHelper::cycleEnd('2026-12')->format('c'));
    }

    /**
     * @dataProvider fromTimestampProvider
     */
    public function testFromTimestampReturnsBerlinTime(string $utc, string $berlin)
    {
        $result = PeriodHelper::fromTimestamp(strtotime($utc));

        $this->assertSame($berlin, $result->format('c'));
        $this->assertSame('Europe/Berlin', $result->getTimezone()->getName());
        $this->assertSame(strtotime($utc), (int)$result->format('U'));
    }

    public function fromTimestampProvider(): array
    {
        return [
            'summer: September collective orders (30.09. 06:05)' => ['2026-09-30T04:05:00Z', '2026-09-30T06:05:00+02:00'],
            'summer: start of the September cycle (1.09.)' => ['2026-08-31T22:00:00Z', '2026-09-01T00:00:00+02:00'],
            'summer: start of the September order window (11.09.)' => ['2026-09-10T22:00:00Z', '2026-09-11T00:00:00+02:00'],
            'summer: last second of the September order window' => ['2026-10-10T21:59:59Z', '2026-10-10T23:59:59+02:00'],
            'summer: end of the September order window (11.10.)' => ['2026-10-10T22:00:00Z', '2026-10-11T00:00:00+02:00'],
            'winter: start of the March order window (11.03.)' => ['2026-03-10T23:00:00Z', '2026-03-11T00:00:00+01:00'],
            'summer: end of the March order window (11.04.)' => ['2026-04-10T22:00:00Z', '2026-04-11T00:00:00+02:00'],
            'last second of summer time (25.10.2026)' => ['2026-10-25T00:59:59Z', '2026-10-25T02:59:59+02:00'],
            'first second of winter time (25.10.2026)' => ['2026-10-25T01:00:00Z', '2026-10-25T02:00:00+01:00'],
            'winter: New Year in Berlin, still 31.12. in UTC' => ['2026-12-31T23:30:00Z', '2027-01-01T00:30:00+01:00'],
            'winter: end of the October order window (11.11.)' => ['2026-11-10T23:00:00Z', '2026-11-11T00:00:00+01:00'],
            'first second of summer time (29.03.2026)' => ['2026-03-29T01:00:00Z', '2026-03-29T03:00:00+02:00'],
            'winter: Unix epoch' => ['1970-01-01T00:00:00Z', '1970-01-01T01:00:00+01:00'],
        ];
    }

    /**
     * 25.10.2026 02:00-02:59 happens twice in Berlin; the formatted time keeps the summer offset. (PHP 8.0's
     * DateTimeImmutable::getTimestamp() is 3600 s off for such a value after setTimezone(), a PHP quirk; the plugin
     * only formats the result of fromTimestamp(), so only format() is asserted.)
     */
    public function testFromTimestampFormatsTheRepeatedHourWithTheSummerOffset()
    {
        $timestamp = strtotime('2026-10-25T00:30:00Z'); // 02:30 summer time, first of the two 02:30

        $this->assertSame('2026-10-25T02:30:00+02:00', PeriodHelper::fromTimestamp($timestamp)->format('c'));
    }

    public function testFromTimestampDoesNotDependOnTheDefaultTimezone()
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $summer = PeriodHelper::fromTimestamp(strtotime('2026-09-30T04:05:00Z'))->format('c');
            $winter = PeriodHelper::fromTimestamp(strtotime('2026-12-31T23:30:00Z'))->format('c');
        } finally {
            date_default_timezone_set($default);
        }

        $this->assertSame('2026-09-30T06:05:00+02:00', $summer);
        $this->assertSame('2027-01-01T00:30:00+01:00', $winter);
    }

    public function testFromTimestampRoundTripsTheCycleBoundaries()
    {
        foreach (['2026-03', '2026-09', '2026-10', '2026-12'] as $period) {
            $start = PeriodHelper::cycleStart($period);
            $end = PeriodHelper::cycleEnd($period);
            $this->assertSame($start->format('c'), PeriodHelper::fromTimestamp($start->getTimestamp())->format('c'), $period);
            $this->assertSame($end->format('c'), PeriodHelper::fromTimestamp($end->getTimestamp())->format('c'), $period);
        }
    }

    public function testLastDay()
    {
        $this->assertSame('2026-09-30', PeriodHelper::lastDay('2026-09')->format('Y-m-d'));
        $this->assertSame('2026-10-31', PeriodHelper::lastDay('2026-10')->format('Y-m-d'));
        $this->assertSame('2027-02-28', PeriodHelper::lastDay('2027-02')->format('Y-m-d'));
        $this->assertSame('2028-02-29', PeriodHelper::lastDay('2028-02')->format('Y-m-d'));
        $this->assertSame('2026-12-31', PeriodHelper::lastDay('2026-12')->format('Y-m-d'));
    }

    // ---------------------------------------------------------------- documentDate / isInvoiceDateOf (design 6.6, 6.8)

    /**
     * @dataProvider documentDateProvider
     */
    public function testDocumentDateIsNoonOfTheLastDayInBerlin(string $period, string $expected)
    {
        $this->assertSame($expected, PeriodHelper::documentDate($period));
    }

    public function documentDateProvider(): array
    {
        return [
            'September 2026, summer time (test invoice)' => ['2026-09', '2026-09-30T12:00:00+02:00'],
            'October 2026, winter time after 25.10. (acceptance AT)' => ['2026-10', '2026-10-31T12:00:00+01:00'],
            'December 2026' => ['2026-12', '2026-12-31T12:00:00+01:00'],
            'February 2027' => ['2027-02', '2027-02-28T12:00:00+01:00'],
            'February 2028, leap year' => ['2028-02', '2028-02-29T12:00:00+01:00'],
            'March 2027, summer time from 28.03.' => ['2027-03', '2027-03-31T12:00:00+02:00'],
            'April 2027 (30 days)' => ['2027-04', '2027-04-30T12:00:00+02:00'],
        ];
    }

    public function testDocumentDateIsTheSameInstantAsNoonOfTheLastDay()
    {
        $date = new DateTimeImmutable(PeriodHelper::documentDate('2026-10'));

        $this->assertSame('2026-10-31 11:00:00', $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $this->assertSame(PeriodHelper::lastDay('2026-10')->format('Y-m-d'), $date->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d'));
    }

    public function testDocumentDateDoesNotDependOnTheDefaultTimezoneOrTheClock()
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati'); // +14:00
        try {
            $september = PeriodHelper::documentDate('2026-09');
            date_default_timezone_set('America/New_York');
            $october = PeriodHelper::documentDate('2026-10');
        } finally {
            date_default_timezone_set($default);
        }

        $this->assertSame('2026-09-30T12:00:00+02:00', $september);
        $this->assertSame('2026-10-31T12:00:00+01:00', $october);
    }

    public function testDocumentDateRejectsInvalidPeriods()
    {
        $this->expectException(InvalidArgumentException::class);
        PeriodHelper::documentDate('2026-13');
    }

    /**
     * @dataProvider invoiceDateProvider
     */
    public function testIsInvoiceDateOf(string $displayDate, string $period, bool $expected)
    {
        $this->assertSame($expected, PeriodHelper::isInvoiceDateOf($displayDate, $period));
    }

    public function invoiceDateProvider(): array
    {
        return [
            'live September invoices (midnight, +02:00)' => ['2026-09-30T00:00:00+02:00', '2026-09', true],
            'the plugin\'s document date' => ['2026-09-30T12:00:00+02:00', '2026-09', true],
            'last second of the day' => ['2026-09-30T23:59:59+02:00', '2026-09', true],
            'UTC: midnight in Berlin' => ['2026-09-29T22:00:00Z', '2026-09', true],
            'UTC: last second in Berlin' => ['2026-09-30T21:59:59Z', '2026-09', true],
            'UTC: already 1 October in Berlin' => ['2026-09-30T22:00:00Z', '2026-09', false],
            'UTC: still 29 September in Berlin' => ['2026-09-29T21:59:59Z', '2026-09', false],
            'without offset, midnight' => ['2026-09-30T00:00:00', '2026-09', true],
            'without offset, noon' => ['2026-09-30 12:00:00', '2026-09', true],
            'date only' => ['2026-09-30', '2026-09', true],
            'without offset, late evening: UTC reading is 1 October' => ['2026-09-30T23:30:00', '2026-09', false],
            'without offset, 29th late: UTC reading is the 30th' => ['2026-09-29T23:30:00', '2026-09', false],
            'run day instead of the last day' => ['2026-10-01T06:07:00+02:00', '2026-09', false],
            'day before the last day' => ['2026-09-29T00:00:00+02:00', '2026-09', false],
            'other month' => ['2026-10-31T00:00:00+01:00', '2026-09', false],
            'October acceptance, winter time' => ['2026-10-31T12:00:00+01:00', '2026-10', true],
            'October, UTC midnight of the 31st in Berlin' => ['2026-10-30T23:00:00Z', '2026-10', true],
            'leap day 2028' => ['2028-02-29T00:00:00+01:00', '2028-02', true],
            'February 2027 has no 29th' => ['2027-03-01T00:00:00+01:00', '2027-02', false],
            'empty' => ['', '2026-09', false],
            'blank' => ['  ', '2026-09', false],
            'garbage' => ['kein Datum', '2026-09', false],
        ];
    }

    /** What generateOrderDocument() is given is always accepted as the invoice date of the same period. */
    public function testDocumentDateIsAnInvoiceDateOfItsPeriodOnly()
    {
        foreach (['2026-09', '2026-10', '2026-12', '2027-02', '2027-03', '2028-02'] as $period) {
            $this->assertTrue(PeriodHelper::isInvoiceDateOf(PeriodHelper::documentDate($period), $period), $period);
        }
        $this->assertFalse(PeriodHelper::isInvoiceDateOf(PeriodHelper::documentDate('2026-10'), '2026-09'));
    }

    public function testIsInvoiceDateOfRejectsInvalidPeriods()
    {
        $this->expectException(InvalidArgumentException::class);
        PeriodHelper::isInvoiceDateOf('2026-09-30T00:00:00+02:00', '09/2026');
    }

    public function testMonthNamesAndFormat()
    {
        $this->assertSame('September', PeriodHelper::monthNameEn('2026-09'));
        $this->assertSame('September', PeriodHelper::monthNameDe('2026-09'));
        $this->assertSame('March', PeriodHelper::monthNameEn('2027-03'));
        $this->assertSame('März', PeriodHelper::monthNameDe('2027-03'));
        $this->assertSame('Oktober', PeriodHelper::monthNameDe('2026-10'));
        $this->assertSame('09.2026', PeriodHelper::formatMonthYear('2026-09'));
        $this->assertSame(2026, PeriodHelper::year('2026-09'));
    }
}
