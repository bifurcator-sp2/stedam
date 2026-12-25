<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Queries\GetScheduleCycleTemplateQuery;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchedulingScene;

/**
 * Песочница не требует БД: домен, планы и курсы подменяются in-memory
 * сценарием, но проверяется реальный HTTP-контракт и валидация контроллера.
 */
function sandboxApiUser(int $id): User
{
    $user = new User();
    $user->id = $id;
    $user->exists = true;

    return $user;
}

function bindSandboxScene(SchedulingScene $scene): void
{
    app()->instance(
        GetLearnDomainAction::class,
        new GetLearnDomainAction($scene->domains, new DomainAccessService($scene->access)),
    );

    app()->instance(
        GetScheduleSandboxPreviewQuery::class,
        $scene->sandboxPreviewQuery(),
    );

    app()->instance(
        GetScheduleCycleTemplateQuery::class,
        new GetScheduleCycleTemplateQuery($scene->plans, $scene->sandboxPreviewQuery()),
    );
}

/**
 * @return array<string, mixed>
 */
function sandboxDraftRules(string $startTime): array
{
    return [
        'version' => 1,
        'availability_mode' => 'lessons_breaks',
        'lesson_schedule' => [
            'weekdays' => ['MO'],
            'weeks' => [[
                'start_time' => $startTime,
                'lessons' => [['duration' => 40, 'break' => 5]],
            ]],
        ],
        'limits' => ['max_lessons_per_day' => 6],
        'periodical' => ['enabled' => true, 'period' => 'week', 'periodLength' => 1],
    ];
}

it('POST /api/schedule/sandbox/preview возвращает расписание без записи', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $response = $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
    ]);

    $response->assertOk()
        ->assertJsonPath('learn_domain_id', $domain->id()->value)
        ->assertJsonPath('timezone', 'Europe/Moscow')
        ->assertJsonPath('date_from', '2026-12-21')
        ->assertJsonPath('date_to', '2026-12-21')
        ->assertJsonPath('background_plan_count', 0)
        ->assertJsonPath('comments', [])
        ->assertJsonPath('plans.0.key', 'vp-1')
        ->assertJsonPath('plans.0.status', 'ok')
        ->assertJsonPath('plans.0.scheduled_lessons', 1)
        ->assertJsonPath('plans.0.date_from', '2026-12-21T05:00:00+00:00')
        ->assertJsonPath('days.0.date', '2026-12-21')
        ->assertJsonPath('days.0.slots.0.start_local', '08:00')
        ->assertJsonPath('days.0.slots.0.entries.0.kind', 'sandbox')
        ->assertJsonPath('days.0.slots.0.entries.0.plan_key', 'vp-1')
        ->assertJsonPath('days.0.slots.0.entries.0.lesson_number', 1)
        ->assertJsonPath('days.0.slots.0.entries.0.manual', false);

    expect($scene->plans->saveCalls)->toBe(0)
        ->and($scene->learns->all())->toBe([]);
});

it('принимает manualSchedules виртуального плана', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $response = $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [
                'version' => 1,
                'manualSchedules' => [
                    'vp-1:1' => '2026-12-21T05:00:00Z',
                ],
            ],
        ]],
    ]);

    $response->assertOk()
        ->assertJsonPath('plans.0.status', 'ok')
        ->assertJsonPath('plans.0.scheduled_lessons', 1)
        ->assertJsonPath('plans.0.date_to', '2026-12-21T06:00:00+00:00')
        ->assertJsonPath('days.0.slots.0.start_local', '08:00')
        ->assertJsonPath('days.0.slots.0.entries.0.kind', 'sandbox')
        ->assertJsonPath('days.0.slots.0.entries.0.plan_key', 'vp-1')
        ->assertJsonPath('days.0.slots.0.entries.0.lesson_number', 1)
        ->assertJsonPath('days.0.slots.0.entries.0.manual', true);

    expect(implode(' ', $response->json('comments')))
        ->toContain('Курс A: Ручные постановки');
});

it('отвергает неизвестное поле запроса', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'virtual_plans' => [],
        'sandbox' => true,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['sandbox']);
});

it('отвергает неизвестное поле внутри виртуального плана', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
            'colorIndex' => 3,
        ]],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['virtual_plans.0']);
});

it('передаёт ошибку правил плана как invalid_schedule_constraint', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [
                'version' => 1,
                'unknown_field' => true,
            ],
        ]],
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_schedule_constraint');
});

it('требует авторизации', function () {
    $this->postJson('/api/schedule/sandbox/preview', [])
        ->assertUnauthorized();
});

it('POST /api/schedule/explain-slot объясняет выбранный слот', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $response = $this->postJson('/api/schedule/explain-slot', [
        'learn_domain_id' => $domain->id()->value,
        'date' => '2026-12-21',
        'start_local' => '08:00',
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
    ]);

    $response->assertOk()
        ->assertJsonPath('learn_domain_id', $domain->id()->value)
        ->assertJsonPath('slot.date', '2026-12-21')
        ->assertJsonPath('slot.start_local', '08:00')
        ->assertJsonPath('entries.0.kind', 'sandbox')
        ->assertJsonPath('entries.0.plan_key', 'vp-1')
        ->assertJsonPath('entries.0.lesson_number', 1)
        ->assertJsonPath('entries.0.manual', false);

    expect($response->json('entries.0.explanation.summary'))->toContain('Урок №1')
        ->and($response->json('entries.0.explanation.steps'))->not->toBeEmpty();
});

