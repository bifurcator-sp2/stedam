<?php

declare(strict_types=1);

use App\Application\Scheduling\Queries\GetScheduleGoalReportQuery;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\SchedulingScene;

function weeklyLimitRules(array $limits, array $extra = []): ScheduleRules
{
    return ScheduleRules::fromArray(array_merge([
        'version' => 1,
        'availability' => [[
            'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
            'windows' => [['from' => '08:00', 'to' => '14:00']],
        ]],
        'periodical' => ['enabled' => false],
        'limits' => array_merge(['max_lessons_per_day' => 6], $limits),
    ], $extra));
}

it('применяет общедоменный лимит веса к нескольким планам', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        weeklyLimitRules(['max_weight_per_day' => 2.5]),
        $scene->clock->now(),
    ));
    $scene->lessonWeights->setWeights([101 => 2.5, 201 => 2.5]);
    $scene->addCourse(10, [101]);
    $scene->addCourse(20, [201]);

    $first = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $second = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $moscow = new DateTimeZone('Europe/Moscow');
    expect($first->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-21 08:30')
        ->and($second->dateTo()->setTimezone($moscow)->format('Y-m-d H:i'))->toBe('2026-12-22 08:30');
});

it('отдаёт отчёт о недостигнутых целях минимума и полного заполнения', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        weeklyLimitRules(
            ['max_lessons_per_day' => 6, 'min_lessons_per_day' => 2],
            ['fill_mode' => 'full'],
        ),
        $scene->clock->now(),
    ));
    $scene->addCourse(10, [101, 102, 103]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $report = (new GetScheduleGoalReportQuery(
        $scene->plans,
        $scene->calculator,
        $scene->schedulePlanner,
    ))->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-23'),
    );

    expect($report->ok)->toBeFalse()
        ->and($report->goals['min_lessons_per_day']['met'])->toBeFalse()
        ->and($report->goals['min_lessons_per_day']['failed_days'])->toBe(3)
        ->and($report->goals['min_lessons_per_day']['total_shortfall'])->toBe(3)
        ->and($report->goals['full_fill']['met'])->toBeFalse()
        ->and($report->goals['full_fill']['failed_days'])->toBe(3)
        ->and($report->goals['full_fill']['total_unfilled_slots'])->toBe(33)
        ->and($report->messages)->not->toBe([]);
});

it('считает цель полного заполнения достигнутой, если все слоты заняты', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        weeklyLimitRules(
            ['max_lessons_per_day' => 2],
            [
                'availability' => [[
                    'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                    'windows' => [['from' => '08:00', 'to' => '09:00']],
                ]],
                'fill_mode' => 'full',
            ],
        ),
        $scene->clock->now(),
    ));
    $scene->addCourse(10, [101, 102]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $report = (new GetScheduleGoalReportQuery(
        $scene->plans,
        $scene->calculator,
        $scene->schedulePlanner,
    ))->execute(
        $domain,
        new LocalDate('2026-12-21'),
        new LocalDate('2026-12-21'),
    );

    expect($report->ok)->toBeTrue()
        ->and($report->goals['full_fill']['met'])->toBeTrue()
        ->and($report->goals['full_fill']['failed_days'])->toBe(0);
});
