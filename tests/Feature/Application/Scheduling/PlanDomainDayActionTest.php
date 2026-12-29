<?php

declare(strict_types=1);

use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\ValueObjects\LearnAnswers;
use App\Domain\Learn\ValueObjects\LearnQuestions;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use Tests\Support\SchedulingScene;

it('ставит маркер и не выдаёт уроки сверх открытого блока', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));

    $result = $scene->planDayAction()->execute($domain->id());
    $learns = $scene->learns->all();
    $saved = $scene->domains->findById($domain->id());

    // При записи уже выдан первый урок (занятие). Крон не выдаёт второе
    // занятие, пока первое не пройдено.
    expect($result->daysProcessed)->toBe(1)
        ->and($learns)->toHaveCount(1)
        ->and($learns[0]->lessonId()->value)->toBe(101)
        ->and($scene->learns->scheduleCalls)->toBe(1)
        ->and($saved->scheduledDate()?->getTimestamp())->toBe($scene->clock->now()->getTimestamp());
});

it('повторный запуск в тот же локальный день не создаёт дублей', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));
    $scene->planDayAction()->execute($domain->id());
    $second = $scene->planDayAction()->execute($domain->id());

    expect($second->daysProcessed)->toBe(0)
        ->and($scene->learns->all())->toHaveCount(1)
        ->and($scene->learns->scheduleCalls)->toBe(1);
});

it('после прохождения занятия довыдаёт задания между ним и следующим занятием', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    // 101 — занятие, 102 — задание, 103 — следующее занятие.
    $scene->addCourse(10, [101, 102, 103], assignmentLessonIds: [102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $first = $scene->learns->all()[0];
    markLearnDone($first, $scene->clock->now());

    // Следующий локальный день: крон догоняет открытый блок.
    $scene->clock->setNow(new DateTimeImmutable('2026-12-22 10:00:00 UTC'));
    $result = $scene->planDayAction()->execute($domain->id());

    $learns = $scene->learns->all();
    $byLesson = [];
    foreach ($learns as $learn) {
        $byLesson[$learn->lessonId()->value] = $learn;
    }

    expect($result->daysProcessed)->toBe(1)
        ->and($learns)->toHaveCount(3)
        ->and($byLesson[102]->status()->value)->toBe('created')
        ->and($byLesson[102]->scheduleDate())->toBeNull()
        ->and($byLesson[103]->status()->value)->toBe('scheduled')
        ->and($byLesson[103]->scheduleDate())->not->toBeNull()
        ->and($scene->learns->scheduleCalls)->toBe(2)
        ->and($scene->learns->assignCalls)->toBe(1);
});

it('не ставит маркер, если выдача следующего блока упала', function () {
    $scene = new SchedulingScene();
    $domain = $scene->addTeacherDomain(5);
    $scene->addCourse(10, [101, 102]);

    $plan = $scene->createPlanAction()->execute(
        new UserId(5),
        $domain->id(),
        PlanObject::course(10),
        $scene->moscow('2026-12-21 00:00:00'),
    );
    $scene->enrollAction()->execute(new UserId(5), $plan->id(), new UserId(9));

    $first = $scene->learns->all()[0];
    markLearnDone($first, $scene->clock->now());

    $scene->clock->setNow(new DateTimeImmutable('2026-12-21 10:00:00 UTC'));
    $scene->learns->failOnNextSchedule = true;

    expect(fn () => $scene->planDayAction()->execute($domain->id()))
        ->toThrow(RuntimeException::class);

    expect($scene->domains->findById($domain->id())->scheduledDate())->toBeNull()
        ->and($scene->transaction->rolledBack)->toBeTrue();
});

/**
 * Переводит выданное занятие в done без слушателя LearnStatusChanged.
 * Крон/материализатор сам увидит завершённое занятие.
 */
function markLearnDone(Learn $learn, DateTimeImmutable $now): void
{
    $learn->start(
        SnapshotHash::fromContent('snapshot'),
        LearnQuestions::empty(),
        $now,
    );
    $learn->markDone(LearnAnswers::empty(), $now);
}
