<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Actions\UpdateScheduleRuleAction;
use App\Application\Scheduling\Queries\GetScheduleGoalReportQuery;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchedulingScene;

function domainSettingsApiUser(int $id): User
{
    $user = new User();
    $user->id = $id;
    $user->exists = true;

    return $user;
}

function bindDomainSettingsScene(SchedulingScene $scene): void
{
    app()->instance(
        GetLearnDomainAction::class,
        new GetLearnDomainAction($scene->domains, new DomainAccessService($scene->access)),
    );
    app()->instance(
        GetScheduleGoalReportQuery::class,
        new GetScheduleGoalReportQuery(
            $scene->plans,
            $scene->calculator,
            $scene->schedulePlanner,
        ),
    );
}

it('отдаёт шаблоны настроек домена для фронтенда', function () {
    Sanctum::actingAs(domainSettingsApiUser(5));

    $this->getJson('/api/schedule/domain-templates')
        ->assertOk()
        ->assertJsonPath('data.0.key', 'school')
        ->assertJsonPath('data.0.rules.version', 1)
        ->assertJsonPath('data.0.rules.lesson_schedule.weeks.0.start_time', '08:00');

    $this->getJson('/api/schedule/domain-templates/university')
        ->assertOk()
        ->assertJsonPath('data.key', 'university')
        ->assertJsonPath('data.title', 'Вуз');

    $this->getJson('/api/schedule/domain-templates/missing')->assertNotFound();
});

it('отдаёт info рядом с rules в настройках домена', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindDomainSettingsScene($scene);

    Sanctum::actingAs(domainSettingsApiUser(5));

    $this->getJson('/api/learn-domains/' . $domain->id()->value . '/rule')
        ->assertOk()
        ->assertJsonPath('rules.version', 1)
        ->assertJsonPath('info.version.required', true)
        ->assertJsonPath('info.version.type', 'integer')
        ->assertJsonPath('info.limits.fields.max_lessons_per_day.type', 'integer')
        ->assertJsonPath('info.limits.fields.by_weekday.key', 'Код дня недели (MO..SU).')
        ->assertJsonPath('info.slot_difficulty.fields.max.key', 'Код дня недели (MO..SU).')
        ->assertJsonPath('info.slot_difficulty.fields.max.additional_properties.key', 'Номер урока в дневной сетке (1-based, до 48).')
        ->assertJsonPath('info.constraints.fields.sequence.fields.size.allowed_values', [2, 3, 4])
        ->assertJsonPath('info.fill_mode.allowed_values', ['free', 'compact', 'start', 'end', 'full'])
        ->assertJsonPath('info.lesson_schedule.fields.weeks.items.fields.days.key', 'Код дня недели (MO..SU).');
});

it('отдаёт info и после сохранения правил', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    bindDomainSettingsScene($scene);
    app()->instance(UpdateScheduleRuleAction::class, $scene->updateRuleAction());
    app()->instance(LearnDomainRepositoryInterface::class, $scene->domains);

    $rules = $domain->rules()->toArray();
    $rules['fill_mode'] = 'compact';

    Sanctum::actingAs(domainSettingsApiUser(5));

    $this->putJson('/api/learn-domains/' . $domain->id()->value . '/rule', ['rules' => $rules])
        ->assertOk()
        ->assertJsonPath('rules.fill_mode', 'compact')
        ->assertJsonPath('info.fill_mode.allowed_values.1', 'compact')
        ->assertJsonPath('changed_plan_ids', []);
});

it('возвращает отчёт о целях по домену', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $domain = $scene->domains->save($domain->changeRules(
        ScheduleRules::fromArray([
            'version' => 1,
            'availability' => [[
                'weekdays' => ['MO', 'TU', 'WE', 'TH', 'FR'],
                'windows' => [['from' => '08:00', 'to' => '14:00']],
            ]],
            'periodical' => ['enabled' => false],
            'limits' => [
                'max_lessons_per_day' => 6,
                'min_lessons_per_day' => 2,
            ],
            'fill_mode' => 'full',
        ]),
        $scene->clock->now(),
    ));
    $scene->addCourse(10, [101, 102, 103]);
    $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    bindDomainSettingsScene($scene);

    Sanctum::actingAs(domainSettingsApiUser(5));

    $this->getJson(
        '/api/schedule/domains/' . $domain->id()->value
        . '/planning-report?date_from=2026-12-21&date_to=2026-12-23'
    )
        ->assertOk()
        ->assertJsonPath('learn_domain_id', $domain->id()->value)
        ->assertJsonPath('periodical', false)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('goals.min_lessons_per_day.met', false)
        ->assertJsonPath('goals.min_lessons_per_day.failed_days', 3)
        ->assertJsonPath('goals.full_fill.met', false)
        ->assertJsonPath('messages.0', 'Минимум уроков в день не выполнен: дней 3, дефицит 3.')
        ->assertJsonPath('messages.1', 'Полное заполнение не достигнуто: дней 3, свободных слотов 33.');
});
