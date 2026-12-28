<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Actions\ChangeCycleOverridesAction;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\CycleOverrideAction;
use App\Domain\Scheduling\ValueObjects\CycleOverrides;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\Weekday;
use Tests\Support\SchedulingScene;

function cycleOverrideAction(SchedulingScene $scene): ChangeCycleOverridesAction
{
    return new ChangeCycleOverridesAction(
        new GetLearnDomainAction($scene->domains, new DomainAccessService($scene->access)),
        $scene->plans,
        $scene->catalog,
        $scene->calculator,
        $scene->updateRuleAction(),
    );
}

it('переносит урок в штампе и повторяет перенос в следующих циклах', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 1],
        ]),
    );

    $baseSlots = $scene->calculator->previewCycleStamp(
        $domain,
        $plan,
        CycleOverrides::empty(),
    );
    expect($baseSlots)->toHaveCount(1);

    $rules = $domain->rules()->withCycleOverrides(
        CycleOverrides::fromArray([
            [
                'plane_schedule_id' => $plan->id()->value,
                'course_id' => 10,
                'lesson_number' => 1,
                'action' => 'move',
                'from' => $baseSlots[0]->toArray(),
                'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
            ],
        ]),
    );
    $scene->updateRuleAction()->execute(new UserId(5), $domain->id(), $rules);

    $fresh = $scene->domains->findById($domain->id());
    $planned = $scene->calculator->planAll($fresh)[$plan->id()->value];
    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    expect($starts)->toBe([
        '2026-12-22 08:45',
        '2026-12-29 08:45',
        '2027-01-05 08:45',
    ])->and($planned->occurrences()[0]->manual)->toBeTrue();

    $template = (new GetScheduleCycleTemplateQuery(
        $scene->plans,
        $scene->sandboxPreviewQuery(),
    ))->execute($fresh)->toArray();

    $movedSlot = null;
    foreach ($template['weeks'][0]['days'] as $day) {
        foreach ($day['slots'] as $slot) {
            if (($slot['entries'][0]['lesson_number'] ?? null) === 1) {
                $movedSlot = $slot;
            }
        }
    }

    expect($movedSlot)->not->toBeNull()
        ->and($movedSlot['week'])->toBe(1)
        ->and($movedSlot['weekday'])->toBe('TU')
        ->and($movedSlot['slot'])->toBe(2)
        ->and($movedSlot['entries'][0]['manual'])->toBeTrue();
});

it('добавляет урок курса в любой слот штампа, включая закрытый правилами день', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103, 104]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 1],
        ]),
    );

    $action = cycleOverrideAction($scene);
    $action->add(
        new UserId(5),
        $domain->id(),
        $plan->id()->value,
        null,
        2,
        new CycleSlot(1, Weekday::Sunday, 1),
    );

    $fresh = $scene->domains->findById($domain->id());
    $planned = $scene->calculator->planAll($fresh)[$plan->id()->value];
    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // Неделя 1: урок 1 — понедельник (шаблон), урок 2 — воскресенье (ручная
    // вставка, хотя воскресенье закрыто правилами домена); далее штамп
    // повторяется: уроки 3 и 4.
    expect($starts)->toBe([
        '2026-12-21 08:00',
        '2026-12-27 08:00',
        '2026-12-28 08:00',
        '2027-01-03 08:00',
    ]);
});

it('удаляет слот штампа и перераспределяет уроки по оставшимся слотам', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102, 103]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 2],
        ]),
    );

    $baseSlots = $scene->calculator->previewCycleStamp(
        $domain,
        $plan,
        CycleOverrides::empty(),
    );
    expect($baseSlots)->toHaveCount(2);

    $action = cycleOverrideAction($scene);
    $action->remove(
        new UserId(5),
        $domain->id(),
        $plan->id()->value,
        null,
        1,
        $baseSlots[0],
    );

    $fresh = $scene->domains->findById($domain->id());
    $planned = $scene->calculator->planAll($fresh)[$plan->id()->value];
    $starts = array_map(
        static fn ($occurrence): string => $occurrence->interval->start
            ->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->format('Y-m-d H:i'),
        $planned->occurrences(),
    );

    // Остался один слот (второй), поэтому все уроки идут по нему раз в неделю.
    expect($starts)->toBe([
        '2026-12-21 08:45',
        '2026-12-28 08:45',
        '2027-01-04 08:45',
    ]);
});

