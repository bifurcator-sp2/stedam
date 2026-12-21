<?php

declare(strict_types=1);

use App\Domain\Scheduling\Services\WorkingCalendar;
use App\Domain\Scheduling\ValueObjects\LocalDate;

it('работает по будням, выходные и праздники закрывает', function () {
    $calendar = WorkingCalendar::fromConfigArray([
        'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
        'windows' => [['from' => '08:00', 'to' => '20:00']],
        'holidays' => ['2026-12-31'],
    ]);

    expect($calendar->windowsFor(new LocalDate('2026-12-17')))->toHaveCount(1)
        ->and($calendar->windowsFor(new LocalDate('2026-12-19')))->toBe([])
        ->and($calendar->windowsFor(new LocalDate('2026-12-20')))->toBe([])
        ->and($calendar->windowsFor(new LocalDate('2026-12-31')))->toBe([])
        ->and($calendar->isWorkingDay(new LocalDate('2026-12-17')))->toBeTrue()
        ->and($calendar->isWorkingDay(new LocalDate('2026-12-19')))->toBeFalse();
});

it('по умолчанию даёт Пн–Пт 08:00–20:00', function () {
    $calendar = WorkingCalendar::default();
    $windows = $calendar->windowsFor(new LocalDate('2026-12-17'));

    expect($windows)->toHaveCount(1)
        ->and($windows[0]->toArray())->toBe(['from' => '08:00', 'to' => '20:00']);
});
