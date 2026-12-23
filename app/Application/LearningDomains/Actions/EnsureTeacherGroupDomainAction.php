<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DuplicateDomain;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;

/**
 * Идемпотентно обеспечить учителя его единственным group.teacher-доменом
 * и правилом расписания по умолчанию (docs/scheduler.md §2.3.1, §2.6).
 *
 * Вызывается при назначении роли teacher и бэкфилле. Снятие роли домен не
 * удаляет и не замораживает.
 */
final readonly class EnsureTeacherGroupDomainAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    public function execute(UserId $teacherId): LearnDomain
    {
        $existing = $this->domains->findTeacherGroupByUser($teacherId);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->transaction->transactional(function () use ($teacherId): LearnDomain {
                $domain = LearnDomain::createTeacherGroup(
                    userId: $teacherId,
                    title: new DomainTitle((string) config(
                        'learning_domains.defaults.teacher_title',
                        'Групповые занятия',
                    )),
                    timezone: new Timezone((string) config('app.timezone', 'UTC')),
                    now: $this->clock->now(),
                    rules: ScheduleRules::defaultForDomain(
                        maxLessonsPerDay: (int) config(
                            'learning_domains.defaults.max_lessons_per_day',
                            6,
                        ),
                    ),
                );

                return $this->domains->save($domain);
            });
        } catch (DuplicateDomain $e) {
            $existing = $this->domains->findTeacherGroupByUser($teacherId);
            if ($existing === null) {
                throw $e;
            }

            return $existing;
        }
    }
}
