<?php

namespace App\Services;

use App\Models\EmployeeLeave;
use App\Models\Holiday;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class WorkingHoursCalendar
{
    /**
     * @param  array<string,bool>  $holidaySet  Set of 'Y-m-d' strings (keys) for
     *                                          O(1) lookup. Both weekends and
     *                                          holidays are treated identically
     *                                          as "off days" — P/Q/S/T never
     *                                          tick during them.
     * @param  array<string,bool>  $leaveSet    Per-user leave dates ORed with
     *                                          the firm holiday set. Empty on
     *                                          the firm-wide calendar; populated
     *                                          by {@see forUser()} when the
     *                                          scheduler runs a per-engineer
     *                                          queue chain.
     */
    public function __construct(
        public int $startHour = 9,
        public int $endHour = 17,
        public array $weekendDays = [CarbonInterface::FRIDAY, CarbonInterface::SATURDAY],
        public array $holidaySet = [],
        public array $leaveSet = [],
    ) {}

    public static function fromConfig(): self
    {
        $holidays = array_fill_keys(Holiday::dateSet(), true);

        return new self(
            startHour: (int) config('scheduling.workday_start_hour', 9),
            endHour: (int) config('scheduling.workday_end_hour', 17),
            weekendDays: (array) config('scheduling.weekend_days', [CarbonInterface::FRIDAY, CarbonInterface::SATURDAY]),
            holidaySet: $holidays,
        );
    }

    /**
     * Calendar variant that also masks the given user's per-employee leaves.
     * Used by TaskScheduler when recomputing a single engineer's queue —
     * leaves push that engineer's P/Q/S forward without affecting anyone
     * else's chain.
     */
    public static function forUser(int $userId): self
    {
        $base = self::fromConfig();
        $base->leaveSet = array_fill_keys(EmployeeLeave::dateSetFor($userId), true);
        return $base;
    }

    public function hoursPerDay(): int
    {
        return $this->endHour - $this->startHour;
    }

    public function isWeekend(CarbonInterface $dt): bool
    {
        return in_array($dt->dayOfWeek, $this->weekendDays, true);
    }

    public function isHoliday(CarbonInterface $dt): bool
    {
        return isset($this->holidaySet[$dt->format('Y-m-d')]);
    }

    /**
     * True when the calendar was built via {@see forUser()} and the user
     * has an EmployeeLeave row for this date. Always false on the firm-wide
     * calendar (leaveSet stays empty there).
     */
    public function isOnLeave(CarbonInterface $dt): bool
    {
        return isset($this->leaveSet[$dt->format('Y-m-d')]);
    }

    /**
     * True for any day this calendar should skip — weekend, firm-wide holiday,
     * or (on a per-user calendar) one of that engineer's leave days. The
     * scheduler treats all three identically.
     */
    public function isOffDay(CarbonInterface $dt): bool
    {
        return $this->isWeekend($dt) || $this->isHoliday($dt) || $this->isOnLeave($dt);
    }

    /**
     * Snap a datetime to the next valid working moment:
     *  - off-day (weekend or holiday) -> next working day at startHour
     *  - before startHour -> bump to startHour same day
     *  - at/after endHour -> next working day at startHour
     */
    public function snap(CarbonInterface $dt): CarbonImmutable
    {
        $dt = CarbonImmutable::instance($dt);

        if ($this->isOffDay($dt)) {
            return $this->advanceToNextWorkingDay($dt)->setTime($this->startHour, 0);
        }

        $minutesIntoDay = $dt->hour * 60 + $dt->minute;
        $startMinutes = $this->startHour * 60;
        $endMinutes   = $this->endHour * 60;

        if ($minutesIntoDay < $startMinutes) {
            return $dt->setTime($this->startHour, 0);
        }

        if ($minutesIntoDay >= $endMinutes) {
            return $this->advanceToNextWorkingDay($dt)->setTime($this->startHour, 0);
        }

        return $dt;
    }

    /**
     * Add `hours` working-hours to `start`, snapping to working hours first.
     * Replicates the M/N/O LET formula in the spreadsheet.
     */
    public function addWorkingHours(CarbonInterface $start, float $hours): CarbonImmutable
    {
        $cur = $this->snap($start);

        if ($hours <= 0) {
            return $cur;
        }

        $minutesRemainingToday = ($this->endHour * 60) - ($cur->hour * 60 + $cur->minute);
        $hoursRemainingToday = $minutesRemainingToday / 60;

        if ($hours <= $hoursRemainingToday) {
            return $cur->addMinutes((int) round($hours * 60));
        }

        $hoursLeft = $hours - $hoursRemainingToday;
        $dayHours = $this->hoursPerDay();
        $fullDays = intdiv((int) floor($hoursLeft), $dayHours);
        $remainderHours = $hoursLeft - ($fullDays * $dayHours);

        $cursorDay = $cur;
        for ($i = 0; $i < $fullDays; $i++) {
            $cursorDay = $this->advanceToNextWorkingDay($cursorDay);
        }

        if ($remainderHours <= 0.0001) {
            return $cursorDay->setTime($this->endHour, 0);
        }

        $cursorDay = $this->advanceToNextWorkingDay($cursorDay);
        return $cursorDay
            ->setTime($this->startHour, 0)
            ->addMinutes((int) round($remainderHours * 60));
    }

    /**
     * Whole working days between two datetimes (date-level, mask weekends + holidays).
     * Same-day = 0 (matches NETWORKDAYS.INTL(...) - 1 in the sheet).
     */
    public function workingDaysBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        $from = CarbonImmutable::instance($from)->startOfDay();
        $to   = CarbonImmutable::instance($to)->startOfDay();

        if ($from->equalTo($to)) {
            return 0;
        }

        $sign = 1;
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
            $sign = -1;
        }

        $count = 0;
        $cur = $from;
        while ($cur->lessThan($to)) {
            $cur = $cur->addDay();
            if (! $this->isOffDay($cur)) {
                $count++;
            }
        }

        return $sign * $count;
    }

    private function advanceToNextWorkingDay(CarbonImmutable $dt): CarbonImmutable
    {
        $dt = $dt->addDay();
        while ($this->isOffDay($dt)) {
            $dt = $dt->addDay();
        }
        return $dt;
    }
}
