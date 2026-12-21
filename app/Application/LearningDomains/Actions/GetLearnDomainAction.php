<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Чтение домена с проверкой видимости (docs/scheduler.md §2.3.1, §2.6).
 *
 * personal — владелец, родители, admin; group — цепочка владельца и
 * ученики/родители через активную запись на план.
 */
final readonly class GetLearnDomainAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessService $access,
    ) {}

    public function execute(UserId $actorId, LearnDomainId $domainId): LearnDomain
    {
        $domain = $this->domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($domainId->value);

        if (!$this->access->canView($domain, $actorId)) {
            throw DomainAccessDenied::forDomain($domainId->value);
        }

        return $domain;
    }
}
