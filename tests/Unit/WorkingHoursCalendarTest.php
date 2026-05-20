<?php

use App\Services\WorkingHoursCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Muscat-style calendar matching config/scheduling.php:
 *   workday 09:00-17:00 · weekend = Fri/Sat (Carbon dayOfWeek 5, 6).
 *
 * Verifying these tests fix the contract of the analog of Excel's
 * `NETWORKDAYS.INTL(...)` that drives every P/Q/S calculation downstream.
 */
beforeEach(function () {
    $this->cal = new WorkingHoursCalendar(
        startHour:   9,
        endHour:     17,
        weekendDays: [CarbonInterface::FRIDAY, CarbonInterface::SATURDAY],
    );
});

test('hoursPerDay = endHour - startHour', function () {
    expect($this->cal->hoursPerDay())->toBe(8);
});

// ============================================================
// snap()
// ============================================================
test('snap: weekday inside working window passes through', function () {
    // 2026-05-04 = Monday (dayOfWeek 1)
    $dt = CarbonImmutable::parse('2026-05-04 11:00');
    expect($this->cal->snap($dt)->toDateTimeString())->toBe('2026-05-04 11:00:00');
});

test('snap: before startHour bumps to startHour same day', function () {
    $dt = CarbonImmutable::parse('2026-05-04 07:30');
    expect($this->cal->snap($dt)->toDateTimeString())->toBe('2026-05-04 09:00:00');
});

test('snap: at endHour advances to next working day startHour', function () {
    $dt = CarbonImmutable::parse('2026-05-04 17:00');
    expect($this->cal->snap($dt)->toDateTimeString())->toBe('2026-05-05 09:00:00');
});

test('snap: Friday (weekend) advances past Saturday to Sunday 09:00', function () {
    // 2026-05-08 = Friday (dayOfWeek 5)
    $dt = CarbonImmutable::parse('2026-05-08 10:00');
    expect($this->cal->snap($dt)->toDateTimeString())->toBe('2026-05-10 09:00:00');
});

test('snap: Saturday afternoon advances to Sunday 09:00', function () {
    $dt = CarbonImmutable::parse('2026-05-09 14:00');
    expect($this->cal->snap($dt)->toDateTimeString())->toBe('2026-05-10 09:00:00');
});

// ============================================================
// addWorkingHours()
// ============================================================
test('addWorkingHours: 0 hours is identity (after snap)', function () {
    $dt = CarbonImmutable::parse('2026-05-04 11:00');
    expect($this->cal->addWorkingHours($dt, 0)->toDateTimeString())->toBe('2026-05-04 11:00:00');
});

test('addWorkingHours: within one day stays in that day', function () {
    // Mon 09:00 + 4h = Mon 13:00
    $dt = CarbonImmutable::parse('2026-05-04 09:00');
    expect($this->cal->addWorkingHours($dt, 4)->toDateTimeString())->toBe('2026-05-04 13:00:00');
});

test('addWorkingHours: exactly fills the day lands at endHour', function () {
    $dt = CarbonImmutable::parse('2026-05-04 09:00');
    expect($this->cal->addWorkingHours($dt, 8)->toDateTimeString())->toBe('2026-05-04 17:00:00');
});

test('addWorkingHours: 16 working hours from Mon 09:00 = Tue 17:00 (2 full days)', function () {
    $dt = CarbonImmutable::parse('2026-05-04 09:00');
    expect($this->cal->addWorkingHours($dt, 16)->toDateTimeString())->toBe('2026-05-05 17:00:00');
});

test('addWorkingHours: jumps over Fri/Sat weekend', function () {
    // Thursday 09:00 + 16h = Sunday 17:00 (Thu 8h + Sun 8h; Fri+Sat skipped)
    // 2026-05-07 = Thursday (dayOfWeek 4)
    $dt = CarbonImmutable::parse('2026-05-07 09:00');
    expect($this->cal->addWorkingHours($dt, 16)->toDateTimeString())->toBe('2026-05-10 17:00:00');
});

test('addWorkingHours: from after-hours snaps then accumulates', function () {
    // Mon 18:00 → snap → Tue 09:00, +3h = Tue 12:00
    $dt = CarbonImmutable::parse('2026-05-04 18:00');
    expect($this->cal->addWorkingHours($dt, 3)->toDateTimeString())->toBe('2026-05-05 12:00:00');
});

test('addWorkingHours: fractional hour (1.5) = 90 minutes', function () {
    $dt = CarbonImmutable::parse('2026-05-04 09:00');
    expect($this->cal->addWorkingHours($dt, 1.5)->toDateTimeString())->toBe('2026-05-04 10:30:00');
});

// ============================================================
// workingDaysBetween() — NETWORKDAYS.INTL(...) - 1 in the sheet
// ============================================================
test('workingDaysBetween: same day = 0', function () {
    $d = CarbonImmutable::parse('2026-05-04 09:00');
    expect($this->cal->workingDaysBetween($d, $d))->toBe(0);
});

test('workingDaysBetween: Mon → Tue = 1', function () {
    $a = CarbonImmutable::parse('2026-05-04');
    $b = CarbonImmutable::parse('2026-05-05');
    expect($this->cal->workingDaysBetween($a, $b))->toBe(1);
});

test('workingDaysBetween: Thu → Sun spans Fri/Sat weekend = 1', function () {
    // Thu(no count, start) → Fri(weekend) → Sat(weekend) → Sun(count) = 1
    $a = CarbonImmutable::parse('2026-05-07');
    $b = CarbonImmutable::parse('2026-05-10');
    expect($this->cal->workingDaysBetween($a, $b))->toBe(1);
});

test('workingDaysBetween: Mon → Mon (next week) = 5', function () {
    // Mon(start) → Tue,Wed,Thu(3) → Fri,Sat(weekend) → Sun,Mon(2) = 5 working days
    $a = CarbonImmutable::parse('2026-05-04');
    $b = CarbonImmutable::parse('2026-05-11');
    expect($this->cal->workingDaysBetween($a, $b))->toBe(5);
});

test('workingDaysBetween: reverse direction returns negative', function () {
    $a = CarbonImmutable::parse('2026-05-05');
    $b = CarbonImmutable::parse('2026-05-04');
    expect($this->cal->workingDaysBetween($a, $b))->toBe(-1);
});
