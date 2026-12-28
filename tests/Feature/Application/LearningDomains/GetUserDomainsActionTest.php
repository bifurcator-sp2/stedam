<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\GetUserDomainsAction;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\ValueObjects\UserId;
use Tests\Support\DomainScene;

function getUserDomainsAction(DomainScene $scene): GetUserDomainsAction
{
    return $scene->userDomainsAction();
}

it('возвращает personal-домен и пустые teacher/enrolled для обычного пользователя', function () {
    $scene = new DomainScene();
    $scene->access->roles = [42 => []];

    $result = getUserDomainsAction($scene)->execute(new UserId(42));

    expect($result->personal->type())->toBe(DomainType::Personal)
        ->and($result->personal->userId()->value)->toBe(42)
        ->and($result->teacher)->toBeNull()
        ->and($result->enrolled)->toBe([])
        ->and(count($scene->domains->domains))->toBe(1);
});

it('возвращает group.teacher-домен только пользователю с ролью teacher', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    $result = getUserDomainsAction($scene)->execute(new UserId(5));

    expect($result->teacher)->not->toBeNull()
        ->and($result->teacher->type())->toBe(DomainType::GroupTeacher)
        ->and($result->teacher->userId()->value)->toBe(5)
        ->and($result->personal->type())->toBe(DomainType::Personal);
});

it('не создаёт teacher-домен без роли teacher', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['student']];

    $result = getUserDomainsAction($scene)->execute(new UserId(5));

    expect($result->teacher)->toBeNull()
        ->and(array_filter(
            $scene->domains->domains,
            static fn ($domain): bool => $domain->type() === DomainType::GroupTeacher,
        ))->toBe([]);
});

it('добавляет домены активных записей на планы в отдельный список', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];

    $first = $scene->addTeacherDomain(5, 'Первый');
    $second = $scene->addTeacherDomain(6, 'Второй');
    $scene->access->enrolled = [9 => [
        $second->id()->value,
        $first->id()->value,
        999999,
    ]];

    $result = getUserDomainsAction($scene)->execute(new UserId(9));

    expect(array_map(
        static fn ($domain): int => $domain->id()->value,
        $result->enrolled,
    ))->toBe([$first->id()->value, $second->id()->value]);
});

it('строит title enrolled teacher-домена из ФИО, города и страны преподавателя', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];

    $domain = $scene->addTeacherDomain(5, 'Класс 6 А');
    $scene->access->enrolled = [9 => [$domain->id()->value]];
    $scene->userProfiles->profiles[5] = [
        'full_name' => 'Бурова Ева Изабеллаовна',
        'city' => 'Пекин',
        'country' => 'Китай',
    ];

    $result = getUserDomainsAction($scene)->execute(new UserId(9));

    expect($result->titleFor($domain))->toBe('Бурова Ева Изабеллаовна, Пекин, Китай')
        ->and($result->titleFor($result->personal))->toBe('Личное обучение');
});

it('включает в title только указанные поля профиля преподавателя', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];

    $domain = $scene->addTeacherDomain(5, 'Класс 6 А');
    $scene->access->enrolled = [9 => [$domain->id()->value]];
    $scene->userProfiles->profiles[5] = [
        'full_name' => 'Иванов Иван Иванович',
        'city' => null,
        'country' => 'Россия',
    ];

    $result = getUserDomainsAction($scene)->execute(new UserId(9));

    expect($result->titleFor($domain))->toBe('Иванов Иван Иванович, Россия');
});

it('оставляет title домена, если профиль преподавателя пуст', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];

    $domain = $scene->addTeacherDomain(5, 'Класс 6 А');
    $scene->access->enrolled = [9 => [$domain->id()->value]];
    $scene->userProfiles->profiles[5] = [
        'full_name' => null,
        'city' => null,
        'country' => null,
    ];

    $result = getUserDomainsAction($scene)->execute(new UserId(9));

    expect($result->titleFor($domain))->toBe('Класс 6 А');
});
