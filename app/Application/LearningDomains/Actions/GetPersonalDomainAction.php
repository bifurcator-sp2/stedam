<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Чтение personal-домена (docs/scheduler.md §2.3.1).
 *
 * Видят владелец и его родители; остальные — отказ. Домен personal у
 * пользователя есть всегда, но если он ещё не создан (старый пользователь
 * до бэкфилла) — возвращается null; вызывающая сторона может запустить
 * EnsurePersonalDomainAction.
 */
final readonly class GetPersonalDomainAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
    ) {}

    public function execute(UserId $actorId, UserId $ownerId): ?LearnDomain
    {
        $isOwner = $actorId->value === $ownerId->value;
        $isParent = in_array(
            $actorId->value,
            $this->access->parentIdsOf($ownerId->value),
            true,
        );

        if (!$isOwner && !$isParent && !$this->access->isAdmin($actorId->value)) {
            throw DomainAccessDenied::forAction('view_personal_domain');
        }

        return $this->domains->findPersonalByUser($ownerId);
    }
}