it('POST /api/schedule/explain-slot возвращает 404 для пустого слота', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/explain-slot', [
        'learn_domain_id' => $domain->id()->value,
        'date' => '2026-12-21',
        'start_local' => '08:00',
    ])->assertNotFound()
        ->assertJsonPath('code', 'schedule_slot_not_found');
});

it('POST /api/schedule/explain-slot работает по боевому расписанию без virtual_plans', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $response = $this->postJson('/api/schedule/explain-slot', [
        'learn_domain_id' => $domain->id()->value,
        'date' => '2026-12-21',
        'start_local' => '08:00',
    ]);

    $response->assertOk()
        ->assertJsonPath('entries.0.kind', 'background')
        ->assertJsonPath('entries.0.lesson_number', 1)
        ->assertJsonPath('entries.0.manual', false);

    expect($response->json('entries.0.explanation.summary'))->toContain('Урок №1');
});


it('применяет domain_rules черновика и не меняет реальный домен', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $before = $scene->domains->findById($domain->id())?->rules()->toArray();
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $response = $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'domain_rules' => sandboxDraftRules('10:00'),
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
    ]);

    $response->assertOk()
        ->assertJsonPath('days.0.slots.0.start_local', '10:00')
        ->assertJsonPath('days.0.slots.0.entries.0.plan_key', 'vp-1');

    expect($scene->domains->findById($domain->id())?->rules()->toArray())->toBe($before)
        ->and($scene->plans->saveCalls)->toBe(0);
});

it('отвергает domain_rules черновика с превышением лимита минут', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-21',
        'domain_rules' => [
            'version' => 1,
            'limits' => ['max_minutes_per_day' => 721],
        ],
        'virtual_plans' => [],
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_schedule_constraint');
});

it('применяет domain_rules черновика в образце цикла', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/cycle-template', [
        'learn_domain_id' => $domain->id()->value,
        'domain_rules' => sandboxDraftRules('10:00'),
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
    ])->assertOk()
        ->assertJsonPath('period_length', 1)
        ->assertJsonPath('weeks.0.days.0.slots.0.start_local', '10:00');
});

it('применяет domain_rules черновика при объяснении слота', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/explain-slot', [
        'learn_domain_id' => $domain->id()->value,
        'date' => '2026-12-21',
        'start_local' => '10:00',
        'domain_rules' => sandboxDraftRules('10:00'),
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
    ])->assertOk()
        ->assertJsonPath('slot.start_local', '10:00')
        ->assertJsonPath('entries.0.plan_key', 'vp-1');
});


it('применяет virtual_cycle_overrides к виртуальному плану в штампе', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/cycle-template', [
        'learn_domain_id' => $domain->id()->value,
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
        'virtual_cycle_overrides' => [[
            'plan_key' => 'vp-1',
            'lesson_number' => 1,
            'action' => 'move',
            'from' => ['week' => 1, 'weekday' => 'MO', 'slot' => 1],
            'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
        ]],
    ])->assertOk()
        ->assertJsonPath('weeks.0.days.1.weekday', 'TU')
        ->assertJsonPath('weeks.0.days.1.slots.1.start_local', '08:45')
        ->assertJsonPath('weeks.0.days.1.slots.1.entries.0.kind', 'sandbox')
        ->assertJsonPath('weeks.0.days.1.slots.1.entries.0.plan_key', 'vp-1')
        ->assertJsonPath('weeks.0.days.1.slots.1.entries.0.lesson_number', 1)
        ->assertJsonPath('weeks.0.days.1.slots.1.entries.0.manual', true);
});

it('добавляет виртуальный урок через virtual_cycle_overrides в образце цикла', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/cycle-template', [
        'learn_domain_id' => $domain->id()->value,
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 2,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [
                'version' => 1,
                'limits' => ['max_lessons_per_week' => 1],
            ],
        ]],
        'virtual_cycle_overrides' => [[
            'plan_key' => 'vp-1',
            'lesson_number' => 2,
            'action' => 'add',
            'to' => ['week' => 1, 'weekday' => 'SU', 'slot' => 1],
        ]],
    ])->assertOk()
        ->assertJsonPath('weeks.0.days.6.weekday', 'SU')
        ->assertJsonPath('weeks.0.days.6.slots.0.entries.0.plan_key', 'vp-1')
        ->assertJsonPath('weeks.0.days.6.slots.0.entries.0.lesson_number', 2)
        ->assertJsonPath('weeks.0.days.6.slots.0.entries.0.manual', true);
});

it('отвергает virtual_cycle_overrides с неверным слотом-источником', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindSandboxScene($scene);

    Sanctum::actingAs(sandboxApiUser(5));

    $this->postJson('/api/schedule/sandbox/preview', [
        'learn_domain_id' => $domain->id()->value,
        'date_from' => '2026-12-21',
        'date_to' => '2026-12-22',
        'virtual_plans' => [[
            'key' => 'vp-1',
            'title' => 'Курс A',
            'lessons_count' => 1,
            'date_from' => '2026-12-21T05:00:00Z',
            'rules' => [],
        ]],
        'virtual_cycle_overrides' => [[
            'plan_key' => 'vp-1',
            'lesson_number' => 1,
            'action' => 'move',
            'from' => ['week' => 1, 'weekday' => 'FR', 'slot' => 1],
            'to' => ['week' => 1, 'weekday' => 'TU', 'slot' => 2],
        ]],
    ])->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_schedule_constraint');
});
