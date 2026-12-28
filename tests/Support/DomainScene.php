<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Actions\EnsureTeacherGroupDomainAction;
use App\Application\LearningDomains\Actions\GetUserDomainsAction;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use DateTimeImmutable;
use Tests\Support\Fakes\FakeDomainAccessPort;
use Tests\Support\Fakes\FakeTransactionManager;
use Tests\Support\Fakes\FakeUserProfilePort;
use Tests\Support\Fakes\InMemoryLearnDomainRepository;

/**
 * Подмены для тестов Application-слоя LearningDomains.
 */
final class DomainScene
{
    public FakeTransactionManager $transaction;

    public InMemoryLearnDomainRepository $domains;

    public FakeDomainAccessPort $access;

    public FakeUserProfilePort $userProfiles;

    public FrozenClock $clock;

    public function __construct()
    {
        $this->transaction = new FakeTransactionManager();
        $this->domains = new InMemoryLearnDomainRepository();
        $this->access = new FakeDomainAccessPort();
        $this->userProfiles = new FakeUserProfilePort();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-17 10:00:00 UTC'));
    }

    public function personalAction(): EnsurePersonalDomainAction
    {
        return new EnsurePersonalDomainAction(
            $this->domains,
            $this->transaction,
            $this->clock,
        );
    }

    public function teacherAction(): EnsureTeacherGroupDomainAction
    {
        return new EnsureTeacherGroupDomainAction(
            $this->domains,
            $this->transaction,
            $this->clock,
        );
    }

    public function userDomainsAction(): GetUserDomainsAction
    {
        return new GetUserDomainsAction(
            $this->domains,
            $this->access,
            $this->personalAction(),
            $this->teacherAction(),
            $this->userProfiles,
        );
    }

    public function addTeacherDomain(int $ownerId, string $title = 'Класс'): LearnDomain
    {
        return $this->domains->add(
            LearnDomain::createTeacherGroup(
                new UserId($ownerId),
                new DomainTitle($title),
                new Timezone('Europe/Moscow'),
                $this->clock->now(),
            ),
        );
    }

    public function addPersonalDomain(int $ownerId): LearnDomain
    {
        return $this->domains->add(
            LearnDomain::createPersonal(
                new UserId($ownerId),
                new DomainTitle('Личное обучение'),
                new Timezone('Europe/Moscow'),
                $this->clock->now(),
            ),
        );
    }
}
