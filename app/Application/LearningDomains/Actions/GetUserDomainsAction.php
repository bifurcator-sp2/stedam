<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\DTOs\UserDomains;
use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Ports\UserProfilePortInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Все домены, к которым относится текущий пользователь:
 *  - personal — его личный домен (создаётся идемпотентно при отсутствии);
 *  - teacher — собственный group.teacher-домен (только с ролью teacher);
 *  - enrolled — домены, в планы которых он записан активной записью.
 *
 * Записи на планы учитываются без ограничения по роли: источник истины —
 * сама запись в plane_schedules_users, а не назначенная роль.
 *
 * Для enrolled-доменов типа group.teacher отображаемое название собирается
 * из профиля преподавателя-владельца: ФИО, город, страна (только указанные
 * поля). Остальные поля домена не меняются.
 */
final readonly class GetUserDomainsAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private EnsurePersonalDomainAction $ensurePersonalDomain,
        private EnsureTeacherGroupDomainAction $ensureTeacherGroupDomain,
        private UserProfilePortInterface $profiles,
    ) {}

    public function execute(UserId $actorId): UserDomains
    {
        $personal = $this->ensurePersonalDomain->execute($actorId);

        $teacher = null;
        if (in_array('teacher', $this->access->rolesOf($actorId->value), true)) {
            $teacher = $this->ensureTeacherGroupDomain->execute($actorId);
        }

        $enrolled = [];
        foreach ($this->access->enrolledDomainIds([$actorId->value]) as $domainId) {
            $domain = $this->domains->findById(new LearnDomainId($domainId));
            if ($domain !== null) {
                $enrolled[] = $domain;
            }
        }

        usort(
            $enrolled,
            static fn (LearnDomain $a, LearnDomain $b): int
                => $a->id()->value <=> $b->id()->value,
        );

        return new UserDomains(
            $personal,
            $teacher,
            $enrolled,
            $this->enrolledTitles($enrolled),
        );
    }

    /**
     * @param list<LearnDomain> $enrolled
     * @return array<int, string>
     */
    private function enrolledTitles(array $enrolled): array
    {
        $teacherIds = [];

        foreach ($enrolled as $domain) {
            if ($domain->type()->isTeacherGroup()) {
                $teacherIds[$domain->userId()->value] = $domain->userId()->value;
            }
        }

        if ($teacherIds === []) {
            return [];
        }

        $profiles = $this->profiles->profiles(array_values($teacherIds));
        $titles = [];

        foreach ($enrolled as $domain) {
            if (!$domain->type()->isTeacherGroup()) {
                continue;
            }

            $profile = $profiles[$domain->userId()->value] ?? null;
            if ($profile === null) {
                continue;
            }

            $parts = array_filter(
                [$profile['full_name'], $profile['city'], $profile['country']],
                static fn (?string $value): bool => $value !== null && trim($value) !== '',
            );

            if ($parts === []) {
                continue;
            }

            $titles[$domain->id()->value] = implode(', ', $parts);
        }

        return $titles;
    }
}