it('меняет уроки двух курсов местами', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);
    $scene->addCourse(20, [201, 202]);

    $planA = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 2],
            'weeklyRhythm' => ['MO' => [1, 2]],
        ]),
    );
    $planB = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(20),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 2],
            'weeklyRhythm' => ['TU' => [1, 2]],
        ]),
    );

    $action = cycleOverrideAction($scene);
    $action->swap(
        new UserId(5),
        $domain->id(),
        $planA->id()->value,
        null,
        1,
        null,
        $planB->id()->value,
        null,
        1,
        null,
    );

    $fresh = $scene->domains->findById($domain->id());
    $schedules = $scene->calculator->planAll($fresh);

    $startsOf = static function ($planned): array {
        return array_map(
            static fn ($occurrence): string => $occurrence->interval->start
                ->setTimezone(new DateTimeZone('Europe/Moscow'))
                ->format('Y-m-d H:i'),
            $planned->occurrences(),
        );
    };

    expect($startsOf($schedules[$planA->id()->value]))->toBe([
        '2026-12-22 08:00',
        '2026-12-21 08:45',
    ])->and($startsOf($schedules[$planB->id()->value]))->toBe([
        '2026-12-21 08:00',
        '2026-12-22 08:45',
    ]);
});

it('заменяет список правок и очищает его', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
        PlanRules::fromArray([
            'version' => 1,
            'limits' => ['max_lessons_per_week' => 1],
        ]),
    );

    $action = cycleOverrideAction($scene);
    $action->move(
        new UserId(5),
        $domain->id(),
        $plan->id()->value,
        null,
        1,
        null,
        new CycleSlot(1, Weekday::Tuesday, 2),
    );

    $action->replace(new UserId(5), $domain->id(), [
        [
            'plane_schedule_id' => $plan->id()->value,
            'lesson_number' => 1,
            'action' => 'move',
            'to' => ['week' => 1, 'weekday' => 'WE', 'slot' => 1],
        ],
    ]);

    $fresh = $scene->domains->findById($domain->id());
    expect($fresh->rules()->cycleOverrides()->count())->toBe(1)
        ->and($fresh->rules()->cycleOverrides()->all()[0]->to?->weekday)->toBe(Weekday::Wednesday);

    $action->clear(new UserId(5), $domain->id());

    $cleared = $scene->domains->findById($domain->id());
    expect($cleared->rules()->cycleOverrides()->isEmpty())->toBeTrue()
        ->and($cleared->rules()->toArray())->not->toHaveKey('cycleOverrides');
});

it('сериализует cycleOverrides в rules и отвергает неверный формат', function () {
    $overrides = CycleOverrides::fromArray([
        [
            'plane_schedule_id' => 10,
            'course_id' => 42,
            'lesson_number' => 1,
            'action' => 'move',
            'from' => ['week' => 1, 'weekday' => 'MO', 'slot' => 1],
            'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
        ],
    ]);

    $rules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_lessons_per_day' => 4],
        'cycleOverrides' => $overrides->toArray(),
    ]);

    expect($rules->cycleOverrides()->toArray())->toBe($overrides->toArray());

    expect(fn () => CycleOverrides::fromArray([
        [
            'plane_schedule_id' => 10,
            'course_id' => 42,
            'lesson_number' => 1,
            'action' => 'move',
            'from' => ['week' => 1, 'weekday' => 'MO', 'slot' => 1],
            'to' => null,
        ],
    ]))->toThrow(InvalidScheduleConstraint::class);
});

it('хранит правки отдельным ключом rules и возвращает их в preview штампа', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );

    $action = cycleOverrideAction($scene);
    $action->move(
        new UserId(5),
        $domain->id(),
        $plan->id()->value,
        null,
        1,
        null,
        new CycleSlot(1, Weekday::Friday, 6),
    );

    $fresh = $scene->domains->findById($domain->id());
    $stored = $fresh->rules()->cycleOverrides();

    expect($fresh->rules()->toArray()['cycleOverrides'] ?? null)->toBeArray()
        ->and($stored->count())->toBe(1)
        ->and($stored->all()[0]->action)->toBe(CycleOverrideAction::Move)
        ->and($stored->all()[0]->courseId)->toBe(10)
        ->and($stored->all()[0]->lessonNumber)->toBe(1)
        ->and($stored->all()[0]->from?->toArray())->toBe(['week' => 1, 'weekday' => 'MO', 'slot' => 1])
        ->and($stored->all()[0]->to?->toArray())->toBe(['week' => 1, 'weekday' => 'FR', 'slot' => 6]);

    $preview = $scene->calculator->previewCycleStamp($fresh, $plan, $stored);
    expect($preview)->toHaveCount(1)
        ->and($preview[0]->toArray())->toBe(['week' => 1, 'weekday' => 'FR', 'slot' => 6]);
});
