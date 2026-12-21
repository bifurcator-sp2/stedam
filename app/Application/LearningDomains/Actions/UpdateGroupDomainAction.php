<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Редактирование домена (docs/scheduler.md §2.3.1, §2.6).
 *
 * Personal-домен редактирует только его владелец; group.teacher — владелец
 * и его начальники по цепочке. Редактируются title, description, timezone.
 * Удаление personal-домена по-прежнему запрещено (DeleteGroupDomainAction).
 */
final readonly class UpdateGroupDomainAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private Clock $clock,
    ) {}

    public function execute(
        UserId $actorId,
        LearnDomainId $domainId,
        ?DomainTitle $title = null,
        ?DomainDescription $description = null,
        bool $changeDescription = false,
        ?Timezone $timezone = null,
    ): LearnDomain {
        $domain = $this->domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($domainId->value);

        if ($domain->isPersonal()) {
            if (!$domain->userId()->equals($actorId)) {
                throw DomainAccessDenied::forDomain($domainId->value);
            }
        } elseif (!$this->access->canManageOwnedDomain($actorId->value, $domain->userId()->value)) {
            throw DomainAccessDenied::forDomain($domainId->value);
        }

        $now = $this->clock->now();
        $updated = $domain;

        if ($title !== null) {
            $updated = $updated->rename($title, $now);
        }
        if ($changeDescription) {
            $updated = $updated->changeDescription($description ?? DomainDescription::empty(), $now);
        }
        if ($timezone !== null) {
            $updated = $updated->changeTimezone($timezone, $now);
        }

        if ($updated !== $domain) {
            return $this->domains->save($updated);
        }

        return $domain;
    }
}
