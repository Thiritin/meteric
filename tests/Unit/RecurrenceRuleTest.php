<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Meteric\Enums\Interval;
use Meteric\Support\Period;
use Meteric\Support\RecurrenceRule;

it('advances by dynamic intervals', function (Interval $interval, int $count, string $start, string $expected) {
    $rule = new RecurrenceRule($interval, $count);

    expect($rule->nextEnd(CarbonImmutable::parse($start))->toDateString())->toBe($expected);
})->with([
    'every 7 days' => [Interval::Day, 7, '2026-06-01', '2026-06-08'],
    'every 2 weeks' => [Interval::Week, 2, '2026-06-01', '2026-06-15'],
    'every 3 months' => [Interval::Month, 3, '2026-06-01', '2026-09-01'],
    'every 1 year' => [Interval::Year, 1, '2026-06-01', '2027-06-01'],
]);

it('advances and steps back by hours', function () {
    $start = CarbonImmutable::parse('2026-06-01 22:30:00');

    expect((new RecurrenceRule(Interval::Hour, 4))->nextEnd($start)->toDateTimeString())->toBe('2026-06-02 02:30:00')
        ->and(Interval::Hour->subtract($start, 4)->toDateTimeString())->toBe('2026-06-01 18:30:00');
});

it('clamps month overflow (Jan 31 + 1 month)', function () {
    $rule = new RecurrenceRule(Interval::Month, 1);

    expect($rule->nextEnd(CarbonImmutable::parse('2026-01-31'))->toDateString())->toBe('2026-02-28');
});

it('treats null count as one-off', function () {
    $rule = RecurrenceRule::oneOff();

    expect($rule->isRecurring())->toBeFalse();
});

it('returns to its own day after a short month', function (string $start, array $ends, int $count = 1) {
    $rule = new RecurrenceRule(Interval::Month, $count);
    $period = $rule->period(CarbonImmutable::parse($start));
    $walked = [];

    foreach ($ends as $_) {
        $walked[] = $period->end->toDateTimeString();
        expect($rule->isWhole($period))->toBeTrue();
        $period = $rule->after($period);
    }

    expect($walked)->toBe($ends);
})->with([
    'the 31st' => ['2027-01-31 10:00:00', ['2027-02-28 10:00:00', '2027-03-31 10:00:00', '2027-04-30 10:00:00', '2027-05-31 10:00:00']],
    'the 30th' => ['2027-01-30 10:00:00', ['2027-02-28 10:00:00', '2027-03-30 10:00:00', '2027-04-30 10:00:00', '2027-05-30 10:00:00']],
    'the 28th stays' => ['2027-01-28 10:00:00', ['2027-02-28 10:00:00', '2027-03-28 10:00:00']],
    'every six months' => ['2027-08-31 00:00:00', ['2028-02-29 00:00:00', '2028-08-31 00:00:00'], 6],
]);

it('keeps the day a period was moved to', function () {
    $rule = new RecurrenceRule(Interval::Month, 1);
    $moved = new Period(CarbonImmutable::parse('2026-12-31'), CarbonImmutable::parse('2027-02-28'));

    expect($rule->isWhole($moved))->toBeFalse()
        ->and($rule->after($moved)->end->toDateString())->toBe('2027-03-28');
});
