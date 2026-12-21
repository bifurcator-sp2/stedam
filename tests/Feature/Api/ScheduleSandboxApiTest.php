<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Services\DomainAccessService;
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
