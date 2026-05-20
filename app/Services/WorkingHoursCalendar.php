<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class WorkingHoursCalendar
{
    public function __construct(
        public int $startHour = 9,
        public int $endHour = 17,
        public array $weekendDays = [CarbonInterface::FRIDAY, CarbonInterface::SATURDAY],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            startHour: (int) config('scheduling.workday_start_hour', 9),
            endHour: (int) config('scheduling.workday_end_hour', 17),
            weekendDays: (array) config('scheduling.weekend_days', [CarbonInterface::FRIDAY, CarbonInterface::SATURDAY]),
        );
    }

    public function hoursPerDay(): int
    {
        return $this->endHour - $this->startHour;
    }

    public function isWeekend(CarbonInterface $dt): bool
    {
        return in_array($dt->dayOfWeek, $this->weekendDays, true);
    }

    /**
     * Snap a datetime to the next valid working moment:
     *  - weekend -> next working day at startHour
     *  - before startHour -> bump to startHour same day
     *  - at/after endHour -> next working day at startHour
     */
    public function snap(CarbonInterface $dt): CarbonImmutable
    {
        $dt = CarbonImmutable::instance($dt);

        if ($this->isWeekend($dt)) {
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
     * Whole working days between two datetimes (date-level, mask Fri/Sat by default).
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
            if (! $this->isWeekend($cur)) {
                $count++;
            }
        }

        return $sign * $count;
    }

    private function advanceToNextWorkingDay(CarbonImmutable $dt): CarbonImmutable
    {
        $dt = $dt->addDay();
        while ($this->isWeekend($dt)) {
            $dt = $dt->addDay();
        }
        return $dt;
    }
}
