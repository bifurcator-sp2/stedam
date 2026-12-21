<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Создание группового домена (docs/scheduler.md §2.6).
 *
 * В MVP доступен только group.teacher: у учителя он один и создаётся
 * автоматически, поэтому действие идемпотентно обеспечивает домен и
 * применяет переданные title/description/timezone. group.organization
 * зарезервирован до появления контекста Organization.
 */
final readonly class CreateGroupDomainAction
{
    public function __construct(
        private EnsureTeacherGroupDomainAction $ensureTeacherDomain,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private Clock $clock,
    ) {}

    public function execute(
        UserId $actorId,
        DomainType $type,
        ?DomainTitle $title = null,
        ?DomainDescription $description = null,
        ?Timezone $timezone = null,
    ): LearnDomain {
        if (!$this->access->isEducator($actorId->value)) {
            throw DomainAccessDenied::forAction('create_group_domain');
        }

        if ($type->isPersonal()) {
            throw DomainAccessDenied::forAction('create_personal_domain');
        }

        if (!$type->isTeacherGroup()) {
            // group.organization: ждём контекст Organization (S10).
            throw DomainTypeUnavailable::forType($type->value);
        }

        // group.teacher — домен именно учителя; начальник без роли teacher
        // управляет чужими доменами, но свой teacher-домен ему не создаётся.
        if (!in_array('teacher', $this->access->rolesOf($actorId->value), true)) {
            throw DomainAccessDenied::forAction('create_teacher_domain');
        }

        $domain = $this->ensureTeacherDomain->execute($actorId);

        $now = $this->clock->now();
        $updated = $domain;

        if ($title !== null) {
            $updated = $updated->rename($title, $now);
        }
        if ($description !== null) {
            $updated = $updated->changeDescription($description, $now);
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
