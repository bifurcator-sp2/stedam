<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Собственный group.teacher-домен текущего учителя (docs/scheduler-api-spec.md §1.2.1).
 *
 * Возвращает существующий домен без изменения его полей/правил, а при
 * отсутствии идемпотентно создаёт домен с дефолтами через
 * EnsureTeacherGroupDomainAction.
 */
final readonly class GetTeacherGroupDomainAction
{
    public function __construct(
        private EnsureTeacherGroupDomainAction $ensureTeacherDomain,
        private DomainAccessPortInterface $access,
    ) {}

    public function execute(UserId $actorId): LearnDomain
    {
        if (!in_array('teacher', $this->access->rolesOf($actorId->value), true)) {
            throw DomainAccessDenied::forAction('view_teacher_domain');
        }

        return $this->ensureTeacherDomain->execute($actorId);
    }
}
