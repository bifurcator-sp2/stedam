<?php

declare(strict_types=1);

use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\InvalidDomainDescription;
use App\Domain\LearningDomains\Exceptions\InvalidDomainTitle;
use App\Domain\LearningDomains\Exceptions\InvalidTimezone;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;

function learningDomainNow(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-12-17 10:00:00 UTC');
}

it('знает типы доменов', function () {
    expect(DomainType::values())->toBe([
        'personal',
        'group.teacher',
        'group.organization',
    ])
        ->and(DomainType::Personal->isPersonal())->toBeTrue()
        ->and(DomainType::Personal->isGroup())->toBeFalse()
        ->and(DomainType::GroupTeacher->isGroup())->toBeTrue()
        ->and(DomainType::Personal->isEditableByOwner())->toBeTrue()
        ->and(DomainType::GroupTeacher->isEditableByOwner())->toBeTrue();
});

it('валидирует название домена', function () {
    expect(fn () => new DomainTitle('   '))->toThrow(InvalidDomainTitle::class)
        ->and(fn () => new DomainTitle(str_repeat('a', 256)))->toThrow(InvalidDomainTitle::class)
        ->and((new DomainTitle('Класс 6 А'))->value)->toBe('Класс 6 А');
});

it('валидирует описание домена', function () {
    expect(fn () => new DomainDescription(str_repeat('a', 5001)))
        ->toThrow(InvalidDomainDescription::class)
        ->and(DomainDescription::empty()->value)->toBeNull();
});

it('принимает только IANA timezone', function () {
    expect((new Timezone('Europe/Moscow'))->value)->toBe('Europe/Moscow')
        ->and(fn () => new Timezone('MSK'))->toThrow(InvalidTimezone::class)
        ->and(fn () => new Timezone(''))->toThrow(InvalidTimezone::class);
});

it('создаёт personal-домен, поля которого редактирует владелец', function () {
    $domain = LearnDomain::createPersonal(
        new UserId(1),
        new DomainTitle('Личное обучение'),
        new Timezone('Europe/Moscow'),
        learningDomainNow(),
    );

    expect($domain->id())->toBeNull()
        ->and($domain->type())->toBe(DomainType::Personal)
        ->and($domain->isPersonal())->toBeTrue()
        ->and($domain->scheduledDate())->toBeNull();

    $renamed = $domain->rename(new DomainTitle('Другое'), learningDomainNow());
    $described = $renamed->changeDescription(new DomainDescription('Моё обучение'), learningDomainNow());
    $moved = $described->changeTimezone(new Timezone('UTC'), learningDomainNow());

    expect($renamed->title()->value)->toBe('Другое')
        ->and($described->description())->toBe('Моё обучение')
        ->and($moved->timezone()->value)->toBe('UTC');
});

it('редактирует group.teacher-домен и меняет время/таймзону', function () {
    $domain = LearnDomain::createTeacherGroup(
        new UserId(2),
        new DomainTitle('Групповые занятия'),
        new Timezone('Europe/Moscow'),
        learningDomainNow(),
    )->withId(new LearnDomainId(10));

    $renamed = $domain->rename(new DomainTitle('Класс 6 А'), learningDomainNow());

    expect($renamed->id()->value)->toBe(10)
        ->and($renamed->title()->value)->toBe('Класс 6 А')
        ->and($renamed->updatedAt())->toEqual(learningDomainNow());

    $described = $renamed->changeDescription(
        new DomainDescription('Описание'),
        learningDomainNow(),
    );
    expect($described->description())->toBe('Описание');

    $cleared = $described->changeDescription(DomainDescription::empty(), learningDomainNow());
    expect($cleared->description())->toBeNull();

    $moved = $cleared->changeTimezone(new Timezone('Asia/Novosibirsk'), learningDomainNow());
    expect($moved->timezone()->value)->toBe('Asia/Novosibirsk');
});

it('не изменяет домен, если значение совпадает', function () {
    $domain = LearnDomain::createTeacherGroup(
        new UserId(2),
        new DomainTitle('Класс'),
        new Timezone('Europe/Moscow'),
        learningDomainNow(),
    );

    expect($domain->rename(new DomainTitle('Класс'), learningDomainNow()))->toBe($domain)
        ->and($domain->changeTimezone(new Timezone('Europe/Moscow'), learningDomainNow()))->toBe($domain);
});

it('отмечает последний спланированный день', function () {
    $domain = LearnDomain::createTeacherGroup(
        new UserId(2),
        new DomainTitle('Класс'),
        new Timezone('Europe/Moscow'),
        learningDomainNow(),
    );

    $marked = $domain->markScheduledDate(new DateTimeImmutable('2026-12-17 21:00:00 UTC'));

    expect($marked->scheduledDate()?->format(DATE_ATOM))->toBe('2026-12-17T21:00:00+00:00')
        ->and($marked->updatedAt()->format(DATE_ATOM))->toBe('2026-12-17T21:00:00+00:00');
});
