<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\Exceptions\DomainHasPlaneSchedules;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\Exceptions\PersonalDomainNotEditable;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Удаление группового домена (docs/scheduler.md §2.3.1, §2.6).
 *
 * Домен с любыми учебными планами (включая мягко удалённые) удалить нельзя:
 * история планов и learns остаётся. Личный домен не удаляется.
 */
final readonly class DeleteGroupDomainAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
    ) {}

    public function execute(UserId $actorId, LearnDomainId $domainId): void
    {
        $domain = $this->domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($domainId->value);

        if ($domain->isPersonal()) {
            throw PersonalDomainNotEditable::forId($domainId->value);
        }

        if (!$this->access->canManageOwnedDomain($actorId->value, $domain->userId()->value)) {
            throw DomainAccessDenied::forDomain($domainId->value);
        }

        if ($this->domains->hasPlaneSchedules($domainId)) {
            throw DomainHasPlaneSchedules::forId($domainId->value);
        }

        $this->domains->delete($domainId);
    }
}
