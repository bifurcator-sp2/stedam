<?php

declare(strict_types=1);

use App\Application\LearningDomains\Actions\CreateGroupDomainAction;
use App\Application\LearningDomains\Actions\DeleteGroupDomainAction;
use App\Application\LearningDomains\Actions\GetTeacherGroupDomainAction;
use App\Application\LearningDomains\Actions\ListGroupDomainsAction;
use App\Application\LearningDomains\Actions\UpdateGroupDomainAction;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\Exceptions\DomainHasPlaneSchedules;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\Exceptions\PersonalDomainNotEditable;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use Tests\Support\DomainScene;

function createGroupAction(DomainScene $scene): CreateGroupDomainAction
{
    return new CreateGroupDomainAction(
        $scene->teacherAction(),
        $scene->domains,
        $scene->access,
        $scene->clock,
    );
}

function updateGroupAction(DomainScene $scene): UpdateGroupDomainAction
{
    return new UpdateGroupDomainAction($scene->domains, $scene->access, $scene->clock);
}

function deleteGroupAction(DomainScene $scene): DeleteGroupDomainAction
{
    return new DeleteGroupDomainAction($scene->domains, $scene->access);
}

function getTeacherGroupAction(DomainScene $scene): GetTeacherGroupDomainAction
{
    return new GetTeacherGroupDomainAction($scene->teacherAction(), $scene->access);
}

function listGroupAction(DomainScene $scene): ListGroupDomainsAction
{
    return new ListGroupDomainsAction($scene->domains, $scene->access);
}

it('учитель создаёт свой group.teacher-домен', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    $domain = createGroupAction($scene)->execute(
        actorId: new UserId(5),
        type: DomainType::GroupTeacher,
        title: new DomainTitle('Класс 6 А'),
        description: new DomainDescription('Мой класс'),
        timezone: new Timezone('Asia/Novosibirsk'),
    );

    expect($domain->type())->toBe(DomainType::GroupTeacher)
        ->and($domain->title()->value)->toBe('Класс 6 А')
        ->and($domain->description())->toBe('Мой класс')
        ->and($domain->timezone()->value)->toBe('Asia/Novosibirsk')
        ->and($domain->rules()->maxMinutesPerDay())->toBe(720);
});

it('создание group.teacher идемпотентно не плодит домены', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    $first = createGroupAction($scene)->execute(new UserId(5), DomainType::GroupTeacher);
    $second = createGroupAction($scene)->execute(new UserId(5), DomainType::GroupTeacher);

    expect($second->id()->value)->toBe($first->id()->value)
        ->and(count($scene->domains->domains))->toBe(1);
});

it('GET own teacher-домен возвращает существующий без перезаписи полей и правил', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    $created = createGroupAction($scene)->execute(
        actorId: new UserId(5),
        type: DomainType::GroupTeacher,
        title: new DomainTitle('Мой класс'),
        description: new DomainDescription('Описание класса'),
        timezone: new Timezone('Asia/Novosibirsk'),
    );
    $customRules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 180],
    ]);
    $scene->domains->save($created->changeRules($customRules, $scene->clock->now()));

    $found = getTeacherGroupAction($scene)->execute(new UserId(5));

    expect($found->id()->value)->toBe($created->id()->value)
        ->and($found->title()->value)->toBe('Мой класс')
        ->and($found->description())->toBe('Описание класса')
        ->and($found->timezone()->value)->toBe('Asia/Novosibirsk')
        ->and($found->rules()->maxMinutesPerDay())->toBe(180)
        ->and(count($scene->domains->domains))->toBe(1);
});

it('GET own teacher-домен создаёт домен с дефолтами, если его ещё нет', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    $domain = getTeacherGroupAction($scene)->execute(new UserId(5));

    expect($domain->id())->not->toBeNull()
        ->and($domain->type())->toBe(DomainType::GroupTeacher)
        ->and($domain->userId()->value)->toBe(5)
        ->and($domain->title()->value)->toBe(config('learning_domains.defaults.teacher_title'))
        ->and($domain->rules()->maxMinutesPerDay())->toBe(720)
        ->and(count($scene->domains->domains))->toBe(1);
});

it('GET own teacher-домен недоступен без роли teacher', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];

    expect(fn () => getTeacherGroupAction($scene)->execute(new UserId(9)))
        ->toThrow(DomainAccessDenied::class);

    expect($scene->domains->domains)->toBe([]);
});

