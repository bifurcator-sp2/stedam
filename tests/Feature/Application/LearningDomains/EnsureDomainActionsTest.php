<?php

declare(strict_types=1);

use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\ValueObjects\UserId;
use Tests\Support\DomainScene;

it('создаёт personal-домен и правила по умолчанию', function () {
    $scene = new DomainScene();

    $domain = $scene->personalAction()->execute(new UserId(1));

    expect($domain->id())->not->toBeNull()
        ->and($domain->type())->toBe(DomainType::Personal)
        ->and($domain->userId()->value)->toBe(1)
        ->and($domain->timezone()->value)->toBe(config('app.timezone'))
        ->and($domain->rules()->maxMinutesPerDay())->toBe(0)
        ->and($domain->rules()->maxLessonsPerDay())->toBe(6)
        ->and($scene->transaction->calls)->toBe(1);
});

it('повторный вызов не создаёт второй personal-домен', function () {
    $scene = new DomainScene();

    $first = $scene->personalAction()->execute(new UserId(1));
    $second = $scene->personalAction()->execute(new UserId(1));

    expect($second->id()->value)->toBe($first->id()->value)
        ->and(count($scene->domains->domains))->toBe(1)
        ->and($scene->domains->saveCalls)->toBe(1);

    expect($second->rules()->maxLessonsPerDay())->toBe(6);
});

it('создаёт group.teacher-домен и правила по умолчанию', function () {
    $scene = new DomainScene();

    $domain = $scene->teacherAction()->execute(new UserId(7));

    expect($domain->id())->not->toBeNull()
        ->and($domain->type())->toBe(DomainType::GroupTeacher)
        ->and($domain->rules()->maxLessonsPerDay())->toBe(6);
});

it('повторный вызов не создаёт второй group.teacher-домен', function () {
    $scene = new DomainScene();

    $first = $scene->teacherAction()->execute(new UserId(7));
    $second = $scene->teacherAction()->execute(new UserId(7));

    expect($second->id()->value)->toBe($first->id()->value)
        ->and(count($scene->domains->domains))->toBe(1)
        ->and($scene->domains->saveCalls)->toBe(1);
});

it('при гонке возвращает уже созданный домен', function () {
    $scene = new DomainScene();

    $existing = $scene->addPersonalDomain(1);

    // Первый поиск «прячется», save упирается в уникальность,
    // action ловит DuplicateDomain и возвращает существующий домен.
    $scene->domains->hidePersonalOnNextFind = true;

    $result = $scene->personalAction()->execute(new UserId(1));

    expect($result->id()->value)->toBe($existing->id()->value)
        ->and($scene->transaction->calls)->toBe(1)
        ->and($scene->transaction->rolledBack)->toBeTrue()
        ->and($result->rules()->maxLessonsPerDay())->toBe(6);
});
