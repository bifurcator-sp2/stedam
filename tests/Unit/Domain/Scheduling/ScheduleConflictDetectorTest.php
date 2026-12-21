<?php

declare(strict_types=1);

use App\Domain\Scheduling\Enums\ScheduleConflictResource;
use App\Domain\Scheduling\Services\ScheduleConflictDetector;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;
use App\Domain\Scheduling\ValueObjects\TimeInterval;

function occurrenceAt(int $planId, int $lessonId, string $start, string $end): ScheduleOccurrence
{
    return new ScheduleOccurrence(
        planeScheduleId: $planId,
        learnDomainId: 1,
        lessonId: $lessonId,
        interval: new TimeInterval(
            new DateTimeImmutable($start, new DateTimeZone('UTC')),
            new DateTimeImmutable($end, new DateTimeZone('UTC')),
        ),
    );
}

it('находит пересечение двух вхождений и возвращает интервал', function () {
    $detector = new ScheduleConflictDetector();

    $conflicts = $detector->detect(
        ScheduleConflictResource::Student,
        9,
        [
            occurrenceAt(1, 101, '2026-12-17 08:00:00', '2026-12-17 09:00:00'),
            occurrenceAt(2, 201, '2026-12-17 08:30:00', '2026-12-17 09:30:00'),
        ],
    );

    expect($conflicts)->toHaveCount(1)
        ->and($conflicts[0]->resourceId)->toBe(9)
        ->and($conflicts[0]->overlap->start->format('H:i'))->toBe('08:30')
        ->and($conflicts[0]->overlap->end->format('H:i'))->toBe('09:00');
});

it('не считает пересечением смежные слоты', function () {
    $detector = new ScheduleConflictDetector();

    $conflicts = $detector->detect(
        ScheduleConflictResource::Teacher,
        5,
        [
            occurrenceAt(1, 101, '2026-12-17 08:00:00', '2026-12-17 09:00:00'),
            occurrenceAt(2, 102, '2026-12-17 09:00:00', '2026-12-17 10:00:00'),
        ],
    );

    expect($conflicts)->toBe([]);
});