it('POST с одним типом group.teacher не затирает существующий домен', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    $created = createGroupAction($scene)->execute(
        actorId: new UserId(5),
        type: DomainType::GroupTeacher,
        title: new DomainTitle('Мой класс'),
        description: new DomainDescription('Описание класса'),
        timezone: new Timezone('Asia/Novosibirsk'),
    );
    $customRules = ScheduleRules::fromArray([
        'version' => 1,
        'limits' => ['max_minutes_per_day' => 120],
    ]);
    $scene->domains->save($created->changeRules($customRules, $scene->clock->now()));

    $again = createGroupAction($scene)->execute(
        actorId: new UserId(5),
        type: DomainType::GroupTeacher,
    );

    expect($again->id()->value)->toBe($created->id()->value)
        ->and($again->title()->value)->toBe('Мой класс')
        ->and($again->description())->toBe('Описание класса')
        ->and($again->timezone()->value)->toBe('Asia/Novosibirsk')
        ->and($again->rules()->maxMinutesPerDay())->toBe(120)
        ->and(count($scene->domains->domains))->toBe(1);
});

it('ученик не может создать групповой домен', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];

    expect(fn () => createGroupAction($scene)->execute(
        new UserId(9),
        DomainType::GroupTeacher,
    ))->toThrow(DomainAccessDenied::class);

    expect($scene->domains->domains)->toBe([]);
});

it('group.organization пока недоступен', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];

    expect(fn () => createGroupAction($scene)->execute(
        new UserId(5),
        DomainType::GroupOrganization,
        new DomainTitle('Школа'),
    ))->toThrow(DomainTypeUnavailable::class);
});

it('владелец редактирует название, описание и таймзону', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];
    $domain = $scene->addTeacherDomain(5, 'Старое название');

    $updated = updateGroupAction($scene)->execute(
        actorId: new UserId(5),
        domainId: $domain->id(),
        title: new DomainTitle('Новое название'),
        description: new DomainDescription('Описание'),
        changeDescription: true,
        timezone: new Timezone('UTC'),
    );

    expect($updated->title()->value)->toBe('Новое название')
        ->and($updated->description())->toBe('Описание')
        ->and($updated->timezone()->value)->toBe('UTC');
});

it('начальник по цепочке редактирует домен учителя', function () {
    $scene = new DomainScene();
    $scene->access->roles = [20 => ['methodologist']];
    $scene->access->managedOwners = [20 => [5, 6]];
    $domain = $scene->addTeacherDomain(5);

    $updated = updateGroupAction($scene)->execute(
        new UserId(20),
        $domain->id(),
        title: new DomainTitle('Переименован методистом'),
    );

    expect($updated->title()->value)->toBe('Переименован методистом');
});

it('посторонний учитель не редактирует чужой домен', function () {
    $scene = new DomainScene();
    $scene->access->roles = [8 => ['teacher']];
    $scene->access->managedOwners = [8 => [8]];
    $domain = $scene->addTeacherDomain(5);

    expect(fn () => updateGroupAction($scene)->execute(
        new UserId(8),
        $domain->id(),
        title: new DomainTitle('Чужое'),
    ))->toThrow(DomainAccessDenied::class);
});

it('владелец редактирует название, описание и таймзону personal-домена', function () {
    $scene = new DomainScene();
    $domain = $scene->addPersonalDomain(5);

    $updated = updateGroupAction($scene)->execute(
        actorId: new UserId(5),
        domainId: $domain->id(),
        title: new DomainTitle('Моё обучение'),
        description: new DomainDescription('Личный домен'),
        changeDescription: true,
        timezone: new Timezone('UTC'),
    );

    expect($updated->title()->value)->toBe('Моё обучение')
        ->and($updated->description())->toBe('Личный домен')
        ->and($updated->timezone()->value)->toBe('UTC');
});

it('не владелец не редактирует personal-домен', function () {
    $scene = new DomainScene();
    $domain = $scene->addPersonalDomain(5);

    expect(fn () => updateGroupAction($scene)->execute(
        new UserId(8),
        $domain->id(),
        title: new DomainTitle('Чужое'),
    ))->toThrow(DomainAccessDenied::class);
});

it('домен с планами удалить нельзя', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];
    $domain = $scene->addTeacherDomain(5);
    $scene->domains->withPlaneSchedules[$domain->id()->value] = true;

    expect(fn () => deleteGroupAction($scene)->execute(new UserId(5), $domain->id()))
        ->toThrow(DomainHasPlaneSchedules::class);

    expect($scene->domains->deleteCalls)->toBe(0);
});

it('пустой group-домен удаляется владельцем', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];
    $domain = $scene->addTeacherDomain(5);

    deleteGroupAction($scene)->execute(new UserId(5), $domain->id());

    expect($scene->domains->findById($domain->id()))->toBeNull()
        ->and($scene->domains->deleteCalls)->toBe(1);
});

it('личный домен удалить нельзя', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];
    $domain = $scene->addPersonalDomain(5);

    expect(fn () => deleteGroupAction($scene)->execute(new UserId(5), $domain->id()))
        ->toThrow(PersonalDomainNotEditable::class);
});

it('администратор видит все групповые домены', function () {
    $scene = new DomainScene();
    $scene->access->roles = [1 => ['admin']];
    $scene->addTeacherDomain(5, 'Домен 5');
    $scene->addTeacherDomain(6, 'Домен 6');
    $scene->addPersonalDomain(5);

    $result = listGroupAction($scene)->execute(new UserId(1));

    expect($result->total)->toBe(2)
        ->and(array_map(
            static fn ($d) => $d->userId()->value,
            $result->items,
        ))->toBe([5, 6]);
});

it('учитель видит только свои групповые домены', function () {
    $scene = new DomainScene();
    $scene->access->roles = [5 => ['teacher']];
    $scene->access->managedOwners = [5 => [5]];
    $scene->addTeacherDomain(5, 'Свой');
    $scene->addTeacherDomain(6, 'Чужой');

    $result = listGroupAction($scene)->execute(new UserId(5));

    expect($result->total)->toBe(1)
        ->and($result->items[0]->title()->value)->toBe('Свой');
});

it('методист видит домены своих учителей', function () {
    $scene = new DomainScene();
    $scene->access->roles = [20 => ['methodologist']];
    $scene->access->managedOwners = [20 => [20, 5, 6]];
    $scene->addTeacherDomain(20, 'Свой методиста');
    $scene->addTeacherDomain(5, 'Учитель 5');
    $scene->addTeacherDomain(6, 'Учитель 6');
    $scene->addTeacherDomain(7, 'Чужой учитель');

    $result = listGroupAction($scene)->execute(new UserId(20));

    expect($result->total)->toBe(3);
});

it('ученик видит групповой домен через запись на план', function () {
    $scene = new DomainScene();
    $scene->access->roles = [9 => ['student']];
    $domain = $scene->addTeacherDomain(5, 'Мой класс');
    $scene->access->enrolled = [9 => [$domain->id()->value]];

    $result = listGroupAction($scene)->execute(new UserId(9));

    expect($result->total)->toBe(1)
        ->and($result->items[0]->id()->value)->toBe($domain->id()->value);
});

it('родитель видит домены, в которые записаны его дети', function () {
    $scene = new DomainScene();
    $scene->access->roles = [30 => ['parent']];
    $scene->access->children = [30 => [9]];
    $domain = $scene->addTeacherDomain(5, 'Класс ребёнка');
    $scene->access->enrolled = [9 => [$domain->id()->value]];

    $result = listGroupAction($scene)->execute(new UserId(30));

    expect($result->total)->toBe(1);
});

it('без ролей и записей список пуст', function () {
    $scene = new DomainScene();
    $scene->addTeacherDomain(5);

    $result = listGroupAction($scene)->execute(new UserId(42));

    expect($result->total)->toBe(0)->and($result->items)->toBe([]);
});

it('поиск фильтрует по названию и описанию', function () {
    $scene = new DomainScene();
    $scene->access->roles = [1 => ['admin']];
    $scene->addTeacherDomain(5, 'Математика 6А');
    $scene->addTeacherDomain(6, 'Литература 6А');

    $result = listGroupAction($scene)->execute(new UserId(1), search: 'математ');

    expect($result->total)->toBe(1)
        ->and($result->items[0]->title()->value)->toBe('Математика 6А');
});

it('пагинация ограничивает страницу, total сохраняется', function () {
    $scene = new DomainScene();
    $scene->access->roles = [1 => ['admin']];

    for ($i = 1; $i <= 5; $i++) {
        $scene->addTeacherDomain(10 + $i, "Домен {$i}");
    }

    $result = listGroupAction($scene)->execute(new UserId(1), page: 2, perPage: 2);

    expect($result->total)->toBe(5)
        ->and(count($result->items))->toBe(2)
        ->and($result->hasMorePages())->toBeTrue();
});
